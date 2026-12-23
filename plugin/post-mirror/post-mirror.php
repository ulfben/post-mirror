<?php
/**
 * Plugin Name: Post Mirror (proof of concept)
 * Description: Receives LinkedIn posts from Make and imports them as Pending Review posts, without a separate server.
 * Version: 0.0.1
 * Requires PHP: 8.1
 * License: MIT
 *
 * Speaks the same requests as linkedin-wordpress-mirror's receiver, so the
 * same Make scenarios work with a new address. Work is done in small steps.
 * Every step is saved, so a request the host kills costs one step at most.
 */

if (!defined('ABSPATH')) {
    exit;
}

const PMIR_MAX_ATTEMPTS = 5;
const PMIR_BUDGET = 15;          // Seconds one worker request may start new steps.
const PMIR_IMAGE_LIMIT = 25 * 1024 * 1024;
const PMIR_POST_URN = '/^urn:li:(share|ugcPost):[0-9]+$/D';
const PMIR_IMAGE_URN = '/^urn:li:image:[A-Za-z0-9_-]+$/D';

require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/text.php';
require_once __DIR__ . '/includes/model.php';
require_once __DIR__ . '/includes/render.php';
require_once __DIR__ . '/includes/links.php';
require_once __DIR__ . '/includes/admin.php';

// --- Setup ------------------------------------------------------------------

register_activation_hook(__FILE__, function () {
    pmir_install_schema();
    add_option('pmir_worker_key', wp_generate_password(48, false), '', false);
    if (!wp_next_scheduled('pmir_tick')) {
        wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
    }
});

add_action('plugins_loaded', 'pmir_maybe_upgrade_schema');

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('pmir_tick');
});

add_filter('cron_schedules', function ($schedules) {
    $schedules['pmir_minute'] = ['interval' => 60, 'display' => 'Every minute (Post Mirror)'];
    return $schedules;
});

// The safety net: WP-Cron resumes work when a chained request was lost.
add_action('pmir_tick', 'pmir_work');

add_action('admin_menu', 'pmir_admin_menu');
add_action('admin_notices', 'pmir_admin_notice');
add_action('admin_post_pmir_save_settings', 'pmir_handle_save_settings');
add_action('admin_post_pmir_new_token', 'pmir_handle_new_token');
add_action('admin_post_pmir_check_reachability', 'pmir_handle_check_reachability');
add_action('admin_post_pmir_retry', 'pmir_handle_retry');

// --- Endpoints --------------------------------------------------------------

add_action('rest_api_init', function () {
    $routes = ['prepare' => 'POST', 'images' => 'POST', 'status' => 'GET'];
    foreach ($routes as $name => $method) {
        register_rest_route('post-mirror/v1', '/' . $name, [
            'methods' => $method,
            'callback' => 'pmir_route_' . $name,
            'permission_callback' => 'pmir_authorized',
        ]);
    }
    register_rest_route('post-mirror/v1', '/work', [
        'methods' => 'POST',
        'callback' => function () {
            pmir_work();
            return ['ok' => true];
        },
        'permission_callback' => function ($request) {
            $key = (string) get_option('pmir_worker_key');
            return $key !== '' && hash_equals($key, (string) $request->get_header('x_pmir_worker'));
        },
    ]);
});

function pmir_authorized($request) {
    // Only a hash is stored. Some hosts drop Authorization before PHP sees it,
    // so the same value is accepted in a header of our own.
    $stored = (string) get_option('pmir_token_hash');
    $sent = (string) ($request->get_header('authorization') ?: $request->get_header('x_post_mirror_token'));
    $token = preg_replace('/^Bearer\s+/i', '', $sent);
    if ($stored === '' || $token === '' || !hash_equals($stored, hash('sha256', $token))) {
        return new WP_Error('pmir_unauthorized', 'Unauthorized', ['status' => 401]);
    }
    return true;
}

function pmir_bad_request($message) {
    return new WP_REST_Response(['error' => $message], 400);
}

