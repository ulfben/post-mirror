<?php

/**
 * Link budget: waiting between steps is free, lookup time and killed lookups count.
 * Run with `wp eval-file /tests/link_budget_cli.php`.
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
$urn_wait = 'urn:li:share:6201';
$urn_killed = 'urn:li:share:6202';

function pmir_budget_cleanup($urns)
{
    global $wpdb;
    foreach ($urns as $urn) {
        $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
        $existing = pmir_find_post($urn, pmir_post_slug($urn))['id'];
        if ($existing) {
            wp_delete_post($existing, true);
        }
    }
}

pmir_budget_cleanup([$urn_wait, $urn_killed]);
register_shutdown_function(function () use ($urn_wait, $urn_killed) {
    pmir_budget_cleanup([$urn_wait, $urn_killed]);
    delete_option('pmir_test_no_loopback');
    update_option('pmir_test_http', [], false);
    update_option('pmir_test_hosts', [], false);
    update_option('pmir_test_http_log', [], false);
});

update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_http_log', 0, false);
update_option('pmir_test_http_log', [], false);
update_option('pmir_test_hosts', [
    'lnkd.in' => ['93.184.216.34'],
    'www.linkedin.com' => ['93.184.216.34'],
    'example.test' => ['93.184.216.34'],
], false);
$stubs = [
    'https://lnkd.in/alpha' => ['code' => 302, 'headers' => ['location' => 'https://example.test/alpha']],
    'https://example.test/alpha' => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<h1>Alpha page</h1>'],
    'https://lnkd.in/beta' => ['code' => 302, 'headers' => ['location' => 'https://example.test/beta']],
    'https://example.test/beta' => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<h1>Beta page</h1>'],
];
for ($i = 1; $i <= 5; $i++) {
    $stubs["https://lnkd.in/k$i"] = ['code' => 302, 'headers' => ['location' => "https://example.test/k$i"]];
    $stubs["https://example.test/k$i"] = ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => "<h1>Page K$i</h1>"];
}
update_option('pmir_test_http', $stubs, false);

function pmir_budget_prepare($urn, $commentary)
{
    global $wpdb;
    $organization = (string) get_option('pmir_organization');
    $raw = [
        'id' => $urn,
        'author' => $organization,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000000000,
        'commentary' => $commentary,
        'content' => [],
    ];
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode(['results' => [$urn => $raw]]));
    require_once '/tests/rest_route_helper.php';
    $response = pmir_test_route_prepare($request);
    pmir_check(is_array($response) && $response['accepted'] === 1, "prepare accepted $urn");
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s", $urn));
}

if (wp_http_validate_url('http://169.254.169.254/') !== false) {
    // Without link lookups every shortened link resolves immediately and no request is made.
    $job = pmir_budget_prepare($urn_wait, 'First https://lnkd.in/alpha and second https://lnkd.in/beta');
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_wait));
    pmir_check_same([$rows[0]->destination, $rows[0]->label, (int) $rows[0]->resolved], ['https://lnkd.in/alpha', 'https://lnkd.in/alpha', 1], 'first short link stays as written without lookups');
    pmir_check_same((int) $rows[1]->resolved, 0, 'second link waits for its own step');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_wait));
    pmir_check_same((int) $job->links_started_ms, 0, 'a skipped lookup clears its start marker');
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_wait));
    pmir_check_same([$rows[1]->destination, $rows[1]->label, (int) $rows[1]->resolved], ['https://lnkd.in/beta', 'https://lnkd.in/beta', 1], 'second short link stays as written without lookups');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_wait));
    pmir_check_same($pending_links($urn_wait), 0, 'both links finish without lookups');
    pmir_check((int) $job->links_spent_ms < 1000, 'no lookup time is charged without lookups');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'no requests are made without lookups');

    $commentary = 'Links';
    for ($i = 1; $i <= 7; $i++) {
        $commentary .= " https://lnkd.in/k$i";
    }
    $job = pmir_budget_prepare($urn_killed, $commentary);
    update_option('pmir_test_http_log', [], false);
    $steps = 0;
    while ($pending_links($urn_killed) > 0 && $steps < 8) {
        $now_ms = (int) round(microtime(true) * 1000);
        $wpdb->update($jobs, ['links_started_ms' => $now_ms - 60000], ['urn' => $urn_killed]);
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_killed));
        pmir_step($job);
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_killed));
        pmir_check_same((int) $job->links_started_ms, 0, "killed lookup step $steps clears the start marker");
        $steps++;
        if ($steps === 1) {
            pmir_check((int) $job->links_spent_ms >= 5000, 'a killed lookup charges the lookup timeout');
        }
    }
    pmir_check_same($pending_links($urn_killed), 0, 'the link stage ends once killed lookups exhaust the budget');
    pmir_check((int) $job->links_spent_ms >= 30000, 'killed lookups consume the post link budget');
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_killed));
    pmir_check_same(array_map(fn($row) => $row->destination, $rows), [
        'https://lnkd.in/k1', 'https://lnkd.in/k2', 'https://lnkd.in/k3', 'https://lnkd.in/k4',
        'https://lnkd.in/k5', 'https://lnkd.in/k6', 'https://lnkd.in/k7',
    ], 'short links stay as written when lookups are off');
    pmir_check_same(get_option('pmir_test_http_log', []), [], 'no requests are made without lookups');
    pmir_check($steps <= 6, 'killed lookups stop after the budget is spent');

} else {
    // Waiting 31 seconds between two lookups is not lookup time: both links resolve.
    $job = pmir_budget_prepare($urn_wait, 'First https://lnkd.in/alpha and second https://lnkd.in/beta');
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_wait));
    pmir_check_same($rows[0]->destination, 'https://example.test/alpha', 'first link resolves before the wait');
    pmir_check_same($rows[0]->label, 'Alpha page', 'first link keeps its page title');
    pmir_check_same((int) $rows[1]->resolved, 0, 'second link waits for the next step');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_wait));
    pmir_check_same((int) $job->links_started_ms, 0, 'a finished lookup clears its start marker');

    sleep(31);

    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_wait));
    pmir_step($job);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_wait));
    pmir_check_same($rows[1]->destination, 'https://example.test/beta', 'waiting 31 seconds does not use up the link budget');
    pmir_check_same($rows[1]->label, 'Beta page', 'the second link still gets its page title');
    pmir_check_same((int) $rows[1]->resolved, 1, 'the second link is resolved after the wait');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_wait));
    pmir_check_same($pending_links($urn_wait), 0, 'both links finish after the wait');
    pmir_check((int) $job->links_spent_ms < 10000, 'only lookup time is charged to the budget');

    // A killed lookup still counts, and repeated kills cannot keep a post forever.
    $commentary = 'Links';
    for ($i = 1; $i <= 7; $i++) {
        $commentary .= " https://lnkd.in/k$i";
    }
    $job = pmir_budget_prepare($urn_killed, $commentary);
    update_option('pmir_test_http_log', [], false);
    $steps = 0;
    while ($pending_links($urn_killed) > 0 && $steps < 8) {
        $now_ms = (int) round(microtime(true) * 1000);
        // As if a previous process set the marker and was killed 60 seconds ago.
        $wpdb->update($jobs, ['links_started_ms' => $now_ms - 60000], ['urn' => $urn_killed]);
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_killed));
        pmir_step($job);
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $urn_killed));
        pmir_check_same((int) $job->links_started_ms, 0, "killed lookup step $steps clears the start marker");
        $steps++;
        if ($steps === 1) {
            pmir_check((int) $job->links_spent_ms >= 5000, 'a killed lookup charges the lookup timeout');
        }
    }
    pmir_check_same($pending_links($urn_killed), 0, 'the link stage ends once killed lookups exhaust the budget');
    pmir_check((int) $job->links_spent_ms >= 30000, 'killed lookups consume the post link budget');
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $links WHERE post_urn = %s ORDER BY position", $urn_killed));
    $log = get_option('pmir_test_http_log', []);
    $requested = array_values(array_filter($log, fn($url) => strpos($url, 'https://lnkd.in/k') === 0));
    pmir_check_same($requested, [
        'https://lnkd.in/k1', 'https://lnkd.in/k2', 'https://lnkd.in/k3', 'https://lnkd.in/k4', 'https://lnkd.in/k5',
    ], 'only the links within the budget were requested');
    pmir_check_same(array_slice(array_map(fn($row) => $row->destination, $rows), 0, 5), [
        'https://example.test/k1', 'https://example.test/k2', 'https://example.test/k3',
        'https://example.test/k4', 'https://example.test/k5',
    ], 'the links within the budget resolve normally');
    pmir_check_same(array_slice(array_map(fn($row) => $row->destination, $rows), 5), [
        'https://lnkd.in/k6', 'https://lnkd.in/k7',
    ], 'the links past the budget stay shortened');
    pmir_check($steps <= 6, 'killed lookups stop after the budget is spent');
}
echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
