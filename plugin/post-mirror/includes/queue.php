<?php

/**
 * Saved work steps, the worker, and health reporting.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

/**
 * @param list<array{id: mixed, reason: mixed}> $entries
 */
function pmir_record_seen(string $outcome, array $entries, int $now): void
{
    global $wpdb;
    foreach ($entries as $entry) {
        pmir_db_write($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}pmir_seen_posts (urn, outcome, reason, first_seen, last_seen, seen)
             VALUES (%s, %s, %s, %d, %d, 1)
             ON DUPLICATE KEY UPDATE outcome = VALUES(outcome), reason = VALUES(reason),
                 last_seen = VALUES(last_seen), seen = seen + 1",
            (string) $entry['id'],
            (string) $outcome,
            (string) $entry['reason'],
            (int) $now,
            (int) $now,
        ));
    }
}

/** Record when a pending job first has all images, links and text in place. */
function pmir_mark_ready_if_done(mixed $urn): void
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $job = pmir_db_row($wpdb->prepare(
        "SELECT links_ready, ready_at FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s AND state = 'pending'",
        $urn,
    ));
    if ($job === null || (int) $job->links_ready === 0 || (int) $job->ready_at > 0) {
        return;
    }
    $waiting = (int) pmir_db_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL",
        $urn,
    ));
    if ($waiting > 0) {
        return;
    }
    pmir_db_update($jobs, ['ready_at' => time()], ['urn' => $urn, 'state' => 'pending', 'ready_at' => 0]);
}

function pmir_iso_time(mixed $timestamp): string
{
    return gmdate('c', (int) $timestamp);
}

/**
 * What an administrator needs to know about stalled or failed work.
 *
 * @return array{ok: bool, failed: int, blocked: int, stalled: int, oldest_ready: string|null, last_run: string|null, messages: list<string>}
 */
function pmir_health(): array
{
    global $wpdb;
    $now = time();
    $failed = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE state = 'failed'");
    $blocked = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE state = 'blocked'");
    $last_run = get_option('pmir_last_run', null);
    $last_run_at = is_array($last_run) ? (int) ($last_run['at'] ?? 0) : 0;
    $threshold = $now - 900;
    $stalled = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs j
         WHERE j.state = 'pending' AND j.links_ready = 1 AND j.ready_at > 0
           AND j.ready_at <= %d AND (%d = 0 OR %d < j.ready_at)
           AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL)",
        $threshold,
        $last_run_at,
        $last_run_at,
    ));
    $oldest_ready = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT MIN(j.ready_at) FROM {$wpdb->prefix}pmir_jobs j
         WHERE j.state = 'pending' AND j.links_ready = 1 AND j.ready_at > 0
           AND j.ready_at <= %d AND (%d = 0 OR %d < j.ready_at)
           AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL)",
        $threshold,
        $last_run_at,
        $last_run_at,
    ));
    $messages = [];
    $setup = pmir_setup_message();
    if ($setup !== '') {
        $messages[] = $setup;
    }
    if ($failed > 0) {
        $messages[] = sprintf(
            /* translators: %d: number of posts. */
            __('%d post(s) failed to import. Open Settings > Post Mirror to see the reason and retry.', 'post-mirror'),
            $failed,
        );
    }
    if ($blocked > 0) {
        $messages[] = sprintf(
            /* translators: %d: number of posts. */
            __('%d post(s) are blocked because LinkedIn keeps reporting an image as unavailable. Open Settings > Post Mirror to retry.', 'post-mirror'),
            $blocked,
        );
    }
    if ($stalled > 0) {
        $messages[] = sprintf(
            /* translators: 1: number of posts, 2: date and time. */
            __('%1$d post(s) have been ready to import for more than 15 minutes, and the worker has not run since %2$s. Check WP-Cron and the loopback test under Tools > Site Health.', 'post-mirror'),
            $stalled,
            pmir_iso_time($oldest_ready),
        );
    }
    return [
        'ok' => $messages === [],
        'failed' => $failed,
        'blocked' => $blocked,
        'stalled' => $stalled,
        'oldest_ready' => $oldest_ready > 0 ? pmir_iso_time($oldest_ready) : null,
        'last_run' => $last_run_at > 0 ? pmir_iso_time($last_run_at) : null,
        'messages' => $messages,
    ];
}

/** Ask WP-Cron for a worker, and let it start a non-blocking request when the site allows it. */
function pmir_schedule_work(): void
{
    update_option('pmir_last_asked', time(), false);
    if (pmir_is_falsy(wp_next_scheduled('pmir_worker'))) {
        wp_schedule_single_event(time(), 'pmir_worker');
    }
    if (!wp_installing() && !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)) {
        spawn_cron();
    }
}

/**
 * When any WP-Cron run ends with our work still due, ask wp-cron.php for another
 * round. spawn_cron() does nothing inside WP-Cron, and it is refused while another
 * plugin's job runs, so without this the work would wait for a visit.
 */