/** Record a skipped or rejected post, keeping the first date and counting sightings. */
function pmir_record_seen($outcome, $entries, $now) {
    global $wpdb;
    $seen = pmir_table('seen_posts');
    foreach ($entries as $entry) {
        $wpdb->query($wpdb->prepare(
            "INSERT INTO $seen (urn, outcome, reason, first_seen, last_seen, seen)
             VALUES (%s, %s, %s, %d, %d, 1)
             ON DUPLICATE KEY UPDATE outcome = VALUES(outcome), reason = VALUES(reason),
                 last_seen = VALUES(last_seen), seen = seen + 1",
            (string) $entry['id'],
            (string) $outcome,
            (string) $entry['reason'],
            (int) $now,
            (int) $now
        ));
    }
}

/** Record when a pending job first has all images, links and text in place. */
function pmir_mark_ready_if_done($urn) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $job = $wpdb->get_row($wpdb->prepare(
        "SELECT links_ready, ready_at FROM $jobs WHERE urn = %s AND state = 'pending'", $urn
    ));
    if (!$job || !(int) $job->links_ready || (int) $job->ready_at > 0) {
        return true;
    }
    $waiting = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $images WHERE post_urn = %s AND attachment_id IS NULL", $urn
    ));
    if ($waiting > 0) {
        return true;
    }
    return $wpdb->update($jobs, ['ready_at' => time()], ['urn' => $urn, 'state' => 'pending', 'ready_at' => 0]) !== false;
}

