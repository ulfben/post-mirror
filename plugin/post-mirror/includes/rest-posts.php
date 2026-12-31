<?php

/**
 * The /prepare route: post batches, classification and storage.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; the route handlers turn a malformed direct call into a generic 500 response.

/** @return WP_REST_Response|array<string, mixed> */
function pmir_route_prepare(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    try {
        $result = pmir_prepare_request($request);
        if ($result instanceof WP_Error) {
            return new WP_REST_Response(['error' => $result->get_error_message()], 400);
        }
        return $result;
    } catch (Throwable $e) {
        return pmir_busy_or_internal($e instanceof PmirDatabaseException ? $e : $wpdb);
    }
}

/**
 * @return array{requested: list<string>|null, statuses: array<mixed>, errors: array<mixed>, results: array<mixed>}|WP_Error
 */
function pmir_prepare_input(WP_REST_Request $request): array|WP_Error
{
    $message = __('Expected a LinkedIn batch posts response with results', 'post-mirror');
    $object = pmir_decode_json_body($request->get_body(), $message);
    if (is_wp_error($object)) {
        return $object;
    }
    $requested = null;
    $inner = $object;
    $wrapped = property_exists($object, 'response');
    if ($wrapped) {
        $raw_requested = property_exists($object, 'requested_ids') ? $object->requested_ids : null;
        if (!pmir_requested_ids_valid($raw_requested)) {
            return pmir_bad_request(__('Missing requested LinkedIn post IDs', 'post-mirror'));
        }
        $requested = array_values($raw_requested);
        $inner = $object->response;
    }
    if (!$inner instanceof stdClass || !property_exists($inner, 'results') || !($inner->results instanceof stdClass)) {
        return pmir_bad_request($message);
    }
    if (!pmir_valid_optional_json_map($inner, 'statuses') || !pmir_valid_optional_json_map($inner, 'errors')) {
        return pmir_bad_request(__('Expected LinkedIn status and error maps', 'post-mirror'));
    }
    $params = $request->get_json_params();
    if (!is_array($params)) {
        return pmir_bad_request($message);
    }
    $inner_params = $wrapped ? pmir_json_map($params['response'] ?? null) : $params;
    return [
        'requested' => $requested,
        'statuses' => pmir_json_map($inner_params['statuses'] ?? null),
        'errors' => pmir_json_map($inner_params['errors'] ?? null),
        'results' => pmir_json_map($inner_params['results'] ?? null),
    ];
}

function pmir_post_result_matches(string $urn, mixed $raw): bool
{
    return is_array($raw) && ($raw === [] || !array_is_list($raw)) && ($raw['id'] ?? null) === $urn;
}

/**
 * @param array<mixed> $statuses
 * @param array<mixed> $errors
 * @return array{kind: 'post', raw: mixed, parsed: PmirParsedPost}|array{kind: 'skipped', reason: string}|array{kind: 'rejected', reason: string, status_code: string, transient?: bool}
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
 * @return array{posts: list<array{urn: string, raw: mixed, parsed: PmirParsedPost}>, skipped: list<PmirPostRecord>, rejected: list<PmirPostRecord>, not_found: list<string>, rejected_ids: array<string, true>, transient: list<string>}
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
            $rejected[] = new PmirPostRecord($urn, __('LinkedIn returned an unrequested post', 'post-mirror'));
            $rejected_ids[$urn] = true;
            continue;
        }
        $outcome = pmir_classify_post_result($urn, $raw, $statuses, $errors, $organization);
        if ($outcome['kind'] === 'post') {
            $posts[] = ['urn' => $urn, 'raw' => $outcome['raw'], 'parsed' => $outcome['parsed']];
        } elseif ($outcome['kind'] === 'skipped') {
            $skipped[] = new PmirPostRecord($urn, $outcome['reason']);
        } else {
            $rejected[] = new PmirPostRecord($urn, $outcome['reason']);
            $rejected_ids[$urn] = true;
            if ($outcome['status_code'] === '404') {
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
 * @return array{rejected: list<PmirPostRecord>, not_found: list<string>, rejected_ids: array<string, true>, transient: list<string>}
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
        $rejected[] = new PmirPostRecord((string) $urn, $reason);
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
 * @return array{rejected: list<PmirPostRecord>, not_found: list<string>, transient: list<string>}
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
        $rejected[] = new PmirPostRecord($urn, pmir_status_reason($status, __('LinkedIn lookup failed', 'post-mirror')));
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
 * @return array{posts: list<array{urn: string, raw: mixed, parsed: PmirParsedPost}>, skipped: list<PmirPostRecord>, rejected: list<PmirPostRecord>, not_found: list<string>, transient: list<string>}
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

/**
 * @return array{person: array<string, true>, all: array<string, true>}
 */
function pmir_requested_urns(): array
{
    $person = [];
    $all = [];
    global $wpdb;
    foreach (pmir_db_results(
        "SELECT urn, requested_by = 'person' AS is_person FROM {$wpdb->prefix}pmir_requests",
    ) as $row) {
        $urn = (string) $row->urn;
        $all[$urn] = true;
        if ((int) $row->is_person === 1) {
            $person[$urn] = true;
        }
    }
    return ['person' => $person, 'all' => $all];
}

/** @param array<string, true> $person_requested */
function pmir_is_short_reshare(PmirParsedPost $parsed, string $urn, array $person_requested, mixed $old_state): bool
{
    return $parsed->is_reshare
        && mb_strlen(pmir_visible_text($parsed->commentary), 'UTF-8') < PMIR_RESHARE_MIN_CHARS
        && !isset($person_requested[$urn])
        && $old_state === null;
}

/** @return WP_REST_Response|array<string, mixed>|WP_Error */
function pmir_prepare_request(WP_REST_Request $request): WP_REST_Response|array|WP_Error
{
    $setup = pmir_setup_message();
    if ($setup !== '') {
        return new WP_REST_Response(['error' => $setup], 503);
    }
    $input = pmir_prepare_input($request);
    if (is_wp_error($input)) {
        return $input;
    }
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
    $requested = pmir_requested_urns();
    $outcome = pmir_save_prepare_batch([
        'posts' => $classified['posts'],
        'rejected' => $classified['rejected'],
        'skipped' => $classified['skipped'],
        'not_found' => $classified['not_found'],
        'transient' => $classified['transient'],
        'person_requested' => $requested['person'],
        'requested' => $requested['all'],
        'omit_trailing_people' => $omit_trailing_people,
        'now' => $now,
    ]);
    pmir_schedule_work();
    pmir_run_inline_work();
    return [
        'accepted' => $outcome['inserted'],
        'duplicates' => $outcome['duplicates'],
        'skipped' => count($outcome['all_skipped']),
        'rejected' => pmir_record_arrays($classified['rejected']),
        'not_found' => $classified['not_found'],
        'image_batches' => pmir_image_batches($outcome['missing']),
        'post_batches' => pmir_request_batches($outcome['request_rows']),
    ];
}
