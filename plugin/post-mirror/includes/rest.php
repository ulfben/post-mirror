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

function pmir_prepare_envelope(mixed $object): stdClass|WP_Error
{
    if (!$object instanceof stdClass) {
        return pmir_bad_request(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $inner = $object;
    if (property_exists($object, 'response')) {
        $requested = property_exists($object, 'requested_ids') ? $object->requested_ids : null;
        if (!pmir_requested_ids_valid($requested)) {
            return pmir_bad_request(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        $inner = $object->response;
    }
    if (!$inner instanceof stdClass || !property_exists($inner, 'results') || !($inner->results instanceof stdClass)) {
        return pmir_bad_request(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    return $inner;
}

function pmir_validate_prepare_route(WP_REST_Request $request): bool|WP_Error
{
    $object = pmir_decode_json_body($request);
    if (is_wp_error($object)) {
        return $object;
    }
    $inner = pmir_prepare_envelope($object);
    if (is_wp_error($inner)) {
        return $inner;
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

/** @return WP_REST_Response|array<string, mixed> */
function pmir_route_prepare(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    try {
        return pmir_prepare_request($request);
    } catch (Throwable $e) {
        return pmir_busy_or_internal($e instanceof PmirDatabaseException ? $e : $wpdb);
    }
}

/**
 * @return array{requested: array<mixed>|null, statuses: array<mixed>, errors: array<mixed>, results: array<mixed>}
 */
function pmir_prepare_input(mixed $params): array
{
    if (!is_array($params)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch posts response with results', 'post-mirror'));
    }
    $requested = null;
    $inner = $params;
    if (array_key_exists('response', $params)) {
        $raw_requested = $params['requested_ids'] ?? null;
        if (!is_array($raw_requested)) {
            throw new InvalidArgumentException(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        $requested = $raw_requested;
        $inner = $params['response'] ?? null;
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
    return ['requested' => $requested, 'statuses' => $statuses, 'errors' => $errors, 'results' => $results];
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

function pmir_post_result_matches(string $urn, mixed $raw): bool
{
    return is_array($raw) && ($raw === [] || !array_is_list($raw)) && ($raw['id'] ?? null) === $urn;
}

/**
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @return array{kind: string, raw?: mixed, parsed?: array<string, mixed>, reason?: string, status_code?: string, transient?: bool}
 */
function pmir_classify_post_result(string $urn, mixed $raw, array $statuses, array $errors, string $organization): array
{
    [$lookup_error, $status] = pmir_rest_statuses_for_urn($urn, $statuses, $errors);
    $status_code = pmir_status_code_text($status);
    if ($lookup_error !== null || ($status !== null && $status_code !== '200')) {
        return [
            'kind' => 'rejected',
            'reason' => pmir_status_reason($status, __('LinkedIn lookup failed', 'post-mirror')),
            'status_code' => $status_code,
            'transient' => pmir_transient_post_status($status),
        ];
    }
    if (!pmir_post_result_matches($urn, $raw)) {
        return ['kind' => 'rejected', 'reason' => __('LinkedIn result key does not match post ID', 'post-mirror'), 'status_code' => ''];
    }
    try {
        $parsed = pmir_parse_post($raw, $organization);
    } catch (InvalidArgumentException $e) {
        return ['kind' => 'rejected', 'reason' => $e->getMessage(), 'status_code' => ''];
    }
    if ($parsed === null) {
        return ['kind' => 'skipped', 'reason' => pmir_skip_reason($raw, $organization)];
    }
    return ['kind' => 'post', 'raw' => $raw, 'parsed' => $parsed];
}

/**
 * @param array<mixed> $results
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @param array<mixed>|null $requested
 * @return array{posts: list<array<string, mixed>>, skipped: list<array{id: string, reason: string}>, rejected: list<array{id: string, reason: string}>, not_found: list<string>, rejected_ids: array<string, true>, transient: list<string>}
 */
function pmir_classify_returned_results(
    array $results,
    array $statuses,
    array $errors,
    ?array $requested,
    string $organization,
): array {
    $posts = [];
    $skipped = [];
    $rejected = [];
    $not_found = [];
    $rejected_ids = [];
    $transient = [];
    foreach ($results as $urn => $raw) {
        $urn = (string) $urn;
        if ($requested !== null && !in_array($urn, $requested, true)) {
            $rejected[] = ['id' => $urn, 'reason' => __('LinkedIn returned an unrequested post', 'post-mirror')];
            $rejected_ids[$urn] = true;
            continue;
        }
        $outcome = pmir_classify_post_result($urn, $raw, $statuses, $errors, $organization);
        if ($outcome['kind'] === 'post') {
            $posts[] = ['urn' => $urn, 'raw' => $outcome['raw'] ?? null, 'parsed' => $outcome['parsed'] ?? []];
        } elseif ($outcome['kind'] === 'skipped') {
            $skipped[] = ['id' => $urn, 'reason' => (string) ($outcome['reason'] ?? '')];
        } else {
            $rejected[] = ['id' => $urn, 'reason' => (string) ($outcome['reason'] ?? '')];
            $rejected_ids[$urn] = true;
            if (($outcome['status_code'] ?? '') === '404') {
                $not_found[] = $urn;
            }
            if (($outcome['transient'] ?? false) === true) {
                $transient[] = $urn;
            }
        }
    }
    return [
        'posts' => $posts,
        'skipped' => $skipped,
        'rejected' => $rejected,
        'not_found' => $not_found,
        'rejected_ids' => $rejected_ids,
        'transient' => $transient,
    ];
}

/**
 * @param array<mixed> $requested
 * @param array<mixed> $results
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @param array<string, true> $rejected_ids
 * @return array{rejected: list<array{id: string, reason: string}>, not_found: list<string>, rejected_ids: array<string, true>, transient: list<string>}
 */
function pmir_reject_missing_requested(
    array $requested,
    array $results,
    array $statuses,
    array $errors,
    array $rejected_ids,
): array {
    $rejected = [];
    $not_found = [];
    $transient = [];
    foreach ($requested as $urn) {
        if (!is_string($urn) && !is_int($urn)) {
            throw new InvalidArgumentException(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        if (array_key_exists($urn, $results) || isset($rejected_ids[(string) $urn])) {
            continue;
        }
        [, $status] = pmir_rest_statuses_for_urn($urn, $statuses, $errors);
        $reason = pmir_status_reason($status, __('LinkedIn did not return this post', 'post-mirror'));
        $rejected[] = ['id' => (string) $urn, 'reason' => $reason];
        $rejected_ids[(string) $urn] = true;
        if (pmir_status_code_text($status) === '404') {
            $not_found[] = (string) $urn;
        }
        if (pmir_transient_post_status($status)) {
            $transient[] = (string) $urn;
        }
    }
    return ['rejected' => $rejected, 'not_found' => $not_found, 'rejected_ids' => $rejected_ids, 'transient' => $transient];
}

/**
 * @param array<mixed> $results
 * @param array<mixed> $errors
 * @param array<string, true> $rejected_ids
 * @return array{rejected: list<array{id: string, reason: string}>, not_found: list<string>, transient: list<string>}
 */
function pmir_reject_unseen_errors(array $results, array $errors, array $rejected_ids): array
{
    $rejected = [];
    $not_found = [];
    $transient = [];
    foreach ($errors as $urn => $lookup_error) {
        $urn = (string) $urn;
        if (array_key_exists($urn, $results) || isset($rejected_ids[$urn])) {
            continue;
        }
        $status = pmir_error_status($lookup_error);
        $rejected[] = ['id' => $urn, 'reason' => pmir_status_reason($status, __('LinkedIn lookup failed', 'post-mirror'))];
        if (pmir_status_code_text($status) === '404') {
            $not_found[] = $urn;
        }
        if (pmir_transient_post_status($status)) {
            $transient[] = $urn;
        }
    }
    return ['rejected' => $rejected, 'not_found' => $not_found, 'transient' => $transient];
}

/**
 * @param array<mixed> $results
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @param array<mixed>|null $requested
 * @return array{posts: list<array<string, mixed>>, skipped: list<array{id: string, reason: string}>, rejected: list<array{id: string, reason: string}>, not_found: list<string>, transient: list<string>}
 */
function pmir_classify_results(
    array $results,
    array $statuses,
    array $errors,
    ?array $requested,
    string $organization,
): array {
    $classified = pmir_classify_returned_results($results, $statuses, $errors, $requested, $organization);
    $rejected = $classified['rejected'];
    $not_found = $classified['not_found'];
    $rejected_ids = $classified['rejected_ids'];
    $transient = $classified['transient'];
    if ($requested !== null) {
        $missing = pmir_reject_missing_requested($requested, $results, $statuses, $errors, $rejected_ids);
        $rejected = array_merge($rejected, $missing['rejected']);
        $not_found = array_merge($not_found, $missing['not_found']);
        $rejected_ids = $missing['rejected_ids'];
        $transient = array_merge($transient, $missing['transient']);
    }
    $unseen = pmir_reject_unseen_errors($results, $errors, $rejected_ids);
    return [
        'posts' => $classified['posts'],
        'skipped' => $classified['skipped'],
        'rejected' => array_merge($rejected, $unseen['rejected']),
        'not_found' => array_merge($not_found, $unseen['not_found']),
        'transient' => array_values(array_unique(array_merge($transient, $unseen['transient']))),
    ];
}

/** @return array<string, true> */
function pmir_person_requested_urns(): array
{
    $requested = [];
    global $wpdb;
    foreach (pmir_db_col("SELECT urn FROM {$wpdb->prefix}pmir_requests WHERE requested_by = 'person'") as $urn) {
        $requested[(string) $urn] = true;
    }
    return $requested;
}

/** @return array<string, true> */
function pmir_all_requested_urns(): array
{
    $requested = [];
    global $wpdb;
    foreach (pmir_db_col("SELECT urn FROM {$wpdb->prefix}pmir_requests") as $urn) {
        $requested[(string) $urn] = true;
    }
    return $requested;
}

/**
 * @param array<string, mixed> $parsed
 * @param array<string, true> $person_requested
 */
function pmir_is_short_reshare(array $parsed, string $urn, array $person_requested, mixed $old_state): bool
{
    return !pmir_is_falsy($parsed['is_reshare'] ?? null)
        && mb_strlen(pmir_visible_text($parsed['commentary']), 'UTF-8') < PMIR_RESHARE_MIN_CHARS
        && !isset($person_requested[$urn])
        && $old_state === null;
}

function pmir_replace_operator_import(string $urn): void
{
    pmir_db_delete(pmir_table('images'), ['post_urn' => $urn]);
    pmir_db_delete(pmir_table('links'), ['post_urn' => $urn]);
    pmir_db_delete(pmir_table('jobs'), ['urn' => $urn]);
}

/**
 * @param list<array{urn: string, alt: string}> $images
 */
function pmir_insert_post_images(string $urn, array $images): void
{
    $table = pmir_table('images');
    foreach ($images as $i => $image) {
        pmir_db_insert($table, [
            'post_urn' => $urn, 'position' => $i + 1, 'urn' => $image['urn'], 'alt' => $image['alt'],
        ]);
    }
}

/**
 * @param array<string, mixed> $parsed
 */
function pmir_insert_post_links(string $urn, array $parsed, bool $omit_trailing_people): int
{
    $links = pmir_table('links');
    $pending = 0;
    foreach (pmir_extract_links($parsed['commentary'], $omit_trailing_people) as $i => $url) {
        $short = pmir_is_shortened_link($url);
        if ($short) {
            $pending++;
        }
        pmir_db_insert($links, [
            'post_urn' => $urn,
            'position' => $i + 1,
            'url' => $url,
            'destination' => $short ? null : pmir_clean_url($url),
            'label' => $short ? null : $url,
            'resolved' => $short ? 0 : 1,
        ]);
    }
    return $pending;
}

/** @param array<string, mixed> $parsed */
function pmir_insert_post_children(string $urn, array $parsed, bool $omit_trailing_people): void
{
    pmir_insert_post_images($urn, $parsed['images']);
    if (pmir_insert_post_links($urn, $parsed, $omit_trailing_people) === 0) {
        pmir_db_update(pmir_table('jobs'), ['links_ready' => 1], ['urn' => $urn]);
    }
}

/**
 * @param array<string, mixed> $entry
 * @param array<string, true> $person_requested
 */
function pmir_store_prepared_post(string $urn, array $entry, array $person_requested, bool $omit_trailing_people): string
{
    global $wpdb;
    $raw = $entry['raw'];
    $parsed = $entry['parsed'];
    $old_state = pmir_db_var($wpdb->prepare("SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s", $urn));
    if (pmir_is_short_reshare($parsed, $urn, $person_requested, $old_state)) {
        return 'short';
    }
    if (isset($person_requested[$urn]) && $old_state === 'imported') {
        pmir_replace_operator_import($urn);
    }
    $inserted_now = pmir_db_write($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->prefix}pmir_jobs (urn, payload, published_ms, links_ready, last_progress) VALUES (%s, %s, %d, 0, %d)",
        $urn,
        wp_json_encode($raw),
        (int) $parsed['published_ms'],
        time(),
    ));
    if ($inserted_now !== 0) {
        pmir_insert_post_children($urn, $parsed, $omit_trailing_people);
    }
    pmir_db_delete(pmir_table('seen_posts'), ['urn' => $urn]);
    pmir_db_delete(pmir_table('requests'), ['urn' => $urn]);
    return $inserted_now !== 0 ? 'inserted' : 'duplicate';
}

/**
 * @param list<array<string, mixed>> $posts
 * @param array<string, true> $person_requested
 * @return array{inserted: int, short_reshares: list<array{id: string, reason: string}>}
 */
function pmir_store_prepared_posts(array $posts, array $person_requested, bool $omit_trailing_people): array
{
    $inserted = 0;
    $short_reshares = [];
    foreach ($posts as $entry) {
        $urn = (string) $entry['urn'];
        $outcome = pmir_store_prepared_post($urn, $entry, $person_requested, $omit_trailing_people);
        if ($outcome === 'short') {
            $short_reshares[] = ['id' => $urn, 'reason' => PMIR_SHORT_RESHARE_REASON];
        } elseif ($outcome === 'inserted') {
            $inserted++;
        }
    }
    return ['inserted' => $inserted, 'short_reshares' => $short_reshares];
}

/**
 * @param array{rejected: list<array{id: string, reason: string}>, skipped: list<array{id: string, reason: string}>, short_reshares: list<array{id: string, reason: string}>, not_found: list<string>, requested: array<string, true>, now: int} $context
 * @return list<array{id: string, reason: string}>
 */
function pmir_record_prepare_seen(array $context): array
{
    $not_found_set = array_fill_keys($context['not_found'], true);
    $seen_rejected_requested = [];
    $seen_rejected = [];
    foreach ($context['rejected'] as $row) {
        $id = (string) $row['id'];
        if (isset($not_found_set[$id]) && isset($context['requested'][$id])) {
            $seen_rejected_requested[] = ['id' => $id, 'reason' => __('LinkedIn reports the requested post no longer exists', 'post-mirror')];
        } elseif (!isset($not_found_set[$id])) {
            $seen_rejected[] = $row;
        }
    }
    $all_skipped = array_merge($context['skipped'], $context['short_reshares']);
    pmir_record_seen('rejected', $seen_rejected_requested, $context['now']);
    pmir_record_seen('rejected', $seen_rejected, $context['now']);
    pmir_record_seen('skipped', $all_skipped, $context['now']);
    return $all_skipped;
}

/**
 * @param list<string> $not_found
 * @param list<array{id: string, reason: string}> $all_skipped
 * @param list<array{id: string, reason: string}> $permanent_rejected
 * @param array<string, true> $requested
 */
function pmir_delete_resolved_requests(array $not_found, array $all_skipped, array $permanent_rejected, array $requested): void
{
    $requests = pmir_table('requests');
    $clear = [];
    foreach ($not_found as $urn) {
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach ($all_skipped as $entry) {
        $urn = (string) $entry['id'];
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach ($permanent_rejected as $entry) {
        $urn = (string) $entry['id'];
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach (array_keys($clear) as $urn) {
        pmir_db_delete($requests, ['urn' => (string) $urn]);
    }
}

function pmir_expire_image_urls(int $now): void
{
    global $wpdb;
    pmir_db_write($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
         WHERE expires <= %d OR attachment_id IS NOT NULL",
        $now + 30,
    ));
}

/**
 * @param array{posts: list<array<string, mixed>>, rejected: list<array{id: string, reason: string}>, skipped: list<array{id: string, reason: string}>, not_found: list<string>, transient: list<string>, person_requested: array<string, true>, requested: array<string, true>, omit_trailing_people: bool, now: int} $state
 * @return array{inserted: int, duplicates: int, all_skipped: list<array{id: string, reason: string}>, missing: list<string>, request_rows: list<string>}
 */
function pmir_save_prepare_batch(array $state): array
{
    global $wpdb;
    pmir_db_begin();
    try {
        $stored = pmir_store_prepared_posts($state['posts'], $state['person_requested'], $state['omit_trailing_people']);
        $short_reshares = $stored['short_reshares'];
        $duplicates = count($state['posts']) - $stored['inserted'] - count($short_reshares);
        $all_skipped = pmir_record_prepare_seen([
            'rejected' => $state['rejected'],
            'skipped' => $state['skipped'],
            'short_reshares' => $short_reshares,
            'not_found' => $state['not_found'],
            'requested' => $state['requested'],
            'now' => $state['now'],
        ]);
        $transient_set = array_fill_keys(array_map('strval', $state['transient']), true);
        $permanent_rejected = array_values(array_filter(
            $state['rejected'],
            static fn(array $entry): bool => !isset($transient_set[(string) $entry['id']]),
        ));
        pmir_delete_resolved_requests($state['not_found'], $all_skipped, $permanent_rejected, $state['requested']);
        foreach ($state['transient'] as $urn) {
            pmir_request_post((string) $urn, 'automatic');
        }
        pmir_end_failing_requests();
        pmir_expire_image_urls($state['now']);
        foreach ($state['posts'] as $entry) {
            pmir_mark_ready_if_done((string) $entry['urn']);
        }
        $missing = pmir_db_col(
            "SELECT DISTINCT i.urn FROM {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
             WHERE j.state = 'pending' AND i.attachment_id IS NULL AND i.url IS NULL
             ORDER BY i.urn LIMIT 200",
        );
        $request_rows = pmir_db_col(
            "SELECT urn FROM {$wpdb->prefix}pmir_requests ORDER BY requested_at, urn LIMIT 200",
        );
        pmir_db_commit();
    } catch (Throwable $e) {
        pmir_db_rollback();
        throw $e;
    }
    return [
        'inserted' => $stored['inserted'],
        'duplicates' => $duplicates,
        'all_skipped' => $all_skipped,
        'missing' => $missing,
        'request_rows' => $request_rows,
    ];
}

/**
 * @return WP_REST_Response|array<string, mixed>
 */
function pmir_prepare_request(WP_REST_Request $request): WP_REST_Response|array
{
    $setup = pmir_setup_message();
    if ($setup !== '') {
        return new WP_REST_Response(['error' => $setup], 503);
    }
    $input = pmir_prepare_input($request->get_json_params());
    $organization = (string) get_option('pmir_organization');
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    $now = time();
    $classified = pmir_classify_results(
        $input['results'],
        $input['statuses'],
        $input['errors'],
        $input['requested'],
        $organization,
    );
    $outcome = pmir_save_prepare_batch([
        'posts' => $classified['posts'],
        'rejected' => $classified['rejected'],
        'skipped' => $classified['skipped'],
        'not_found' => $classified['not_found'],
        'transient' => $classified['transient'],
        'person_requested' => pmir_person_requested_urns(),
        'requested' => pmir_all_requested_urns(),
        'omit_trailing_people' => $omit_trailing_people,
        'now' => $now,
    ]);
    pmir_schedule_work();
    pmir_run_inline_work();
    return [
        'accepted' => $outcome['inserted'],
        'duplicates' => $outcome['duplicates'],
        'skipped' => count($outcome['all_skipped']),
        'rejected' => $classified['rejected'],
        'not_found' => $classified['not_found'],
        'image_batches' => pmir_image_batches($outcome['missing']),
        'post_batches' => pmir_request_batches($outcome['request_rows']),
    ];
}

/** Count one unavailable image answer and block posts after three strikes. */
function pmir_count_unavailable_image(mixed $urn, mixed $status): void
{
    global $wpdb;
    pmir_db_write($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
         WHERE urn = %s AND attachment_id IS NULL
           AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('pending', 'ready'))",
        (string) $urn,
    ));
    $posts = pmir_db_col($wpdb->prepare(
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
        pmir_db_write($wpdb->prepare(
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
        return pmir_busy_or_internal($e instanceof PmirDatabaseException ? $e : $wpdb);
    }
}

/** @return array{errors: array<mixed>, results: array<mixed>} */
function pmir_images_input(mixed $params): array
{
    if (!is_array($params)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    $errors = pmir_optional_json_map($params, 'errors');
    $results = $params['results'] ?? null;
    if (!is_array($results)) {
        throw new InvalidArgumentException(__('Expected a LinkedIn batch images response with results', 'post-mirror'));
    }
    return ['errors' => $errors, 'results' => $results];
}

/**
 * @return array{kind: string, reason?: string, status?: mixed, url?: string, expires?: int, alt?: string|null}
 */
function pmir_classify_image_result(string $urn, mixed $image, int $now): array
{
    if (preg_match(PMIR_IMAGE_URN, $urn) !== 1
        || !is_array($image)
        || ($image !== [] && array_is_list($image))
        || ($image['id'] ?? null) !== $urn) {
        return ['kind' => 'invalid'];
    }
    $status = array_key_exists('status', $image) ? $image['status'] : null;
    if ($status !== 'AVAILABLE') {
        return [
            'kind' => 'unavailable_status',
            'status' => $status,
            'reason' => sprintf(
                /* translators: %s: LinkedIn status or error text. */
                __('LinkedIn reported status %s', 'post-mirror'),
                pmir_image_status_text($status),
            ),
        ];
    }
    $url = $image['downloadUrl'] ?? null;
    $expires = pmir_image_expiry($image['downloadUrlExpiresAt'] ?? null, $now);
    if (!is_string($url) || !pmir_valid_download_url($url) || $expires === null) {
        return ['kind' => 'invalid_url'];
    }
    $alt = $image['altText'] ?? null;
    return [
        'kind' => 'update',
        'url' => $url,
        'expires' => $expires,
        'alt' => is_string($alt) ? $alt : null,
    ];
}

/**
 * @param array<mixed> $results
 * @return array{updates: list<array{urn: string, url: string, expires: int, alt: string|null}>, unavailable: list<array{0: string, 1: mixed}>, transient: list<array{0: string, 1: mixed}>, rejected: list<array{id: string, reason: string}>, unavailable_count: int, answered: array<string, true>}
 */
function pmir_collect_image_results(array $results, int $now): array
{
    $updates = [];
    $unavailable = [];
    $transient = [];
    $rejected = [];
    $unavailable_count = 0;
    $answered = [];
    foreach ($results as $urn => $image) {
        $urn = (string) $urn;
        $answered[$urn] = true;
        $outcome = pmir_classify_image_result($urn, $image, $now);
        if ($outcome['kind'] === 'invalid') {
            $rejected[] = ['id' => $urn, 'reason' => __('Image result is invalid', 'post-mirror')];
            continue;
        }
        if ($outcome['kind'] === 'unavailable_status') {
            $unavailable_count++;
            $rejected[] = ['id' => $urn, 'reason' => (string) ($outcome['reason'] ?? '')];
            if (pmir_transient_image_status($outcome['status'] ?? null)) {
                $transient[] = [$urn, $outcome['status'] ?? null];
            } else {
                $unavailable[] = [$urn, $outcome['status'] ?? null];
            }
            continue;
        }
        if ($outcome['kind'] === 'invalid_url') {
            $unavailable_count++;
            $rejected[] = ['id' => $urn, 'reason' => __('Image download URL is invalid or expired', 'post-mirror')];
            $unavailable[] = [$urn, null];
            continue;
        }
        $updates[] = [
            'urn' => $urn,
            'url' => (string) ($outcome['url'] ?? ''),
            'expires' => (int) ($outcome['expires'] ?? 0),
            'alt' => $outcome['alt'] ?? null,
        ];
    }
    return [
        'updates' => $updates,
        'unavailable' => $unavailable,
        'transient' => $transient,
        'rejected' => $rejected,
        'unavailable_count' => $unavailable_count,
        'answered' => $answered,
    ];
}

/**
 * @param array<mixed> $errors
 * @param array<string, true> $answered
 * @return array{unavailable: list<array{0: string, 1: mixed}>, transient: list<array{0: string, 1: mixed}>, rejected: list<array{id: string, reason: string}>}
 */
function pmir_collect_image_errors(array $errors, array $answered): array
{
    $unavailable = [];
    $transient = [];
    $rejected = [];
    foreach ($errors as $urn => $error) {
        $urn = (string) $urn;
        if (isset($answered[$urn])) {
            continue;
        }
        $status = pmir_error_status($error);
        $rejected[] = [
            'id' => $urn,
            'reason' => pmir_status_reason($status, __('LinkedIn image lookup failed', 'post-mirror')),
        ];
        if (preg_match(PMIR_IMAGE_URN, $urn) === 1) {
            if (pmir_transient_image_status($status)) {
                $transient[] = [$urn, $status];
            } else {
                $unavailable[] = [$urn, $status];
            }
        }
    }
    return ['unavailable' => $unavailable, 'transient' => $transient, 'rejected' => $rejected];
}

function pmir_clear_transient_job_errors(): void
{
    global $wpdb;
    pmir_db_write($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_jobs SET error = NULL, retry_at = 0
         WHERE state = 'pending' AND error LIKE %s AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->prefix}pmir_images i
            WHERE i.post_urn = {$wpdb->prefix}pmir_jobs.urn AND i.attachment_id IS NULL AND i.url IS NULL
         )",
        'image: % is temporarily unavailable (LinkedIn status %',
    ));
}

/**
 * @param list<array{urn: string, url: string, expires: int, alt: string|null}> $updates
 * @param list<array{0: string, 1: mixed}> $unavailable
 * @param list<array{0: string, 1: mixed}> $transient
 */
function pmir_apply_image_updates(array $updates, array $unavailable, array $transient, int $now): int
{
    global $wpdb;
    $supplied = 0;
    pmir_db_begin();
    try {
        foreach ($updates as $update) {
            $changed = pmir_db_write($wpdb->prepare(
                "UPDATE {$wpdb->prefix}pmir_images i
                 SET i.url = %s, i.expires = %d,
                     i.alt = IF(i.alt IS NULL OR i.alt = '', %s, i.alt), i.unavailable = 0
                 WHERE i.urn = %s AND i.attachment_id IS NULL
                   AND EXISTS (
                       SELECT 1 FROM {$wpdb->prefix}pmir_jobs j
                       WHERE j.urn = i.post_urn AND j.state IN ('pending', 'ready')
                   )",
                $update['url'],
                (int) $update['expires'],
                $update['alt'] === null ? '' : $update['alt'],
                $update['urn'],
            ));
            if ($changed > 0) {
                pmir_db_write($wpdb->prepare(
                    "UPDATE {$wpdb->prefix}pmir_jobs j JOIN {$wpdb->prefix}pmir_images i ON i.post_urn = j.urn
                     SET j.last_progress = %d
                     WHERE i.urn = %s AND i.attachment_id IS NULL AND j.state IN ('pending', 'ready')",
                    $now,
                    $update['urn'],
                ));
            }
            $supplied += $changed;
        }
        foreach ($unavailable as [$urn, $status]) {
            pmir_count_unavailable_image($urn, $status);
        }
        foreach ($transient as [$urn, $status]) {
            pmir_defer_transient_image($urn, $status, $now);
        }
        pmir_expire_image_urls($now);
        pmir_clear_transient_job_errors();
        pmir_db_commit();
    } catch (Throwable $e) {
        pmir_db_rollback();
        throw $e;
    }
    return $supplied;
}

/**
 * @return array{supplied_references: int, unavailable_images: int, rejected: list<array{id: string, reason: string}>}
 */
function pmir_supply_images_request(WP_REST_Request $request): array
{
    $input = pmir_images_input($request->get_json_params());
    $now = time();
    $collected = pmir_collect_image_results($input['results'], $now);
    $error_results = pmir_collect_image_errors($input['errors'], $collected['answered']);
    $supplied = pmir_apply_image_updates(
        $collected['updates'],
        array_merge($collected['unavailable'], $error_results['unavailable']),
        array_merge($collected['transient'], $error_results['transient']),
        $now,
    );
    pmir_schedule_work();
    pmir_run_inline_work();
    return [
        'supplied_references' => $supplied,
        'unavailable_images' => $collected['unavailable_count'] + count($input['errors']),
        'rejected' => array_merge($collected['rejected'], $error_results['rejected']),
    ];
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