function pmir_route_prepare($request) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $links = pmir_table('links');
    $body = $request->get_json_params();
    $requested = null;
    if (is_array($body) && array_key_exists('response', $body)) {
        $requested = $body['requested_ids'] ?? null;
        if (!is_array($requested)) {
            return pmir_bad_request('Missing requested LinkedIn post IDs');
        }
        $body = $body['response'];
    }
    if (!is_array($body) || !is_array($body['results'] ?? null)) {
        return pmir_bad_request('Expected a LinkedIn batch posts response with results');
    }
    $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
    $statuses = is_array($body['statuses'] ?? null) ? $body['statuses'] : [];
    $organization = (string) get_option('pmir_organization');
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    $accepted = $duplicates = $skipped = 0;
    $rejected = $not_found = $seen_skipped = $seen_rejected = [];
    $now = time();
    $ids = array_unique(array_merge(array_keys($body['results']), $requested ?? [], array_keys($errors)));
    foreach ($ids as $urn) {
        $urn = (string) $urn;
        $status = $statuses[$urn] ?? $errors[$urn]['status'] ?? null;
        $has_result = array_key_exists($urn, $body['results']);
        $raw = $has_result ? $body['results'][$urn] : null;
        $parsed = null;
        $reason = null;
        $skip = false;
        if ($has_result && $requested !== null && !in_array($urn, $requested, true)) {
            $reason = 'LinkedIn returned an unrequested post';
        } elseif (isset($errors[$urn]) || ($status !== null && (string) $status !== '200')) {
            $reason = $status !== null ? "LinkedIn reported status $status" : 'LinkedIn lookup failed';
            if ((string) $status === '404') {
                $not_found[] = $urn;
            }
        } elseif (!$has_result) {
            $reason = $status !== null ? "LinkedIn reported status $status" : 'LinkedIn did not return this post';
        } else {
            try {
                $parsed = pmir_parse_post($raw, $organization);
                if ($parsed === null) {
                    $reason = pmir_skip_reason($raw, $organization);
                    $skip = true;
                } elseif (!empty($parsed['is_reshare'])
                    && mb_strlen(pmir_visible_text($parsed['commentary']), 'UTF-8') < PMIR_RESHARE_MIN_CHARS
                    && !$wpdb->get_var($wpdb->prepare("SELECT 1 FROM $jobs WHERE urn = %s", $urn))) {
                    $reason = PMIR_SHORT_RESHARE_REASON;
                    $skip = true;
                }
            } catch (InvalidArgumentException $e) {
                $reason = $e->getMessage();
            }
        }
        if ($skip) {
            $skipped++;
            $seen_skipped[] = ['id' => $urn, 'reason' => $reason];
            continue;
        }
        if ($reason !== null) {
            $rejected[] = ['id' => $urn, 'reason' => $reason];
            if (!in_array($urn, $not_found, true)) {
                $seen_rejected[] = ['id' => $urn, 'reason' => $reason];
            }
            continue;
        }
        // The job, its images and its saved link steps are stored together or not at all.
        $wpdb->query('START TRANSACTION');
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $jobs (urn, payload, published_ms, links_ready) VALUES (%s, %s, %d, 0)",
            $urn, wp_json_encode($raw), (int) $parsed['published_ms']
        ));
        $saved = $inserted !== false;
        if ($inserted) {
            $accepted++;
            foreach ($parsed['images'] as $i => $image) {
                $saved = $saved && $wpdb->insert($images, [
                    'post_urn' => $urn, 'position' => $i + 1, 'urn' => $image['urn'], 'alt' => $image['alt'],
                ]);
            }
            $pending = 0;
            foreach (pmir_extract_links($parsed['commentary'], $omit_trailing_people) as $i => $url) {
                $short = pmir_is_shortened_link($url);
                if ($short) {
                    $pending++;
                }
                $saved = $saved && $wpdb->insert($links, [
                    'post_urn' => $urn,
                    'position' => $i + 1,
                    'url' => $url,
                    'destination' => $short ? null : pmir_clean_url($url),
                    'label' => $short ? null : $url,
                    'resolved' => $short ? 0 : 1,
                ]);
            }
            if ($saved && $pending === 0) {
                $saved = $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $urn]) !== false;
            }
            if ($saved) {
                $saved = pmir_mark_ready_if_done($urn);
            }
        } else {
            $duplicates++;
        }
        $saved = $saved && $wpdb->delete(pmir_table('seen_posts'), ['urn' => $urn]) !== false;
        $wpdb->query($saved ? 'COMMIT' : 'ROLLBACK');
        if (!$saved) {
            return new WP_REST_Response(['error' => 'Could not save the queue'], 500);
        }
    }
    pmir_record_seen('rejected', $seen_rejected, $now);
    pmir_record_seen('skipped', $seen_skipped, $now);
    $missing = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT i.urn FROM $images i JOIN $jobs j ON j.urn = i.post_urn
         WHERE j.state = 'pending' AND i.attachment_id IS NULL AND (i.url IS NULL OR i.expires <= %d)
         ORDER BY i.urn LIMIT 200",
        time() + 30
    ));
    pmir_kick(true);
    return [
        'accepted' => $accepted,
        'duplicates' => $duplicates,
        'skipped' => $skipped,
        'rejected' => $rejected,
        'not_found' => $not_found,
        'image_batches' => array_map(
            fn($batch) => ['ids_query' => 'List(' . implode(',', array_map('rawurlencode', $batch)) . ')'],
            array_chunk($missing, 20)
        ),
        'post_batches' => [],
    ];
}

function pmir_valid_download_url($url) {
    $parts = is_string($url) ? wp_parse_url($url) : false;
    return $parts && ($parts['scheme'] ?? '') === 'https' && in_array($parts['port'] ?? null, [null, 443], true)
        && !isset($parts['user']) && !isset($parts['pass'])
        && preg_match('/\.licdn(-ei)?\.com$/D', $parts['host'] ?? '');
}

