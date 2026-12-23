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

// --- Setup ------------------------------------------------------------------

function pmir_table($name) {
    global $wpdb;
    return $wpdb->prefix . 'pmir_' . $name;
}

register_activation_hook(__FILE__, function () {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    // LinkedIn IDs are case-sensitive; WordPress's default collation is not.
    $urn = 'varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
    dbDelta("CREATE TABLE $jobs (
        urn $urn,
        payload longtext,
        published_ms bigint NOT NULL,
        state varchar(20) NOT NULL DEFAULT 'pending',
        wp_id bigint,
        error text,
        attempts int NOT NULL DEFAULT 0,
        retry_at bigint NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY state (state, retry_at)
    ) {$wpdb->get_charset_collate()};");
    dbDelta("CREATE TABLE $images (
        post_urn $urn,
        position int NOT NULL,
        urn $urn,
        url text,
        expires bigint,
        alt text,
        attachment_id bigint,
        unavailable int NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY urn (urn)
    ) {$wpdb->get_charset_collate()};");
    add_option('pmir_worker_key', wp_generate_password(48, false), '', false);
    if (!wp_next_scheduled('pmir_tick')) {
        wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('pmir_tick');
});

add_filter('cron_schedules', function ($schedules) {
    $schedules['pmir_minute'] = ['interval' => 60, 'display' => 'Every minute (Post Mirror)'];
    return $schedules;
});

// The safety net: WP-Cron resumes work when a chained request was lost.
add_action('pmir_tick', 'pmir_work');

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

/** Why a post can't be imported, or null when it can. Sets $skip for an ineligible post. */
function pmir_post_problem($raw, $urn, &$skip) {
    $skip = false;
    if (!is_array($raw) || ($raw['id'] ?? null) !== $urn) {
        return 'LinkedIn result key does not match post ID';
    }
    if (!preg_match(PMIR_POST_URN, $urn)) {
        return 'Invalid LinkedIn post URN';
    }
    $skip = true;
    if (($raw['author'] ?? null) !== get_option('pmir_organization')) {
        return 'post author is no longer the configured organization';
    }
    if (isset($raw['reshareContext'])) {
        return 'post became a reshare';
    }
    if (($raw['visibility'] ?? null) !== 'PUBLIC' || ($raw['lifecycleState'] ?? null) !== 'PUBLISHED') {
        return 'post is no longer public and published';
    }
    $skip = false;
    if (!is_int($raw['publishedAt'] ?? null) && !is_float($raw['publishedAt'] ?? null)) {
        return 'LinkedIn post is missing its publication date';
    }
    return is_string($raw['commentary'] ?? '') ? null : 'LinkedIn commentary must be text';
}

function pmir_post_images($raw) {
    $content = is_array($raw['content'] ?? null) ? $raw['content'] : [];
    $media = isset($content['multiImage']) ? ($content['multiImage']['images'] ?? []) : [$content['media'] ?? null];
    $images = [];
    foreach (is_array($media) ? $media : [] as $item) {
        if (is_array($item) && is_string($item['id'] ?? null) && preg_match(PMIR_IMAGE_URN, $item['id'])) {
            $images[] = ['urn' => $item['id'], 'alt' => is_string($item['altText'] ?? null) ? $item['altText'] : ''];
        }
    }
    return $images;
}

function pmir_route_prepare($request) {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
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
    $accepted = $duplicates = $skipped = 0;
    $rejected = $not_found = [];
    $ids = array_unique(array_merge(array_keys($body['results']), $requested ?? [], array_keys($errors)));
    foreach ($ids as $urn) {
        $urn = (string) $urn;
        $status = $statuses[$urn] ?? $errors[$urn]['status'] ?? null;
        $has_result = array_key_exists($urn, $body['results']);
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
            $reason = pmir_post_problem($body['results'][$urn], $urn, $skip);
        }
        if ($skip) {
            $skipped++;
            continue;
        }
        if ($reason !== null) {
            $rejected[] = ['id' => $urn, 'reason' => $reason];
            continue;
        }
        $raw = $body['results'][$urn];
        // The job and its images are saved together or not at all.
        $wpdb->query('START TRANSACTION');
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $jobs (urn, payload, published_ms) VALUES (%s, %s, %d)",
            $urn, wp_json_encode($raw), $raw['publishedAt']
        ));
        $saved = $inserted !== false;
        if ($inserted) {
            $accepted++;
            foreach (pmir_post_images($raw) as $i => $image) {
                $saved = $saved && $wpdb->insert($images, [
                    'post_urn' => $urn, 'position' => $i + 1, 'urn' => $image['urn'], 'alt' => $image['alt'],
                ]);
            }
        } else {
            $duplicates++;
        }
        $wpdb->query($saved ? 'COMMIT' : 'ROLLBACK');
        if (!$saved) {
            return new WP_REST_Response(['error' => 'Could not save the queue'], 500);
        }
    }
    $missing = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT i.urn FROM $images i JOIN $jobs j ON j.urn = i.post_urn
         WHERE j.state = 'pending' AND i.attachment_id IS NULL AND (i.url IS NULL OR i.expires <= %d)
         ORDER BY i.urn LIMIT 200",
        time() + 30
    ));
    pmir_kick();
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
    pmir_kick();
    return ['supplied_references' => $supplied, 'unavailable_images' => $unavailable, 'rejected' => $rejected];
}

