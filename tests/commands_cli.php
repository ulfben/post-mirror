<?php

/**
 * Fetch, reconcile, report, retry-all, list table and Site Health checks.
 * Run with `wp eval-file /tests/commands_cli.php`.
 */

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php?page=post-mirror';

$GLOBALS['pmir_checks'] = 0;
require_once __DIR__ . '/pmir_test_helper.php';
$GLOBALS['pmir_test_posts'] = [];
$GLOBALS['pmir_test_urns'] = [];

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

function pmir_test_urn($number)
{
    $urn = 'urn:li:share:88' . str_pad((string) $number, 7, '0', STR_PAD_LEFT);
    $GLOBALS['pmir_test_urns'][$urn] = true;
    return $urn;
}

function pmir_test_post($urn, $status = 'publish', $meta = null)
{
    $meta = $meta ?? ['_linkedin_mirror_source' => $urn];
    $id = wp_insert_post(wp_slash([
        'post_type' => 'post',
        'post_status' => $status,
        'post_title' => 'Post Mirror command test ' . uniqid(),
        'post_content' => 'Synthetic content.',
        'meta_input' => $meta,
    ]), true);
    if (is_wp_error($id)) {
        fwrite(STDERR, "FAIL: could not create test post: " . $id->get_error_message() . "\n");
        exit(1);
    }
    $GLOBALS['pmir_test_posts'][] = (int) $id;
    return (int) $id;
}

function pmir_test_insert_job($urn, $state, $fields = [])
{
    global $wpdb;
    $row = array_merge([
        'urn' => $urn,
        'payload' => null,
        'published_ms' => 1,
        'state' => $state,
        'wp_id' => null,
        'error' => null,
        'attempts' => 0,
        'retry_at' => 0,
        'links_ready' => 1,
        'last_progress' => time(),
    ], $fields);
    $wpdb->insert(pmir_table('jobs'), $row);
}

function pmir_test_cleanup()
{
    global $wpdb;
    $ids = $wpdb->get_col(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_title LIKE 'Post Mirror command test%'",
    );
    foreach ($ids as $id) {
        wp_delete_post($id, true);
    }
    pmir_test_clear_tables();
    foreach ($GLOBALS['pmir_test_saved_rows'] as $name => $rows) {
        $table = pmir_table($name);
        foreach ($rows as $row) {
            $wpdb->insert($table, $row);
        }
    }
}

function pmir_test_clear_tables()
{
    global $wpdb;
    foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
        $table = pmir_table($name);
        $wpdb->query("DELETE FROM $table");
    }
}

register_shutdown_function('pmir_test_cleanup');

global $wpdb;
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$seen = pmir_table('seen_posts');
$requests = pmir_table('requests');
$GLOBALS['pmir_test_saved_rows'] = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    $GLOBALS['pmir_test_saved_rows'][$name] = $wpdb->get_results("SELECT * FROM $table", ARRAY_A);
    $wpdb->query("DELETE FROM $table");
}
$leftovers = $wpdb->get_col(
    "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_title LIKE 'Post Mirror command test%'",
);
foreach ($leftovers as $id) {
    wp_delete_post($id, true);
}
pmir_check(!function_exists('pmir_find'), 'the plugin does not expose the test-only pmir_find() helper');

// Parse fetch input: URNs, addresses and the activity error.
$u = pmir_test_urn(1);
pmir_check_same(pmir_parse_fetch_input($u), ['urn' => $u, 'error' => ''], 'a share URN is accepted');
$ugc = 'urn:li:ugcPost:8800000002';
$GLOBALS['pmir_test_urns'][$ugc] = true;
pmir_check_same(pmir_parse_fetch_input($ugc), ['urn' => $ugc, 'error' => ''], 'a ugcPost URN is accepted');
pmir_check_same(
    pmir_parse_fetch_input('https://www.linkedin.com/feed/update/' . $u . '/'),
    ['urn' => $u, 'error' => ''],
    'a LinkedIn feed address is accepted',
);
pmir_check_same(
    pmir_parse_fetch_input('https://www.linkedin.com/feed/update/' . rawurlencode($u) . '?lipi=urn'),
    ['urn' => $u, 'error' => ''],
    'an encoded LinkedIn feed address with query text is accepted',
);
pmir_check_same(
    pmir_parse_fetch_input('https://www.linkedin.com/posts/name_words-share-7123456789012345678-AbCd'),
    ['urn' => 'urn:li:share:7123456789012345678', 'error' => ''],
    'a LinkedIn /posts/ share address is accepted',
);
pmir_check_same(
    pmir_parse_fetch_input('https://www.linkedin.com/posts/name_words-ugcPost-7123456789012345679-AbCd?utm_source=copy'),
    ['urn' => 'urn:li:ugcPost:7123456789012345679', 'error' => ''],
    'a LinkedIn /posts/ ugcPost address with query text is accepted',
);
pmir_check_same(
    pmir_parse_fetch_input('  ' . $u . '  '),
    ['urn' => $u, 'error' => ''],
    'whitespace around a URN is trimmed',
);
$empty = pmir_parse_fetch_input('');
pmir_check($empty['urn'] === null && $empty['error'] === 'Enter a LinkedIn post URN or address.', 'empty fetch input explains what to enter');
foreach ([
    'urn:li:activity:1234567890',
    'https://www.linkedin.com/feed/update/urn:li:activity:1234567890/',
    'https://www.linkedin.com/posts/some-post-activity-1234567890-AbCd/',
] as $activity_input) {
    $parsed = pmir_parse_fetch_input($activity_input);
    pmir_check($parsed['urn'] === null, 'an activity input is refused: ' . $activity_input);
    pmir_check(strpos($parsed['error'], 'cannot be used') !== false, 'the activity error says it cannot be used');
    pmir_check(strpos($parsed['error'], 'urn:li:share:... or urn:li:ugcPost:...') !== false, 'the activity error names the URNs to use');
    pmir_check(strpos($parsed['error'], 'Watch organization posts') !== false, 'the activity error says where to find the right URN');
}
$other = pmir_parse_fetch_input('https://example.org/not-linkedin');
pmir_check($other['urn'] === null && strpos($other['error'], 'Not a LinkedIn post URN') !== false, 'an unrelated address is refused');

// Fetch rules and refusals.
$unknown = pmir_test_urn(10);
$result = pmir_fetch_post($unknown);
pmir_check($result['ok'], 'an unknown post is requested');
pmir_check(strpos($result['message'], 'Requested ' . $unknown) !== false, 'the request message names the URN');
pmir_check(pmir_test_is_requested($unknown), 'the request row is stored');
$again = pmir_fetch_post($unknown);
pmir_check($again['ok'] && strpos($again['message'], 'already requested') !== false, 'a repeated request changes nothing');
$invalid = pmir_fetch_post('urn:li:activity:1');
pmir_check(!$invalid['ok'] && strpos($invalid['message'], 'Not a LinkedIn post URN') !== false, 'fetch refuses a non-post URN');