function pmir_route_images($request) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $body = $request->get_json_params();
    if (!is_array($body) || !is_array($body['results'] ?? null)) {
        return pmir_bad_request('Expected a LinkedIn batch images response with results');
    }
    $supplied = $unavailable = 0;
    $rejected = [];
    foreach ($body['results'] as $urn => $image) {
        $urn = (string) $urn;
        $expires = isset($image['downloadUrlExpiresAt']) ? intdiv((int) $image['downloadUrlExpiresAt'], 1000) : time() + 600;
        if (!preg_match(PMIR_IMAGE_URN, $urn) || !is_array($image) || ($image['id'] ?? null) !== $urn) {
            $rejected[] = ['id' => $urn, 'reason' => 'Image result is invalid'];
        } elseif (($image['status'] ?? null) !== 'AVAILABLE' || !pmir_valid_download_url($image['downloadUrl'] ?? null) || $expires <= time() + 30) {
            $unavailable++;
            $rejected[] = ['id' => $urn, 'reason' => 'Image is unavailable or its download URL is invalid or expired'];
            $wpdb->query($wpdb->prepare("UPDATE $images SET unavailable = unavailable + 1 WHERE urn = %s AND attachment_id IS NULL", $urn));
        } else {
            $supplied += (int) $wpdb->query($wpdb->prepare(
                "UPDATE $images i JOIN $jobs j ON j.urn = i.post_urn
                 SET i.url = %s, i.expires = %d, i.unavailable = 0
                 WHERE i.urn = %s AND i.attachment_id IS NULL AND j.state = 'pending'",
                $image['downloadUrl'], $expires, $urn
            ));
        }
    }
    $wpdb->query("UPDATE $jobs j JOIN $images i ON i.post_urn = j.urn
        SET j.state = 'blocked', j.error = 'LinkedIn keeps reporting an image as unavailable'
        WHERE j.state = 'pending' AND i.unavailable >= 3");
    pmir_kick(true);
    return ['supplied_references' => $supplied, 'unavailable_images' => $unavailable, 'rejected' => $rejected];
}

function pmir_iso_time($timestamp) {
    return gmdate('c', (int) $timestamp);
}

