<?php

/**
 * REST endpoints and authentication.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; the route handlers turn a malformed direct call into a generic 500 response.

function pmir_register_routes(): void
{
    register_rest_route('post-mirror/v1', '/prepare', [
        'methods' => 'POST',
        'callback' => 'pmir_route_prepare',
        'permission_callback' => 'pmir_authorized',
        'validate_callback' => 'pmir_validate_prepare_route',
        'args' => [
            'requested_ids' => [
                'description' => __('List of LinkedIn post IDs requested from Make.', 'post-mirror'),
                'type' => 'array',
                'items' => ['type' => 'string'],
                'sanitize_callback' => 'pmir_passthrough',
            ],
            'response' => [
                'description' => __('LinkedIn batch posts response wrapper.', 'post-mirror'),
                'type' => 'object',
                'properties' => [
                    'results' => ['type' => 'object'],
                    'statuses' => ['type' => 'object'],
                    'errors' => ['type' => 'object'],
                ],
                'sanitize_callback' => 'pmir_passthrough',
            ],
            'results' => [
                'description' => __('LinkedIn batch posts results map.', 'post-mirror'),
                'type' => 'object',
                'sanitize_callback' => 'pmir_passthrough',
            ],
            'statuses' => [
                'description' => __('LinkedIn batch posts status map.', 'post-mirror'),
                'type' => 'object',
                'sanitize_callback' => 'pmir_passthrough',
            ],
            'errors' => [
                'description' => __('LinkedIn batch posts error map.', 'post-mirror'),
                'type' => 'object',
                'sanitize_callback' => 'pmir_passthrough',
            ],
        ],
    ]);
    register_rest_route('post-mirror/v1', '/images', [
        'methods' => 'POST',
        'callback' => 'pmir_route_images',
        'permission_callback' => 'pmir_authorized',
        'validate_callback' => 'pmir_validate_images_route',
        'args' => [
            'results' => [
                'description' => __('LinkedIn batch images results map.', 'post-mirror'),
                'type' => 'object',
                'required' => true,
                'sanitize_callback' => 'pmir_passthrough',
            ],
            'errors' => [
                'description' => __('LinkedIn batch images error map.', 'post-mirror'),
                'type' => 'object',
                'sanitize_callback' => 'pmir_passthrough',
            ],
        ],
    ]);
    register_rest_route('post-mirror/v1', '/status', [
        'methods' => 'GET',
        'callback' => 'pmir_route_status',
        'permission_callback' => 'pmir_authorized',
    ]);
}

function pmir_passthrough(mixed $value): mixed
{
    return $value;
}

function pmir_authorized(mixed $request): bool|WP_Error
{
    if (!$request instanceof WP_REST_Request) {
        return new WP_Error('pmir_unauthorized', __('Unauthorized', 'post-mirror'), ['status' => 401]);
    }
    // Only a hash is stored. Some hosts drop Authorization before PHP sees it,
    // so the same value is accepted in a header of our own.
    $stored = (string) get_option('pmir_token_hash');
    $auth = $request->get_header('authorization');
    $sent = (string) (pmir_is_falsy($auth) ? $request->get_header('x_post_mirror_token') : $auth);
    $token = (string) preg_replace('/^Bearer\s+/i', '', $sent);
    $valid = false;
    if ($stored !== '' && $token !== '') {
        if (strpos($stored, '$generic$') === 0) {
            $valid = wp_verify_fast_hash($token, $stored);
        } elseif (preg_match('/^[0-9a-f]{64}$/D', $stored) === 1) {
            $valid = hash_equals($stored, hash('sha256', $token));
        }
    }
    if (!$valid) {
        return new WP_Error('pmir_unauthorized', __('Unauthorized', 'post-mirror'), ['status' => 401]);
    }
    return true;
}

function pmir_bad_request(string $message): WP_Error
{
    return new WP_Error('pmir_bad_request', $message, ['status' => 400]);
}

function pmir_decode_json_body(WP_REST_Request $request): mixed
{
    $object = json_decode((string) $request->get_body(), false);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return pmir_bad_request(__('Invalid JSON payload', 'post-mirror'));
    }
    return $object;
}

function pmir_valid_optional_json_map(stdClass $object, string $name): bool
{
    $properties = get_object_vars($object);
    if (!array_key_exists($name, $properties)) {
        return true;
    }
    $value = $properties[$name];
    if ($value === null || $value === false || $value === 0 || $value === 0.0 || $value === '' || $value === []) {
        return true;
    }
    return $value instanceof stdClass;
}

function pmir_validate_prepare_route(WP_REST_Request $request): bool|WP_Error
{
    $object = pmir_decode_json_body($request);
    if (is_wp_error($object)) {
        return $object;
    }
    if (!$object instanceof stdClass) {
        return pmir_bad_request(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $inner = $object;
    if (property_exists($object, 'response')) {
        $requested = property_exists($object, 'requested_ids') ? $object->requested_ids : null;
        $valid_ids = is_array($requested) && array_is_list($requested);
        if ($valid_ids) {
            foreach ($requested as $item) {
                if (!is_string($item)) {
                    $valid_ids = false;
                    break;
                }
            }
        }
        if (!$valid_ids) {
            return pmir_bad_request(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        $inner = $object->response;
    }
    if (!$inner instanceof stdClass || !property_exists($inner, 'results') || !($inner->results instanceof stdClass)) {
        return pmir_bad_request(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    if (!pmir_valid_optional_json_map($inner, 'statuses') || !pmir_valid_optional_json_map($inner, 'errors')) {
        return pmir_bad_request(__('Expected LinkedIn status and error maps', 'post-mirror'));
    }
    return true;
}

function pmir_validate_images_route(WP_REST_Request $request): bool|WP_Error
{
    $object = pmir_decode_json_body($request);
    if (is_wp_error($object)) {
        return $object;
    }
    if (!$object instanceof stdClass) {
        return pmir_bad_request(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    if (!property_exists($object, 'results') || !($object->results instanceof stdClass)) {
        return pmir_bad_request(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    if (!pmir_valid_optional_json_map($object, 'errors')) {
        return pmir_bad_request(__('Expected a LinkedIn image error map', 'post-mirror'));
    }
    return true;
}

/** Turn WordPress's schema errors on Make's routes back into Make's error envelope. */
function pmir_rest_validation_response(mixed $response, mixed $handler, mixed $request): mixed
{
    if (!($response instanceof WP_Error)) {
        return $response;
    }
    if (!$request instanceof WP_REST_Request) {
        return $response;
    }
    $route = (string) $request->get_route();
    $posts = $route === '/post-mirror/v1/prepare';
    $images = $route === '/post-mirror/v1/images';
    if (!$posts && !$images) {
        return $response;
    }
    $code = $response->get_error_code();
    $data = $response->get_error_data();
    $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
    $message = '';
    if ($code === 'rest_invalid_json') {
        $message = __('Invalid JSON payload', 'post-mirror');
    } elseif ($code === 'rest_missing_callback_param') {
        $message = $posts
            ? __('Expected a LinkedIn batch posts response with results', 'post-mirror')
            : __('Expected a LinkedIn batch images response with results', 'post-mirror');
    } elseif ($code === 'pmir_bad_request') {
        $message = $response->get_error_message();
    } elseif ($code === 'rest_invalid_param') {
        $params = is_array($data) && isset($data['params']) && is_array($data['params']) ? $data['params'] : [];
        foreach ($params as $param_message) {
            if (is_string($param_message) && $param_message !== '') {
                $message = $param_message;
                break;
            }
        }
        if ($message === '') {
            $message = $response->get_error_message();
        }
    } else {
        return $response;
    }
    $status = $status >= 100 && $status <= 599 ? $status : 400;
    return new WP_REST_Response(['error' => $message], $status);
}

