<?php

/**
 * Fetching an imported post again replaces its job, images and links without
 * breaking /prepare for the rest of the batch.
 * Run with `wp eval-file /tests/refetch_cli.php`.
 */

$GLOBALS['pmir_checks'] = 0;
function pmir_check($condition, $message)
{
    $GLOBALS['pmir_checks']++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function pmir_check_same($actual, $expected, $message)
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $message\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    pmir_check(true, $message);
}

global $wpdb;
$tables = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $tables[$name] = pmir_table($name);
}
$saved_rows = [];
foreach ($tables as $name => $table) {
    $saved_rows[$name] = $wpdb->get_results("SELECT * FROM $table", ARRAY_A);
    $wpdb->query("DELETE FROM $table");
}
$option_names = ['pmir_organization', 'pmir_author', 'pmir_last_asked', 'pmir_last_make_contact', 'pmir_last_run', 'pmir_test_no_loopback', 'pmir_test_http_log'];
$saved_options = [];
foreach ($option_names as $name) {
    $saved_options[$name] = get_option($name, null);
}
$urn_a = 'urn:li:share:7900000001';
$urn_b = 'urn:li:share:7900000002';
$created = [];
add_filter('pmir_inline_work', '__return_false');

register_shutdown_function(function () use ($tables, $saved_rows, $saved_options, &$created) {
    global $wpdb;
    foreach ($created as $id) {
        if (get_post_type($id) === 'attachment') {
            wp_delete_attachment($id, true);
        } else {
            wp_delete_post($id, true);
        }
    }
    foreach ($tables as $table) {
        $wpdb->query("DELETE FROM $table");
    }
    foreach ($saved_rows as $name => $rows) {
        foreach ($rows as $row) {
            $wpdb->insert($tables[$name], $row);
        }
    }
    foreach ($saved_options as $name => $value) {
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value, false);
        }
    }
});

update_option('pmir_organization', 'urn:li:organization:123456', false);
update_option('pmir_author', 1, false);
update_option('pmir_test_no_loopback', 1, false);

$post_id = wp_insert_post(wp_slash([
    'post_type' => 'post',
    'post_status' => 'publish',
    'post_title' => 'Refetch link cleanup test',
    'post_content' => 'Synthetic post.',
    'meta_input' => ['_linkedin_mirror_source' => $urn_a, '_linkedin_mirror_complete' => '1'],
]), true);
pmir_check(!is_wp_error($post_id), 'test post created');
$created[] = (int) $post_id;
$wpdb->insert($tables['jobs'], [
    'urn' => $urn_a,
    'payload' => null,
    'published_ms' => 1600000000000,
    'state' => 'imported',
    'wp_id' => (int) $post_id,
    'links_ready' => 1,
]);
$wpdb->insert($tables['links'], [
    'post_urn' => $urn_a,
    'position' => 1,
    'url' => 'https://example.org/old-link',
    'destination' => 'https://example.org/old-link',
    'label' => 'old link',
    'resolved' => 1,
]);
pmir_check(wp_delete_post((int) $post_id, true), 'the imported post is deleted');
$fetch = pmir_fetch_post($urn_a);
pmir_check($fetch['ok'] && strpos($fetch['message'], 'gone') !== false, 'a deleted imported post is requested again');

$post_a = [
    'id' => $urn_a,
    'author' => 'urn:li:organization:123456',
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000000000,
    'commentary' => "Synthetic refetch with a link https://example.org/article\n\nBody.",
    'content' => [],
];
$post_b = [
    'id' => $urn_b,
    'author' => 'urn:li:organization:123456',
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000001000,
    'commentary' => "Second post in the batch\n\nBody.",
    'content' => [],
];
$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
$request->set_header('content-type', 'application/json');
$request->set_body(wp_json_encode(['results' => [$urn_a => $post_a, $urn_b => $post_b]]));
require_once '/tests/rest_route_helper.php';
$response = pmir_test_route_prepare($request);
$status = $response instanceof WP_REST_Response ? $response->get_status() : 200;
$data = $response instanceof WP_REST_Response ? $response->get_data() : $response;
pmir_check_same($status, 200, 'prepare accepts the refetched post and the second post');
pmir_check_same($data['accepted'] ?? null, 2, 'both posts are accepted');

$links_a = $wpdb->get_results($wpdb->prepare(
    "SELECT url, destination, label, resolved FROM {$tables['links']} WHERE post_urn = %s ORDER BY position",
    $urn_a,
), ARRAY_A);
pmir_check_same(count($links_a), 1, 'the refetched post has only its new link row');
pmir_check_same($links_a[0]['url'], 'https://example.org/article', 'the old link row is replaced by the new one');
$links_b = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$tables['links']} WHERE post_urn = %s",
    $urn_b,
));
pmir_check_same($links_b, 0, 'the second post has no link rows');
foreach ([$urn_a, $urn_b] as $urn) {
    $state = $wpdb->get_var($wpdb->prepare("SELECT state FROM {$tables['jobs']} WHERE urn = %s", $urn));
    pmir_check_same($state, 'pending', "the refetched batch is queued for $urn");
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
