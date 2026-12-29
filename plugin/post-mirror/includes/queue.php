<?php

/**
 * Saved work steps, the worker, and health reporting.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

function pmir_record_seen($outcome, $entries, $now)
{
    global $wpdb;
    foreach ($entries as $entry) {
        $wpdb->query($wpdb->prepare(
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
function pmir_mark_ready_if_done($urn)
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $job = $wpdb->get_row($wpdb->prepare(
        "SELECT links_ready, ready_at FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s AND state = 'pending'",
        $urn,
    ));
    if (!$job || !(int) $job->links_ready || (int) $job->ready_at > 0) {
        return true;
    }
    $waiting = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL",
        $urn,
    ));
    if ($waiting > 0) {
        return true;
    }
    return $wpdb->update($jobs, ['ready_at' => time()], ['urn' => $urn, 'state' => 'pending', 'ready_at' => 0]) !== false;
}

function pmir_iso_time($timestamp)
{
    return gmdate('c', (int) $timestamp);
}

/** What an administrator needs to know about stalled or failed work. */
function pmir_health()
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
        $messages[] = $failed . ' post(s) failed to import. Open Settings > Post Mirror to see the reason and retry.';
    }
    if ($blocked > 0) {
        $messages[] = $blocked . ' post(s) are blocked because LinkedIn keeps reporting an image as unavailable. Open Settings > Post Mirror to retry.';
    }
    if ($stalled > 0) {
        $messages[] = $stalled . ' post(s) have been ready to import for more than 15 minutes, and the worker has not run since '
            . pmir_iso_time($oldest_ready) . '. Check that the site can reach itself in Settings > Post Mirror.';
    }
    return [
        'ok' => !$messages,
        'failed' => $failed,
        'blocked' => $blocked,
        'stalled' => $stalled,
        'oldest_ready' => $oldest_ready > 0 ? pmir_iso_time($oldest_ready) : null,
        'last_run' => $last_run_at > 0 ? pmir_iso_time($last_run_at) : null,
        'messages' => $messages,
    ];
}

/** Ask for a worker; on a Make request, do the work here if the site cannot reach itself. */
function pmir_kick($wait = false)
{
    update_option('pmir_last_asked', time(), false);
    // Behind a proxy, rest_url() takes https from the visitor's request even
    // when the site itself only answers on http. Use the configured scheme.
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $response = wp_remote_post(set_url_scheme(rest_url('post-mirror/v1/work'), $scheme), [
        'timeout' => $wait ? 1 : 0.5,
        'blocking' => $wait,
        'redirection' => 0,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        'sslverify' => apply_filters('https_local_ssl_verify', false),
        'headers' => ['X-Pmir-Worker' => (string) get_option('pmir_worker_key')],
    ]);
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $failed = is_wp_error($response) || $code < 200 || $code >= 300;
    if ($wait && $failed && apply_filters('pmir_inline_fallback', true)) {
        // The self-request was blocked, refused, or took longer than the short
        // wait. The MySQL lock makes this a no-op if that worker is running.
        pmir_work();
    }
    return $response;
}

function pmir_next_job()
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pmir_jobs j WHERE j.state = 'pending' AND j.retry_at <= %d AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->prefix}pmir_images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL
              AND (i.url IS NULL OR i.expires <= %d)
         ) ORDER BY j.published_ms, j.urn LIMIT 1",
        time(),
        time() + 5,
    ));
}

function pmir_work()
{
    global $wpdb;
    ignore_user_abort(true);
    // MySQL drops this lock with the connection, so a killed worker can't hold it.
    $lock = 'pmir_' . md5($wpdb->dbname . $wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
        return;
    }
    $started = microtime(true);
    $steps = 0;
    $longest = 0;
    while (microtime(true) - $started < PMIR_BUDGET && ($job = pmir_next_job())) {
        $step_started = microtime(true);
        pmir_step($job);
        $steps++;
        $longest = max($longest, microtime(true) - $step_started);
    }
    update_option('pmir_last_run', [
        'at' => time(),
        'steps' => $steps,
        'seconds' => round(microtime(true) - $started, 1),
        'longest_step' => round($longest, 1),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576),
    ], false);
    $more = (bool) pmir_next_job();
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    if ($more) {
        pmir_kick(false);
    }
}