/** What an administrator needs to know about stalled or failed work. */
function pmir_health() {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $now = time();
    $failed = (int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE state = 'failed'");
    $blocked = (int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE state = 'blocked'");
    $last_run = get_option('pmir_last_run', null);
    $last_run_at = is_array($last_run) ? (int) ($last_run['at'] ?? 0) : 0;
    $stalled_sql = "SELECT COUNT(*) FROM $jobs j
        WHERE j.state = 'pending' AND j.links_ready = 1 AND j.ready_at > 0
          AND j.ready_at <= %d AND (%d = 0 OR %d < j.ready_at)
          AND NOT EXISTS (SELECT 1 FROM $images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL)";
    $threshold = $now - 900;
    $stalled = (int) $wpdb->get_var($wpdb->prepare($stalled_sql, $threshold, $last_run_at, $last_run_at));
    $oldest_ready = (int) $wpdb->get_var($wpdb->prepare(
        str_replace('SELECT COUNT(*)', 'SELECT MIN(j.ready_at)', $stalled_sql),
        $threshold,
        $last_run_at,
        $last_run_at
    ));
    $messages = [];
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

function pmir_route_status() {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $seen = pmir_table('seen_posts');
    $counts = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM $jobs GROUP BY state") as $row) {
        $counts[$row->state] = (int) $row->n;
    }
    $rejected = [];
    foreach ($wpdb->get_results(
        "SELECT urn, reason, first_seen, last_seen, seen FROM $seen
         WHERE outcome = 'rejected' AND urn NOT IN (SELECT urn FROM $jobs) ORDER BY urn"
    ) as $row) {
        $rejected[] = [
            'urn' => $row->urn,
            'reason' => $row->reason,
            'first_seen' => pmir_iso_time($row->first_seen),
            'last_seen' => pmir_iso_time($row->last_seen),
            'seen' => (int) $row->seen,
        ];
    }
    $skipped_reshares = [];
    foreach ($wpdb->get_results($wpdb->prepare(
        "SELECT urn, reason, first_seen, last_seen FROM $seen
         WHERE outcome = 'skipped' AND reason IN (%s, %s)
           AND urn NOT IN (SELECT urn FROM $jobs)
         ORDER BY last_seen DESC, urn",
        PMIR_SHORT_RESHARE_REASON,
        PMIR_LEGACY_RESHARE_REASON
    )) as $row) {
        $skipped_reshares[] = [
            'urn' => $row->urn,
            'reason' => $row->reason,
            'first_seen' => pmir_iso_time($row->first_seen),
            'last_seen' => pmir_iso_time($row->last_seen),
        ];
    }
    return [
        'counts' => (object) $counts,
        'images_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $images WHERE attachment_id IS NULL"),
        'problems' => $wpdb->get_results("SELECT urn, state, attempts, error FROM $jobs WHERE error IS NOT NULL ORDER BY urn"),
        'last_run' => get_option('pmir_last_run', null),
        'last_asked' => ($asked = get_option('pmir_last_asked', null)) ? pmir_iso_time($asked) : null,
        'health' => pmir_health(),
        'rejected' => $rejected,
        'skipped_reshares' => $skipped_reshares,
    ];
}

// --- Worker -----------------------------------------------------------------

/** Ask for a worker; on a Make request, do the work here if the site cannot reach itself. */
function pmir_kick($wait = false) {
    update_option('pmir_last_asked', time(), false);
    // Behind a proxy, rest_url() takes https from the visitor's request even
    // when the site itself only answers on http. Use the configured scheme.
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $response = wp_remote_post(set_url_scheme(rest_url('post-mirror/v1/work'), $scheme), [
        'timeout' => $wait ? 1 : 0.5,
        'blocking' => $wait,
        'redirection' => 0,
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

function pmir_next_job() {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $jobs j WHERE j.state = 'pending' AND j.retry_at <= %d AND NOT EXISTS (
            SELECT 1 FROM $images i WHERE i.post_urn = j.urn AND i.attachment_id IS NULL
              AND (i.url IS NULL OR i.expires <= %d)
         ) ORDER BY j.published_ms, j.urn LIMIT 1",
        time(), time() + 5
    ));
}

function pmir_work() {
    global $wpdb;
    ignore_user_abort(true);
    // MySQL drops this lock with the connection, so a killed worker can't hold it.
    $lock = 'pmir_' . md5(DB_NAME . $wpdb->prefix);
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
function pmir_resolve_next_link($job) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $links = pmir_table('links');
    $deadline_ms = (int) ($job->links_deadline ?? 0);
    if ($deadline_ms <= 0) {
        $deadline_ms = (int) round((microtime(true) + PMIR_POST_LINK_BUDGET) * 1000);
        $wpdb->update($jobs, ['links_deadline' => $deadline_ms], ['urn' => $job->urn]);
    }
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $links WHERE post_urn = %s AND resolved = 0 ORDER BY position LIMIT 1",
        $job->urn
    ));
    if (!$row) {
        $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $now_ms = (int) round(microtime(true) * 1000);
    if ($now_ms >= $deadline_ms) {
        $wpdb->query($wpdb->prepare(
            "UPDATE $links SET destination = url, label = url, resolved = 1 WHERE post_urn = %s AND resolved = 0",
            $job->urn
        ));
        $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
        return;
    }
    $link_deadline = min($deadline_ms, $now_ms + (int) round(PMIR_LINK_TIMEOUT * 1000)) / 1000.0;
    try {
        [$destination, $label] = pmir_resolve_link($row->url, null, null, $link_deadline);
    } catch (Throwable $e) {
        $destination = $row->url;
        $label = $row->url;
    }
    $wpdb->update($links, [
        'destination' => (string) $destination,
        'label' => (string) $label,
        'resolved' => 1,
    ], ['post_urn' => $job->urn, 'position' => $row->position]);
    $pending = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $links WHERE post_urn = %s AND resolved = 0",
        $job->urn
    ));
    if ($pending === 0) {
        $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $job->urn]);
        pmir_mark_ready_if_done($job->urn);
    }
}