// Request sources: automatic failures never replace a person, a person replaces an automatic one.
pmir_check_same(pmir_request_source($unknown), 'person', 'a fetch request belongs to a person');
$auto_urn = pmir_test_urn(40);
pmir_check(pmir_request_post($auto_urn, 'automatic'), 'an automatic request is stored');
pmir_check_same(pmir_request_source($auto_urn), 'automatic', 'the automatic request says who asked');
$wpdb->update($requests, ['requested_at' => time() - 100], ['urn' => $auto_urn]);
pmir_check(pmir_request_post($auto_urn, 'automatic'), 'a repeated automatic failure changes the request');
$auto_row = $wpdb->get_row($wpdb->prepare("SELECT requested_at, requested_by FROM $requests WHERE urn = %s", $auto_urn));
pmir_check((int) $auto_row->requested_at > time() - 50, 'a repeated automatic failure moves the request to the end of the queue');
pmir_check_same($auto_row->requested_by, 'automatic', 'a repeated automatic failure stays automatic');
pmir_check(pmir_request_post($auto_urn), 'a person can take over an automatic request');
$auto_row = $wpdb->get_row($wpdb->prepare("SELECT requested_by FROM $requests WHERE urn = %s", $auto_urn));
pmir_check_same($auto_row->requested_by, 'person', 'a person owns the request after taking over');
pmir_check(!pmir_request_post($auto_urn), 'a repeated person request changes nothing');
$wpdb->update($requests, ['requested_at' => time() - 100], ['urn' => $auto_urn]);
pmir_check(pmir_request_post($auto_urn, 'automatic'), 'an automatic failure on a person request updates the queue position');
$auto_row = $wpdb->get_row($wpdb->prepare("SELECT requested_at, requested_by FROM $requests WHERE urn = %s", $auto_urn));
pmir_check((int) $auto_row->requested_at > time() - 50, 'an automatic failure moves a person request to the end');
pmir_check_same($auto_row->requested_by, 'person', 'an automatic failure never takes a person request');
$odd_urn = pmir_test_urn(41);
pmir_check(pmir_request_post($odd_urn, 'robot'), 'an unknown source is accepted');
pmir_check_same(pmir_request_source($odd_urn), 'person', 'an unknown source counts as a person');
$auto_fetch_urn = pmir_test_urn(42);
pmir_request_post($auto_fetch_urn, 'automatic');
$promoted = pmir_fetch_post($auto_fetch_urn);
pmir_check($promoted['ok'] && strpos($promoted['message'], 'next recovery run') !== false, 'fetching an automatic request names the recovery run');
pmir_check_same(pmir_request_source($auto_fetch_urn), 'person', 'fetching an automatic request makes it a person request');
$promoted_again = pmir_fetch_post($auto_fetch_urn);
pmir_check(strpos($promoted_again['message'], 'already requested') !== false, 'a fetched person request stays requested');

foreach (['pending', 'ready', 'processing'] as $state) {
    $urn = pmir_test_urn(11 + array_search($state, ['pending', 'ready', 'processing'], true));
    pmir_test_insert_job($urn, $state);
    $result = pmir_fetch_post($urn);
    pmir_check(!$result['ok'], "fetch refuses a $state job");
    pmir_check(strpos($result['message'], 'already queued') !== false && strpos($result['message'], $state) !== false, "the $state refusal names the state");
    pmir_check(!pmir_test_is_requested($urn), "a $state refusal does not request the post");
}
foreach (['failed', 'blocked'] as $state) {
    $urn = pmir_test_urn(20 + array_search($state, ['failed', 'blocked'], true));
    pmir_test_insert_job($urn, $state, ['attempts' => 5, 'error' => 'boom']);
    $result = pmir_fetch_post($urn);
    pmir_check(!$result['ok'], "fetch refuses a $state job");
    pmir_check(strpos($result['message'], $state) !== false && strpos($result['message'], 'retry it first') !== false, "the $state refusal says to retry first");
    pmir_check(!pmir_test_is_requested($urn), "a $state refusal does not request the post");
}

$active_urn = pmir_test_urn(31);
$active_id = pmir_test_post($active_urn);
pmir_test_insert_job($active_urn, 'imported', ['wp_id' => $active_id]);
$result = pmir_fetch_post($active_urn);
pmir_check(!$result['ok'], 'fetch refuses an imported post that still exists');
pmir_check(strpos($result['message'], (string) $active_id) !== false && strpos($result['message'], 'publish') !== false, 'the imported refusal names the post and status');
pmir_check(!pmir_test_is_requested($active_urn), 'an imported refusal does not request the post');

$gone_urn = pmir_test_urn(32);
pmir_test_insert_job($gone_urn, 'imported', ['wp_id' => 99999999]);
$result = pmir_fetch_post($gone_urn);
pmir_check($result['ok'] && strpos($result['message'], 'gone') !== false && pmir_test_is_requested($gone_urn), 'a deleted imported post is requested again');

$trash_urn = pmir_test_urn(33);
$trash_id = pmir_test_post($trash_urn, 'trash');
pmir_test_insert_job($trash_urn, 'imported', ['wp_id' => $trash_id]);
$result = pmir_fetch_post($trash_urn);
pmir_check($result['ok'] && strpos($result['message'], 'trash') !== false && pmir_test_is_requested($trash_urn), 'a trashed imported post is requested again');

$reassigned_urn = pmir_test_urn(34);
$other_source = pmir_test_urn(35);
$reassigned_id = pmir_test_post($reassigned_urn, 'publish', ['_linkedin_mirror_source' => $other_source]);
pmir_test_insert_job($reassigned_urn, 'imported', ['wp_id' => $reassigned_id]);
$result = pmir_fetch_post($reassigned_urn);
pmir_check($result['ok'] && strpos($result['message'], 'another LinkedIn post') !== false && pmir_test_is_requested($reassigned_urn), 'a reassigned imported post is requested again');

// A damaged queue row without a WordPress ID falls back to source metadata.
$no_id_urn = pmir_test_urn(36);
$no_id_post = pmir_test_post($no_id_urn);
pmir_test_insert_job($no_id_urn, 'imported', ['wp_id' => null]);
$result = pmir_fetch_post($no_id_urn);
pmir_check(!$result['ok'] && strpos($result['message'], (string) $no_id_post) !== false, 'a job without a WordPress ID finds its post by source metadata');
pmir_check(!pmir_test_is_requested($no_id_urn), 'the metadata match is not requested');