function pmir_status_text(mixed $value): string
{
    if (is_string($value) || is_int($value) || is_float($value)) {
        return (string) $value;
    }
    $json = wp_json_encode($value);
    return is_string($json) ? $json : '';
}

/** The status field of an errors map entry, whether decoded as an object or array. */
function pmir_error_status(mixed $error): mixed
{
    if (is_array($error)) {
        return array_key_exists('status', $error) ? $error['status'] : null;
    }
    return null;
}

/**
 * Read an optional map field; falsy values mean an empty map.
 *
 * @return array<mixed>
 */
function pmir_optional_json_map(mixed $body, string $name): array
{
    $value = is_array($body) && array_key_exists($name, $body) ? $body[$name] : null;
    if ($value === null || $value === false || $value === 0 || $value === 0.0 || $value === '' || $value === []) {
        return [];
    }
    return is_array($value) ? $value : [];
}

function pmir_status_code_text(mixed $status): string
{
    if (is_string($status) || is_int($status) || is_float($status)) {
        return (string) $status;
    }
    return '';
}

function pmir_busy_or_internal(wpdb $wpdb): WP_REST_Response
{
    $error = (string) $wpdb->last_error;
    if ($error !== '' && preg_match('/deadlock|lock wait timeout|locked|busy/i', $error) === 1) {
        return new WP_REST_Response(['error' => __('The queue is busy. Try again.', 'post-mirror')], 503);
    }
    return new WP_REST_Response(['error' => __('Internal server error', 'post-mirror')], 500);
}