function pmir_route_status() {
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $counts = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM $jobs GROUP BY state") as $row) {
        $counts[$row->state] = (int) $row->n;
    }
    return [
        'counts' => (object) $counts,
        'images_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $images WHERE attachment_id IS NULL"),
        'problems' => $wpdb->get_results("SELECT urn, state, attempts, error FROM $jobs WHERE error IS NOT NULL ORDER BY urn"),
        'last_run' => get_option('pmir_last_run', null),
    ];
}

// --- Worker -----------------------------------------------------------------

/** Start a worker in a request of its own, without waiting for it. */
function pmir_kick() {
    // Behind a proxy, rest_url() takes https from the visitor's request even
    // when the site itself only answers on http. Use the configured scheme.
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    wp_remote_post(set_url_scheme(rest_url('post-mirror/v1/work'), $scheme), [
        'timeout' => 0.5,
        'blocking' => false,
        'sslverify' => apply_filters('https_local_ssl_verify', false),
        'headers' => ['X-Pmir-Worker' => (string) get_option('pmir_worker_key')],
    ]);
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
    if ($steps) {
        update_option('pmir_last_run', [
            'steps' => $steps,
            'seconds' => round(microtime(true) - $started, 1),
            'longest_step' => round($longest, 1),
            'peak_mb' => round(memory_get_peak_usage(true) / 1048576),
        ], false);
    }
    $more = (bool) pmir_next_job();
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    if ($more) {
        pmir_kick();
    }
}

/** Import one image, or create the post when all its images are in place. */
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
        } else {
            $done = ['state' => 'imported', 'wp_id' => pmir_create_post($job), 'payload' => null] + $done;
        }
        $wpdb->update($jobs, $done, ['urn' => $job->urn]);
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

/** Text for HTML content: brackets must not become a shortcode. */
function pmir_html($text) {
    return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
}

/** LinkedIn's "little" markup as a list of plain strings and [text, urn] mentions. */
function pmir_tokens($text) {
    $reserved = '[|{}@\[\]()<>#\\\\*_~]';
    $pattern = "/\\\\($reserved)|@\\[((?:\\\\.|[^\\\\\\]])*)\\]\\s*\\((urn:li:[^)]+)\\)|\\{hashtag\\|\\\\?([#＃])\\|((?:\\\\.|[^\\\\}])*)\\}/u";
    $plain = fn($value) => preg_replace("/\\\\($reserved)/", '$1', $value);
    $tokens = [];
    $cursor = 0;
    preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
    foreach ($matches as $m) {
        $tokens[] = substr($text, $cursor, $m[0][1] - $cursor);
        if ($m[1][0] !== null) {
            $tokens[] = $m[1][0];
        } elseif ($m[3][0] !== null) {
            $tokens[] = [$plain($m[2][0]), $plain($m[3][0])];
        } else {
            $tokens[] = $m[4][0] . $plain($m[5][0]);
        }
        $cursor = $m[0][1] + strlen($m[0][0]);
    }
    $tokens[] = substr($text, $cursor);
    // Join neighbouring text, so a link split by an escaped character stays whole.
    $joined = [];
    foreach ($tokens as $token) {
        $end = count($joined) - 1;
        if (is_string($token) && $end >= 0 && is_string($joined[$end])) {
            $joined[$end] .= $token;
        } else {
            $joined[] = $token;
        }
    }
    return $joined;
}