/** Import one image, resolve one link, or create the post when all its work is in place. */
function pmir_step($job) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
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
        $image = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $images WHERE post_urn = %s AND attachment_id IS NULL ORDER BY position LIMIT 1", $job->urn
        ));
        $done = ['attempts' => 0, 'retry_at' => 0, 'error' => null, 'state' => 'pending'];
        if ($image) {
            $id = pmir_import_image($image);
            $wpdb->update($images, ['attachment_id' => $id, 'url' => null, 'expires' => null],
                ['post_urn' => $image->post_urn, 'position' => $image->position]);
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
            // Ask Make for a fresh address before trying this image again.
            $wpdb->update($images, ['url' => null, 'expires' => null],
                ['post_urn' => $image->post_urn, 'position' => $image->position]);
        }
        $message = preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?<redacted>', $e->getMessage());
        $wpdb->update($jobs, ['error' => mb_substr($message, 0, 300)], ['urn' => $job->urn]);
    }
}

function pmir_find($type, $meta) {
    $query = [];
    foreach ($meta as $key => $value) {
        $query[] = ['key' => $key, 'value' => $value];
    }
    $ids = get_posts([
        'post_type' => $type, 'post_status' => $type === 'attachment' ? 'inherit' : ['publish', 'pending', 'draft', 'future', 'private'],
        'meta_query' => $query, 'fields' => 'ids', 'numberposts' => 5, 'orderby' => 'ID', 'order' => 'ASC',
        'suppress_filters' => true,
    ]);
    foreach ($ids as $id) {
        foreach ($meta as $key => $value) {
            if (get_post_meta($id, $key, true) !== $value) {
                continue 2;
            }
        }
        return (int) $id;
    }
    return 0;
}

function pmir_import_image($image) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $source = ['_linkedin_mirror_image_source' => $image->urn, '_linkedin_mirror_post_source' => $image->post_urn];
    $id = pmir_find('attachment', $source);
    if ($id) {
        // A killed request can leave the file saved but its sizes unfinished.
        $file = get_attached_file($id);
        if (!$file || !is_readable($file)) {
            throw new RuntimeException("Attachment $id has no readable file");
        }
        wp_update_image_subsizes($id);
        return $id;
    }
    if (!pmir_valid_download_url($image->url)) {
        throw new RuntimeException('Image URL is outside the permitted LinkedIn hosts');
    }
    $path = wp_tempnam('pmir');
    try {
        $response = wp_safe_remote_get($image->url, [
            'timeout' => 20, 'redirection' => 0, 'stream' => true, 'filename' => $path,
            'limit_response_size' => PMIR_IMAGE_LIMIT + 1,
        ]);
        if (is_wp_error($response)) {
            throw new RuntimeException('Image download failed: ' . $response->get_error_message());
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException('Image download returned status ' . wp_remote_retrieve_response_code($response));
        }
        clearstatcache(true, $path);
        if (filesize($path) > PMIR_IMAGE_LIMIT) {
            throw new RuntimeException('Image is larger than the download limit');
        }
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];
        $extension = $extensions[(string) wp_get_image_mime($path)] ?? null;
        if (!$extension) {
            throw new RuntimeException('Unsupported image format');
        }
        $title = 'linkedin-' . str_replace(':', '-', $image->post_urn) . '-' . $image->position;
        $id = media_handle_sideload(['name' => "$title.$extension", 'tmp_name' => $path], 0, null, [
            'post_title' => $title, 'meta_input' => $source,
        ]);
        if (is_wp_error($id)) {
            throw new RuntimeException('Media upload failed: ' . $id->get_error_message());
        }
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $image->alt));
        return (int) $id;
    } finally {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
    }
}

// --- Text and post ----------------------------------------------------------