$no_id_trash_urn = pmir_test_urn(37);
$no_id_trash_id = pmir_test_post($no_id_trash_urn, 'trash');
pmir_test_insert_job($no_id_trash_urn, 'imported', ['wp_id' => null]);
$result = pmir_fetch_post($no_id_trash_urn);
pmir_check($result['ok'] && strpos($result['message'], 'trash') !== false && pmir_test_is_requested($no_id_trash_urn), 'a job without an ID and only a trashed match is requested again');
pmir_check($no_id_trash_id > 0, 'trashed match exists');

$no_id_gone_urn = pmir_test_urn(38);
pmir_test_insert_job($no_id_gone_urn, 'imported', ['wp_id' => null]);
$result = pmir_fetch_post($no_id_gone_urn);
pmir_check($result['ok'] && strpos($result['message'], 'gone') !== false && pmir_test_is_requested($no_id_gone_urn), 'a job without an ID and no match is requested again');

$weird_urn = pmir_test_urn(39);
pmir_test_insert_job($weird_urn, 'nonsense');
$result = pmir_fetch_post($weird_urn);
pmir_check(!$result['ok'] && strpos($result['message'], 'Unknown queue state') !== false, 'an unknown queue state is refused with a reason');

// Reconcile: the four differences and no changes.
$rec_ok_urn = pmir_test_urn(50);
$rec_ok_id = pmir_test_post($rec_ok_urn);
pmir_test_insert_job($rec_ok_urn, 'imported', ['wp_id' => $rec_ok_id]);
$rec_missing_urn = pmir_test_urn(51);
pmir_test_insert_job($rec_missing_urn, 'imported', ['wp_id' => 99999998]);
$rec_trash_urn = pmir_test_urn(52);
$rec_trash_id = pmir_test_post($rec_trash_urn, 'trash');
pmir_test_insert_job($rec_trash_urn, 'imported', ['wp_id' => $rec_trash_id]);
$rec_reassigned_urn = pmir_test_urn(53);
$rec_reassigned_id = pmir_test_post($rec_reassigned_urn, 'publish', ['_linkedin_mirror_source' => pmir_test_urn(54)]);
pmir_test_insert_job($rec_reassigned_urn, 'imported', ['wp_id' => $rec_reassigned_id]);
$rec_no_id_urn = pmir_test_urn(55);
$rec_no_id_post = pmir_test_post($rec_no_id_urn, 'pending');
pmir_test_insert_job($rec_no_id_urn, 'imported', ['wp_id' => null]);
$rec_unknown_urn = pmir_test_urn(56);
$rec_unknown_id = pmir_test_post($rec_unknown_urn, 'publish', [
    '_linkedin_mirror_source' => $rec_unknown_urn,
    '_linkedin_mirror_complete' => '1',
]);
$rec_incomplete_urn = pmir_test_urn(57);
pmir_test_post($rec_incomplete_urn, 'draft', ['_linkedin_mirror_source' => $rec_incomplete_urn]);
$rec_trash_unknown_urn = pmir_test_urn(58);
pmir_test_post($rec_trash_unknown_urn, 'trash', [
    '_linkedin_mirror_source' => $rec_trash_unknown_urn,
    '_linkedin_mirror_complete' => '1',
]);
$before_counts = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    $before_counts[$name] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
}

$report = pmir_reconcile();
$missing_urns = array_column($report['missing'], 'urn');
$trash_urns = array_column($report['in_trash'], 'urn');
$reassigned_urns = array_column($report['reassigned'], 'urn');
$unknown_urns = array_column($report['unknown_imports'], 'urn');
pmir_check(in_array($rec_missing_urn, $missing_urns, true), 'reconcile lists a missing post');
pmir_check(in_array($rec_trash_urn, $trash_urns, true), 'reconcile lists a trashed post');
pmir_check(in_array($rec_reassigned_urn, $reassigned_urns, true), 'reconcile lists a reassigned post');
pmir_check(in_array($rec_unknown_urn, $unknown_urns, true), 'reconcile lists an unknown finished import');
pmir_check(!in_array($rec_ok_urn, $missing_urns, true), 'a healthy imported post is not missing');
pmir_check(!in_array($rec_no_id_urn, $missing_urns, true), 'a post found by source metadata is not missing');
pmir_check(!in_array($rec_incomplete_urn, $unknown_urns, true), 'an unfinished import is not an unknown finished import');
pmir_check(!in_array($rec_trash_unknown_urn, $unknown_urns, true), 'a trashed finished import is not listed');
$reassigned_entry = null;
foreach ($report['reassigned'] as $entry) {
    if ($entry['urn'] === $rec_reassigned_urn) {
        $reassigned_entry = $entry;
    }
}
pmir_check($reassigned_entry !== null, 'reassigned entry exists');
pmir_check(
    $reassigned_entry !== null && $reassigned_entry['wordpress_source'] === pmir_test_urn(54),
    'reconcile shows the source that owns the WordPress post now',
);
$report_counts = $report['counts'];
pmir_check_same($report_counts['missing'], count($report['missing']), 'missing count matches the rows');
pmir_check_same($report_counts['in_trash'], count($report['in_trash']), 'trash count matches the rows');
pmir_check_same($report_counts['reassigned'], count($report['reassigned']), 'reassigned count matches the rows');
pmir_check_same($report_counts['unknown_imports'], count($report['unknown_imports']), 'unknown count matches the rows');
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM $table"), $before_counts[$name], "reconcile changes no $name rows");
}

