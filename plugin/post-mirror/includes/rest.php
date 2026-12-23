<?php

/**
 * REST endpoints and authentication.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

function pmir_register_routes()
{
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
}

function pmir_authorized($request)
{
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

function pmir_bad_request($message)
{
    return new WP_REST_Response(['error' => $message], 400);
}

function pmir_route_prepare($request)
{
    global $wpdb;
    $setup = pmir_setup_message();
    if ($setup !== '') {
        return new WP_REST_Response(['error' => $setup], 503);
    }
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
                    && !$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s", $urn))) {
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
            "INSERT IGNORE INTO {$wpdb->prefix}pmir_jobs (urn, payload, published_ms, links_ready) VALUES (%s, %s, %d, 0)",
            $urn,
            wp_json_encode($raw),
            (int) $parsed['published_ms'],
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
        if ($saved) {
            $wpdb->query('COMMIT');
        } else {
            $wpdb->query('ROLLBACK');
        }
        if (!$saved) {
            return new WP_REST_Response(['error' => 'Could not save the queue'], 500);
        }
    }
    pmir_record_seen('rejected', $seen_rejected, $now);
    pmir_record_seen('skipped', $seen_skipped, $now);
    $missing = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT i.urn FROM {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
         WHERE j.state = 'pending' AND i.attachment_id IS NULL AND (i.url IS NULL OR i.expires <= %d)
         ORDER BY i.urn LIMIT 200",
        time() + 30,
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
            array_chunk($missing, 20),
        ),
        'post_batches' => [],
    ];
}

function pmir_route_images($request)
{
    global $wpdb;
    $body = $request->get_json_params();
    if (!is_array($body) || !is_array($body['results'] ?? null)
        || ($body['results'] !== [] && array_is_list($body['results']))) {
        return pmir_bad_request('Expected a LinkedIn batch images response with results');
    }
    $errors = $body['errors'] ?? [];
    if (!is_array($errors) || ($errors !== [] && array_is_list($errors))) {
        return pmir_bad_request('Expected a LinkedIn image error map');
    }
    $supplied = $unavailable = 0;
    $rejected = [];
    $answered = [];
    $now = time();
    foreach ($body['results'] as $urn => $image) {
        $urn = (string) $urn;
        $answered[$urn] = true;
        if (!preg_match(PMIR_IMAGE_URN, $urn) || !is_array($image) || ($image['id'] ?? null) !== $urn) {
            $rejected[] = ['id' => $urn, 'reason' => 'Image result is invalid'];
            continue;
        }
        $status = array_key_exists('status', $image) ? $image['status'] : null;
        if ($status !== 'AVAILABLE') {
            $unavailable++;
            $rejected[] = ['id' => $urn, 'reason' => 'LinkedIn reported status ' . pmir_image_status_text($status)];
            if (pmir_transient_image_status($status)) {
                pmir_defer_transient_image($urn, $status, $now);
                continue;
            }
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
                 WHERE urn = %s AND attachment_id IS NULL
                   AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state = 'pending')",
                $urn,
            ));
            continue;
        }
        $url = $image['downloadUrl'] ?? null;
        $expires = pmir_image_expiry($image['downloadUrlExpiresAt'] ?? null, $now);
        if (!is_string($url) || !pmir_valid_download_url($url) || $expires === null) {
            $unavailable++;
            $rejected[] = ['id' => $urn, 'reason' => 'Image download URL is invalid or expired'];
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
                 WHERE urn = %s AND attachment_id IS NULL
                   AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state = 'pending')",
                $urn,
            ));
        } else {
            // The description in the post wins, as in the Python version.
            $alt = is_string($image['altText'] ?? null) ? $image['altText'] : '';
            $changed = (int) $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
                 SET i.url = %s, i.expires = %d, i.alt = IF(i.alt IS NULL OR i.alt = '', %s, i.alt), i.unavailable = 0
                 WHERE i.urn = %s AND i.attachment_id IS NULL AND j.state = 'pending'",
                $url,
                $expires,
                $alt,
                $urn,
            ));
            $supplied += $changed;
            if ($changed > 0) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->prefix}pmir_jobs j JOIN {$wpdb->prefix}pmir_images i ON i.post_urn = j.urn
                     SET j.retry_at = 0, j.error = NULL
                     WHERE i.urn = %s AND j.state = 'pending'",
                    $urn,
                ));
            }
        }
    }
    foreach ($errors as $urn => $error) {
        $urn = (string) $urn;
        if (isset($answered[$urn])) {
            continue;
        }
        $status = is_array($error) && array_key_exists('status', $error) ? $error['status'] : null;
        $reason = $status !== null
            ? 'LinkedIn reported status ' . pmir_scalar_text($status)
            : 'LinkedIn image lookup failed';
        $rejected[] = ['id' => $urn, 'reason' => $reason];
        if (!preg_match(PMIR_IMAGE_URN, $urn)) {
            continue;
        }
        if (pmir_transient_image_status($status)) {
            pmir_defer_transient_image($urn, $status, $now);
            continue;
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
             WHERE urn = %s AND attachment_id IS NULL
               AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state = 'pending')",
            $urn,
        ));
    }
    $wpdb->query("UPDATE {$wpdb->prefix}pmir_jobs j JOIN {$wpdb->prefix}pmir_images i ON i.post_urn = j.urn
        SET j.state = 'blocked', j.error = 'LinkedIn keeps reporting an image as unavailable'
        WHERE j.state = 'pending' AND i.unavailable >= 3");
    pmir_kick(true);
    return [
        'supplied_references' => $supplied,
        'unavailable_images' => $unavailable + count($errors),
        'rejected' => $rejected,
    ];
}

function pmir_route_status()
{
    global $wpdb;
    $counts = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM {$wpdb->prefix}pmir_jobs GROUP BY state") as $row) {
        $counts[$row->state] = (int) $row->n;
    }
    $rejected = [];
    foreach ($wpdb->get_results(
        "SELECT urn, reason, first_seen, last_seen, seen FROM {$wpdb->prefix}pmir_seen_posts
         WHERE outcome = 'rejected' AND urn NOT IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs) ORDER BY urn",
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
        "SELECT urn, reason, first_seen, last_seen FROM {$wpdb->prefix}pmir_seen_posts
         WHERE outcome = 'skipped' AND reason IN (%s, %s)
           AND urn NOT IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs)
         ORDER BY last_seen DESC, urn",
        PMIR_SHORT_RESHARE_REASON,
        PMIR_LEGACY_RESHARE_REASON,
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
        'images_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE attachment_id IS NULL"),
        'problems' => $wpdb->get_results("SELECT urn, state, attempts, error FROM {$wpdb->prefix}pmir_jobs WHERE error IS NOT NULL ORDER BY urn"),
        'last_run' => get_option('pmir_last_run', null),
        'last_asked' => ($asked = get_option('pmir_last_asked', null)) ? pmir_iso_time($asked) : null,
        'health' => pmir_health(),
        'rejected' => $rejected,
        'skipped_reshares' => $skipped_reshares,
    ];
}