/**
 * @param array<mixed> $urns
 * @return list<array{ids_query: string, ids: list<string>}>
 */
function pmir_request_batches(array $urns): array
{
    $batches = [];
    foreach (array_chunk(array_values(array_map('strval', $urns)), 20) as $ids) {
        $batches[] = [
            'ids_query' => 'List(' . implode(',', array_map('rawurlencode', $ids)) . ')',
            'ids' => $ids,
        ];
    }
    return $batches;
}

/**
 * @param array<mixed> $urns
 * @return list<array{ids_query: string}>
 */
function pmir_image_batches(array $urns): array
{
    $batches = [];
    foreach (array_chunk(array_values(array_map('strval', $urns)), 20) as $ids) {
        $batches[] = [
            'ids_query' => 'List(' . implode(',', array_map('rawurlencode', $ids)) . ')',
        ];
    }
    return $batches;
}

/** Validate the request body the way Python's receiver does. */
function pmir_rest_pre_dispatch(mixed $result, mixed $server, mixed $request): mixed
{
    if (!$request instanceof WP_REST_Request) {
        return $result;
    }
    $route = (string) $request->get_route();
    if (!in_array($route, ['/post-mirror/v1/prepare', '/post-mirror/v1/images'], true)
        || $request->get_method() !== 'POST') {
        return $result;
    }
    if (pmir_authorized($request) !== true) {
        return new WP_REST_Response(['error' => __('Unauthorized', 'post-mirror')], 401);
    }
    update_option('pmir_last_make_contact', time(), false);
    $content_type = (string) $request->get_header('content_type');
    $type = strtolower(trim(explode(';', $content_type, 2)[0]));
    if ($type !== 'application/json') {
        return new WP_REST_Response(['error' => __('Expected application/json', 'post-mirror')], 415);
    }
    if (strlen((string) $request->get_body()) > 4 * 1024 * 1024) {
        return new WP_REST_Response(['error' => __('Invalid request size', 'post-mirror')], 413);
    }
    if ($route === '/post-mirror/v1/prepare') {
        $setup = pmir_setup_message();
        if ($setup !== '') {
            return new WP_REST_Response(['error' => $setup], 503);
        }
    }
    return $result;
}

/** @return WP_REST_Response|array<string, mixed> */
function pmir_route_prepare(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    try {
        return pmir_prepare_request($request);
    } catch (Throwable $e) {
        return pmir_busy_or_internal($wpdb);
    }
}

/**
 * @return WP_REST_Response|array<string, mixed>
 */