// Report: counts, reasons, skipped reshares and jobs taking precedence.
pmir_test_clear_tables();
$rep_base = 887000000;
pmir_test_insert_job('urn:li:share:' . ($rep_base + 1), 'imported', ['wp_id' => 1]);
pmir_test_insert_job('urn:li:share:' . ($rep_base + 2), 'imported', ['wp_id' => 2]);
pmir_test_insert_job('urn:li:share:' . ($rep_base + 3), 'failed', ['error' => 'x']);
pmir_test_insert_job('urn:li:share:' . ($rep_base + 4), 'blocked', ['error' => 'y']);
pmir_test_insert_job('urn:li:share:' . ($rep_base + 5), 'pending');
pmir_test_insert_job('urn:li:share:' . ($rep_base + 6), 'ready');
pmir_test_insert_job('urn:li:share:' . ($rep_base + 7), 'processing');
$rep_seen = [
    // Rejected, not in jobs.
    ['urn:li:share:' . ($rep_base + 11), 'rejected', 'not an organisation post', 1700000000, 1700000100, 2],
    ['urn:li:share:' . ($rep_base + 12), 'rejected', 'not an organisation post', 1700000000, 1700000200, 1],
    ['urn:li:share:' . ($rep_base + 13), 'rejected', 'visibility is LOGGED_IN', 1700000000, 1700000300, 1],
    // Skipped reshares (short and legacy) plus another skipped reason.
    ['urn:li:share:' . ($rep_base + 21), 'skipped', PMIR_SHORT_RESHARE_REASON, 1700000000, 1700000500, 3],
    ['urn:li:share:' . ($rep_base + 22), 'skipped', PMIR_LEGACY_RESHARE_REASON, 1700000000, 1700000700, 1],
    ['urn:li:share:' . ($rep_base + 23), 'skipped', 'some other reason', 1700000000, 1700000800, 1],
    // A seen row whose URN is also a job is counted by the job alone.
    ['urn:li:share:' . ($rep_base + 5), 'skipped', PMIR_SHORT_RESHARE_REASON, 1700000000, 1700000900, 1],
];
foreach ($rep_seen as [$urn, $outcome, $reason, $first, $last, $count]) {
    $wpdb->replace($seen, [
        'urn' => $urn, 'outcome' => $outcome, 'reason' => $reason,
        'first_seen' => $first, 'last_seen' => $last, 'seen' => $count,
    ]);
    $GLOBALS['pmir_test_urns'][$urn] = true;
}
for ($i = 1; $i <= 7; $i++) {
    $GLOBALS['pmir_test_urns']['urn:li:share:' . ($rep_base + $i)] = true;
}
$report = pmir_report();
pmir_check_same($report['total'], 13, 'report counts every distinct seen post');
pmir_check_same($report['imported'], 2, 'report counts imported posts');
pmir_check_same($report['failed'], 1, 'report counts failed posts');
pmir_check_same($report['blocked'], 1, 'report counts blocked posts');
pmir_check_same($report['pending'], 2, 'report combines pending and ready');
pmir_check_same($report['processing'], 1, 'report counts processing posts');
pmir_check_same($report['rejected'], 3, 'report counts rejected posts not in jobs');
pmir_check_same($report['skipped'], 3, 'report counts skipped posts not in jobs');
$reasons = [];
foreach ($report['reasons'] as $row) {
    $reasons[$row['outcome'] . '|' . $row['reason']] = $row['count'];
}
pmir_check_same($reasons['rejected|not an organisation post'], 2, 'report groups rejected reasons');
pmir_check_same($reasons['rejected|visibility is LOGGED_IN'], 1, 'report keeps distinct rejected reasons');
pmir_check_same(
    array_keys($reasons)[0],
    'rejected|not an organisation post',
    'report orders reasons by outcome and then count descending',
);
pmir_check_same(count($report['skipped_reshares']), 2, 'report lists only skipped reshares not in jobs');
pmir_check_same(
    array_column($report['skipped_reshares'], 'urn'),
    [
        'urn:li:share:' . ($rep_base + 22),
        'urn:li:share:' . ($rep_base + 21),
    ],
    'skipped reshares are newest first',
);
pmir_check_same($report['skipped_reshares'][0]['first_seen'], gmdate('c', 1700000000), 'skipped reshares keep their first seen time');
pmir_check_same($report['skipped_reshares'][0]['last_seen'], gmdate('c', 1700000700), 'skipped reshares keep their last seen time');
pmir_check_same($report['skipped_reshares'][0]['reason'], PMIR_LEGACY_RESHARE_REASON, 'skipped reshares keep their reason');

// Retry all: failed and blocked reset, images cleared and a worker can continue.
pmir_test_clear_tables();
$retry_failed = pmir_test_urn(60);
$retry_blocked = pmir_test_urn(61);
$retry_pending = pmir_test_urn(62);
pmir_test_insert_job($retry_failed, 'failed', ['attempts' => 5, 'error' => 'old error', 'retry_at' => 999]);
pmir_test_insert_job($retry_blocked, 'blocked', ['attempts' => 3, 'error' => 'blocked error', 'retry_at' => 999]);
pmir_test_insert_job($retry_pending, 'pending', ['attempts' => 2, 'error' => 'keep me', 'retry_at' => 999]);
foreach ([$retry_failed, $retry_blocked, $retry_pending] as $index => $urn) {
    $wpdb->insert($images, [
        'post_urn' => $urn, 'position' => 1, 'urn' => 'urn:li:image:Test' . $index,
        'url' => 'https://example.org/image.png', 'expires' => time() + 3600, 'unavailable' => 3,
    ]);
}
$reset = pmir_retry_all_jobs();
pmir_check_same($reset, 2, 'retry all resets only failed and blocked jobs');
foreach ([$retry_failed, $retry_blocked] as $urn) {
    $row = $wpdb->get_row($wpdb->prepare("SELECT state, attempts, error, retry_at FROM $jobs WHERE urn = %s", $urn));
    pmir_check_same((string) $row->state, 'pending', "retry all makes $urn pending");
    pmir_check_same((int) $row->attempts, 0, "retry all clears attempts for $urn");
    pmir_check($row->error === null && (int) $row->retry_at === 0, "retry all clears error and retry_at for $urn");
    $unavailable = (int) $wpdb->get_var($wpdb->prepare("SELECT unavailable FROM $images WHERE post_urn = %s", $urn));
    pmir_check_same($unavailable, 0, "retry all clears image unavailable for $urn");
}
$pending_row = $wpdb->get_row($wpdb->prepare("SELECT state, attempts, error, retry_at FROM $jobs WHERE urn = %s", $retry_pending));
pmir_check_same((string) $pending_row->state, 'pending', 'retry all leaves a pending job pending');
pmir_check_same((int) $pending_row->attempts, 2, 'retry all leaves a pending job attempts alone');
pmir_check_same((string) $pending_row->error, 'keep me', 'retry all leaves a pending job error alone');
pmir_check_same((int) $pending_row->retry_at, 999, 'retry all leaves a pending job retry_at alone');
pmir_check_same(
    (int) $wpdb->get_var($wpdb->prepare("SELECT unavailable FROM $images WHERE post_urn = %s", $retry_pending)),
    3,
    'retry all leaves another post image alone',
);
// The reset jobs are eligible for the worker again (images already have URLs).
$next = pmir_next_job();
pmir_check($next !== null && in_array($next->urn, [$retry_failed, $retry_blocked], true), 'the worker can pick up a retried job');
pmir_check_same(pmir_retry_all_jobs(), 0, 'retry all is a no-op when nothing failed or blocked');

