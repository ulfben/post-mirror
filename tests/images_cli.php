<?php
/**
 * Image response handling: transient statuses, error maps, shared images.
 * Run with `wp eval-file /tests/images_cli.php`.
 */

$GLOBALS['pmir_checks'] = 0;
function pmir_check($condition, $message) {
    $GLOBALS['pmir_checks']++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}
function pmir_check_same($actual, $expected, $message) {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $message\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    pmir_check(true, $message);
}
function pmir_images_post($body) {
    $request = new WP_REST_Request('POST', '/post-mirror/v1/images');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($body));
    return pmir_route_images($request);
}

global $wpdb;
add_filter('pmir_inline_fallback', '__return_false');
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_http', [], false);
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$test_urns = ['urn:li:share:6801', 'urn:li:share:6802', 'urn:li:share:6803'];
foreach ($test_urns as $urn) {
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($jobs, ['urn' => $urn]);
}
register_shutdown_function(function () use ($test_urns) {
    global $wpdb;
    foreach ($test_urns as $urn) {
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
    }
    delete_option('pmir_test_no_loopback');
    update_option('pmir_test_http', [], false);
});

// Temporary image errors defer instead of counting towards blocking.
$transient_cases = [
    ['urn:li:share:6801', 'urn:li:image:Z6801-1', ['id' => 'urn:li:image:Z6801-1', 'status' => 503], '503'],
    ['urn:li:share:6802', 'urn:li:image:Z6802-1', ['id' => 'urn:li:image:Z6802-1', 'status' => 429], '429'],
    ['urn:li:share:6803', 'urn:li:image:Z6803-1', ['id' => 'urn:li:image:Z6803-1'], 'UNKNOWN'],
];
foreach ($transient_cases as [$post_urn, $image_urn, $image, $label]) {
    $wpdb->insert($jobs, ['urn' => $post_urn, 'payload' => null, 'published_ms' => 1, 'state' => 'pending', 'links_ready' => 1]);
    $wpdb->insert($images, ['post_urn' => $post_urn, 'position' => 1, 'urn' => $image_urn]);
    for ($i = 1; $i <= 3; $i++) {
        $reply = pmir_images_post(['results' => [$image_urn => $image]]);
        pmir_check_same($reply['unavailable_images'], 1, "$label is still counted in unavailable_images");
        pmir_check_same($reply['supplied_references'], 0, "$label supplies no reference");
        pmir_check_same($reply['rejected'][0]['reason'], "LinkedIn reported status $label", "$label rejection reason");
    }
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $post_urn));
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $images WHERE post_urn = %s AND position = 1", $post_urn));
    pmir_check_same($job->state, 'pending', "$label does not block the post");
    pmir_check_same((int) $row->unavailable, 0, "$label never counts towards blocking");
    pmir_check(strpos((string) $job->error, 'temporarily unavailable') !== false, "$label tells the administrator it is temporary");
    pmir_check((int) $job->retry_at > time() + 30, "$label defers the next attempt");
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