function pmir_prepare_request(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    $setup = pmir_setup_message();
    if ($setup !== '') {
        return new WP_REST_Response(['error' => $setup], 503);
    }
    $assoc = $request->get_json_params();
    if (!is_array($assoc)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $requested = null;
    $inner = $assoc;
    if (array_key_exists('response', $assoc)) {
        $raw_requested = $assoc['requested_ids'] ?? null;
        if (!is_array($raw_requested)) {
            throw new InvalidArgumentException(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        $requested = $raw_requested;
        $inner = $assoc['response'] ?? null;
    }
    if (!is_array($inner)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $statuses = pmir_optional_json_map($inner, 'statuses');
    $errors = pmir_optional_json_map($inner, 'errors');
    $results = $inner['results'] ?? null;
    if (!is_array($results)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $links = pmir_table('links');
    $requests = pmir_table('requests');
    $organization = (string) get_option('pmir_organization');
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    $now = time();

    $posts = [];
    $skipped = [];
    $rejected = [];
    $not_found = [];
    $rejected_ids = [];
    foreach ($results as $urn => $raw) {
        $urn = (string) $urn;
        if ($requested !== null && !in_array($urn, $requested, true)) {
            $rejected[] = ['id' => $urn, 'reason' => __('LinkedIn returned an unrequested post', 'post-mirror')];
            $rejected_ids[$urn] = true;
            continue;
        }
        $lookup_error = array_key_exists($urn, $errors) ? $errors[$urn] : null;
        $error_status = pmir_error_status($lookup_error);
        $status = array_key_exists($urn, $statuses) ? $statuses[$urn] : $error_status;
        if ($lookup_error !== null || ($status !== null && pmir_status_code_text($status) !== '200')) {
            $reason = $status !== null
                ? sprintf(
                    /* translators: %s: LinkedIn status or error text. */
                    __('LinkedIn reported status %s', 'post-mirror'),
                    pmir_status_text($status),
                )
                : __('LinkedIn lookup failed', 'post-mirror');
            $rejected[] = ['id' => $urn, 'reason' => $reason];
            $rejected_ids[$urn] = true;
            if (pmir_status_code_text($status) === '404') {
                $not_found[] = $urn;
            }
            continue;
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw)) || ($raw['id'] ?? null) !== $urn) {
            $rejected[] = ['id' => $urn, 'reason' => __('LinkedIn result key does not match post ID', 'post-mirror')];
            $rejected_ids[$urn] = true;
            continue;
        }
        try {
            $parsed = pmir_parse_post($raw, $organization);
        } catch (InvalidArgumentException $e) {
            $rejected[] = ['id' => $urn, 'reason' => $e->getMessage()];
            $rejected_ids[$urn] = true;
            continue;
        }
        if ($parsed === null) {
            $skipped[] = ['id' => $urn, 'reason' => pmir_skip_reason($raw, $organization)];
        } else {
            $posts[] = ['urn' => $urn, 'raw' => $raw, 'parsed' => $parsed];
        }
    }
    if ($requested !== null) {
        foreach ($requested as $urn) {
            if (array_key_exists($urn, $results) || isset($rejected_ids[$urn])) {
                continue;
            }
            $lookup_error = array_key_exists($urn, $errors) ? $errors[$urn] : null;
            $error_status = pmir_error_status($lookup_error);
            $status = array_key_exists($urn, $statuses) ? $statuses[$urn] : $error_status;
            $reason = __('LinkedIn did not return this post', 'post-mirror');
            if ($status !== null) {
                $reason = sprintf(
                    /* translators: %s: LinkedIn status or error text. */
                    __('LinkedIn reported status %s', 'post-mirror'),
                    pmir_status_text($status),
                );
            }
            $rejected[] = ['id' => $urn, 'reason' => $reason];
            $rejected_ids[$urn] = true;
            if (pmir_status_code_text($status) === '404') {
                $not_found[] = $urn;
            }
        }
    }
    foreach ($errors as $urn => $lookup_error) {
        $urn = (string) $urn;
        if (array_key_exists($urn, $results) || isset($rejected_ids[$urn])) {
            continue;
        }
        $status = pmir_error_status($lookup_error);
        $reason = $status !== null
            ? sprintf(
                /* translators: %s: LinkedIn status or error text. */
                __('LinkedIn reported status %s', 'post-mirror'),
                pmir_status_text($status),
            )
            : __('LinkedIn lookup failed', 'post-mirror');
        $rejected[] = ['id' => $urn, 'reason' => $reason];
        if (pmir_status_code_text($status) === '404') {
            $not_found[] = $urn;
        }
    }

    $operator_requested = [];
    foreach ($wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_requests") as $urn) {
        $operator_requested[(string) $urn] = true;
    }
    $not_found_set = array_fill_keys($not_found, true);

    $wpdb->query('START TRANSACTION');
    try {
        $inserted = 0;
        $short_reshares = [];
        foreach ($posts as $entry) {
            $urn = $entry['urn'];
            $raw = $entry['raw'];
            $parsed = $entry['parsed'];
            $old_state = $wpdb->get_var($wpdb->prepare("SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s", $urn));
            if ($parsed['is_reshare']
                && mb_strlen(pmir_visible_text($parsed['commentary']), 'UTF-8') < PMIR_RESHARE_MIN_CHARS
                && !isset($operator_requested[$urn])
                && $old_state === null) {
                $short_reshares[] = ['id' => $urn, 'reason' => PMIR_SHORT_RESHARE_REASON];
                continue;
            }
            if (isset($operator_requested[$urn]) && $old_state === 'imported') {
                // A requested URN is being fetched again. Replace the old imported
                // job, its image manifest and its link rows as one unit.
                if ($wpdb->delete($images, ['post_urn' => $urn]) === false
                    || $wpdb->delete($links, ['post_urn' => $urn]) === false
                    || $wpdb->delete($jobs, ['urn' => $urn]) === false) {
                    $wpdb->query('ROLLBACK');
                    return pmir_busy_or_internal($wpdb);
                }
            }
            $inserted_now = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}pmir_jobs (urn, payload, published_ms, links_ready) VALUES (%s, %s, %d, 0)",
                $urn,
                wp_json_encode($raw),
                (int) $parsed['published_ms'],
            ));
            if ($inserted_now === false) {
                $wpdb->query('ROLLBACK');
                return pmir_busy_or_internal($wpdb);
            }
            if ($inserted_now) {
                $inserted++;
                foreach ($parsed['images'] as $i => $image) {
                    if ($wpdb->insert($images, [
                        'post_urn' => $urn, 'position' => $i + 1, 'urn' => $image['urn'], 'alt' => $image['alt'],
                    ]) === false) {
                        $wpdb->query('ROLLBACK');
                        return pmir_busy_or_internal($wpdb);
                    }
                }
                $pending = 0;
                foreach (pmir_extract_links($parsed['commentary'], $omit_trailing_people) as $i => $url) {
                    $short = pmir_is_shortened_link($url);
                    if ($short) {
                        $pending++;
                    }
                    if ($wpdb->insert($links, [
                        'post_urn' => $urn,
                        'position' => $i + 1,
                        'url' => $url,
                        'destination' => $short ? null : pmir_clean_url($url),
                        'label' => $short ? null : $url,
                        'resolved' => $short ? 0 : 1,
                    ]) === false) {
                        $wpdb->query('ROLLBACK');
                        return pmir_busy_or_internal($wpdb);
                    }
                }
                if ($pending === 0 && $wpdb->update($jobs, ['links_ready' => 1], ['urn' => $urn]) === false) {
                    $wpdb->query('ROLLBACK');
                    return pmir_busy_or_internal($wpdb);
                }
            }
            $wpdb->delete(pmir_table('seen_posts'), ['urn' => $urn]);
            if (isset($operator_requested[$urn])) {
                $wpdb->delete($requests, ['urn' => $urn]);
            }
        }
        $duplicates = count($posts) - $inserted - count($short_reshares);

        $seen_rejected_requested = [];
        $seen_rejected = [];
        foreach ($rejected as $row) {
            $id = (string) $row['id'];
            if (isset($not_found_set[$id]) && isset($operator_requested[$id])) {
                $seen_rejected_requested[] = ['id' => $id, 'reason' => __('LinkedIn reports the requested post no longer exists', 'post-mirror')];
            } elseif (!isset($not_found_set[$id])) {
                $seen_rejected[] = $row;
            }
        }
        $all_skipped = array_merge($skipped, $short_reshares);
        pmir_record_seen('rejected', $seen_rejected_requested, $now);
        pmir_record_seen('rejected', $seen_rejected, $now);
        pmir_record_seen('skipped', $all_skipped, $now);
        foreach ($not_found as $urn) {
            if (isset($operator_requested[$urn])) {
                $wpdb->delete($requests, ['urn' => $urn]);
            }
        }
        foreach ($all_skipped as $entry) {
            if (isset($operator_requested[(string) $entry['id']])) {
                $wpdb->delete($requests, ['urn' => (string) $entry['id']]);
            }
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
         WHERE expires <= %d OR attachment_id IS NOT NULL",
            $now + 30,
        ));
        $wpdb->query('COMMIT');
    } catch (Throwable $e) {
        $wpdb->query('ROLLBACK');
        throw $e;
    }

    foreach ($posts as $entry) {
        pmir_mark_ready_if_done($entry['urn']);
    }
    $missing = $wpdb->get_col(
        "SELECT DISTINCT i.urn FROM {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
         WHERE j.state = 'pending' AND i.attachment_id IS NULL AND i.url IS NULL
         ORDER BY i.urn LIMIT 200",
    );
    $request_rows = $wpdb->get_col(
        "SELECT urn FROM {$wpdb->prefix}pmir_requests ORDER BY requested_at, urn LIMIT 200",
    );
    pmir_schedule_work();
    pmir_run_inline_work();
    return [
        'accepted' => $inserted,
        'duplicates' => $duplicates,
        'skipped' => count($all_skipped),
        'rejected' => $rejected,
        'not_found' => $not_found,
        'image_batches' => pmir_image_batches($missing),
        'post_batches' => pmir_request_batches($request_rows),
    ];
}

