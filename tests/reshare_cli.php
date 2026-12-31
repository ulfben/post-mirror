<?php

/**
 * Reshare eligibility, skipped/rejected persistence and reporting.
 * Run with `wp eval-file /tests/reshare_cli.php`.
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
$seen = pmir_table('seen_posts');
$GLOBALS['pmir_test_org'] = (string) get_option('pmir_organization');
$organization = $GLOBALS['pmir_test_org'];
$urns = [];
for ($n = 6201; $n <= 6212; $n++) {
    $urns[] = "urn:li:share:$n";
}
$urns[] = 'urn:li:share:6299';

// Clean up a previous run.
foreach ($urns as $urn) {
    $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
    $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($seen, ['urn' => $urn]);
    $wpdb->delete(pmir_table('requests'), ['urn' => $urn]);
    $existing = pmir_find_post($urn, pmir_post_slug($urn))['id'];
    if ($existing) {
        wp_delete_post($existing, true);
    }
}

function reshare_raw($urn, $commentary, $extra = [])
{
    return array_merge([
        'id' => $urn,
        'author' => $GLOBALS['pmir_test_org'],
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000000000,
        'commentary' => $commentary,
        'reshareContext' => ['parent' => 'urn:li:share:5'],
        'content' => [],
    ], $extra);
}

function prepare_batch($results, $errors = [])
{
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode(['results' => $results, 'errors' => $errors]));
    require_once '/tests/rest_route_helper.php';
    return pmir_test_route_prepare($request);
}

update_option('pmir_test_no_loopback', 1, false);
$previous_omit = get_option('pmir_omit_trailing_people');
update_option('pmir_omit_trailing_people', '0', false);

$results = [
    'urn:li:share:6201' => reshare_raw('urn:li:share:6201', str_repeat('a', 199)),
    'urn:li:share:6202' => reshare_raw('urn:li:share:6202', str_repeat('a', 200)),
    'urn:li:share:6203' => reshare_raw('urn:li:share:6203', str_repeat('a', 193) . ' @[Alice](urn:li:person:1234567890)'),
    'urn:li:share:6204' => reshare_raw('urn:li:share:6204', str_repeat('a', 194) . ' @[Alice](urn:li:person:1234567890)'),
    'urn:li:share:6205' => reshare_raw('urn:li:share:6205', str_repeat('a', 199) . "\n\n@[Alice](urn:li:person:1) @[Bob](urn:li:person:2)"),
    'urn:li:share:6206' => reshare_raw('urn:li:share:6206', str_repeat('a', 200) . "\n\n@[Alice](urn:li:person:1) @[Bob](urn:li:person:2)"),
    'urn:li:share:6207' => reshare_raw('urn:li:share:6207', str_repeat('a', 250), ['author' => 'urn:li:organization:9']),
    'urn:li:share:6208' => reshare_raw('urn:li:share:6208', str_repeat('a', 250), ['visibility' => 'PRIVATE']),
    'urn:li:share:6209' => [
        'id' => 'urn:li:share:6209',
        'author' => $organization,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000000000,
        'commentary' => 'A normal post.',
        'content' => [],
    ],
    'urn:li:share:6210' => reshare_raw('urn:li:share:6210', str_repeat('a', 250), ['publishedAt' => null]),
];
$response = prepare_batch($results, [
    'urn:li:share:6211' => ['status' => 404],
    'urn:li:share:6212' => ['status' => 500],
]);

pmir_check_same($response['accepted'], 4, 'accepted long reshares and the ordinary post');
pmir_check_same($response['duplicates'], 0, 'no duplicates on first sight');
pmir_check_same($response['skipped'], 5, 'skipped short reshares and ineligible posts');
pmir_check_same($response['not_found'], ['urn:li:share:6211'], '404 is reported as not found');
pmir_check_same($response['post_batches'], [
    ['ids_query' => 'List(' . rawurlencode('urn:li:share:6212') . ')', 'ids' => ['urn:li:share:6212']],
], 'a 500 post is asked for again in the same answer');
pmir_check_same(pmir_request_source('urn:li:share:6212'), 'automatic', 'a 500 post becomes an automatic request');
pmir_check(pmir_request_source('urn:li:share:6211') === null, 'a 404 post is not requested');
$rejected_by_id = [];
foreach ($response['rejected'] as $entry) {
    $rejected_by_id[$entry['id']] = $entry['reason'];
}
ksort($rejected_by_id);
pmir_check_same($rejected_by_id, [
    'urn:li:share:6210' => 'LinkedIn post is missing its publication date',
    'urn:li:share:6211' => 'LinkedIn reported status 404',
    'urn:li:share:6212' => 'LinkedIn reported status 500',
], 'rejections carry their reasons');

$job_urns = $wpdb->get_col("SELECT urn FROM $jobs WHERE urn LIKE 'urn:li:share:62%' ORDER BY urn");
pmir_check_same($job_urns, [
    'urn:li:share:6202',
    'urn:li:share:6204',
    'urn:li:share:6206',
    'urn:li:share:6209',
], 'only eligible reshares and the ordinary post became jobs');

$seen_rows = [];
foreach ($wpdb->get_results("SELECT * FROM $seen WHERE urn LIKE 'urn:li:share:62%'") as $row) {
    $seen_rows[$row->urn] = $row;
}
pmir_check(!isset($seen_rows['urn:li:share:6202']) && !isset($seen_rows['urn:li:share:6204'])
    && !isset($seen_rows['urn:li:share:6206']) && !isset($seen_rows['urn:li:share:6209']), 'accepted posts are not in seen_posts');
pmir_check(!isset($seen_rows['urn:li:share:6211']), '404 was not recorded in seen_posts');
foreach (['urn:li:share:6201', 'urn:li:share:6203', 'urn:li:share:6205'] as $urn) {
    pmir_check(isset($seen_rows[$urn]), "$urn recorded");
    pmir_check_same($seen_rows[$urn]->outcome, 'skipped', "$urn is skipped");
    pmir_check_same($seen_rows[$urn]->reason, PMIR_SHORT_RESHARE_REASON, "$urn has the short reshare reason");
    pmir_check_same((int) $seen_rows[$urn]->seen, 1, "$urn seen once");
    pmir_check_same((int) $seen_rows[$urn]->first_seen, (int) $seen_rows[$urn]->last_seen, "$urn first and last date match");
}
pmir_check_same($seen_rows['urn:li:share:6207']->outcome, 'skipped', 'other author skipped');
pmir_check_same($seen_rows['urn:li:share:6207']->reason, 'post author is no longer the configured organization', 'other author reason');
pmir_check_same($seen_rows['urn:li:share:6208']->reason, 'post is no longer public and published', 'private reshare reason');
pmir_check_same($seen_rows['urn:li:share:6210']->outcome, 'rejected', 'malformed post is rejected');
pmir_check_same($seen_rows['urn:li:share:6210']->reason, 'LinkedIn post is missing its publication date', 'malformed reason');
pmir_check_same($seen_rows['urn:li:share:6212']->outcome, 'rejected', 'status 500 post is rejected');
pmir_check_same($seen_rows['urn:li:share:6212']->reason, 'LinkedIn reported status 500', 'status 500 reason');
pmir_check_same(pmir_request_source('urn:li:share:6212'), 'automatic', 'the rejected 500 post stays requested until it arrives');

// Seeing the same short reshare again keeps the first date and increments the count.
$wpdb->update($seen, ['first_seen' => 1000, 'last_seen' => 1000, 'seen' => 1], ['urn' => 'urn:li:share:6201']);
$again = prepare_batch([
    'urn:li:share:6201' => reshare_raw('urn:li:share:6201', str_repeat('a', 199)),
]);
pmir_check_same(
    [$again['accepted'], $again['duplicates'], $again['skipped']],
    [0, 0, 1],
    'short reshare seen again is skipped',
);
$row = $wpdb->get_row("SELECT * FROM $seen WHERE urn = 'urn:li:share:6201'");
pmir_check_same((int) $row->seen, 2, 'seen count incremented');
pmir_check_same((int) $row->first_seen, 1000, 'first seen date preserved');
pmir_check((int) $row->last_seen > 1000, 'last seen date updated');

// A skipped reshare becomes eligible when it gains enough text.
$grown = prepare_batch([
    'urn:li:share:6201' => reshare_raw('urn:li:share:6201', str_repeat('b', 200)),
]);
pmir_check_same(
    [$grown['accepted'], $grown['duplicates'], $grown['skipped']],
    [1, 0, 0],
    'previously skipped reshare accepted once it is long enough',
);
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM $seen WHERE urn = 'urn:li:share:6201'"), 0, 'accepted post removed from seen_posts');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE urn = 'urn:li:share:6201'"), 1, 'grown reshare has a job');

// A previously rejected post becomes eligible when it is fixed.
$fixed = prepare_batch([
    'urn:li:share:6210' => reshare_raw('urn:li:share:6210', str_repeat('c', 250), ['publishedAt' => 1600000002000]),
]);
pmir_check_same([$fixed['accepted'], $fixed['skipped']], [1, 0], 'previously rejected post accepted when fixed');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM $seen WHERE urn = 'urn:li:share:6210'"), 0, 'fixed post removed from seen_posts');

// An existing job is a duplicate, even if the text is now short.
$dupe = prepare_batch([
    'urn:li:share:6202' => reshare_raw('urn:li:share:6202', 'short now'),
]);
pmir_check_same([$dupe['accepted'], $dupe['duplicates'], $dupe['skipped']], [0, 1, 0], 'existing job counts as duplicate');

// Status reports skipped reshares with links and reasons, and rejected posts.
$wpdb->insert($seen, [
    'urn' => 'urn:li:share:6299',
    'outcome' => 'skipped',
    'reason' => PMIR_LEGACY_RESHARE_REASON,
    'first_seen' => 1700000000,
    'last_seen' => 1700000100,
    'seen' => 1,
]);
$status = pmir_route_status();
$skipped_urns = array_map(fn($r) => $r['urn'], $status['skipped_reshares']);
pmir_check(in_array('urn:li:share:6203', $skipped_urns, true), 'status lists short reshare 6203');
pmir_check(in_array('urn:li:share:6205', $skipped_urns, true), 'status lists short reshare 6205');
pmir_check(in_array('urn:li:share:6299', $skipped_urns, true), 'status lists legacy reshare reason');
pmir_check(!in_array('urn:li:share:6201', $skipped_urns, true), 'status hides a reshare that is now a job');
pmir_check(!in_array('urn:li:share:6207', $skipped_urns, true), 'status excludes other-author skips from reshares');
$legacy = null;
foreach ($status['skipped_reshares'] as $entry) {
    if ($entry['urn'] === 'urn:li:share:6299') {
        $legacy = $entry;
    }
}
pmir_check_same($legacy['reason'], PMIR_LEGACY_RESHARE_REASON, 'legacy reason reported');
pmir_check_same($legacy['first_seen'], gmdate('c', 1700000000), 'first seen formatted as ISO');
pmir_check_same($legacy['last_seen'], gmdate('c', 1700000100), 'last seen formatted as ISO');
$rejected_urns = array_map(fn($r) => $r['urn'], $status['rejected']);
pmir_check(in_array('urn:li:share:6212', $rejected_urns, true), 'status lists rejected post 6212');
pmir_check(!in_array('urn:li:share:6210', $rejected_urns, true), 'status hides a fixed post');
pmir_check(!in_array('urn:li:share:6211', $rejected_urns, true), 'status hides 404 posts');

// Rendering a long reshare adds the note and title prefix.
$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", 'urn:li:share:6202'));
pmir_step($job);
$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", 'urn:li:share:6202'));
pmir_check_same($job->state, 'imported', 'long reshare imported');
$post = get_post((int) $job->wp_id);
pmir_check(strpos($post->post_title, 'Reshare: aaaa') === 0, 'reshare title prefix');
pmir_check(strpos($post->post_content, "<!-- wp:paragraph -->\n<p>Reshare: see <a href=\"https://www.linkedin.com/feed/update/urn:li:share:6202/\">the shared post on LinkedIn</a>.") === 0, 'reshare note block');
pmir_check(strpos($post->post_content, 'Originally posted on LinkedIn') !== false, 'attribution block');

// Clean up.
$wpdb->delete(pmir_table('requests'), ['urn' => 'urn:li:share:6212']);
$wpdb->delete($seen, ['urn' => 'urn:li:share:6299']);
update_option('pmir_test_no_loopback', 0, false);
if ($previous_omit === false) {
    delete_option('pmir_omit_trailing_people');
} else {
    update_option('pmir_omit_trailing_people', $previous_omit);
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
