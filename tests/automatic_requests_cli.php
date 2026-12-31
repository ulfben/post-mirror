<?php

/**
 * Automatic requests: transient failures ask again, sources are kept, and requests end.
 * Run with `wp eval-file /tests/automatic_requests_cli.php`.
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
$tables = [
    'jobs' => pmir_table('jobs'),
    'images' => pmir_table('images'),
    'links' => pmir_table('links'),
    'seen_posts' => pmir_table('seen_posts'),
    'requests' => pmir_table('requests'),
];
$saved_rows = [];
foreach ($tables as $name => $table) {
    $saved_rows[$name] = $wpdb->get_results("SELECT * FROM $table", ARRAY_A);
    $wpdb->query("DELETE FROM $table");
}
$saved_options = [];
foreach (['pmir_organization', 'pmir_author', 'pmir_omit_trailing_people', 'pmir_test_no_loopback'] as $name) {
    $saved_options[$name] = get_option($name, null);
}
register_shutdown_function(function () use ($tables, $saved_rows, $saved_options) {
    global $wpdb;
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
    delete_transient('doing_cron');
});

$org = 'urn:li:organization:123456';
update_option('pmir_organization', $org, false);
update_option('pmir_author', 1, false);
update_option('pmir_omit_trailing_people', '0', false);
update_option('pmir_test_no_loopback', 1, false);
delete_transient('doing_cron');

function ar_reset(): void
{
    global $wpdb;
    foreach ([pmir_table('jobs'), pmir_table('images'), pmir_table('links'), pmir_table('seen_posts'), pmir_table('requests')] as $table) {
        $wpdb->query("DELETE FROM $table");
    }
    delete_transient('doing_cron');
}

function ar_post(string $urn, string $commentary = "Automatic request post\n\nBody.", array $extra = []): array
{
    return array_merge([
        'id' => $urn,
        'author' => $GLOBALS['ar_org'],
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1700000000000,
        'commentary' => $commentary,
        'content' => [],
    ], $extra);
}

function ar_prepare(array $payload): array
{
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($payload));
    require_once '/tests/rest_route_helper.php';
    $response = pmir_test_route_prepare($request);
    if ($response instanceof WP_REST_Response) {
        if ($response->get_status() !== 200) {
            fwrite(STDERR, "FAIL: prepare answered " . $response->get_status() . ": " . wp_json_encode($response->get_data()) . "\n");
            exit(1);
        }
        return $response->get_data();
    }
    return $response;
}

function ar_batch_ids(array $batches): array
{
    $ids = [];
    foreach ($batches as $batch) {
        foreach ($batch['ids'] as $id) {
            $ids[] = (string) $id;
        }
    }
    return $ids;
}

function ar_row(string $table, string $column, string $urn): ?stdClass
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . pmir_table($table) . " WHERE $column = %s", $urn));
}

$GLOBALS['ar_org'] = $org;

// 429 and 503 posts in one batch are asked for again, and arrive later.
$p1 = 'urn:li:share:635001';
$p2 = 'urn:li:share:635002';
$p3 = 'urn:li:share:635003';
ar_reset();
$response = ar_prepare([
    'requested_ids' => [$p1, $p2, $p3],
    'response' => [
        'results' => [$p1 => ar_post($p1)],
        'errors' => [$p2 => ['status' => 429], $p3 => ['status' => 503]],
    ],
]);
pmir_check_same($response['accepted'], 1, 'the good post in the batch is accepted');
$sent = ar_batch_ids($response['post_batches']);
sort($sent);
pmir_check_same($sent, [$p2, $p3], '429 and 503 posts are asked for again in the same answer');
$row = ar_row('requests', 'urn', $p2);
pmir_check($row !== null && $row->requested_by === 'automatic', 'a 429 post becomes an automatic request');
$row = ar_row('requests', 'urn', $p3);
pmir_check($row !== null && $row->requested_by === 'automatic', 'a 503 post becomes an automatic request');
$seen = ar_row('seen_posts', 'urn', $p2);
pmir_check($seen !== null && $seen->outcome === 'rejected' && strpos($seen->reason, '429') !== false, 'a 429 post stays visible with its reason');
$seen = ar_row('seen_posts', 'urn', $p3);
pmir_check($seen !== null && $seen->outcome === 'rejected' && strpos($seen->reason, '503') !== false, 'a 503 post stays visible with its reason');

$again = ar_prepare(['results' => (object) []]);
$sent = ar_batch_ids($again['post_batches']);
sort($sent);
pmir_check_same($sent, [$p2, $p3], 'the next Prepare asks for the same posts again');

$arrived = ar_prepare([
    'requested_ids' => [$p2, $p3],
    'response' => ['results' => [$p2 => ar_post($p2), $p3 => ar_post($p3)]],
]);
pmir_check_same($arrived['accepted'], 2, 'both retried posts are imported when they arrive');
pmir_check_same($arrived['post_batches'], [], 'arrived posts leave the request queue');
pmir_check(ar_row('requests', 'urn', $p2) === null && ar_row('requests', 'urn', $p3) === null, 'arrived posts clear their requests');
pmir_check(ar_row('seen_posts', 'urn', $p2) === null && ar_row('seen_posts', 'urn', $p3) === null, 'arrived posts clear their rejected rows');

// No status at all is a lasting rejection; so is 400.
$q = 'urn:li:share:635011';
ar_reset();
ar_prepare(['requested_ids' => [$q], 'response' => ['results' => (object) [], 'errors' => [$q => null]]]);
pmir_check(ar_row('requests', 'urn', $q) === null, 'a post with no status is not retried');
$seen = ar_row('seen_posts', 'urn', $q);
pmir_check($seen !== null && $seen->outcome === 'rejected', 'a post with no status is recorded as rejected');

$q2 = 'urn:li:share:635012';
ar_prepare(['requested_ids' => [$q2], 'response' => ['results' => (object) [], 'errors' => [$q2 => ['status' => 503]]]]);
pmir_check(ar_row('requests', 'urn', $q2) !== null, 'the 503 post is requested');
ar_prepare(['requested_ids' => [$q2], 'response' => ['results' => (object) [], 'errors' => [$q2 => ['status' => 400]]]]);
pmir_check(ar_row('requests', 'urn', $q2) === null, 'a lasting rejection clears the request');
$seen = ar_row('seen_posts', 'urn', $q2);
pmir_check($seen !== null && strpos($seen->reason, '400') !== false, 'a lasting rejection records its reason');

// The same post failing three nights in a row keeps one request, moves last.
$fail = 'urn:li:share:635021';
$other = 'urn:li:share:635022';
ar_reset();
$wpdb->insert(pmir_table('requests'), ['urn' => $other, 'requested_at' => time() - 50, 'requested_by' => 'automatic']);
$first = ar_prepare([
    'requested_ids' => [$fail],
    'response' => ['results' => (object) [], 'errors' => [$fail => ['status' => 503]]],
]);
$row = ar_row('requests', 'urn', $fail);
pmir_check($row !== null && $row->requested_by === 'automatic', 'night one records an automatic request');
pmir_check((int) $row->requested_at > time() - 50, 'a new failure goes behind older requests');
$order = ar_batch_ids($first['post_batches']);
pmir_check(array_search($other, $order, true) < array_search($fail, $order, true), 'the older request is sent before the new failure');
for ($night = 2; $night <= 3; $night++) {
    $wpdb->update(pmir_table('requests'), ['requested_at' => time() - 100], ['urn' => $fail]);
    $before = (int) $wpdb->get_var($wpdb->prepare("SELECT requested_at FROM " . pmir_table('requests') . " WHERE urn = %s", $fail));
    ar_prepare([
        'requested_ids' => [$fail],
        'response' => ['results' => (object) [], 'errors' => [$fail => ['status' => 503]]],
    ]);
    $row = ar_row('requests', 'urn', $fail);
    pmir_check($row !== null && $row->requested_by === 'automatic', "night $night keeps one automatic request");
    pmir_check((int) $row->requested_at > $before, "night $night moves the request to the end of the queue");
}
pmir_check_same((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn = %s", $fail)), 1, 'three failures keep a single request row');
$seen = ar_row('seen_posts', 'urn', $fail);
pmir_check_same((int) $seen->seen, 3, 'the rejected post counts three sightings');

// A post that LinkedIn never delivers stops costing Make operations.
$fail_again = fn() => ar_prepare([
    'requested_ids' => [$fail],
    'response' => ['results' => (object) [], 'errors' => [$fail => ['status' => 503]]],
]);
for ($night = 4; $night < PMIR_REQUEST_ATTEMPTS; $night++) {
    $fail_again();
}
pmir_check_same(pmir_request_source($fail), 'automatic', 'the request is still open before the last try');
$last = $fail_again();
pmir_check(pmir_request_source($fail) === null, 'the request ends after the last try');
pmir_check(!in_array($fail, ar_batch_ids($last['post_batches']), true), 'the ended request is not sent again');
pmir_check(ar_row('seen_posts', 'urn', $fail) !== null, 'the post stays in the rejected list');
pmir_check_same(pmir_request_source($other), 'automatic', 'other requests stay open');

// Taking over an automatic request gives a person all the tries.
$fail_again();
$fail_again();
pmir_check(pmir_fetch_post($fail)['ok'], 'a person can fetch the failing post');
pmir_check_same((int) ar_row('requests', 'urn', $fail)->attempts, 0, 'fetching starts counting again');
for ($night = 1; $night < PMIR_REQUEST_ATTEMPTS; $night++) {
    $fail_again();
}
pmir_check_same(pmir_request_source($fail), 'person', 'the person keeps the request before the last try');
$fail_again();
pmir_check(pmir_request_source($fail) === null, 'the request of a person ends too');

// A short reshare that failed for the moment is still skipped when it arrives.
$short = 'urn:li:share:635031';
ar_reset();
ar_prepare(['requested_ids' => [$short], 'response' => ['results' => (object) [], 'errors' => [$short => ['status' => 503]]]]);
pmir_check(ar_row('requests', 'urn', $short) !== null, 'the short reshare is requested after a 503');
$skipped = ar_prepare([
    'requested_ids' => [$short],
    'response' => ['results' => [$short => ar_post($short, 'short reshare', ['reshareContext' => ['parent' => 'urn:li:share:5']])]],
]);
pmir_check_same($skipped['skipped'], 1, 'the short reshare is still skipped when it arrives');
pmir_check(ar_row('requests', 'urn', $short) === null, 'a skipped post ends its automatic request');
pmir_check(ar_row('jobs', 'urn', $short) === null, 'a skipped short reshare is not imported');
$seen = ar_row('seen_posts', 'urn', $short);
pmir_check($seen !== null && $seen->outcome === 'skipped' && $seen->reason === PMIR_SHORT_RESHARE_REASON, 'the skipped reshare is recorded');

// An already imported post is not replaced by an automatic request.
$imported = 'urn:li:share:635041';
ar_reset();
$wpdb->insert(pmir_table('jobs'), ['urn' => $imported, 'payload' => '{}', 'published_ms' => 1, 'state' => 'imported', 'wp_id' => 4321, 'links_ready' => 1]);
$wpdb->insert(pmir_table('images'), ['post_urn' => $imported, 'position' => 1, 'urn' => 'urn:li:image:Old1', 'attachment_id' => 77]);
pmir_request_post($imported, 'automatic');
$duplicate = ar_prepare([
    'requested_ids' => [$imported],
    'response' => ['results' => [$imported => ar_post($imported, "Imported again\n\nBody.", ['content' => ['media' => ['id' => 'urn:li:image:New1', 'altText' => 'New']]])]],
]);
pmir_check_same($duplicate['accepted'], 0, 'an automatic request does not reimport an existing post');
pmir_check_same($duplicate['duplicates'], 1, 'the existing post is a duplicate');
$job = ar_row('jobs', 'urn', $imported);
pmir_check($job !== null && $job->state === 'imported' && (int) $job->wp_id === 4321, 'the imported job is unchanged');
pmir_check_same((string) $wpdb->get_var($wpdb->prepare("SELECT urn FROM " . pmir_table('images') . " WHERE post_urn = %s", $imported)), 'urn:li:image:Old1', 'the old image is still there');
pmir_check(ar_row('requests', 'urn', $imported) === null, 'the arrived duplicate clears its automatic request');

// A person's request on top of an automatic one replaces the imported post.
ar_reset();
$wpdb->insert(pmir_table('jobs'), ['urn' => $imported, 'payload' => '{}', 'published_ms' => 1, 'state' => 'imported', 'wp_id' => 4321, 'links_ready' => 1]);
$wpdb->insert(pmir_table('images'), ['post_urn' => $imported, 'position' => 1, 'urn' => 'urn:li:image:Old1', 'attachment_id' => 77]);
pmir_request_post($imported, 'automatic');
pmir_check(pmir_request_post($imported), 'a person takes over an automatic request');
pmir_check_same(pmir_request_source($imported), 'person', 'the request is now a person request');
$replaced = ar_prepare([
    'requested_ids' => [$imported],
    'response' => ['results' => [$imported => ar_post($imported, "Imported again\n\nBody.", ['content' => ['media' => ['id' => 'urn:li:image:New1', 'altText' => 'New']]])]],
]);
pmir_check_same($replaced['accepted'], 1, 'a person request replaces the imported post');
$job = ar_row('jobs', 'urn', $imported);
pmir_check($job !== null && $job->state === 'pending', 'the replacement job is queued');
pmir_check_same((string) $wpdb->get_var($wpdb->prepare("SELECT urn FROM " . pmir_table('images') . " WHERE post_urn = %s", $imported)), 'urn:li:image:New1', 'the old image is replaced');
pmir_check(ar_row('requests', 'urn', $imported) === null, 'the person request is cleared when the post arrives');

// A 404 after a 503 ends the request and keeps the reason.
$gone = 'urn:li:share:635051';
ar_reset();
ar_prepare(['requested_ids' => [$gone], 'response' => ['results' => (object) [], 'errors' => [$gone => ['status' => 503]]]]);
pmir_check(ar_row('requests', 'urn', $gone) !== null, 'the 503 post is requested');
$missing = ar_prepare(['requested_ids' => [$gone], 'response' => ['results' => (object) [], 'errors' => [$gone => ['status' => 404]]]]);
pmir_check_same($missing['not_found'], [$gone], 'the next 404 is reported as not found');
pmir_check(ar_row('requests', 'urn', $gone) === null, 'a 404 clears the automatic request');
$seen = ar_row('seen_posts', 'urn', $gone);
pmir_check($seen !== null && $seen->outcome === 'rejected', 'the 404 stays in the rejected list');
pmir_check_same($seen->reason, 'LinkedIn reports the requested post no longer exists', 'the 404 reason says the requested post is gone');
$after = ar_prepare(['results' => (object) []]);
pmir_check_same($after['post_batches'], [], 'the gone post is not asked for again');

// A transient failure never turns a person request automatic.
$person = 'urn:li:share:635061';
ar_reset();
pmir_request_post($person);
ar_prepare(['requested_ids' => [$person], 'response' => ['results' => (object) [], 'errors' => [$person => ['status' => 503]]]]);
$row = ar_row('requests', 'urn', $person);
pmir_check($row !== null && $row->requested_by === 'person', 'a transient failure leaves a person request a person request');

// Only 200 requests are sent, oldest first; a repeated failure moves last.
ar_reset();
$queued = [];
for ($i = 1; $i <= 201; $i++) {
    $urn = sprintf('urn:li:share:635%04d', 100 + $i);
    $queued[] = $urn;
    $wpdb->insert(pmir_table('requests'), ['urn' => $urn, 'requested_at' => 1700000000 + $i, 'requested_by' => 'automatic']);
}
$batch = ar_prepare(['results' => (object) []]);
pmir_check_same(count($batch['post_batches']), 10, '200 requests are sent in ten batches of 20');
$sent = ar_batch_ids($batch['post_batches']);
pmir_check_same(count($sent), 200, '200 requests are sent at a time');
pmir_check_same($sent[0], $queued[0], 'the oldest request is sent first');
pmir_check_same($sent[199], $queued[199], 'the 200th oldest request is sent last');
pmir_check(!in_array($queued[200], $sent, true), 'the 201st request waits for the next run');
ar_prepare(['requested_ids' => [$queued[0]], 'response' => ['results' => (object) [], 'errors' => [$queued[0] => ['status' => 503]]]]);
$next = ar_prepare(['results' => (object) []]);
$sent = ar_batch_ids($next['post_batches']);
pmir_check(!in_array($queued[0], $sent, true), 'a repeated failure moves the request behind the 200 sent');
pmir_check_same($sent[0], $queued[1], 'the next oldest request is now first');
pmir_check(in_array($queued[200], $sent, true), 'the 201st request moves into the 200 sent');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
