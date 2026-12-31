<?php

/**
 * The /images route: image answers, validation and storage.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; the route handlers turn a malformed direct call into a generic 500 response.

/** @return WP_REST_Response|array<string, mixed> */
function pmir_route_images(WP_REST_Request $request): WP_REST_Response|array
{
    global $wpdb;
    try {
        $result = pmir_supply_images_request($request);
        if ($result instanceof WP_Error) {
            return new WP_REST_Response(['error' => $result->get_error_message()], 400);
        }
        return $result;
    } catch (Throwable $e) {
        return pmir_busy_or_internal($e instanceof PmirDatabaseException ? $e : $wpdb);
    }
}

/** @return array{errors: array<mixed>, results: array<mixed>}|WP_Error */
function pmir_images_input(WP_REST_Request $request): array|WP_Error
{
    $message = __('Expected a LinkedIn batch images response with results', 'post-mirror');
    $object = pmir_decode_json_body($request->get_body() ?? '', $message);
    if (is_wp_error($object)) {
        return $object;
    }
    if (!property_exists($object, 'results') || !($object->results instanceof stdClass)) {
        return pmir_bad_request($message);
    }
    if (!pmir_valid_optional_json_map($object, 'errors')) {
        return pmir_bad_request(__('Expected a LinkedIn image error map', 'post-mirror'));
    }
    $params = $request->get_json_params();
    if (!is_array($params)) {
        return pmir_bad_request($message);
    }
    return [
        'errors' => pmir_json_map($params['errors'] ?? null),
        'results' => pmir_json_map($params['results'] ?? null),
    ];
}

function pmir_classify_image_result(string $urn, mixed $image, int $now): PmirImageAnswer
{
    if (preg_match(PMIR_IMAGE_URN, $urn) !== 1
        || !is_array($image)
        || ($image !== [] && array_is_list($image))
        || ($image['id'] ?? null) !== $urn) {
        return new PmirImageAnswer('invalid');
    }
    $status = array_key_exists('status', $image) ? $image['status'] : null;
    if ($status !== 'AVAILABLE') {
        return new PmirImageAnswer(
            'unavailable_status',
            status: $status,
            reason: sprintf(
                /* translators: %s: LinkedIn status or error text. */
                __('LinkedIn reported status %s', 'post-mirror'),
                pmir_image_status_text($status),
            ),
        );
    }
    $url = $image['downloadUrl'] ?? null;
    $expires = pmir_image_expiry($image['downloadUrlExpiresAt'] ?? null, $now);
    if (!is_string($url) || !pmir_valid_download_url($url) || $expires === null) {
        return new PmirImageAnswer('invalid_url');
    }
    $alt = $image['altText'] ?? null;
    return new PmirImageAnswer('update', url: $url, expires: $expires, alt: is_string($alt) ? $alt : null);
}

/**
 * @param array<mixed> $results
 * @return array{updates: list<array{urn: string, url: string, expires: int, alt: string|null}>, unavailable: list<array{0: string, 1: mixed}>, transient: list<array{0: string, 1: mixed}>, rejected: list<PmirPostRecord>, unavailable_count: int, answered: array<string, true>}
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
        if ($outcome->kind === 'invalid') {
            $rejected[] = new PmirPostRecord($urn, __('Image result is invalid', 'post-mirror'));
            continue;
        }
        if ($outcome->kind === 'unavailable_status') {
            $unavailable_count++;
            $rejected[] = new PmirPostRecord($urn, $outcome->reason);
            if (pmir_transient_image_status($outcome->status)) {
                $transient[] = [$urn, $outcome->status];
            } else {
                $unavailable[] = [$urn, $outcome->status];
            }
            continue;
        }
        if ($outcome->kind === 'invalid_url') {
            $unavailable_count++;
            $rejected[] = new PmirPostRecord($urn, __('Image download URL is invalid or expired', 'post-mirror'));
            $unavailable[] = [$urn, null];
            continue;
        }
        $updates[] = [
            'urn' => $urn,
            'url' => $outcome->url,
            'expires' => $outcome->expires,
            'alt' => $outcome->alt,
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
 * @return array{unavailable: list<array{0: string, 1: mixed}>, transient: list<array{0: string, 1: mixed}>, rejected: list<PmirPostRecord>}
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
        $rejected[] = new PmirPostRecord($urn, pmir_status_reason($status, __('LinkedIn image lookup failed', 'post-mirror')));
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

/** @return array{supplied_references: int, unavailable_images: int, rejected: list<array{id: string, reason: string}>}|WP_Error */
function pmir_supply_images_request(WP_REST_Request $request): array|WP_Error
{
    $input = pmir_images_input($request);
    if (is_wp_error($input)) {
        return $input;
    }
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
        'rejected' => pmir_record_arrays(array_merge($collected['rejected'], $error_results['rejected'])),
    ];
}