// WP_List_Table: paging, sorting, search, bulk actions and rendering.
pmir_test_clear_tables();
pmir_require_list_tables();
$_REQUEST = [];
$list_base = 886000000;
for ($i = 1; $i <= 25; $i++) {
    $urn = 'urn:li:share:' . ($list_base + $i);
    pmir_test_insert_job($urn, $i % 2 ? 'failed' : 'blocked', [
        'attempts' => $i % 5,
        'error' => $i === 7 ? 'special find me' : 'ordinary failure',
    ]);
}
pmir_test_insert_job('urn:li:share:' . ($list_base + 99), 'imported');
$_REQUEST = ['paged' => 1, 'orderby' => 'attempts', 'order' => 'desc'];
$table = new Pmir_Problems_Table();
$table->prepare_items();
pmir_check_same($table->get_pagination_arg('total_items'), 25, 'the problems table counts failed and blocked jobs');
pmir_check_same($table->get_pagination_arg('per_page'), 20, 'the problems table uses 20 rows per page');
pmir_check_same(count($table->items), 20, 'the first problems page has 20 rows');
pmir_check_same((int) $table->items[0]->attempts, 4, 'the problems table sorts by attempts descending');
pmir_check(array_key_exists('retry', $table->get_bulk_actions()), 'the problems table has a bulk retry action');
$_REQUEST = ['paged' => 2];
$table2 = new Pmir_Problems_Table();
$table2->prepare_items();
pmir_check_same(count($table2->items), 5, 'the second problems page has the remaining rows');
$_REQUEST = ['s' => 'special find me'];
$searched = new Pmir_Problems_Table();
$searched->prepare_items();
pmir_check_same($searched->get_pagination_arg('total_items'), 1, 'the problems table searches the reason');
pmir_check_same((string) $searched->items[0]->urn, 'urn:li:share:' . ($list_base + 7), 'the search finds the matching post');
ob_start();
$table->display();
$html = ob_get_clean();
pmir_check(strpos($html, 'Retry selected') !== false && strpos($html, 'action=pmir_retry') !== false, 'the problems table renders its bulk action and retry link');
pmir_check(strpos($html, 'urn:li:share:' . ($list_base + 1)) !== false, 'the problems table renders its rows');

foreach (['skipped' => 'skipped', 'rejected' => 'rejected'] as $outcome => $reason) {
    for ($i = 1; $i <= 25; $i++) {
        $urn = 'urn:li:share:' . ($list_base + 100 + ($outcome === 'skipped' ? 0 : 100) + $i);
        $wpdb->replace($seen, [
            'urn' => $urn,
            'outcome' => $outcome,
            'reason' => $outcome === 'rejected' ? ($i % 2 ? 'bad visibility' : 'wrong author') : PMIR_SHORT_RESHARE_REASON,
            'first_seen' => 1700000000 + $i,
            'last_seen' => 1700001000 + $i,
            'seen' => $i,
        ]);
        $GLOBALS['pmir_test_urns'][$urn] = true;
    }
}
$_REQUEST = ['paged' => 1, 'orderby' => 'seen', 'order' => 'desc'];
$skipped_table = new Pmir_Seen_Table('skipped', [PMIR_SHORT_RESHARE_REASON, PMIR_LEGACY_RESHARE_REASON]);
$skipped_table->prepare_items();
pmir_check_same($skipped_table->get_pagination_arg('total_items'), 25, 'the skipped reshare table lists skipped reshares');
pmir_check_same(count($skipped_table->items), 20, 'the skipped table pages at 20 rows');
pmir_check_same((int) $skipped_table->items[0]->seen, 25, 'the skipped table sorts by seen descending');
pmir_check(array_key_exists('fetch', $skipped_table->get_bulk_actions()), 'the skipped table has a bulk fetch action');
$_REQUEST = ['s' => ($list_base + 125)];
$skipped_search = new Pmir_Seen_Table('skipped', [PMIR_SHORT_RESHARE_REASON, PMIR_LEGACY_RESHARE_REASON]);
$skipped_search->prepare_items();
pmir_check_same($skipped_search->get_pagination_arg('total_items'), 1, 'the skipped table searches URN and reason');
ob_start();
$skipped_table->display();
$html = ob_get_clean();
pmir_check(strpos($html, 'Fetch selected') !== false && strpos($html, 'https://www.linkedin.com/feed/update/urn:li:share:') !== false, 'the skipped table renders a LinkedIn link and bulk fetch');
pmir_check(strpos($html, 'action=pmir_fetch_urn') !== false, 'the skipped table renders a fetch link beside each row');

$_REQUEST = ['paged' => 1];
$rejected_table = new Pmir_Seen_Table('rejected');
$rejected_table->prepare_items();
pmir_check_same($rejected_table->get_pagination_arg('total_items'), 25, 'the rejected table lists rejected posts');

$_REQUEST = ['s' => 'visibility'];
$reasons_table = new Pmir_Reasons_Table('rejected');
$reasons_table->prepare_items();
pmir_check_same($reasons_table->get_pagination_arg('total_items'), 1, 'the reasons table searches reason text');
pmir_check_same((string) $reasons_table->items[0]->reason, 'bad visibility', 'the reasons table returns the matching reason');
pmir_check_same((int) $reasons_table->items[0]->count, 13, 'the reasons table counts matching posts');
ob_start();
$reasons_table->display();
$html = ob_get_clean();
pmir_check(strpos($html, 'bad visibility') !== false && strpos($html, '13') !== false, 'the reasons table renders reasons and counts');

$reconcile_rows = [];
for ($i = 1; $i <= 23; $i++) {
    $reconcile_rows[] = ['urn' => 'urn:li:share:' . ($list_base + 300 + $i), 'wp_id' => $i % 3 ? $list_base + $i : null];
}
$_REQUEST = ['paged' => 2, 'orderby' => 'wp_id', 'order' => 'desc'];
$reconcile_table = new Pmir_Reconcile_Table('reassigned', array_map(static function ($row) {
    $row['wordpress_source'] = 'urn:li:share:999';
    return $row;
}, $reconcile_rows));
$reconcile_table->prepare_items();
pmir_check_same($reconcile_table->get_pagination_arg('total_items'), 23, 'the reconcile table counts every difference');
pmir_check_same(count($reconcile_table->items), 3, 'the reconcile table pages at 20 rows');
pmir_check(array_key_exists('fetch', $reconcile_table->get_bulk_actions()), 'the reconcile table has a bulk fetch action');
ob_start();
$reconcile_table->display();
$html = ob_get_clean();
pmir_check(strpos($html, 'WordPress source now') !== false, 'the reassigned table shows the current source column');
pmir_check(strpos($html, 'No WordPress ID') !== false, 'the reconcile table explains a missing WordPress ID');
pmir_check(strpos($html, 'Fetch') !== false, 'the reconcile table has Fetch buttons');