/** Count one unavailable image answer and block posts after three strikes. */
function pmir_count_unavailable_image(mixed $urn, mixed $status): void
{
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
         WHERE urn = %s AND attachment_id IS NULL
           AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('pending', 'ready'))",
        (string) $urn,
    ));
    $posts = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT post_urn FROM {$wpdb->prefix}pmir_images WHERE urn = %s AND unavailable >= 3",
        (string) $urn,
    ));
    $reason = sprintf(
        /* translators: 1: LinkedIn image URN, 2: LinkedIn status or error text. */
        __('block image: %1$s is unavailable (LinkedIn status %2$s)', 'post-mirror'),
        $urn,
        pmir_image_status_text($status),
    );
    foreach ($posts as $post_urn) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_jobs SET state = 'blocked', error = %s, retry_at = 0
             WHERE urn = %s AND state IN ('pending', 'ready')",
            $reason,
            (string) $post_urn,
        ));
    }
}

/** @return WP_REST_Response|array<string, mixed> */
function pmir_route_images(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    try {
        return pmir_supply_images_request($request);
    } catch (Throwable $e) {
        return pmir_busy_or_internal($wpdb);
    }
}

/**
 * @return array{supplied_references: int, unavailable_images: int, rejected: list<array{id: string, reason: string}>}
 */
