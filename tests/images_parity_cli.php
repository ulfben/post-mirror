<?php

/**
 * Prepare synthetic posts and apply an images response, for parity with Python.
 * Run with PMIR_PARITY_PAYLOAD set to a JSON object {prepare, images}.
 */

$payload = json_decode((string) base64_decode((string) getenv('PMIR_PARITY_PAYLOAD')), true);
if (!is_array($payload) || !isset($payload['prepare'], $payload['images'])) {
    fwrite(STDERR, "Missing PMIR_PARITY_PAYLOAD\n");
    exit(1);
}

global $wpdb;
add_filter('pmir_inline_work', '__return_false');
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_http', [], false);
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$prepared_urns = array_map('strval', array_keys($payload['prepare']['response']['results']));
register_shutdown_function(function () use ($prepared_urns) {
    global $wpdb;
    foreach ($prepared_urns as $urn) {
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
    }
    delete_option('pmir_test_no_loopback');
    update_option('pmir_test_http', [], false);
});

foreach ($prepared_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
}

$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
$request->set_header('content-type', 'application/json');
$request->set_body(wp_json_encode($payload['prepare']));
require_once '/tests/rest_route_helper.php';
$prepared = pmir_test_route_prepare($request);

$request = new WP_REST_Request('POST', '/post-mirror/v1/images');
$request->set_header('content-type', 'application/json');
$request->set_body(wp_json_encode($payload['images']));
$supplied = pmir_test_route_images($request);

$image_rows = [];
foreach ($prepared_urns as $urn) {
    foreach ($wpdb->get_results($wpdb->prepare(
        "SELECT urn, url, expires, alt, unavailable FROM $images WHERE post_urn = %s ORDER BY position",
        $urn,
    )) as $row) {
        $image_rows[$row->urn] = [
            'url' => $row->url,
            'expires' => $row->expires === null ? null : (int) $row->expires,
            'alt' => $row->alt,
            'unavailable' => (int) $row->unavailable,
        ];
    }
}
$job_rows = [];
foreach ($prepared_urns as $urn) {
    $row = $wpdb->get_row($wpdb->prepare("SELECT state, error, retry_at FROM $jobs WHERE urn = %s", $urn));
    $job_rows[$urn] = [
        'state' => $row->state,
        'error' => $row->error,
        'retry_at' => (int) $row->retry_at,
    ];
}

echo wp_json_encode([
    'prepared' => is_array($prepared) ? ['accepted' => $prepared['accepted']] : $prepared,
    'supplied' => $supplied,
    'images' => $image_rows,
    'jobs' => $job_rows,
]), "\n";