// A 2,000-row list must page in SQL and render quickly.
foreach (array_chunk(range(1, 2000), 200) as $chunk) {
    $values = [];
    foreach ($chunk as $i) {
        $values[] = $wpdb->prepare(
            '(%s, %s, %s, %d, %d, %d)',
            'urn:li:share:889' . str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            'skipped',
            'bulk performance row',
            1700000000,
            1700000000 + $i,
            1,
        );
    }
    $wpdb->query("INSERT INTO $seen (urn, outcome, reason, first_seen, last_seen, seen) VALUES " . implode(',', $values));
}
$_REQUEST = ['paged' => 1];
$started = microtime(true);
$big_table = new Pmir_Seen_Table('skipped');
$big_table->prepare_items();
ob_start();
$big_table->display();
$big_html = ob_get_clean();
$elapsed = microtime(true) - $started;
pmir_check_same((int) $big_table->get_pagination_arg('total_items') >= 2000, true, 'the large list reports its full total');
pmir_check_same(count($big_table->items), 20, 'the large list returns only 20 rows');
pmir_check(strpos((string) $wpdb->last_query, 'LIMIT 20') !== false, 'the large list pages in SQL with LIMIT 20');
pmir_check($elapsed < 3.0, 'a 2,000-row list prepares and renders quickly (' . round($elapsed, 3) . 's)');
pmir_check(strlen($big_html) > 1000, 'the large list renders its page');

global $wpdb;
$wpdb->query("DELETE FROM $requests");
$_REQUEST = [];
$empty_requests = new Pmir_Requests_Table();
$empty_requests->prepare_items();
ob_start();
$empty_requests->display();
$empty_html = ob_get_clean();
pmir_check(strpos($empty_html, 'No open requests.') !== false, 'the requests table explains an empty list');
for ($i = 1; $i <= 25; $i++) {
    $wpdb->insert($requests, [
        'urn' => 'urn:li:share:' . ($list_base + 500 + $i),
        'requested_at' => $list_base + $i,
        'requested_by' => $i % 2 ? 'person' : 'automatic',
    ]);
}
$_REQUEST = ['paged' => 1];
$requests_table = new Pmir_Requests_Table();
$requests_table->prepare_items();
pmir_check_same($requests_table->get_pagination_arg('total_items'), 25, 'the requests table counts open requests');
pmir_check_same($requests_table->get_pagination_arg('per_page'), 20, 'the requests table uses 20 rows per page');
pmir_check_same(count($requests_table->items), 20, 'the first requests page has 20 rows');
pmir_check_same((string) $requests_table->items[0]->urn, 'urn:li:share:' . ($list_base + 501), 'the requests table lists the oldest request first');
pmir_check(array_key_exists('fetch', $requests_table->get_bulk_actions()), 'the requests table has a bulk fetch action');
pmir_check_same($requests_table->pmir_plural(), 'post-mirror-requests', 'the requests table uses its own bulk nonce name');
pmir_check_same(pmir_list_view_counts()['requests'], 25, 'the list view counts the open requests');
pmir_check(pmir_list_table_for('requests') instanceof Pmir_Requests_Table, 'the requests view uses the requests table');
$_REQUEST = ['paged' => 2];
$requests_page2 = new Pmir_Requests_Table();
$requests_page2->prepare_items();
pmir_check_same(count($requests_page2->items), 5, 'the second requests page has the remaining rows');
$_REQUEST = ['s' => 'automatic'];
$requests_search = new Pmir_Requests_Table();
$requests_search->prepare_items();
pmir_check_same($requests_search->get_pagination_arg('total_items'), 12, 'the requests table searches the source');
$_REQUEST = ['orderby' => 'requested_at', 'order' => 'desc'];
$requests_sorted = new Pmir_Requests_Table();
$requests_sorted->prepare_items();
pmir_check_same((string) $requests_sorted->items[0]->urn, 'urn:li:share:' . ($list_base + 525), 'the requests table sorts by requested date');
$_REQUEST = ['paged' => 1];
ob_start();
$requests_table->display();
$requests_html = ob_get_clean();
pmir_check(strpos($requests_html, 'Person') !== false && strpos($requests_html, 'Automatic') !== false, 'the requests table shows who asked');
pmir_check(strpos($requests_html, 'Fetch selected') !== false && strpos($requests_html, 'action=pmir_fetch_urn') !== false, 'the requests table renders its bulk action and fetch link');
pmir_check(strpos($requests_html, 'urn:li:share:' . ($list_base + 501)) !== false, 'the requests table renders its rows');
ob_start();
$requests_table->views();
$requests_views = ob_get_clean();
pmir_check(strpos($requests_views, 'Requested <span class="count">(25)</span>') !== false, 'the requests view tab shows its count');

// Site Health tests and debug information.
$tests = pmir_site_status_tests([]);
$expected_tests = [
    'pmir_organization' => 'pmir_site_health_organization',
    'pmir_author' => 'pmir_site_health_author',
    'pmir_category' => 'pmir_site_health_category',
    'pmir_tag' => 'pmir_site_health_tag',
    'pmir_token' => 'pmir_site_health_token',
    'pmir_uploads' => 'pmir_site_health_uploads',
    'pmir_tables' => 'pmir_site_health_tables',
    'pmir_links' => 'pmir_site_health_links',
    'pmir_https' => 'pmir_site_health_https',
    'pmir_cron' => 'pmir_site_health_cron',
    'pmir_last_contact' => 'pmir_site_health_last_contact',
];
pmir_check_same(count($tests['direct']), 11, 'Site Health registers eleven Post Mirror tests');
foreach ($expected_tests as $key => $callback) {
    pmir_check(isset($tests['direct'][$key]['test']) && $tests['direct'][$key]['test'] === $callback, "Site Health registers $key");
    pmir_check($tests['direct'][$key]['label'] !== '', "Site Health labels $key");
}

$saved_options = [];
foreach (['pmir_organization', 'pmir_author', 'pmir_category', 'pmir_tag', 'pmir_token_hash', 'pmir_schema_version', 'pmir_last_asked', 'pmir_last_make_contact', 'pmir_last_run'] as $name) {
    $saved_options[$name] = get_option($name, null);
}
$saved_cron = _get_cron_array();
$restore_options = function () use ($saved_options, $saved_cron) {
    foreach ($saved_options as $name => $value) {
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value, false);
        }
    }
    if ($saved_cron !== false) {
        _set_cron_array($saved_cron);
    }
};
register_shutdown_function($restore_options);