function pmir_cron_on_shutdown(): void
{
    if (!wp_doing_cron()) {
        return;
    }
    // This request read the events when it began. Another may have added ours since.
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('cron', 'options');
    $next = wp_next_scheduled('pmir_worker');
    $gmt_time = microtime(true);
    if ($next === false || $next === 0 || $next > $gmt_time) {
        return;
    }
    $lock = (float) (wp_using_ext_object_cache()
        ? wp_cache_get('doing_cron', 'transient', true) : get_transient('doing_cron'));
    if ($lock + (int) constant('WP_CRON_LOCK_TIMEOUT') > $gmt_time) {
        return; // Another run is going, and does this when it ends.
    }
    $doing_wp_cron = sprintf('%.22F', $gmt_time);
    set_transient('doing_cron', $doing_wp_cron);
    $cron_url = add_query_arg('doing_wp_cron', $doing_wp_cron, site_url('wp-cron.php'));
    /** @var array{url: string, args: array<string, mixed>} $cron_request */
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
    $cron_request = apply_filters('cron_request', [
        'url' => $cron_url,
        'key' => $doing_wp_cron,
        'args' => [
            'timeout' => 0.01,
            'blocking' => false,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
            'sslverify' => apply_filters('https_local_ssl_verify', false, $cron_url),
        ],
    ], $doing_wp_cron);
    wp_remote_post($cron_request['url'], $cron_request['args']);
}

/** Do one bounded round in this request, for sites that cannot call themselves. */
function pmir_run_inline_work(): void
{
    if (apply_filters('pmir_inline_work', true)) {
        pmir_work();
    }
}

function pmir_next_job(): ?stdClass
{
    global $wpdb;
    return pmir_db_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pmir_jobs j WHERE j.state = 'pending' AND j.retry_at <= %d AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->prefix}pmir_images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL
              AND (i.url IS NULL OR i.expires <= %d)
         ) ORDER BY j.published_ms, j.urn LIMIT 1",
        time(),
        time() + 5,
    ));
}

/** The longest a job's next step could wait for the network, to see whether it fits the round. */
function pmir_step_longest_wait(stdClass $job): float
{
    global $wpdb;
    $waiting = pmir_db_var($wpdb->prepare(
        "SELECT 1 FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL LIMIT 1",
        $job->urn,
    ));
    if ($waiting !== null) {
        return (float) PMIR_IMAGE_TIMEOUT;
    }
    if ((int) $job->links_ready === 0) {
        $spent = max(0, (int) ($job->links_spent_ms ?? 0)) / 1000.0;
        return max(0.0, min((float) PMIR_LINK_TIMEOUT, (float) PMIR_POST_LINK_BUDGET - $spent));
    }
    return 0.0;
}

function pmir_work(): void
{
    global $wpdb;
    ignore_user_abort(true);
    // MySQL drops this lock with the connection, so a killed worker can't hold it.
    $lock = 'pmir_' . md5($wpdb->dbname . $wpdb->prefix);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
        return;
    }
    $started = microtime(true);
    $deadline = $started + (float) PMIR_ROUND_BUDGET;
    $steps = 0;
    $longest = 0;
    $more = false;
    try {
        try {
            while (($job = pmir_next_job()) !== null) {
                if ($steps > 0 && microtime(true) + pmir_step_longest_wait($job) > $deadline) {
                    break;
                }
                $step_started = microtime(true);
                pmir_step($job, $deadline);
                $steps++;
                $longest = max($longest, microtime(true) - $step_started);
            }
        } catch (Throwable $e) {
            // The queue could not record the step or its failure; let a later round try again.
        }
        update_option('pmir_last_run', [
            'at' => time(),
            'steps' => $steps,
            'seconds' => round(microtime(true) - $started, 1),
            'longest_step' => round($longest, 1),
            'peak_mb' => round(memory_get_peak_usage(true) / 1048576),
        ], false);
        try {
            $more = pmir_next_job() !== null;
        } catch (Throwable $e) {
            $more = false;
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    if ($more) {
        pmir_schedule_work();
    }
}

/** Resolve one saved link step for a post, updating the stored label and destination. */
function pmir_resolve_next_link(stdClass $job, ?float $deadline = null): void
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $links = pmir_table('links');
    $budget_ms = (int) round(PMIR_POST_LINK_BUDGET * 1000);
    $link_timeout_ms = (int) round(PMIR_LINK_TIMEOUT * 1000);
    $now_ms = (int) round(microtime(true) * 1000);
    $spent_ms = max(0, (int) ($job->links_spent_ms ?? 0));
    $killed_started_ms = (int) ($job->links_started_ms ?? 0);
    if ($killed_started_ms > 0) {
        // A previous worker set the marker and never cleared it, so the lookup
        // was stopped. Charge the time it could have used, up to its timeout.
        $spent_ms += min($link_timeout_ms, max(0, $now_ms - $killed_started_ms));
        pmir_db_update($jobs, ['links_spent_ms' => $spent_ms, 'links_started_ms' => 0], ['urn' => $job->urn]);
    }
    if ($spent_ms >= $budget_ms) {
        pmir_db_write($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_links SET destination = url, label = url, resolved = 1 WHERE post_urn = %s AND resolved = 0",
            $job->urn,
        ));
        pmir_db_update($jobs, ['links_ready' => 1, 'links_started_ms' => 0], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $row = pmir_db_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s AND resolved = 0 ORDER BY position LIMIT 1",
        $job->urn,
    ));
    if ($row === null) {
        pmir_db_update($jobs, ['links_ready' => 1, 'links_started_ms' => 0], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $remaining_ms = max(1, $budget_ms - $spent_ms);
    $timeout_ms = min($link_timeout_ms, $remaining_ms);
    if ($deadline !== null) {
        $round_ms = (int) floor(($deadline - microtime(true)) * 1000);
        $timeout_ms = max(1, min($timeout_ms, $round_ms));
    }
    $started_ms = (int) round(microtime(true) * 1000);
    pmir_db_update($jobs, ['links_started_ms' => $started_ms], ['urn' => $job->urn]);
    try {
        [$destination, $label] = pmir_resolve_link($row->url, null, null, microtime(true) + $timeout_ms / 1000.0);
    } catch (Throwable $e) {
        $destination = $row->url;
        $label = $row->url;
    }
    $elapsed_ms = (int) round(microtime(true) * 1000) - $started_ms;
    $spent_ms += max(0, min($timeout_ms, $elapsed_ms));
    pmir_db_update($links, [
        'destination' => (string) $destination,
        'label' => (string) $label,
        'resolved' => 1,
    ], ['post_urn' => $job->urn, 'position' => $row->position]);
    pmir_db_update($jobs, [
        'links_spent_ms' => $spent_ms,
        'links_started_ms' => 0,
    ], ['urn' => $job->urn]);
    $pending = (int) pmir_db_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s AND resolved = 0",
        $job->urn,
    ));
    if ($pending === 0) {
        pmir_db_update($jobs, ['links_ready' => 1], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
    }
}

