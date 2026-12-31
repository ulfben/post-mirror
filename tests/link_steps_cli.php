<?php

/**
 * End-to-end saved link steps through the queue and worker.
 * Run with `wp eval-file /tests/link_steps_cli.php`.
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
add_filter('pmir_inline_work', '__return_false');
$jobs = pmir_table('jobs');
$links = pmir_table('links');
$pending_links = static fn(string $post_urn): int => (int) $wpdb->get_var(
    $wpdb->prepare("SELECT COUNT(*) FROM $links WHERE post_urn = %s AND resolved = 0", $post_urn),
);
$urn = 'urn:li:share:6101';
$urn_budget = 'urn:li:share:6102';
$organization = (string) get_option('pmir_organization');

// Clean up a previous run of this test.
foreach ([$urn, $urn_budget] as $clean) {
    $wpdb->delete($links, ['post_urn' => $clean]);
    $wpdb->delete($jobs, ['urn' => $clean]);
    $existing = pmir_find_post($clean, pmir_post_slug($clean))['id'];
    if ($existing) {
        wp_delete_post($existing, true);
    }
}

update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_log_http', 0, false);
update_option('pmir_test_http_log', [], false);
update_option('pmir_test_hosts', [
    'lnkd.in' => ['93.184.216.34'],
    'www.linkedin.com' => ['93.184.216.34'],
    'example.test' => ['93.184.216.34'],
    'internal.example.test' => ['127.0.0.1'],
], false);
update_option('pmir_test_http', [
    'https://lnkd.in/chain' => [
        'code' => 302,
        'headers' => ['location' => 'https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/old?utm_source=li')],
    ],
    'https://example.test/old' => [
        'code' => 302,
        'headers' => ['location' => '/article?item=2&utm_source=redirect'],
    ],
    'https://example.test/article?item=2&utm_source=redirect' => [
        'code' => 200,
        'headers' => ['content-type' => 'text/html; charset=UTF-8'],
        'body' => '<title>Site title</title><h1>Games &amp; Innovation <span>2026</span></h1>',
    ],
    'https://lnkd.in/fail' => ['error' => 'offline'],
    'https://lnkd.in/private' => [
        'code' => 302,
        'headers' => ['location' => 'https://internal.example.test/secret'],
    ],
], false);

$raw = [
    'id' => $urn,
    'author' => $organization,
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000000000,
    'commentary' => "Read https://lnkd.in/chain and https://lnkd.in/fail.\n"
        . "Direct https://example.org/direct?utm_source=li and private https://lnkd.in/private.",
    'content' => [],
];
$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
$request->set_header('content-type', 'application/json');
$request->set_body(wp_json_encode(['results' => [$urn => $raw]]));
require_once '/tests/rest_route_helper.php';
$response = pmir_test_route_prepare($request);
pmir_check(is_array($response), 'prepare returns a response');
pmir_check_same($response['accepted'], 1, 'prepare accepted the post');

$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
pmir_check_same($pending_links($urn), 3, 'links are not resolved at prepare');
pmir_check_same((int) $job->links_spent_ms, 0, 'no lookup time spent before the first step');
pmir_check_same((int) $job->links_started_ms, 0, 'no lookup in progress before the first step');
$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn));
pmir_check_same(count($rows), 4, 'prepare saved four link rows');
pmir_check_same(array_map(fn($r) => $r->url, $rows), [
    'https://lnkd.in/chain',
    'https://lnkd.in/fail',
    'https://example.org/direct?utm_source=li',
    'https://lnkd.in/private',
], 'links saved in rendering order');
pmir_check_same(array_map(fn($r) => (int) $r->resolved, $rows), [0, 0, 1, 0], 'only the direct link is resolved at prepare');
pmir_check_same($rows[2]->destination, 'https://example.org/direct', 'direct link destination cleaned');
pmir_check_same($rows[2]->label, 'https://example.org/direct?utm_source=li', 'direct link keeps its original label');
pmir_check_same(get_option('pmir_test_http_log', []), [], 'no link lookup happens during prepare');

if (wp_http_validate_url('http://169.254.169.254/') !== false) {
    for ($step = 1; $step <= 3; $step++) {
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
        pmir_step($job);
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
        pmir_check_same($job->state, 'pending', "no-lookup link step $step leaves the post pending");
    }
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn));
    pmir_check_same(array_map(fn($r) => [$r->destination, $r->label, (int) $r->resolved], $rows), [
        ['https://lnkd.in/chain', 'https://lnkd.in/chain', 1],
        ['https://lnkd.in/fail', 'https://lnkd.in/fail', 1],
        ['https://example.org/direct', 'https://example.org/direct?utm_source=li', 1],
        ['https://lnkd.in/private', 'https://lnkd.in/private', 1],
    ], 'without link lookups every shortened link stays as written');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'no link request is made without lookups');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same((int) $job->links_started_ms, 0, 'a skipped lookup clears its start marker');
    pmir_check_same($pending_links($urn), 0, 'all links are finished without lookups');

    pmir_step($job);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same($job->state, 'imported', 'post created after no-lookup link steps');
    $post = get_post((int) $job->wp_id);
    pmir_check(strpos($post->post_content, '<a href="https://lnkd.in/chain">https://lnkd.in/chain</a>') !== false, 'short link as written in post');
    pmir_check(strpos($post->post_content, '<a href="https://example.org/direct">https://example.org/direct?utm_source=li</a>') !== false, 'direct link cleaned in post');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'post creation makes no network requests');

    $raw_budget = [
        'id' => $urn_budget,
        'author' => $organization,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000001000,
        'commentary' => 'Two links https://lnkd.in/one and https://lnkd.in/two',
        'content' => [],
    ];
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode(['results' => [$urn_budget => $raw_budget]]));
    pmir_test_route_prepare($request);
    $wpdb->update($jobs, ['links_spent_ms' => 30000], ['urn' => $urn_budget]);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_budget));
    pmir_step($job);
    $budget_rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_budget));
    pmir_check_same(array_map(fn($r) => [$r->destination, $r->label, (int) $r->resolved], $budget_rows), [
        ['https://lnkd.in/one', 'https://lnkd.in/one', 1],
        ['https://lnkd.in/two', 'https://lnkd.in/two', 1],
    ], 'short links stay shortened without lookups');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'no requests are made without lookups');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_budget));
    pmir_check_same($pending_links($urn_budget), 0, 'links finish without lookups');
} else {
    // Step 1: resolve the first link (redirect chain plus page title).
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn));
    pmir_check_same((int) $rows[0]->resolved, 1, 'first step resolves the first link');
    pmir_check_same($rows[0]->destination, 'https://example.test/article?item=2', 'first link destination cleaned');
    pmir_check_same($rows[0]->label, 'Games & Innovation 2026', 'first link uses page h1 as label');
    pmir_check_same((int) $rows[1]->resolved, 0, 'second link waits for its own step');
    $log = get_option('pmir_test_http_log', []);
    pmir_check_same($log, [
        'https://lnkd.in/chain',
        'https://example.test/old',
        'https://example.test/article?item=2&utm_source=redirect',
    ], 'first step followed the chain one request at a time');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same($job->state, 'pending', 'post is not created before its links are resolved');
    pmir_check_same($pending_links($urn), 2, 'links stay pending while a link waits');
    pmir_check_same((int) $job->links_started_ms, 0, 'a finished lookup clears its start marker');
    pmir_check((int) $job->links_spent_ms >= 0 && (int) $job->links_spent_ms <= 5000, 'first step charges at most one lookup timeout');

    // Step 2: failed lookup keeps the short link and does not fail the import.
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn));
    pmir_check_same($rows[1]->destination, 'https://lnkd.in/fail', 'failed lookup keeps short destination');
    pmir_check_same($rows[1]->label, 'https://lnkd.in/fail', 'failed lookup keeps short label');
    pmir_check_same((int) $rows[1]->resolved, 1, 'failed lookup is saved as resolved');
    pmir_check_same((int) $rows[3]->resolved, 0, 'private destination link still waits');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same($job->state, 'pending', 'failed lookup did not fail the import');
    pmir_check_same($job->error, null, 'failed lookup leaves no error');
    pmir_check_same(end(get_option('pmir_test_http_log', [])), 'https://lnkd.in/fail', 'failed lookup made one request');

    // Step 3: a private destination is never requested; the destination label is used.
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn));
    pmir_check_same($rows[3]->destination, 'https://internal.example.test/secret', 'private target stays as destination');
    pmir_check_same($rows[3]->label, 'https://internal.example.test/secret', 'private target uses destination as label');
    pmir_check(!in_array('https://internal.example.test/secret', get_option('pmir_test_http_log', []), true), 'private address was never requested');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same($pending_links($urn), 0, 'all links resolved after the last link step');
    pmir_check_same($job->state, 'pending', 'post still waits for the next step');

    // Step 4: creating the post makes no network requests at all.
    $before_create_log = get_option('pmir_test_http_log', []);
    pmir_step($job);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same($job->state, 'imported', 'post created after link steps');
    pmir_check((int) $job->wp_id > 0, 'created post has a WordPress ID');
    pmir_check_same(get_option('pmir_test_http_log', []), $before_create_log, 'post creation makes no network requests');
    $post = get_post((int) $job->wp_id);
    $content = $post->post_content;
    pmir_check(strpos($content, '<a href="https://example.test/article?item=2">Games &amp; Innovation 2026</a>') !== false, 'resolved link and label in post');
    pmir_check(strpos($content, '<a href="https://lnkd.in/fail">https://lnkd.in/fail</a>') !== false, 'failed short link in post');
    pmir_check(strpos($content, '<a href="https://example.org/direct">https://example.org/direct?utm_source=li</a>') !== false, 'direct link cleaned with original label in post');
    pmir_check(strpos($content, '<a href="https://internal.example.test/secret">https://internal.example.test/secret</a>') !== false, 'private destination present but never fetched');

    // Post budget: once 30 seconds of lookup time are spent, remaining links stay short.
    update_option('pmir_test_http_log', [], false);
    $raw_budget = [
        'id' => $urn_budget,
        'author' => $organization,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000001000,
        'commentary' => 'Two links https://lnkd.in/one and https://lnkd.in/two',
        'content' => [],
    ];
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode(['results' => [$urn_budget => $raw_budget]]));
    require_once '/tests/rest_route_helper.php';
    pmir_test_route_prepare($request);
    $wpdb->update($jobs, ['links_spent_ms' => 30000], ['urn' => $urn_budget]);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_budget));
    pmir_step($job);
    $budget_rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_budget));
    pmir_check_same(array_map(fn($r) => [$r->destination, $r->label, (int) $r->resolved], $budget_rows), [
        ['https://lnkd.in/one', 'https://lnkd.in/one', 1],
        ['https://lnkd.in/two', 'https://lnkd.in/two', 1],
    ], 'spent post link budget keeps remaining links shortened');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'spent post link budget makes no requests');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_budget));
    pmir_check_same($pending_links($urn_budget), 0, 'spent budget finishes the link stage');
}

// Clean up the test options, leaving the queue rows for inspection.
update_option('pmir_test_no_loopback', 0, false);
update_option('pmir_test_http', [], false);
update_option('pmir_test_hosts', [], false);
update_option('pmir_test_http_log', [], false);

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