function pmir_supply_images_request(WP_REST_Request $request): array
{
    global $wpdb;
    $assoc = $request->get_json_params();
    if (!is_array($assoc)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    $errors = pmir_optional_json_map($assoc, 'errors');
    $results = $assoc['results'] ?? null;
    if (!is_array($results)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    $now = time();
    $updates = [];
    $unavailable = [];
    $transient = [];
    $rejected = [];
    $unavailable_count = 0;
    $answered = [];
    foreach ($results as $urn => $image) {
        $urn = (string) $urn;
        $answered[$urn] = true;
        if (preg_match(PMIR_IMAGE_URN, $urn) !== 1
            || !is_array($image)
            || ($image !== [] && array_is_list($image))
            || ($image['id'] ?? null) !== $urn) {
            $rejected[] = ['id' => $urn, 'reason' => __('Image result is invalid', 'post-mirror')];
            continue;
        }
        $status = array_key_exists('status', $image) ? $image['status'] : null;
        if ($status !== 'AVAILABLE') {
            $unavailable_count++;
            $rejected[] = ['id' => $urn, 'reason' => sprintf(
                /* translators: %s: LinkedIn status or error text. */
                __('LinkedIn reported status %s', 'post-mirror'),
                pmir_image_status_text($status),
            )];
            if (pmir_transient_image_status($status)) {
                $transient[] = [$urn, $status];
            } else {
                $unavailable[] = [$urn, $status];
            }
            continue;
        }
        $url = $image['downloadUrl'] ?? null;
        $expires = pmir_image_expiry($image['downloadUrlExpiresAt'] ?? null, $now);
        if (!is_string($url) || !pmir_valid_download_url($url) || $expires === null) {
            $unavailable_count++;
            $rejected[] = ['id' => $urn, 'reason' => __('Image download URL is invalid or expired', 'post-mirror')];
            $unavailable[] = [$urn, null];
            continue;
        }
        $alt = $image['altText'] ?? null;
        $updates[] = [
            'urn' => $urn,
            'url' => $url,
            'expires' => $expires,
            'alt' => is_string($alt) ? $alt : null,
        ];
    }
    foreach ($errors as $urn => $error) {
        $urn = (string) $urn;
        if (isset($answered[$urn])) {
            continue;
        }
        $status = pmir_error_status($error);
        $reason = $status !== null
            ? sprintf(
                /* translators: %s: LinkedIn status or error text. */
                __('LinkedIn reported status %s', 'post-mirror'),
                pmir_status_text($status),
            )
            : __('LinkedIn image lookup failed', 'post-mirror');
        $rejected[] = ['id' => $urn, 'reason' => $reason];
        if (preg_match(PMIR_IMAGE_URN, $urn) === 1) {
            if (pmir_transient_image_status($status)) {
                $transient[] = [$urn, $status];
            } else {
                $unavailable[] = [$urn, $status];
            }
        }
    }

    $supplied = 0;
    $wpdb->query('START TRANSACTION');
    try {
        foreach ($updates as $update) {
            $changed = (int) $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
                 SET i.url = %s, i.expires = %d,
                     i.alt = IF(i.alt IS NULL OR i.alt = '', %s, i.alt), i.unavailable = 0
                 WHERE i.urn = %s AND i.attachment_id IS NULL AND j.state IN ('pending', 'ready')",
                $update['url'],
                (int) $update['expires'],
                $update['alt'] === null ? '' : $update['alt'],
                $update['urn'],
            ));
            $supplied += $changed;
        }
        foreach ($unavailable as [$urn, $status]) {
            pmir_count_unavailable_image($urn, $status);
        }
        foreach ($transient as [$urn, $status]) {
            pmir_defer_transient_image($urn, $status, $now);
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
             WHERE expires <= %d OR attachment_id IS NOT NULL",
            $now + 30,
        ));
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pmir_jobs SET error = NULL, retry_at = 0
             WHERE state = 'pending' AND error LIKE %s AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}pmir_images i
                WHERE i.post_urn = {$wpdb->prefix}pmir_jobs.urn AND i.attachment_id IS NULL AND i.url IS NULL
             )",
            'image: % is temporarily unavailable (LinkedIn status %',
        ));
        $wpdb->query('COMMIT');
    } catch (Throwable $e) {
        $wpdb->query('ROLLBACK');
        throw $e;
    }
    pmir_schedule_work();
    pmir_run_inline_work();
    return [
        'supplied_references' => $supplied,
        'unavailable_images' => $unavailable_count + count($errors),
        'rejected' => $rejected,
    ];
}