function pmir_paragraph($text) {
    $html = '';
    foreach (pmir_tokens($text) as $token) {
        if (is_array($token)) {
            $html .= preg_match('/^urn:li:organization:([0-9]+)$/D', $token[1], $m)
                ? '<a href="https://www.linkedin.com/company/' . $m[1] . '/">' . pmir_html($token[0]) . '</a>'
                : pmir_html($token[0]);
            continue;
        }
        foreach (preg_split('~(https?://[^\s<>"\']+[^\s<>"\'.,!?;:)])~', $token, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
            $html .= $i % 2
                ? '<a href="' . esc_url(str_replace(['[', ']'], ['%5B', '%5D'], $part)) . '">' . pmir_html($part) . '</a>'
                : str_replace("\n", '<br />', pmir_html($part));
        }
    }
    return "<!-- wp:paragraph -->\n<p>$html</p>\n<!-- /wp:paragraph -->";
}

function pmir_title($text) {
    $plain = implode('', array_map(fn($token) => is_array($token) ? $token[0] : $token, pmir_tokens($text)));
    $line = trim(strtok($plain, "\n") ?: '');
    if ($line === '') {
        return 'LinkedIn post';
    }
    return mb_strlen($line) <= 100 ? $line : rtrim(preg_replace('/\s\S*$/u', '', mb_substr($line, 0, 100))) . '…';
}

function pmir_create_post($job) {
    global $wpdb;
    $existing = pmir_find('post', ['_linkedin_mirror_source' => $job->urn]);
    if ($existing && (get_post_status($existing) !== 'draft' || get_post_meta($existing, '_linkedin_mirror_complete', true) === '1')) {
        return $existing;
    }
    $raw = json_decode((string) $job->payload, true);
    if (!is_array($raw)) {
        throw new RuntimeException('Stored post is empty');
    }
    $text = trim(str_replace(["\r\n", "\r"], "\n", $raw['commentary'] ?? ''));
    $blocks = [];
    foreach (preg_split('/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY) as $paragraph) {
        $blocks[] = pmir_paragraph($paragraph);
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT * FROM ' . pmir_table('images') . ' WHERE post_urn = %s ORDER BY position', $job->urn
    ));
    foreach ($rows as $row) {
        $url = wp_get_attachment_url((int) $row->attachment_id);
        if (!$url) {
            throw new RuntimeException("Attachment {$row->attachment_id} is missing");
        }
        $blocks[] = sprintf(
            "<!-- wp:image {\"id\":%d,\"sizeSlug\":\"full\",\"linkDestination\":\"media\"} -->\n"
            . '<figure class="wp-block-image size-full"><a href="%s"><img src="%s" alt="%s" class="wp-image-%d"/></a></figure>'
            . "\n<!-- /wp:image -->",
            $row->attachment_id, esc_url($url), esc_url($url), pmir_html((string) $row->alt), $row->attachment_id
        );
    }
    $blocks[] = "<!-- wp:paragraph -->\n<p><em><a href=\"https://www.linkedin.com/feed/update/{$job->urn}/\">"
        . "Originally posted on LinkedIn</a></em></p>\n<!-- /wp:paragraph -->";
    $date = gmdate('Y-m-d H:i:s', intdiv((int) $job->published_ms, 1000));
    $data = [
        'post_type' => 'post', 'post_status' => 'draft', 'post_author' => (int) get_option('pmir_author'),
        'post_title' => pmir_title($text), 'post_content' => implode("\n\n", $blocks),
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
    if ($rows) {
        set_post_thumbnail($id, (int) $rows[0]->attachment_id);
    }
    // Finished and Pending Review in one update, so an unfinished draft is recognisable.
    $done = wp_update_post(['ID' => $id, 'post_status' => 'pending', 'meta_input' => ['_linkedin_mirror_complete' => '1']], true);
    if (is_wp_error($done)) {
        throw new RuntimeException('Could not finish the post: ' . $done->get_error_message());
    }
    return (int) $id;
}
