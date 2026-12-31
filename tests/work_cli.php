<?php

/**
 * Work notices, health reporting and zero-step worker runs.
 * Run with `wp eval-file /tests/work_cli.php`.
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
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$links = pmir_table('links');
$seen = pmir_table('seen_posts');
$test_urns = ['urn:li:share:6401', 'urn:li:share:6402', 'urn:li:share:6403', 'urn:li:share:6404', 'urn:li:share:6405', 'urn:li:share:6406', 'urn:li:share:6407'];

foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($links, ['post_urn' => $urn]);
}

$saved_last_run = get_option('pmir_last_run', null);
$saved_last_asked = get_option('pmir_last_asked', null);
$saved_last_make = get_option('pmir_last_make_contact', null);
$saved_cron = _get_cron_array();
$saved_no_loopback = get_option('pmir_test_no_loopback', null);
$saved_user = get_current_user_id();
delete_option('pmir_last_run');
delete_option('pmir_last_asked');
delete_option('pmir_last_make_contact');

$ready_at = time() - 1000;
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6401',
    'payload' => null,
    'published_ms' => 1600000000000,
    'state' => 'pending',
    'last_progress' => $ready_at,
]);
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6402',
    'payload' => null,
    'published_ms' => 1600000000000,
    'state' => 'failed',
    'attempts' => 5,
    'error' => 'boom',
]);
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6403',
    'payload' => null,
    'published_ms' => 1600000000000,
    'state' => 'blocked',
    'attempts' => 1,
    'error' => 'LinkedIn keeps reporting an image as unavailable',
]);

$health = pmir_health();
pmir_check_same($health['ok'], false, 'health is not ok with problems');
pmir_check_same($health['failed'], 1, 'health counts failed jobs');
pmir_check_same($health['blocked'], 1, 'health counts blocked jobs');
pmir_check_same($health['stalled'], 1, 'health finds a ready post older than 15 minutes');
pmir_check_same($health['oldest_ready'], gmdate('c', $ready_at), 'health reports the oldest ready time');
pmir_check_same(count($health['messages']), 3, 'health explains all three problems');
$text = implode(' ', $health['messages']);
pmir_check(strpos($text, 'failed to import') !== false, 'message explains failed posts');
pmir_check(strpos($text, 'blocked') !== false, 'message explains blocked posts');
pmir_check(strpos($text, 'more than 15 minutes') !== false, 'message explains stalled ready posts');
pmir_check(strpos($text, 'Settings > Post Mirror > Not imported') !== false, 'message says where to go for failed and blocked posts');
pmir_check(strpos($text, 'Site Health') !== false, 'stalled message points to Site Health');

$status = pmir_route_status();
pmir_check_same($status['health'], $health, 'status exposes the same health');
pmir_check_same($status['last_asked'], null, 'status reports no ask yet');

// The notice is shown to administrators only.
wp_set_current_user(1);
ob_start();
do_action('admin_notices');
$notice = ob_get_clean();
pmir_check(strpos($notice, 'Post Mirror') !== false, 'administrator sees Post Mirror notice');
pmir_check(strpos($notice, 'failed to import') !== false, 'notice explains failed posts');
pmir_check(strpos($notice, 'options-general.php?page=post-mirror') !== false, 'notice links to settings');
wp_set_current_user(0);
ob_start();
do_action('admin_notices');
$non_admin_notice = ob_get_clean();
pmir_check(strpos($non_admin_notice, 'Post Mirror') === false, 'non-administrator does not see the notice');
wp_set_current_user($saved_user);

// A fresh worker run settles the stalled condition.
update_option('pmir_last_run', ['at' => time(), 'steps' => 0, 'seconds' => 0.0, 'longest_step' => 0.0, 'peak_mb' => 1], false);
$after_run = pmir_health();
pmir_check_same($after_run['stalled'], 0, 'a worker run after the post was ready clears the stall');
pmir_check(strpos(implode(' ', $after_run['messages']), 'more than 15 minutes') === false, 'stall message gone after worker run');
pmir_check_same($after_run['failed'], 1, 'failed post still reported');

// Pending posts that have not moved for 48 hours are reported with what they wait for.
$old_progress = time() - 49 * 60 * 60;
foreach ([6404, 6405, 6406, 6407] as $number) {
    $urn = 'urn:li:share:' . $number;
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($links, ['post_urn' => $urn]);
}
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6404', 'payload' => null, 'published_ms' => 1, 'state' => 'pending',
    'last_progress' => $old_progress,
]);
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6405', 'payload' => null, 'published_ms' => 1, 'state' => 'pending',
    'last_progress' => $old_progress + 10,
]);
$wpdb->insert($links, [
    'post_urn' => 'urn:li:share:6405', 'position' => 1,
    'url' => 'https://lnkd.in/waiting', 'resolved' => 0,
]);
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6406', 'payload' => null, 'published_ms' => 1, 'state' => 'pending',
    'last_progress' => $old_progress + 20,
]);
$wpdb->insert($images, [
    'post_urn' => 'urn:li:share:6406', 'position' => 1, 'urn' => 'urn:li:image:W6406',
    'url' => 'https://fake.licdn.com/photo/w6406', 'expires' => time() + 3600, 'alt' => 'Photo',
]);
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6407', 'payload' => null, 'published_ms' => 1, 'state' => 'pending',
    'last_progress' => $old_progress + 30,
]);
$wpdb->insert($images, [
    'post_urn' => 'urn:li:share:6407', 'position' => 1, 'urn' => 'urn:li:image:W6407',
    'url' => null, 'expires' => null, 'alt' => 'Photo',
]);
$waiting = pmir_health();
pmir_check_same($waiting['waiting'], 4, 'health counts pending posts that have not moved for 48 hours');
pmir_check_same($waiting['waiting_images'], 1, 'health counts posts waiting for an image address from Make');
pmir_check_same($waiting['waiting_downloads'], 1, 'health counts posts waiting to download an image');
pmir_check_same($waiting['waiting_links'], 1, 'health counts posts waiting for link lookups');
pmir_check_same($waiting['waiting_posts'], 1, 'health counts posts waiting to be created');
pmir_check_same($waiting['oldest_waiting'], gmdate('c', $old_progress), 'health reports the oldest waiting progress time');
$waiting_text = implode(' ', $waiting['messages']);
pmir_check(strpos($waiting_text, '48 hours') !== false, 'health explains the 48-hour wait');
pmir_check(strpos($waiting_text, 'image address from Make') !== false && strpos($waiting_text, 'recovery scenario') !== false, 'health says what to check for a post waiting for Make');
pmir_check(strpos($waiting_text, 'download images') !== false, 'health says when a post waits for an image download');
pmir_check(strpos($waiting_text, 'link lookups') !== false, 'health says when a post waits for link lookups');
pmir_check(strpos($waiting_text, 'to be created') !== false, 'health says when a post waits to be created');
pmir_check(strpos($waiting_text, 'WP-Cron') !== false, 'health says what to check for a post waiting for the worker');

$supply_now = time();
$supplied = pmir_apply_image_updates([[
    'urn' => 'urn:li:image:W6407',
    'url' => 'https://fake.licdn.com/photo/w6407',
    'expires' => $supply_now + 3600,
    'alt' => 'Photo',
]], [], [], $supply_now);
pmir_check_same($supplied, 1, 'an image address supply updates one image');
$supplied_job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6407'");
pmir_check($supplied_job !== null && (int) $supplied_job->last_progress >= $supply_now, 'supplying an image address records progress');
$after_supply = pmir_health();
pmir_check_same($after_supply['waiting'], 3, 'a job that just progressed leaves the 48-hour waiting count');
pmir_check_same($after_supply['waiting_images'], 0, 'an image address supply clears the image-address wait');
foreach ([6404, 6405, 6406, 6407] as $number) {
    $urn = 'urn:li:share:' . $number;
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($links, ['post_urn' => $urn]);
}

// Scheduling records when work was last asked for and queues a single WP-Cron event.
$paused = $wpdb->get_col("SELECT urn FROM $jobs WHERE state = 'pending'");
$wpdb->query("UPDATE $jobs SET state = 'test_paused' WHERE state = 'pending'");
delete_option('pmir_last_run');
wp_clear_scheduled_hook('pmir_worker');
delete_transient('doing_cron');
update_option('pmir_test_no_loopback', 1, false);
pmir_schedule_work();
pmir_check(is_int(get_option('pmir_last_asked', null)) || ctype_digit((string) get_option('pmir_last_asked', '')), 'scheduling records when work was last asked for');
pmir_check(get_option('pmir_last_make_contact', null) === null, 'scheduling does not count as contact from Make');
pmir_check(wp_next_scheduled('pmir_worker') !== false, 'scheduling creates the single pmir_worker event');
pmir_check(get_option('pmir_last_run', null) === null, 'scheduling alone does not run a worker');
delete_transient('doing_cron');
// A worker run with no eligible jobs still records last_run.
pmir_work();
$zero = get_option('pmir_last_run', null);
pmir_check(is_array($zero), 'zero-step worker run records last_run');
pmir_check_same((int) ($zero['steps'] ?? -1), 0, 'zero-step worker run has zero steps');
pmir_check(!empty($zero['at']), 'worker run records its time');
if ($paused) {
    foreach ($paused as $urn) {
        $wpdb->update($jobs, ['state' => 'pending'], ['urn' => $urn]);
    }
}
update_option('pmir_test_no_loopback', 0, false);
wp_clear_scheduled_hook('pmir_worker');
if ($saved_no_loopback === null) {
    delete_option('pmir_test_no_loopback');
} else {
    update_option('pmir_test_no_loopback', $saved_no_loopback, false);
}
if ($saved_cron !== false) {
    _set_cron_array($saved_cron);
}

// Clean up test rows and restore options.
foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($links, ['post_urn' => $urn]);
}
if ($saved_last_run === null) {
    delete_option('pmir_last_run');
} else {
    update_option('pmir_last_run', $saved_last_run, false);
}
if ($saved_last_asked === null) {
    delete_option('pmir_last_asked');
} else {
    update_option('pmir_last_asked', $saved_last_asked, false);
}
if ($saved_last_make === null) {
    delete_option('pmir_last_make_contact');
} else {
    update_option('pmir_last_make_contact', $saved_last_make, false);
}

// Setup must be complete before prepare accepts any posts or saves anything.
$setup_urns = ['urn:li:share:6460', 'urn:li:share:6461', 'urn:li:share:6462'];
foreach ($setup_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($wpdb->prefix . 'pmir_links', ['post_urn' => $urn]);
    $wpdb->delete($seen, ['urn' => $urn]);
}
$saved_org = get_option('pmir_organization', null);
$saved_author = get_option('pmir_author', null);
$restore_setup = static function () use ($saved_org, $saved_author) {
    if ($saved_org === null) {
        delete_option('pmir_organization');
    } else {
        update_option('pmir_organization', $saved_org);
    }
    if ($saved_author === null) {
        delete_option('pmir_author');
    } else {
        update_option('pmir_author', $saved_author);
    }
};
register_shutdown_function($restore_setup);

$setup_payload = [
    'requested_ids' => $setup_urns,
    'response' => [
        'results' => [
            'urn:li:share:6460' => [
                'id' => 'urn:li:share:6460',
                'author' => 'urn:li:organization:123456',
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'publishedAt' => 1600000064600,
                'commentary' => "Setup test\n\nBody.",
                'content' => ['media' => ['id' => 'urn:li:image:Setup6460', 'altText' => 'Pic']],
            ],
            'urn:li:share:6461' => [
                'id' => 'urn:li:share:6461',
                'author' => 'urn:li:organization:999999',
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'publishedAt' => 1600000064610,
                'commentary' => "Skipped setup post\n\nBody.",
                'content' => [],
            ],
        ],
        'errors' => ['urn:li:share:6462' => ['status' => 404]],
    ],
];
$setup_counts = static function () use ($wpdb, $setup_urns) {
    $in = "'" . implode("','", $setup_urns) . "'";
    return [
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE urn IN ($in)"),
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE post_urn IN ($in)"),
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_links WHERE post_urn IN ($in)"),
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_seen_posts WHERE urn IN ($in)"),
    ];
};
$setup_response = static function () use ($setup_payload) {
    $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($setup_payload));
    require_once '/tests/rest_route_helper.php';
    return pmir_test_route_prepare($request);
};
pmir_check_same($setup_counts(), [0, 0, 0, 0], 'setup test starts clean');

foreach ([
    ['missing organisation', '', $saved_author ?? 1, 'organisation'],
    ['missing author', 'urn:li:organization:123456', 0, 'author'],
    ['unknown author', 'urn:li:organization:123456', 999999, 'author'],
    ['both missing', 'not-an-org', 0, 'organisation'],
] as [$label, $org, $author, $word]) {
    update_option('pmir_organization', $org);
    update_option('pmir_author', $author);
    $response = $setup_response();
    pmir_check($response instanceof WP_REST_Response, "prepare without setup returns a REST response ($label)");
    pmir_check_same($response->get_status(), 503, "prepare answers 503 without setup ($label)");
    $error = (string) ($response->get_data()['error'] ?? '');
    pmir_check(strpos($error, $word) !== false, "setup error says to set $word ($label)");
    pmir_check(strpos($error, 'Settings > Post Mirror') !== false, "setup error says where to go ($label)");
    $health = pmir_health();
    pmir_check_same($health['ok'], false, "health is not ok without setup ($label)");
    pmir_check(in_array($error, $health['messages'], true), "health and prepare say the same setup message ($label)");
    pmir_check(in_array($error, pmir_route_status()['health']['messages'], true), "status says the same setup message ($label)");
    pmir_check_same($setup_counts(), [0, 0, 0, 0], "prepare without setup saves nothing ($label)");
}

update_option('pmir_organization', 'urn:li:organization:123456');
update_option('pmir_author', 1);
$health = pmir_health();
pmir_check(strpos(implode(' ', $health['messages']), 'not set up') === false, 'setup message gone once configured');
$ok_response = $setup_response();
pmir_check(is_array($ok_response) && ($ok_response['accepted'] ?? 0) === 1, 'prepare accepts posts once setup is complete');
pmir_check_same($setup_counts(), [1, 1, 0, 1], 'accepted batch saves the job, image and skipped post');
$prepared_job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6460'");
pmir_check($prepared_job !== null && (int) $prepared_job->last_progress > 0, 'prepare records when a new job last progressed');
foreach ($setup_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($links, ['post_urn' => $urn]);
    $wpdb->delete($seen, ['urn' => $urn]);
}
$restore_setup();
if ($saved_last_run === null) {
    delete_option('pmir_last_run');
} else {
    update_option('pmir_last_run', $saved_last_run, false);
}
if ($saved_last_asked === null) {
    delete_option('pmir_last_asked');
} else {
    update_option('pmir_last_asked', $saved_last_asked, false);
}
if ($saved_last_make === null) {
    delete_option('pmir_last_make_contact');
} else {
    update_option('pmir_last_make_contact', $saved_last_make, false);
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