/** Import one image, resolve one link, or create the post when all its work is in place. */
function pmir_step(stdClass $job, ?float $deadline = null): void
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $links = pmir_table('links');
    $attempt = (int) $job->attempts + 1;
    // Count the attempt first: if the host kills this request there is nothing
    // left to report it, and the same step must not be tried forever.
    $last = $attempt >= PMIR_MAX_ATTEMPTS;
    pmir_db_update($jobs, [
        'attempts' => $attempt,
        'retry_at' => $last ? 0 : time() + min(60 * 2 ** ($attempt - 1), 3600),
        'state' => $last ? 'failed' : 'pending',
        'error' => __('The request was stopped before this step finished', 'post-mirror'),
    ], ['urn' => $job->urn]);
    $image = null;
    try {
        $found = pmir_find_post((string) $job->urn, pmir_post_slug((string) $job->urn));
        if (!pmir_is_falsy($found['id']) && $found['complete']) {
            pmir_db_delete($images, ['post_urn' => $job->urn]);
            pmir_db_delete($links, ['post_urn' => $job->urn]);
            pmir_db_update($jobs, [
                'state' => 'imported',
                'wp_id' => (int) $found['id'],
                'payload' => null,
                'attempts' => 0,
                'retry_at' => 0,
                'error' => null,
            ], ['urn' => $job->urn]);
            return;
        }
        $image = pmir_db_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL ORDER BY position LIMIT 1",
            $job->urn,
        ));
        $done = ['attempts' => 0, 'retry_at' => 0, 'error' => null, 'state' => 'pending'];
        if ($image !== null) {
            $id = pmir_import_image($image, $deadline);
            pmir_db_update(
                $images,
                ['attachment_id' => $id, 'url' => null, 'expires' => null],
                ['post_urn' => $image->post_urn, 'position' => $image->position],
            );
        } elseif ((int) $job->links_ready === 0) {
            pmir_resolve_next_link($job, $deadline);
        } else {
            $done = ['state' => 'imported', 'wp_id' => pmir_create_post($job), 'payload' => null] + $done;
        }
        pmir_db_update($jobs, $done, ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
    } catch (PmirPermanentImportException $e) {
        $message = (string) preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?<redacted>', $e->getMessage());
        pmir_db_update($jobs, [
            'attempts' => PMIR_MAX_ATTEMPTS,
            'retry_at' => 0,
            'state' => 'failed',
            'error' => sprintf(
                /* translators: %s: error message. */
                __('parse stored post: %s', 'post-mirror'),
                mb_substr($message, 0, 300),
            ),
        ], ['urn' => $job->urn]);
    } catch (Throwable $e) {
        if ($image !== null && !$e instanceof PmirDatabaseException && !$e instanceof PmirImageTimeLimitException) {
            // A refused signed address means the rest of the batch is suspect too.
            // Ask Make for fresh addresses for every image still unattempted.
            pmir_db_write($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
                 WHERE post_urn = %s AND attachment_id IS NULL",
                $image->post_urn,
            ));
        }
        $message = (string) preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?<redacted>', $e->getMessage());
        pmir_db_update($jobs, ['error' => mb_substr($message, 0, 300)], ['urn' => $job->urn]);
    }
}