/** Resolve one saved link step for a post, updating the stored label and destination. */
function pmir_resolve_next_link($job)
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
        $wpdb->update($jobs, ['links_spent_ms' => $spent_ms, 'links_started_ms' => 0], ['urn' => $job->urn]);
    }
    if ($spent_ms >= $budget_ms) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_links SET destination = url, label = url, resolved = 1 WHERE post_urn = %s AND resolved = 0",
            $job->urn,
        ));
        $wpdb->update($jobs, ['links_ready' => 1, 'links_started_ms' => 0], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s AND resolved = 0 ORDER BY position LIMIT 1",
        $job->urn,
    ));
    if (!$row) {
        $wpdb->update($jobs, ['links_ready' => 1, 'links_started_ms' => 0], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $remaining_ms = max(1, $budget_ms - $spent_ms);
    $timeout_ms = min($link_timeout_ms, $remaining_ms);
    $started_ms = (int) round(microtime(true) * 1000);
    $wpdb->update($jobs, ['links_started_ms' => $started_ms], ['urn' => $job->urn]);
    try {
        [$destination, $label] = pmir_resolve_link($row->url, null, null, microtime(true) + $timeout_ms / 1000.0);
    } catch (Throwable $e) {
        $destination = $row->url;
        $label = $row->url;
    }
    $elapsed_ms = (int) round(microtime(true) * 1000) - $started_ms;
    $spent_ms += max(0, min($timeout_ms, $elapsed_ms));
    $wpdb->update($links, [
        'destination' => (string) $destination,
        'label' => (string) $label,
        'resolved' => 1,
    ], ['post_urn' => $job->urn, 'position' => $row->position]);
    $wpdb->update($jobs, [
        'links_spent_ms' => $spent_ms,
        'links_started_ms' => 0,
    ], ['urn' => $job->urn]);
    $pending = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s AND resolved = 0",
        $job->urn,
    ));
    if ($pending === 0) {
        $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
    }
}

/** Import one image, resolve one link, or create the post when all its work is in place. */
function pmir_step($job)
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $links = pmir_table('links');
    $attempt = (int) $job->attempts + 1;
    // Count the attempt first: if the host kills this request there is nothing
    // left to report it, and the same step must not be tried forever.
    $last = $attempt >= PMIR_MAX_ATTEMPTS;
    $wpdb->update($jobs, [
        'attempts' => $attempt,
        'retry_at' => $last ? 0 : time() + min(60 * 2 ** ($attempt - 1), 3600),
        'state' => $last ? 'failed' : 'pending',
        'error' => 'The request was stopped before this step finished',
    ], ['urn' => $job->urn]);
    $image = null;
    try {
        $found = pmir_find_post((string) $job->urn, pmir_post_slug((string) $job->urn));
        if ($found['id'] && $found['complete']) {
            $wpdb->delete($images, ['post_urn' => $job->urn]);
            $wpdb->delete($links, ['post_urn' => $job->urn]);
            $wpdb->update($jobs, [
                'state' => 'imported',
                'wp_id' => (int) $found['id'],
                'payload' => null,
                'attempts' => 0,
                'retry_at' => 0,
                'error' => null,
            ], ['urn' => $job->urn]);
            return;
        }
        $image = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL ORDER BY position LIMIT 1",
            $job->urn,
        ));
        $done = ['attempts' => 0, 'retry_at' => 0, 'error' => null, 'state' => 'pending'];
        if ($image) {
            $id = pmir_import_image($image);
            $wpdb->update(
                $images,
                ['attachment_id' => $id, 'url' => null, 'expires' => null],
                ['post_urn' => $image->post_urn, 'position' => $image->position],
            );
        } elseif (!(int) $job->links_ready) {
            pmir_resolve_next_link($job);
        } else {
            $done = ['state' => 'imported', 'wp_id' => pmir_create_post($job), 'payload' => null] + $done;
        }
        $wpdb->update($jobs, $done, ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
    } catch (PmirPermanentImportException $e) {
        $message = preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?<redacted>', $e->getMessage());
        $wpdb->update($jobs, [
            'attempts' => PMIR_MAX_ATTEMPTS,
            'retry_at' => 0,
            'state' => 'failed',
            'error' => 'parse stored post: ' . mb_substr($message, 0, 300),
        ], ['urn' => $job->urn]);
    } catch (Throwable $e) {
        if ($image) {
            // A refused signed address means the rest of the batch is suspect too.
            // Ask Make for fresh addresses for every image still unattempted.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
                 WHERE post_urn = %s AND attachment_id IS NULL",
                $image->post_urn,
            ));
        }
        $message = preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?<redacted>', $e->getMessage());
        $wpdb->update($jobs, ['error' => mb_substr($message, 0, 300)], ['urn' => $job->urn]);
    }
}
