<?php

/**
 * Queue writes and deciding reads fail loudly, and a failed batch leaves nothing behind.
 * Run with `wp eval-file /tests/db_errors_cli.php`.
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
$wpdb->suppress_errors(true);
$test_urns = [
    'urn:li:share:8101', 'urn:li:share:8102', 'urn:li:share:8103', 'urn:li:share:8104', 'urn:li:share:8105',
    'urn:li:share:8201', 'urn:li:share:8202', 'urn:li:share:8203', 'urn:li:share:8204', 'urn:li:share:8205',
    'urn:li:share:8301', 'urn:li:share:8302', 'urn:li:share:8303', 'urn:li:share:8304', 'urn:li:share:8305',
    'urn:li:share:8401', 'urn:li:share:8402', 'urn:li:share:8403', 'urn:li:share:8404',
    'urn:li:share:8405', 'urn:li:share:8406', 'urn:li:share:8407', 'urn:li:share:8408', 'urn:li:share:8409',
];
$saved_rows = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $saved_name) {
    $saved_table = pmir_table($saved_name);
    $saved_rows[$saved_name] = $wpdb->get_results("SELECT * FROM $saved_table", ARRAY_A);
    $wpdb->query("DELETE FROM $saved_table");
}
$saved_options = [];
foreach ([
    'pmir_test_no_loopback', 'pmir_test_no_cron', 'pmir_test_http', 'pmir_test_hosts',
    'pmir_last_run', 'pmir_last_asked', 'pmir_organization', 'pmir_author', 'pmir_omit_trailing_people',
] as $saved_option) {
    $saved_options[$saved_option] = get_option($saved_option, null);
}
register_shutdown_function(function () use ($wpdb, $test_urns, $saved_rows, $saved_options): void {
    foreach ($test_urns as $urn) {
        foreach (get_posts([
            'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids',
        ]) as $id) {
            wp_delete_post((int) $id, true);
        }
        foreach (get_posts([
            'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
        ]) as $id) {
            wp_delete_attachment((int) $id, true);
        }
    }
    foreach ($saved_rows as $name => $rows) {
        $table = pmir_table($name);
        $wpdb->query("DELETE FROM $table");
        foreach ($rows as $row) {
            $wpdb->insert($table, $row);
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
add_filter('pmir_inline_work', '__return_false');
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_no_cron', 1, false);
update_option('pmir_organization', 'urn:li:organization:123456');
update_option('pmir_author', 1);
update_option('pmir_omit_trailing_people', '1');

$GLOBALS['pmir_rules'] = [];
$GLOBALS['pmir_hits'] = [];
add_filter('query', function ($query) {
    $normal = (string) preg_replace('/\s+/', ' ', (string) $query);
    foreach ($GLOBALS['pmir_rules'] as $index => $rule) {
        if (preg_match($rule['pattern'], $normal) !== 1) {
            continue;
        }
        unset($GLOBALS['pmir_rules'][$index]);
        $GLOBALS['pmir_hits'][] = $rule['name'];
        return $rule['mode'] === 'error' ? 'SELECT * FROM wp_pmir_missing_table_xyz' : false;
    }
    return $query;
});

function pmir_dbt_break(array $rules): void
{
    $GLOBALS['pmir_rules'] = $rules;
    $GLOBALS['pmir_hits'] = [];
}
function pmir_dbt_break_one(string $name, string $pattern, string $mode = 'false'): void
{
    pmir_dbt_break([['name' => $name, 'pattern' => $pattern, 'mode' => $mode]]);
}
function pmir_dbt_hit(string $name): void
{
    pmir_check(in_array($name, $GLOBALS['pmir_hits'], true), "the chosen statement was reached: $name");
}
function pmir_dbt_clean(array $urns): void
{
    global $wpdb;
    foreach ($urns as $urn) {
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('seen_posts'), ['urn' => $urn]);
        $wpdb->delete(pmir_table('requests'), ['urn' => $urn]);
    }
}
function pmir_dbt_clean_posts(array $urns): void
{
    global $wpdb;
    pmir_dbt_clean($urns);
    foreach ($urns as $urn) {
        foreach (get_posts([
            'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids',
        ]) as $id) {
            wp_delete_post((int) $id, true);
        }
        foreach (get_posts([
            'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
        ]) as $id) {
            wp_delete_attachment((int) $id, true);
        }
    }
}
function pmir_dbt_snapshot(array $urns): array
{
    global $wpdb;
    $in = "'" . implode("','", array_map('esc_sql', $urns)) . "'";
    return [
        'jobs' => $wpdb->get_results("SELECT urn, state, attempts, error, links_ready, ready_at FROM " . pmir_table('jobs') . " WHERE urn IN ($in) ORDER BY urn", ARRAY_A),
        'images' => $wpdb->get_results("SELECT post_urn, position, urn, url, expires, attachment_id, unavailable FROM " . pmir_table('images') . " WHERE post_urn IN ($in) ORDER BY post_urn, position", ARRAY_A),
        'links' => $wpdb->get_results("SELECT post_urn, position, url, destination, label, resolved FROM " . pmir_table('links') . " WHERE post_urn IN ($in) ORDER BY post_urn, position", ARRAY_A),
        'seen' => $wpdb->get_results("SELECT urn, outcome, reason, seen FROM " . pmir_table('seen_posts') . " WHERE urn IN ($in) ORDER BY urn", ARRAY_A),
        'requests' => $wpdb->get_results("SELECT urn, requested_at, requested_by, attempts FROM " . pmir_table('requests') . " WHERE urn IN ($in) ORDER BY urn", ARRAY_A),
    ];
}
function pmir_dbt_prepare_route(array $payload): array
{
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($payload));
    require_once '/tests/rest_route_helper.php';
    $response = pmir_test_route_prepare($request);
    if ($response instanceof WP_REST_Response) {
        return [$response->get_status(), $response->get_data()];
    }
    return [200, $response];
}
function pmir_dbt_images_route(array $payload): array
{
    $request = new WP_REST_Request('POST', '/post-mirror/v1/images');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($payload));
    require_once '/tests/rest_route_helper.php';
    $response = pmir_test_route_images($request);
    if ($response instanceof WP_REST_Response) {
        return [$response->get_status(), $response->get_data()];
    }
    return [200, $response];
}
function pmir_dbt_post(string $urn, string $author, string $commentary, array $content = []): array
{
    return [
        'id' => $urn,
        'author' => $author,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000000000,
        'commentary' => $commentary,
        'content' => $content,
    ];
}
function pmir_dbt_prepare_payload(): array
{
    $org = 'urn:li:organization:123456';
    return [
        'requested_ids' => ['urn:li:share:8101', 'urn:li:share:8102', 'urn:li:share:8103', 'urn:li:share:8104'],
        'response' => [
            'results' => [
                'urn:li:share:8101' => pmir_dbt_post(
                    'urn:li:share:8101',
                    $org,
                    "Post A https://lnkd.in/dbt-a\n\nBody.",
                    ['multiImage' => ['images' => [['id' => 'urn:li:image:A1'], ['id' => 'urn:li:image:A2']]]],
                ),
                'urn:li:share:8102' => pmir_dbt_post('urn:li:share:8102', $org, "Post B\n\nBody."),
                'urn:li:share:8103' => pmir_dbt_post('urn:li:share:8103', 'urn:li:organization:999', 'Skipped'),
            ],
            'statuses' => [],
            'errors' => ['urn:li:share:8104' => ['status' => 503]],
        ],
    ];
}
$GLOBALS['pmir_prepare_urns'] = ['urn:li:share:8101', 'urn:li:share:8102', 'urn:li:share:8103', 'urn:li:share:8104'];
function pmir_dbt_seed_prepare(): void
{
    global $wpdb;
    pmir_dbt_clean($GLOBALS['pmir_prepare_urns']);
    $wpdb->insert(pmir_table('requests'), ['urn' => 'urn:li:share:8102', 'requested_at' => 1700000000]);
    $wpdb->insert(pmir_table('requests'), ['urn' => 'urn:li:share:8103', 'requested_at' => 1700000000]);
    $wpdb->insert(pmir_table('seen_posts'), [
        'urn' => 'urn:li:share:8101', 'outcome' => 'rejected', 'reason' => 'old',
        'first_seen' => 1, 'last_seen' => 1, 'seen' => 1,
    ]);
}
function pmir_dbt_check_prepare_final(string $label): void
{
    global $wpdb;
    $jobs = $wpdb->get_results("SELECT urn, state, attempts, error, links_ready, ready_at FROM " . pmir_table('jobs') . " WHERE urn IN ('urn:li:share:8101','urn:li:share:8102') ORDER BY urn", ARRAY_A);
    pmir_check_same(count($jobs), 2, "$label: both posts are queued once");
    pmir_check_same($jobs[0]['urn'], 'urn:li:share:8101', "$label: post A is first");
    pmir_check_same($jobs[0]['state'], 'pending', "$label: post A is pending");
    pmir_check_same((int) $jobs[0]['attempts'], 0, "$label: post A has no failed attempts");
    pmir_check_same($jobs[0]['error'], null, "$label: post A has no error");
    pmir_check_same((int) $jobs[0]['links_ready'], 0, "$label: post A waits for its link");
    pmir_check_same($jobs[1]['urn'], 'urn:li:share:8102', "$label: post B is second");
    pmir_check_same((int) $jobs[1]['links_ready'], 1, "$label: post B needs no links");
    pmir_check((int) $jobs[1]['ready_at'] > 0, "$label: post B is marked ready");
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8101'"), 2, "$label: post A keeps two images");
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('links') . " WHERE post_urn = 'urn:li:share:8101'"), 1, "$label: post A keeps one link");
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('seen_posts') . " WHERE urn = 'urn:li:share:8101'"), 0, "$label: the old seen row is cleared");
    $seen = $wpdb->get_row("SELECT outcome, seen FROM " . pmir_table('seen_posts') . " WHERE urn = 'urn:li:share:8103'");
    pmir_check($seen !== null && $seen->outcome === 'skipped', "$label: skipped post is recorded once");
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn IN ('urn:li:share:8102','urn:li:share:8103')"), 0, "$label: resolved requests are cleared");
    $transient = $wpdb->get_row("SELECT requested_by, requested_at FROM " . pmir_table('requests') . " WHERE urn = 'urn:li:share:8104'");
    pmir_check($transient !== null && $transient->requested_by === 'automatic' && (int) $transient->requested_at > 0, "$label: the transient post is an automatic request");
    $transient_seen = $wpdb->get_row("SELECT outcome, reason FROM " . pmir_table('seen_posts') . " WHERE urn = 'urn:li:share:8104'");
    pmir_check($transient_seen !== null && $transient_seen->outcome === 'rejected' && strpos($transient_seen->reason, '503') !== false, "$label: the transient post is recorded as rejected");
}

// Every write in one /prepare batch is checked: break it, and nothing of the batch survives.
$prefix = preg_quote($wpdb->prefix, '/');
$prepare_targets = [
    ['begin prepare', "/^START TRANSACTION$/"],
    ['insert job A', "/^INSERT IGNORE INTO {$prefix}pmir_jobs .*urn:li:share:8101/"],
    ['insert image A1', "/^INSERT INTO `{$prefix}pmir_images` .*urn:li:image:A1/"],
    ['insert image A2', "/^INSERT INTO `{$prefix}pmir_images` .*urn:li:image:A2/"],
    ['insert link A', "/^INSERT INTO `{$prefix}pmir_links` .*urn:li:share:8101/"],
    ['delete seen A', "/^DELETE FROM `{$prefix}pmir_seen_posts` WHERE `urn` = 'urn:li:share:8101'/"],
    ['insert job B', "/^INSERT IGNORE INTO {$prefix}pmir_jobs .*urn:li:share:8102/"],
    ['mark links ready B', "/^UPDATE `{$prefix}pmir_jobs` SET `links_ready` = '1' WHERE `urn` = 'urn:li:share:8102'/"],
    ['delete seen B', "/^DELETE FROM `{$prefix}pmir_seen_posts` WHERE `urn` = 'urn:li:share:8102'/"],
    ['delete request B', "/^DELETE FROM `{$prefix}pmir_requests` WHERE `urn` = 'urn:li:share:8102'/"],
    ['insert seen D', "/^INSERT INTO {$prefix}pmir_seen_posts .*urn:li:share:8104/"],
    ['insert seen C', "/^INSERT INTO {$prefix}pmir_seen_posts .*urn:li:share:8103/"],
    ['delete request C', "/^DELETE FROM `{$prefix}pmir_requests` WHERE `urn` = 'urn:li:share:8103'/"],
    ['insert request D', "/^INSERT INTO {$prefix}pmir_requests .*urn:li:share:8104/"],
    ['end failing requests', "/^DELETE FROM {$prefix}pmir_requests WHERE attempts >=/"],
    ['expire image urls', "/^UPDATE {$prefix}pmir_images SET url = NULL, expires = NULL WHERE expires <=/"],
    ['mark ready B', "/^UPDATE `{$prefix}pmir_jobs` SET `ready_at` = .*urn:li:share:8102/"],
    ['commit prepare', "/^COMMIT$/"],
];
$payload = pmir_dbt_prepare_payload();
foreach ($prepare_targets as [$name, $pattern]) {
    pmir_dbt_seed_prepare();
    $baseline = pmir_dbt_snapshot($GLOBALS['pmir_prepare_urns']);
    pmir_dbt_break_one($name, $pattern);
    [$status] = pmir_dbt_prepare_route($payload);
    pmir_dbt_hit($name);
    pmir_check_same($status, 500, "/prepare answers 500 when $name fails");
    pmir_check_same(pmir_dbt_snapshot($GLOBALS['pmir_prepare_urns']), $baseline, "no part of the prepare batch survives when $name fails");
    [$status, $reply] = pmir_dbt_prepare_route($payload);
    pmir_check_same($status, 200, "/prepare succeeds on retry after $name");
    pmir_check_same($reply['accepted'], 2, "retry after $name imports both posts");
    pmir_check_same($reply['duplicates'], 0, "retry after $name has no duplicates");
    pmir_dbt_check_prepare_final("retry after $name");
    [$status, $again] = pmir_dbt_prepare_route($payload);
    pmir_check_same($status, 200, "second retry after $name answers 200");
    pmir_check_same($again['accepted'], 0, "second retry after $name accepts nothing new");
    pmir_check_same($again['duplicates'], 2, "second retry after $name is idempotent");
}

// Deciding reads in /prepare report errors instead of taking an empty result as truth.
$prepare_reads = [
    ['read person requests', "/^SELECT urn FROM {$prefix}pmir_requests WHERE requested_by = 'person'$/"],
    ['read all requests', "/^SELECT urn FROM {$prefix}pmir_requests$/"],
    ['read old state A', "/^SELECT state FROM {$prefix}pmir_jobs WHERE urn = 'urn:li:share:8101'/"],
    ['read missing images', "/^SELECT DISTINCT i\\.urn FROM {$prefix}pmir_images i JOIN {$prefix}pmir_jobs j/"],
    ['read request rows', "/^SELECT urn FROM {$prefix}pmir_requests ORDER BY requested_at, urn LIMIT 200$/"],
    ['read ready row', "/^SELECT links_ready, ready_at FROM {$prefix}pmir_jobs WHERE urn = 'urn:li:share:8102'/"],
    ['read waiting images', "/^SELECT COUNT\\(\\*\\) FROM {$prefix}pmir_images WHERE post_urn = 'urn:li:share:8102'/"],
];
foreach ($prepare_reads as [$name, $pattern]) {
    pmir_dbt_seed_prepare();
    $baseline = pmir_dbt_snapshot($GLOBALS['pmir_prepare_urns']);
    pmir_dbt_break_one($name, $pattern, 'error');
    [$status] = pmir_dbt_prepare_route($payload);
    pmir_dbt_hit($name);
    pmir_check_same($status, 500, "/prepare answers 500 when $name fails");
    pmir_check_same(pmir_dbt_snapshot($GLOBALS['pmir_prepare_urns']), $baseline, "no part of the prepare batch survives a failed $name");
    [$status, $reply] = pmir_dbt_prepare_route($payload);
    pmir_check_same($status, 200, "/prepare succeeds after a failed $name");
    pmir_check_same($reply['accepted'], 2, "retry after a failed $name imports both posts");
}

// An operator-requested reimport deletes the old rows first; each delete is checked too.
$op_urn = 'urn:li:share:8105';
$op_payload = [
    'requested_ids' => [$op_urn],
    'response' => ['results' => [$op_urn => pmir_dbt_post(
        $op_urn,
        'urn:li:organization:123456',
        "Operator https://lnkd.in/dbt-op\n\nBody.",
        ['media' => ['id' => 'urn:li:image:E1', 'altText' => 'E']],
    )], 'statuses' => [], 'errors' => []],
];
$op_targets = [
    ['delete old image', "/^DELETE FROM `{$prefix}pmir_images` WHERE `post_urn` = 'urn:li:share:8105'/"],
    ['delete old link', "/^DELETE FROM `{$prefix}pmir_links` WHERE `post_urn` = 'urn:li:share:8105'/"],
    ['delete old job', "/^DELETE FROM `{$prefix}pmir_jobs` WHERE `urn` = 'urn:li:share:8105'/"],
];
$seed_operator = static function () use ($wpdb, $op_urn): void {
    pmir_dbt_clean([$op_urn]);
    $wpdb->insert(pmir_table('jobs'), [
        'urn' => $op_urn, 'payload' => '{}', 'published_ms' => 1, 'state' => 'imported', 'wp_id' => 42,
    ]);
    $wpdb->insert(pmir_table('images'), [
        'post_urn' => $op_urn, 'position' => 1, 'urn' => 'urn:li:image:E0', 'attachment_id' => 50,
    ]);
    $wpdb->insert(pmir_table('links'), [
        'post_urn' => $op_urn, 'position' => 1, 'url' => 'https://old.example/', 'destination' => 'https://old.example/', 'label' => 'old', 'resolved' => 1,
    ]);
    $wpdb->insert(pmir_table('requests'), ['urn' => $op_urn, 'requested_at' => 1700000000]);
};
foreach ($op_targets as [$name, $pattern]) {
    $seed_operator();
    $baseline = pmir_dbt_snapshot([$op_urn]);
    pmir_dbt_break_one($name, $pattern);
    [$status] = pmir_dbt_prepare_route($op_payload);
    pmir_dbt_hit($name);
    pmir_check_same($status, 500, "/prepare answers 500 when $name fails");
    pmir_check_same(pmir_dbt_snapshot([$op_urn]), $baseline, "the old operator import survives when $name fails");
    [$status, $reply] = pmir_dbt_prepare_route($op_payload);
    pmir_check_same($status, 200, "/prepare succeeds on retry after $name");
    pmir_check_same($reply['accepted'], 1, "retry after $name reimports the operator post");
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s", $op_urn));
    pmir_check($job !== null && $job->state === 'pending', "the operator post is queued again after $name");
    pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn = 'urn:li:share:8105'"), 0, "the operator request is cleared after $name");
}

// Every write in one /images batch is checked too.
$image_urns = ['urn:li:share:8201', 'urn:li:share:8202', 'urn:li:share:8203', 'urn:li:share:8204', 'urn:li:share:8205'];
$seed_images = static function () use ($wpdb, $image_urns): void {
    pmir_dbt_clean($image_urns);
    $seed = static function (string $post, string $image, array $extra = []) use ($wpdb): void {
        $wpdb->insert(pmir_table('jobs'), [
            'urn' => $post, 'payload' => null, 'published_ms' => 1, 'state' => 'pending', 'links_ready' => 1,
        ] + ($extra['job'] ?? []));
        $wpdb->insert(pmir_table('images'), [
            'post_urn' => $post, 'position' => 1, 'urn' => $image, 'alt' => '',
        ] + ($extra['image'] ?? []));
    };
    $seed('urn:li:share:8201', 'urn:li:image:U1');
    $seed('urn:li:share:8202', 'urn:li:image:U2', ['image' => ['unavailable' => 2]]);
    $seed('urn:li:share:8203', 'urn:li:image:U3');
    $seed('urn:li:share:8204', 'urn:li:image:U4', ['image' => ['url' => 'https://fake.licdn.com/old', 'expires' => 1]]);
    $wpdb->insert(pmir_table('jobs'), [
        'urn' => 'urn:li:share:8205', 'payload' => null, 'published_ms' => 1, 'state' => 'pending', 'links_ready' => 1,
    ]);
    $wpdb->update(pmir_table('jobs'), [
        'error' => 'image: urn:li:image:U0 is temporarily unavailable (LinkedIn status 503)',
        'retry_at' => time() + 60,
    ], ['urn' => 'urn:li:share:8205']);
};
$image_payload = static function (): array {
    $now = time();
    return ['results' => [
        'urn:li:image:U1' => [
            'id' => 'urn:li:image:U1', 'status' => 'AVAILABLE',
            'downloadUrl' => 'https://fake.licdn.com/u1', 'downloadUrlExpiresAt' => ($now + 3600) * 1000,
        ],
        'urn:li:image:U2' => ['id' => 'urn:li:image:U2', 'status' => 404],
        'urn:li:image:U3' => ['id' => 'urn:li:image:U3', 'status' => 503],
    ]];
};
$images_targets = [
    ['begin images', '/^START TRANSACTION$/'],
    ['supply image U1', "/^UPDATE {$prefix}pmir_images i SET i\\.url = .*urn:li:image:U1/"],
    ['record image progress U1', "/^UPDATE {$prefix}pmir_jobs j JOIN {$prefix}pmir_images i .*urn:li:image:U1/"],
    ['count U2 unavailable', "/^UPDATE {$prefix}pmir_images SET unavailable = unavailable \\+ 1 WHERE urn = 'urn:li:image:U2'/"],
    ['block post 8202', "/^UPDATE {$prefix}pmir_jobs SET state = 'blocked'/"],
    ['defer transient U3', "/^UPDATE {$prefix}pmir_jobs SET error = CASE WHEN error IS NULL/"],
    ['expire image urls', "/^UPDATE {$prefix}pmir_images SET url = NULL, expires = NULL WHERE expires <=/"],
    ['clear transient errors', "/^UPDATE {$prefix}pmir_jobs SET error = NULL, retry_at = 0 WHERE state = 'pending' AND error LIKE/"],
    ['commit images', '/^COMMIT$/'],
];
foreach ($images_targets as [$name, $pattern]) {
    $seed_images();
    $baseline = pmir_dbt_snapshot($image_urns);
    pmir_dbt_break_one($name, $pattern);
    [$status] = pmir_dbt_images_route($image_payload());
    pmir_dbt_hit($name);
    pmir_check_same($status, 500, "/images answers 500 when $name fails");
    pmir_check_same(pmir_dbt_snapshot($image_urns), $baseline, "no part of the images batch survives when $name fails");
    [$status, $reply] = pmir_dbt_images_route($image_payload());
    pmir_check_same($status, 200, "/images succeeds on retry after $name");
    pmir_check_same($reply['supplied_references'], 1, "retry after $name supplies the image");
    pmir_check_same($reply['unavailable_images'], 2, "retry after $name counts the two unavailable answers");
    $u1 = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8201' AND position = 1");
    pmir_check($u1 !== null && $u1->url === 'https://fake.licdn.com/u1' && (int) $u1->expires > time(), "retry after $name stores the download address");
    $u2 = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8202' AND position = 1");
    pmir_check_same((int) $u2->unavailable, 3, "retry after $name counts three strikes");
    $j2 = $wpdb->get_row("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8202'");
    pmir_check($j2 !== null && $j2->state === 'blocked', "retry after $name blocks the post");
    $u3 = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8203' AND position = 1");
    pmir_check_same((int) $u3->unavailable, 0, "retry after $name does not strike a transient image");
    $j3 = $wpdb->get_row("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8203'");
    pmir_check($j3 !== null && strpos((string) $j3->error, 'temporarily unavailable') !== false, "retry after $name defers the transient post");
    $u4 = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8204' AND position = 1");
    pmir_check($u4 !== null && $u4->url === null && $u4->expires === null, "retry after $name expires old addresses");
    $j5 = $wpdb->get_row("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8205'");
    pmir_check($j5 !== null && $j5->error === null && (int) $j5->retry_at === 0, "retry after $name clears a transient job error");
}
$seed_images();
$baseline = pmir_dbt_snapshot($image_urns);
pmir_dbt_break_one('read blocked posts', "/^SELECT DISTINCT post_urn FROM {$prefix}pmir_images WHERE urn = 'urn:li:image:U2' AND unavailable >= 3/", 'error');
[$status] = pmir_dbt_images_route($image_payload());
pmir_dbt_hit('read blocked posts');
pmir_check_same($status, 500, "/images answers 500 when the blocked-post read fails");
pmir_check_same(pmir_dbt_snapshot($image_urns), $baseline, "the images batch rolls back when the blocked-post read fails");
[$status] = pmir_dbt_images_route($image_payload());
pmir_check_same($status, 200, "/images succeeds after the blocked-post read recovers");
pmir_dbt_clean($image_urns);

// Admin retry and operator commands use the checked writes and reads too.
pmir_dbt_clean(['urn:li:share:8301']);
$wpdb->insert(pmir_table('jobs'), [
    'urn' => 'urn:li:share:8301', 'payload' => null, 'published_ms' => 1, 'state' => 'failed', 'attempts' => 5, 'error' => 'boom',
]);
$wpdb->insert(pmir_table('images'), [
    'post_urn' => 'urn:li:share:8301', 'position' => 1, 'urn' => 'urn:li:image:R1', 'unavailable' => 2,
]);
pmir_dbt_break_one('retry read state', "/^SELECT state FROM {$prefix}pmir_jobs WHERE urn = 'urn:li:share:8301'/", 'error');
$threw = false;
try {
    pmir_retry_job('urn:li:share:8301');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('retry read state');
pmir_check($threw, 'retry throws when the job state cannot be read');
pmir_check_same((string) $wpdb->get_var("SELECT state FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8301'"), 'failed', 'a failed state read leaves the job failed');
pmir_dbt_break_one('retry reset images', "/^UPDATE {$prefix}pmir_images SET unavailable = 0 WHERE post_urn = 'urn:li:share:8301'/");
$threw = false;
try {
    pmir_retry_job('urn:li:share:8301');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('retry reset images');
pmir_check($threw, 'retry throws when image strikes cannot be reset');
pmir_check_same((string) $wpdb->get_var("SELECT state FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8301'"), 'failed', 'a failed image reset leaves the job failed');
pmir_dbt_break_one('retry update job', "/^UPDATE `{$prefix}pmir_jobs` SET `state` = 'pending'/");
$threw = false;
try {
    pmir_retry_job('urn:li:share:8301');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('retry update job');
pmir_check($threw, 'retry throws when the job cannot be reset');
pmir_check_same((string) $wpdb->get_var("SELECT state FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8301'"), 'failed', 'a failed job update leaves the job failed');
pmir_check(pmir_retry_job('urn:li:share:8301'), 'retry succeeds once the database recovers');
pmir_check_same((int) $wpdb->get_var("SELECT unavailable FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8301'"), 0, 'retry clears image strikes');
pmir_check((int) $wpdb->get_var("SELECT last_progress FROM " . pmir_table('jobs') . " WHERE urn = 'urn:li:share:8301'") > time() - 60, 'a retried post is not reported as waiting for days');

pmir_dbt_clean(['urn:li:share:8302', 'urn:li:share:8303']);
foreach (['urn:li:share:8302' => 'failed', 'urn:li:share:8303' => 'blocked'] as $urn => $state) {
    $wpdb->insert(pmir_table('jobs'), ['urn' => $urn, 'payload' => null, 'published_ms' => 1, 'state' => $state, 'attempts' => 5, 'error' => 'boom']);
    $wpdb->insert(pmir_table('images'), ['post_urn' => $urn, 'position' => 1, 'urn' => 'urn:li:image:R' . substr($urn, -2), 'unavailable' => 1]);
}
pmir_dbt_break_one('retry all reset images', "/^UPDATE {$prefix}pmir_images SET unavailable = 0 WHERE post_urn = 'urn:li:share:8302'/");
$threw = false;
try {
    pmir_retry_all_jobs();
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('retry all reset images');
pmir_check($threw, 'retry all throws when an image reset fails');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('jobs') . " WHERE state IN ('failed','blocked') AND urn IN ('urn:li:share:8302','urn:li:share:8303')"), 2, 'a failed image reset leaves both jobs waiting');
pmir_dbt_break_one('retry all update jobs', "/^UPDATE {$prefix}pmir_jobs SET state = 'pending', attempts = 0/");
$threw = false;
try {
    pmir_retry_all_jobs();
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('retry all update jobs');
pmir_check($threw, 'retry all throws when the jobs cannot be reset');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('jobs') . " WHERE state IN ('failed','blocked') AND urn IN ('urn:li:share:8302','urn:li:share:8303')"), 2, 'a failed job update leaves both jobs waiting');
pmir_check_same(pmir_retry_all_jobs(), 2, 'retry all succeeds once the database recovers');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('jobs') . " WHERE state = 'pending' AND attempts = 0 AND error IS NULL AND urn IN ('urn:li:share:8302','urn:li:share:8303')"), 2, 'retry all resets both jobs');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('jobs') . " WHERE last_progress > " . (time() - 60) . " AND urn IN ('urn:li:share:8302','urn:li:share:8303')"), 2, 'retry all starts the wait again');

pmir_dbt_clean(['urn:li:share:8304']);
pmir_dbt_break_one('request insert', "/^INSERT INTO {$prefix}pmir_requests/");
$threw = false;
try {
    pmir_request_post('urn:li:share:8304');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('request insert');
pmir_check($threw, 'requesting a post throws when the insert fails');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn = 'urn:li:share:8304'"), 0, 'a failed request insert adds no row');
pmir_check(pmir_request_post('urn:li:share:8304'), 'requesting a post succeeds once the database recovers');
pmir_check(!pmir_request_post('urn:li:share:8304'), 'a second request is ignored');
pmir_dbt_break_one('request read', "/^SELECT requested_by FROM {$prefix}pmir_requests WHERE urn = 'urn:li:share:8304'/", 'error');
$threw = false;
try {
    pmir_is_requested('urn:li:share:8304');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('request read');
pmir_check($threw, 'checking a request throws when the read fails');
pmir_dbt_clean(['urn:li:share:8305']);
pmir_dbt_break_one('fetch read request', "/^SELECT requested_by FROM {$prefix}pmir_requests WHERE urn = 'urn:li:share:8305'/", 'error');
$threw = false;
try {
    pmir_fetch_post('urn:li:share:8305');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('fetch read request');
pmir_check($threw, 'fetching a post throws when the request read fails');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn = 'urn:li:share:8305'"), 0, 'a failed request read adds no request');
pmir_dbt_clean(['urn:li:share:8305']);
pmir_dbt_break_one('fetch read job', "/^SELECT urn, state, wp_id FROM {$prefix}pmir_jobs WHERE urn = 'urn:li:share:8305'/", 'error');
$threw = false;
try {
    pmir_fetch_post('urn:li:share:8305');
} catch (Throwable $e) {
    $threw = true;
}
pmir_dbt_hit('fetch read job');
pmir_check($threw, 'fetching a post throws when the job read fails');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . pmir_table('requests') . " WHERE urn = 'urn:li:share:8305'"), 0, 'a failed fetch read adds no request');
pmir_dbt_clean(['urn:li:share:8302', 'urn:li:share:8303', 'urn:li:share:8304', 'urn:li:share:8305']);

// Worker: a result that cannot be saved counts as a failed attempt, and an unrecordable failure ends the round.
$worker_urns = [
    'urn:li:share:8401', 'urn:li:share:8402', 'urn:li:share:8403', 'urn:li:share:8404',
    'urn:li:share:8405', 'urn:li:share:8406', 'urn:li:share:8407', 'urn:li:share:8408', 'urn:li:share:8409',
];
$seed_worker = static function (string $urn, array $job = [], array $image = []): void {
    global $wpdb;
    $wpdb->insert(pmir_table('jobs'), array_merge([
        'urn' => $urn, 'payload' => '{}', 'published_ms' => 1, 'state' => 'pending', 'links_ready' => 1,
    ], $job));
    if ($image !== []) {
        $wpdb->insert(pmir_table('images'), [
            'post_urn' => $urn, 'position' => 1, 'urn' => $image['urn'], 'alt' => '',
        ] + $image);
    }
};
$worker_job = static function (string $urn): ?stdClass {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s", $urn));
};
$lock_name = 'pmir_' . md5($wpdb->dbname . $wpdb->prefix);
$lock_free = static function () use ($wpdb, $lock_name): bool {
    return (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock_name)) === 1;
};

pmir_dbt_clean_posts(['urn:li:share:8401']);
$seed_worker('urn:li:share:8401', [
    'payload' => wp_json_encode(pmir_dbt_post(
        'urn:li:share:8401',
        'urn:li:organization:123456',
        "Worker post\n\nBody.",
        ['media' => ['id' => 'urn:li:image:W8401', 'altText' => 'Photo']],
    )),
], [
    'urn' => 'urn:li:image:W8401', 'url' => 'https://fake.licdn.com/photo/w8401', 'expires' => time() + 3600,
]);
pmir_dbt_break_one('save attachment id', "/^UPDATE `{$prefix}pmir_images` SET `attachment_id` =/");
pmir_step($worker_job('urn:li:share:8401'));
pmir_dbt_hit('save attachment id');
$job = $worker_job('urn:li:share:8401');
pmir_check_same((int) $job->attempts, 1, 'a step that cannot save its result counts as a failed attempt');
pmir_check_same($job->state, 'pending', 'the post stays pending after an unsaved result');
pmir_check($job->error !== null && $job->error !== '', 'the failed attempt stores an error');
pmir_check((int) $job->retry_at > time(), 'the failed attempt backs off before retrying');
$image_row = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8401' AND position = 1");
pmir_check($image_row !== null && $image_row->attachment_id === null, 'the attachment is not linked yet');
pmir_check($image_row !== null && $image_row->url === 'https://fake.licdn.com/photo/w8401', 'a database failure keeps the image address');
$attachments = get_posts([
    'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
    'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => 'urn:li:share:8401', 'fields' => 'ids',
]);
pmir_check_same(count($attachments), 1, 'the image download still left one attachment');
pmir_step($worker_job('urn:li:share:8401'));
$image_row = $wpdb->get_row("SELECT * FROM " . pmir_table('images') . " WHERE post_urn = 'urn:li:share:8401' AND position = 1");
pmir_check($image_row !== null && (int) $image_row->attachment_id > 0, 'the next attempt links the existing attachment');
$job = $worker_job('urn:li:share:8401');
pmir_check_same((int) $job->attempts, 0, 'a successful step clears the failed attempt count');
pmir_check_same($job->error, null, 'a successful step clears the error');
$attachments = get_posts([
    'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
    'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => 'urn:li:share:8401', 'fields' => 'ids',
]);
pmir_check_same(count($attachments), 1, 'the next attempt does not make a second attachment');
pmir_step($worker_job('urn:li:share:8401'));
$job = $worker_job('urn:li:share:8401');
pmir_check_same($job->state, 'imported', 'the retried post finishes importing');
pmir_check((int) $job->wp_id > 0, 'the imported post has a WordPress ID');

pmir_dbt_clean_posts(['urn:li:share:8402']);
$seed_worker('urn:li:share:8402');
pmir_dbt_break_one('worker attempts update', "/^UPDATE `{$prefix}pmir_jobs` SET `attempts` =/");
pmir_work();
pmir_dbt_hit('worker attempts update');
$job = $worker_job('urn:li:share:8402');
pmir_check_same((int) $job->attempts, 0, 'an unsaved attempt counter does not pretend to have run');
pmir_check_same($job->state, 'pending', 'an unsaved attempt leaves the post pending');
pmir_check($lock_free(), 'a round that cannot start its step releases the worker lock');
pmir_check_same((int) (get_option('pmir_last_run')['steps'] ?? -1), 0, 'a round that cannot start a step records zero steps');

pmir_dbt_clean_posts(['urn:li:share:8403', 'urn:li:share:8404']);
$seed_worker('urn:li:share:8403', ['published_ms' => 1], [
    'urn' => 'urn:li:image:W8403', 'url' => 'https://fake.licdn.com/photo/w8403', 'expires' => time() + 3600,
]);
$seed_worker('urn:li:share:8404', ['published_ms' => 2]);
pmir_dbt_break([
    ['name' => 'save attachment id', 'pattern' => "/^UPDATE `{$prefix}pmir_images` SET `attachment_id` =/", 'mode' => 'false'],
    ['name' => 'record job error', 'pattern' => "/^UPDATE `{$prefix}pmir_jobs` SET `error` =/", 'mode' => 'false'],
]);
pmir_work();
pmir_dbt_hit('save attachment id');
pmir_dbt_hit('record job error');
$job = $worker_job('urn:li:share:8403');
pmir_check_same((int) $job->attempts, 1, 'the failed attempt is still counted when recording its error fails');
pmir_check_same($job->state, 'pending', 'a round that cannot record an error leaves the post pending');
pmir_check_same($job->error, 'The request was stopped before this step finished', 'the original step marker stays when the error cannot be saved');
$next = $worker_job('urn:li:share:8404');
pmir_check_same((int) $next->attempts, 0, 'a round that cannot record an error stops before the next post');
pmir_check($lock_free(), 'a round that cannot record an error releases the worker lock');

pmir_dbt_clean_posts(['urn:li:share:8405']);
$seed_worker('urn:li:share:8405', [], ['urn' => 'urn:li:image:W8405']);
pmir_dbt_break_one('read image row', "/^SELECT \\* FROM {$prefix}pmir_images WHERE post_urn = 'urn:li:share:8405' AND attachment_id IS NULL ORDER BY position LIMIT 1$/", 'error');
pmir_step($worker_job('urn:li:share:8405'));
pmir_dbt_hit('read image row');
$job = $worker_job('urn:li:share:8405');
pmir_check_same((int) $job->attempts, 1, 'a failed image-row read counts as a failed attempt');
pmir_check($job->error !== null && $job->error !== '', 'a failed image-row read is stored as an error');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . $wpdb->posts . " WHERE post_type = 'post' AND post_content LIKE '%urn:li:share:8405%'"), 0, 'a failed image-row read creates no post');

pmir_dbt_clean_posts(['urn:li:share:8406']);
$existing_id = wp_insert_post([
    'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Existing 8406', 'post_content' => 'Existing',
    'meta_input' => ['_linkedin_mirror_source' => 'urn:li:share:8406', '_linkedin_mirror_complete' => '1'],
]);
pmir_check(is_int($existing_id) && $existing_id > 0, 'seeded the existing post for 8406');
$seed_worker('urn:li:share:8406');
pmir_dbt_break_one('find post candidates', "/^SELECT DISTINCT p\\.ID FROM {$prefix}posts p/", 'error');
pmir_step($worker_job('urn:li:share:8406'));
pmir_dbt_hit('find post candidates');
$job = $worker_job('urn:li:share:8406');
pmir_check_same((int) $job->attempts, 1, 'a failed post lookup counts as a failed attempt');
pmir_check_same($job->state, 'pending', 'a failed post lookup leaves the job pending');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . $wpdb->posts . " WHERE post_type = 'post' AND post_content = 'Existing'"), 1, 'a failed post lookup creates no duplicate');
pmir_step($worker_job('urn:li:share:8406'));
$job = $worker_job('urn:li:share:8406');
pmir_check_same($job->state, 'imported', 'the next step finds the existing post');
pmir_check_same((int) $job->wp_id, (int) $existing_id, 'the found post is reused');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM " . $wpdb->posts . " WHERE post_type = 'post' AND post_content = 'Existing'"), 1, 'no duplicate post appears after retry');

pmir_dbt_clean_posts(['urn:li:share:8407']);
$seed_worker('urn:li:share:8407', [
    'payload' => wp_json_encode(pmir_dbt_post('urn:li:share:8407', 'urn:li:organization:123456', "Link map post\n\nBody.")),
]);
pmir_dbt_break_one('read link map', "/^SELECT url, destination, label FROM {$prefix}pmir_links WHERE post_urn = 'urn:li:share:8407' ORDER BY position$/", 'error');
pmir_step($worker_job('urn:li:share:8407'));
pmir_dbt_hit('read link map');
$job = $worker_job('urn:li:share:8407');
pmir_check_same((int) $job->attempts, 1, 'a failed link-map read counts as a failed attempt');
pmir_check($job->error !== null && $job->error !== '', 'a failed link-map read stores an error');
pmir_check_same((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_content LIKE '%urn:li:share:8407%'"), 0, 'a failed link-map read creates no post');

pmir_dbt_clean_posts(['urn:li:share:8408']);
$saved_http = get_option('pmir_test_http', null);
$saved_hosts = get_option('pmir_test_hosts', null);
update_option('pmir_test_http', [
    'https://lnkd.in/dbt-w7' => ['code' => 302, 'headers' => ['location' => 'https://example.test/dbt-w7']],
    'https://example.test/dbt-w7' => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<h1>W7 page</h1>'],
], false);
update_option('pmir_test_hosts', [
    'lnkd.in' => ['93.184.216.34'],
    'example.test' => ['93.184.216.34'],
], false);
$seed_worker('urn:li:share:8408', ['links_ready' => 0]);
$wpdb->insert(pmir_table('links'), [
    'post_urn' => 'urn:li:share:8408', 'position' => 1, 'url' => 'https://lnkd.in/dbt-w7', 'resolved' => 0,
]);
pmir_dbt_break_one('read pending links', "/^SELECT COUNT\\(\\*\\) FROM {$prefix}pmir_links WHERE post_urn = 'urn:li:share:8408' AND resolved = 0$/", 'error');
pmir_step($worker_job('urn:li:share:8408'));
pmir_dbt_hit('read pending links');
$job = $worker_job('urn:li:share:8408');
pmir_check_same((int) $job->attempts, 1, 'a failed pending-link count counts as a failed attempt');
pmir_check($job->error !== null && $job->error !== '', 'a failed pending-link count stores an error');
pmir_check_same((int) $job->links_ready, 0, 'a failed pending-link count does not mark links ready');

pmir_dbt_clean_posts(['urn:li:share:8409']);
$seed_worker('urn:li:share:8409');
delete_option('pmir_last_run');
wp_clear_scheduled_hook('pmir_worker');
pmir_dbt_break_one('read next job', "/^SELECT \\* FROM {$prefix}pmir_jobs j WHERE j\\.state = 'pending'/", 'error');
pmir_work();
pmir_dbt_hit('read next job');
$job = $worker_job('urn:li:share:8409');
pmir_check_same((int) $job->attempts, 0, 'a failed next-job read runs no step');
pmir_check_same((int) (get_option('pmir_last_run')['steps'] ?? -1), 0, 'a failed next-job read records zero steps');
pmir_check($lock_free(), 'a round that cannot read the queue releases the worker lock');
pmir_check_same(wp_next_scheduled('pmir_worker'), false, 'a round stopped by the database does not start the next one at once');

pmir_dbt_clean_posts($worker_urns);
foreach (['urn:li:share:8101', 'urn:li:share:8102', 'urn:li:share:8103', 'urn:li:share:8105'] as $urn) {
    pmir_dbt_clean([$urn]);
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