function pmir_create_post($job) {
    global $wpdb;
    $existing = pmir_find('post', ['_linkedin_mirror_source' => $job->urn]);
    if ($existing && (get_post_status($existing) !== 'draft' || get_post_meta($existing, '_linkedin_mirror_complete', true) === '1')) {
        return $existing;
    }
    $raw = json_decode((string) $job->payload, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new PmirPermanentImportException('stored payload is not valid JSON: ' . json_last_error_msg());
    }
    if ($raw === null) {
        throw new PmirPermanentImportException('stored LinkedIn post payload is empty');
    }
    $organization = (string) get_option('pmir_organization');
    try {
        $post = pmir_parse_post($raw, $organization);
    } catch (InvalidArgumentException $e) {
        throw new PmirPermanentImportException($e->getMessage());
    }
    if ($post === null) {
        throw new PmirPermanentImportException(pmir_skip_reason($raw, $organization));
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT * FROM ' . pmir_table('images') . ' WHERE post_urn = %s ORDER BY position', $job->urn
    ));
    if (count($post['images']) !== count($rows)) {
        throw new RuntimeException('Imported images are incomplete or out of order');
    }
    $images = [];
    $attachments = [];
    foreach ($rows as $index => $row) {
        $url = wp_get_attachment_url((int) $row->attachment_id);
        if (!$url) {
            throw new RuntimeException("Attachment {$row->attachment_id} is missing");
        }
        $ref = $post['images'][$index];
        if ($ref['urn'] !== (string) $row->urn) {
            throw new RuntimeException('Imported images are incomplete or out of order');
        }
        $alt = $ref['alt'] !== '' ? $ref['alt'] : (string) $row->alt;
        $images[] = ['urn' => $ref['urn'], 'alt' => $alt];
        $attachments[] = ['urn' => $ref['urn'], 'id' => (int) $row->attachment_id, 'url' => $url];
    }
    $post['images'] = $images;
    $link_map = [];
    $link_rows = $wpdb->get_results($wpdb->prepare(
        'SELECT url, destination, label FROM ' . pmir_table('links') . ' WHERE post_urn = %s ORDER BY position',
        $job->urn
    ));
    foreach ($link_rows as $row) {
        $link_map[(string) $row->url] = [(string) $row->destination, (string) $row->label];
    }
    $resolver = static function ($url) use ($link_map) {
        if (isset($link_map[$url])) {
            return $link_map[$url];
        }
        return [pmir_clean_url($url), $url];
    };
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    [$title, $content, $featured] = pmir_render_post($post, $attachments, $resolver, $omit_trailing_people);
    $date = gmdate('Y-m-d H:i:s', intdiv((int) $job->published_ms, 1000));
    $data = [
        'post_type' => 'post', 'post_status' => 'draft', 'post_author' => (int) get_option('pmir_author'),
        'post_title' => $title, 'post_content' => $content,
        'post_date_gmt' => $date, 'post_date' => get_date_from_gmt($date),
        'meta_input' => ['_linkedin_mirror_source' => $job->urn],
    ];
    if ($existing) {
        $data['ID'] = $existing;
    }
    $id = wp_insert_post(wp_slash($data), true);
    if (is_wp_error($id)) {
        throw new RuntimeException('Post creation failed: ' . $id->get_error_message());
    }
    if ($featured) {
        set_post_thumbnail($id, $featured);
    } else {
        delete_post_thumbnail($id);
    }
    // Finished and Pending Review in one update, so an unfinished draft is recognisable.
    $done = wp_update_post(['ID' => $id, 'post_status' => 'pending', 'meta_input' => ['_linkedin_mirror_complete' => '1']], true);
    if (is_wp_error($done)) {
        throw new RuntimeException('Could not finish the post: ' . $done->get_error_message());
    }
    $category = (int) get_option('pmir_category', 0);
    if ($category > 0 && term_exists($category, 'category')) {
        $set = wp_set_post_categories($id, [$category]);
        if (is_wp_error($set)) {
            throw new RuntimeException('Could not set the post category: ' . $set->get_error_message());
        }
    }
    $tag = (int) get_option('pmir_tag', 0);
    if ($tag > 0 && term_exists($tag, 'post_tag')) {
        $set = wp_set_object_terms($id, [$tag], 'post_tag', false);
        if (is_wp_error($set)) {
            throw new RuntimeException('Could not set the post tag: ' . $set->get_error_message());
        }
    }
    return (int) $id;
}