$GLOBALS['pmir_health_test_keys'] = array_flip($expected_tests);
function pmir_test_health_status($callback)
{
    $result = $callback();
    pmir_check(is_array($result) && isset($result['label'], $result['status'], $result['badge'], $result['description'], $result['actions'], $result['test']), "Site Health result shape for $callback");
    pmir_check(in_array($result['status'], ['good', 'recommended', 'critical'], true), "Site Health status for $callback");
    pmir_check(
        is_array($result['badge']) && isset($result['badge']['label'], $result['badge']['color'])
        && is_string($result['badge']['label']) && $result['badge']['label'] !== ''
        && in_array($result['badge']['color'], ['green', 'orange', 'red'], true),
        "Site Health badge has a label and a color for $callback",
    );
    $colors = ['good' => 'green', 'recommended' => 'orange', 'critical' => 'red'];
    pmir_check_same($result['badge']['color'], $colors[$result['status']], "Site Health badge color matches status for $callback");
    $expected_key = $GLOBALS['pmir_health_test_keys'][$callback] ?? null;
    pmir_check($expected_key !== null && $result['test'] === $expected_key, "Site Health result names its test key for $callback");
    return $result;
}

delete_option('pmir_organization');
pmir_check_same(pmir_test_health_status('pmir_site_health_organization')['status'], 'critical', 'organization is critical when unset');
update_option('pmir_organization', 'not-an-org', false);
pmir_check_same(pmir_test_health_status('pmir_site_health_organization')['status'], 'critical', 'organization is critical when invalid');
update_option('pmir_organization', 'urn:li:organization:880000', false);
pmir_check_same(pmir_test_health_status('pmir_site_health_organization')['status'], 'good', 'organization is good when valid');

