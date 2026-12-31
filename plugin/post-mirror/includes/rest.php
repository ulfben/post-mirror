<?php

/**
 * REST endpoints, authentication and shared response rules.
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
    ]);
    register_rest_route('post-mirror/v1', '/images', [
        'methods' => 'POST',
        'callback' => 'pmir_route_images',
        'permission_callback' => 'pmir_authorized',
    ]);
    register_rest_route('post-mirror/v1', '/status', [
        'methods' => 'GET',
        'callback' => 'pmir_route_status',
        'permission_callback' => 'pmir_authorized',
    ]);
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
    if ($auth === null || $auth === '' || $auth === '0') {
        $auth = $request->get_header('x_post_mirror_token');
    }
    $sent = (string) $auth;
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

function pmir_decode_json_body(mixed $body, string $message): stdClass|WP_Error
{
    $object = json_decode((string) $body, false);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return pmir_bad_request(__('Invalid JSON payload', 'post-mirror'));
    }
    return $object instanceof stdClass ? $object : pmir_bad_request($message);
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

/** @param mixed $requested */
function pmir_requested_ids_valid(mixed $requested): bool
{
    if (!is_array($requested) || !array_is_list($requested)) {
        return false;
    }
    foreach ($requested as $item) {
        if (!is_string($item)) {
            return false;
        }
    }
    return true;
}

/** Convert a decoded JSON value to the associative arrays the rest of the plugin uses. */
function pmir_json_values(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $values = [];
        foreach (get_object_vars($value) as $key => $item) {
            $values[$key] = pmir_json_values($item);
        }
        return $values;
    }
    if (is_array($value)) {
        return array_map(static fn(mixed $item): mixed => pmir_json_values($item), $value);
    }
    return $value;
}

/** @return array<mixed> */
function pmir_optional_json_map(stdClass $object, string $name): array
{
    $value = property_exists($object, $name) ? $object->$name : null;
    return $value instanceof stdClass || is_array($value) ? pmir_json_values($value) : [];
}

function pmir_invalid_param_message(WP_Error $response, mixed $data): string
{
    $params = is_array($data) && isset($data['params']) && is_array($data['params']) ? $data['params'] : [];
    foreach ($params as $param_message) {
        if (is_string($param_message) && $param_message !== '') {
            return $param_message;
        }
    }
    return $response->get_error_message();
}

function pmir_rest_validation_message(WP_Error $response, bool $posts, mixed $data): ?string
{
    $code = $response->get_error_code();
    if ($code === 'rest_invalid_json') {
        return __('Invalid JSON payload', 'post-mirror');
    }
    if ($code === 'rest_missing_callback_param') {
        return $posts
            ? __('Expected a LinkedIn batch posts response with results', 'post-mirror')
            : __('Expected a LinkedIn batch images response with results', 'post-mirror');
    }
    if ($code === 'pmir_bad_request') {
        return $response->get_error_message();
    }
    if ($code === 'rest_invalid_param') {
        return pmir_invalid_param_message($response, $data);
    }
    return null;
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
    $data = $response->get_error_data();
    $message = pmir_rest_validation_message($response, $posts, $data);
    if ($message === null) {
        return $response;
    }
    $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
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

function pmir_status_code_text(mixed $status): string
{
    if (is_string($status) || is_int($status) || is_float($status)) {
        return (string) $status;
    }
    return '';
}

function pmir_busy_or_internal(PmirDatabaseException|wpdb $source): WP_REST_Response
{
    $error = $source instanceof PmirDatabaseException ? $source->getMessage() : (string) $source->last_error;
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

/**
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @return array{0: mixed, 1: mixed}
 */
function pmir_rest_statuses_for_urn(int|string $urn, array $statuses, array $errors): array
{
    $lookup_error = array_key_exists($urn, $errors) ? $errors[$urn] : null;
    $error_status = pmir_error_status($lookup_error);
    $status = array_key_exists($urn, $statuses) ? $statuses[$urn] : $error_status;
    return [$lookup_error, $status];
}

function pmir_status_reason(mixed $status, string $fallback): string
{
    if ($status === null) {
        return $fallback;
    }
    return sprintf(
        /* translators: %s: LinkedIn status or error text. */
        __('LinkedIn reported status %s', 'post-mirror'),
        pmir_status_text($status),
    );
}

/**
 * @param list<PmirPostRecord> $records
 * @return list<array{id: string, reason: string}>
 */
function pmir_record_arrays(array $records): array
{
    return array_map(static fn(PmirPostRecord $record): array => ['id' => $record->id, 'reason' => $record->reason], $records);
}

/**
 * @return array{counts: stdClass, images_waiting: int, problems: array<mixed>, last_run: mixed, last_asked: string|null, health: array{ok: bool, failed: int, blocked: int, stalled: int, waiting: int, waiting_images: int, waiting_downloads: int, waiting_links: int, waiting_posts: int, oldest_waiting: string|null, oldest_ready: string|null, last_run: string|null, messages: list<string>}, rejected: list<array{urn: string, reason: string, first_seen: string, last_seen: string, seen: int}>, skipped_reshares: list<array{urn: string, reason: string, first_seen: string, last_seen: string}>, requests: list<array{urn: string, requested_at: string, requested_by: string}>}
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
        "SELECT urn, requested_at, requested_by FROM {$wpdb->prefix}pmir_requests ORDER BY requested_at, urn",
    ) as $row) {
        $requests[] = [
            'urn' => $row->urn,
            'requested_at' => pmir_iso_time($row->requested_at),
            'requested_by' => (string) $row->requested_by,
        ];
    }
    $asked = (int) get_option('pmir_last_asked', 0);
    return [
        'counts' => (object) $counts,
        'images_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE attachment_id IS NULL"),
        'problems' => $wpdb->get_results("SELECT urn, state, attempts, error FROM {$wpdb->prefix}pmir_jobs WHERE error IS NOT NULL ORDER BY urn"),
        'last_run' => get_option('pmir_last_run', null),
        'last_asked' => $asked > 0 ? pmir_iso_time($asked) : null,
        'health' => pmir_health(),
        'rejected' => $rejected,
        'skipped_reshares' => $skipped_reshares,
        'requests' => $requests,
    ];
}