/**
 * @return array{counts: stdClass, images_waiting: int, problems: array<mixed>, last_run: mixed, last_asked: string|null, health: array{ok: bool, failed: int, blocked: int, stalled: int, oldest_ready: string|null, last_run: string|null, messages: list<string>}, rejected: list<array{urn: string, reason: string, first_seen: string, last_seen: string, seen: int}>, skipped_reshares: list<array{urn: string, reason: string, first_seen: string, last_seen: string}>, requests: list<array{urn: string, requested_at: string}>}
 */
function pmir_route_status(): array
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
    $requests = [];
    foreach ($wpdb->get_results(
        "SELECT urn, requested_at FROM {$wpdb->prefix}pmir_requests ORDER BY requested_at, urn",
    ) as $row) {
        $requests[] = [
            'urn' => $row->urn,
            'requested_at' => pmir_iso_time($row->requested_at),
        ];
    }
    $asked = get_option('pmir_last_asked', null);
    return [
        'counts' => (object) $counts,
        'images_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE attachment_id IS NULL"),
        'problems' => $wpdb->get_results("SELECT urn, state, attempts, error FROM {$wpdb->prefix}pmir_jobs WHERE error IS NOT NULL ORDER BY urn"),
        'last_run' => get_option('pmir_last_run', null),
        'last_asked' => !pmir_is_falsy($asked) ? pmir_iso_time($asked) : null,
        'health' => pmir_health(),
        'rejected' => $rejected,
        'skipped_reshares' => $skipped_reshares,
        'requests' => $requests,
    ];
}