update_option('pmir_author', 0, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_author')['status'], 'critical', 'author is critical when unset');
update_option('pmir_author', 99999999, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_author')['status'], 'critical', 'author is critical when the user is gone');
update_option('pmir_author', 1, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_author')['status'], 'good', 'author is good when the user exists');

update_option('pmir_category', 0, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_category')['status'], 'good', 'an unset category is good');
$category = wp_insert_term('Post Mirror Health Category ' . uniqid(), 'category');
pmir_check(!is_wp_error($category), 'health category created');
update_option('pmir_category', (int) $category['term_id'], false);
pmir_check_same(pmir_test_health_status('pmir_site_health_category')['status'], 'good', 'an existing category is good');
update_option('pmir_category', 99999999, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_category')['status'], 'critical', 'a missing category is critical');
wp_delete_term((int) $category['term_id'], 'category');

update_option('pmir_tag', 0, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_tag')['status'], 'good', 'an unset tag is good');
$tag = wp_insert_term('Post Mirror Health Tag ' . uniqid(), 'post_tag');
pmir_check(!is_wp_error($tag), 'health tag created');
update_option('pmir_tag', (int) $tag['term_id'], false);
pmir_check_same(pmir_test_health_status('pmir_site_health_tag')['status'], 'good', 'an existing tag is good');
update_option('pmir_tag', 99999999, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_tag')['status'], 'critical', 'a missing tag is critical');
wp_delete_term((int) $tag['term_id'], 'post_tag');

update_option('pmir_token_hash', '', false);
pmir_check_same(pmir_test_health_status('pmir_site_health_token')['status'], 'critical', 'token is critical when unset');
update_option('pmir_token_hash', hash('sha256', 'test-token-value'), false);
pmir_check_same(pmir_test_health_status('pmir_site_health_token')['status'], 'good', 'token is good when set');

pmir_check_same(pmir_test_health_status('pmir_site_health_uploads')['status'], 'good', 'uploads are good when writable');
$bad_uploads = static function ($dirs) {
    $dirs['basedir'] = '/nonexistent-post-mirror-uploads';
    $dirs['error'] = 'not writable';
    return $dirs;
};
add_filter('upload_dir', $bad_uploads);
pmir_check_same(pmir_test_health_status('pmir_site_health_uploads')['status'], 'critical', 'uploads are critical when not writable');
remove_filter('upload_dir', $bad_uploads);

pmir_check_same(pmir_test_health_status('pmir_site_health_tables')['status'], 'good', 'queue tables are good when all five are present');
update_option('pmir_schema_version', PMIR_SCHEMA_VERSION - 1, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_tables')['status'], 'recommended', 'an older schema is recommended for upgrade');
update_option('pmir_schema_version', PMIR_SCHEMA_VERSION, false);
$tmp_table = pmir_table('requests') . '_tmp';
$wpdb->query('RENAME TABLE ' . pmir_table('requests') . ' TO ' . $tmp_table);
try {
    $missing_tables = pmir_test_health_status('pmir_site_health_tables');
    pmir_check_same($missing_tables['status'], 'critical', 'missing queue tables are critical');
    pmir_check(strpos($missing_tables['description'], 'requests') !== false, 'the table error names the missing table');
} finally {
    $wpdb->query('RENAME TABLE ' . $tmp_table . ' TO ' . pmir_table('requests'));
}

wp_clear_scheduled_hook('pmir_tick');
wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
pmir_check(function_exists('pmir_site_health_links') && function_exists('pmir_links_can_look_up'), 'Site Health has a link lookup test');
$links_can = wp_http_validate_url('http://169.254.169.254/') === false;
pmir_check_same(pmir_links_can_look_up(), $links_can, 'link lookup capability asks WordPress');
if (function_exists('pmir_site_health_links')) {
    $links_on = pmir_test_health_status('pmir_site_health_links');
    pmir_check_same($links_on['status'], $links_can ? 'good' : 'recommended', 'link lookups match what WordPress can check');
}
if ($links_can) {
    add_filter('http_request_host_is_external', '__return_true');
    $links_off = pmir_test_health_status('pmir_site_health_links');
    remove_filter('http_request_host_is_external', '__return_true');
    pmir_check_same($links_off['status'], 'recommended', 'a WordPress that cannot check addresses recommends an update');
} else {
    $links_off = pmir_test_health_status('pmir_site_health_links');
}
pmir_check(strpos($links_off['description'], 'Update WordPress') !== false, 'the link lookup recommendation says an update turns lookups on');

pmir_check(function_exists('pmir_site_needs_https') && function_exists('pmir_https_warning'), 'Site Health has an HTTPS test');
pmir_check(pmir_site_needs_https(), 'the lab site over HTTP needs HTTPS');
$https_warning = pmir_test_health_status('pmir_site_health_https');
pmir_check_same($https_warning['status'], 'recommended', 'an HTTP site recommends HTTPS');
pmir_check(
    strpos($https_warning['description'], 'Make token can be read on the way') !== false
    && strpos($https_warning['description'], 'Switch the site to HTTPS') !== false,
    'the HTTPS warning explains the exposed Make token and the fix',
);
$saved_home = get_option('home');
update_option('home', 'https://example.test', false);
pmir_check(!pmir_site_needs_https(), 'an HTTPS site needs no HTTPS warning');
pmir_check_same(pmir_test_health_status('pmir_site_health_https')['status'], 'good', 'an HTTPS site is good');
update_option('home', $saved_home, false);

pmir_check_same(pmir_test_health_status('pmir_site_health_cron')['status'], 'good', 'WP-Cron is good when scheduled');
wp_clear_scheduled_hook('pmir_tick');
pmir_check_same(pmir_test_health_status('pmir_site_health_cron')['status'], 'critical', 'WP-Cron is critical when not scheduled');
wp_schedule_event(time() - 600, 'pmir_minute', 'pmir_tick');
pmir_check_same(pmir_test_health_status('pmir_site_health_cron')['status'], 'recommended', 'a stale WP-Cron event is recommended for attention');
wp_clear_scheduled_hook('pmir_tick');
wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');

pmir_check(function_exists('pmir_db_lock_available'), 'Site Health can probe MySQL named locks');
pmir_check(pmir_db_lock_available(), 'the lab database supports GET_LOCK');
$no_lock = static function ($query) {
    global $wpdb;
    if (is_string($query) && strpos($query, 'GET_LOCK') !== false) {
        $wpdb->last_result = [];
        return false;
    }
    return $query;
};
add_filter('query', $no_lock);
$unsupported_lock = pmir_site_health_cron();
remove_filter('query', $no_lock);
pmir_check_same($unsupported_lock['status'], 'critical', 'a database without GET_LOCK is critical');
pmir_check(strpos($unsupported_lock['description'], 'GET_LOCK') !== false, 'the unsupported lock message names GET_LOCK');
pmir_check(strpos($unsupported_lock['description'], 'WP-Cron') === false, 'the unsupported lock message does not blame WP-Cron');

delete_option('pmir_last_asked');
delete_option('pmir_last_make_contact');
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'recommended', 'last contact is recommended before Make calls');
update_option('pmir_last_asked', 1700000000, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'recommended', 'a worker kick is not contact from Make');
update_option('pmir_last_make_contact', 1700000000, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'good', 'last contact is good after Make calls');
$pending_contact_urn = pmir_test_urn(91);
pmir_test_insert_job($pending_contact_urn, 'pending', ['last_progress' => time()]);
update_option('pmir_last_make_contact', time() - 49 * 60 * 60, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'recommended', 'a waiting post makes stale Make contact a recommendation');
$stale_contact = pmir_test_health_status('pmir_site_health_last_contact');
pmir_check(
    strpos($stale_contact['description'], '48 hours') !== false
    && strpos($stale_contact['description'], 'still waiting') !== false,
    'the stale contact message says posts are waiting',
);
update_option('pmir_last_make_contact', time(), false);
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'good', 'recent Make contact is good while posts wait');
$wpdb->delete($jobs, ['urn' => $pending_contact_urn]);
update_option('pmir_last_make_contact', time() - 49 * 60 * 60, false);
pmir_check_same(pmir_test_health_status('pmir_site_health_last_contact')['status'], 'good', 'old Make contact stays good when nothing is waiting');
update_option('pmir_last_make_contact', 1700000000, false);

$secret_token = 'super-secret-make-token-value';
update_option('pmir_token_hash', hash('sha256', $secret_token), false);
update_option('pmir_organization', 'urn:li:organization:880001', false);
update_option('pmir_author', 1, false);
update_option('pmir_last_asked', 1700000000, false);
update_option('pmir_last_make_contact', 1700000000, false);

// Only authorised requests to /prepare and /images count as Make contact.
delete_option('pmir_last_make_contact');
$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
$request->set_header('content-type', 'application/json');
$request->set_header('content-length', '2');
$request->set_header('authorization', 'Bearer wrong-token');
$request->set_body('{}');
pmir_rest_pre_dispatch(null, null, $request);
pmir_check(get_option('pmir_last_make_contact', null) === null, 'an unauthorised prepare request is not Make contact');
$before_contact = time();
$request->set_header('authorization', 'Bearer ' . $secret_token);
pmir_rest_pre_dispatch(null, null, $request);
$contact_after_prepare = get_option('pmir_last_make_contact', null);
pmir_check(is_int($contact_after_prepare) || ctype_digit((string) $contact_after_prepare), 'an authorised prepare request records Make contact');
pmir_check((int) $contact_after_prepare >= $before_contact, 'the recorded Make contact is the request time');

delete_option('pmir_last_make_contact');
$images_request = new WP_REST_Request('POST', '/post-mirror/v1/images');
$images_request->set_header('content-type', 'application/json');
$images_request->set_header('content-length', '2');
$images_request->set_header('authorization', 'Bearer ' . $secret_token);
$images_request->set_body('{}');
pmir_rest_pre_dispatch(null, null, $images_request);
pmir_check(is_int(get_option('pmir_last_make_contact', null)) || ctype_digit((string) get_option('pmir_last_make_contact', '')), 'an authorised images request records Make contact');

update_option('pmir_last_make_contact', 1700000000, false);
update_option('pmir_last_run', ['at' => 1700000000, 'steps' => 2, 'seconds' => 0.3], false);
$debug = pmir_debug_information([])['post-mirror'] ?? null;
pmir_check(is_array($debug) && $debug['label'] === 'Post Mirror' && $debug['show_count'] === false, 'debug information adds a Post Mirror section');
foreach (['organisation', 'author', 'category', 'tag', 'token', 'uploads', 'schema', 'queue', 'cron', 'last_make', 'last_run'] as $key) {
    pmir_check(isset($debug['fields'][$key]['label'], $debug['fields'][$key]['value']), "debug information includes $key");
}
pmir_check_same($debug['fields']['organisation']['value'], 'urn:li:organization:880001', 'debug information shows the organisation');
pmir_check_same($debug['fields']['token']['value'], 'Set', 'debug information says the token is set');
pmir_check(strpos((string) wp_json_encode($debug), $secret_token) === false, 'debug information never contains the token');
pmir_check(strpos((string) wp_json_encode($debug), hash('sha256', $secret_token)) === false, 'debug information never contains the token hash');
pmir_check(strpos((string) wp_json_encode($debug), '1700000000') === false, 'debug information formats timestamps instead of raw values');
pmir_check_same($debug['fields']['last_make']['value'], pmir_admin_time(1700000000), 'debug information uses the last Make contact, not a worker kick');
update_option('pmir_last_run', null, false);
delete_option('pmir_last_run');
$empty_debug = pmir_debug_information([])['post-mirror'];
pmir_check_same($empty_debug['fields']['last_run']['value'], 'Never', 'debug information says when the worker never ran');

$restore_options();
echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
