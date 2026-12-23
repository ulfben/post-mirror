<?php
/**
 * Work notices, health reporting and zero-step worker runs.
 * Run with `wp eval-file /tests/work_cli.php`.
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

global $wpdb;
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$seen = pmir_table('seen_posts');
$test_urns = ['urn:li:share:6401', 'urn:li:share:6402', 'urn:li:share:6403'];

foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
}

$saved_last_run = get_option('pmir_last_run', null);
$saved_last_asked = get_option('pmir_last_asked', null);
$saved_user = get_current_user_id();
delete_option('pmir_last_run');
delete_option('pmir_last_asked');

$ready_at = time() - 1000;
$wpdb->insert($jobs, [
    'urn' => 'urn:li:share:6401',
    'payload' => null,
    'published_ms' => 1600000000000,
    'state' => 'pending',
    'links_ready' => 1,
    'ready_at' => $ready_at,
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
pmir_check(strpos($text, 'Settings > Post Mirror') !== false, 'message says where to go');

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

// A kick records when work was last asked for, even when the self-request is blocked.
$paused = $wpdb->get_col("SELECT urn FROM $jobs WHERE state = 'pending'");
$wpdb->query("UPDATE $jobs SET state = 'test_paused' WHERE state = 'pending'");
delete_option('pmir_last_run');
update_option('pmir_test_no_loopback', 1, false);
add_filter('pmir_inline_fallback', '__return_false');
pmir_kick(true);
pmir_check(is_int(get_option('pmir_last_asked', null)) || ctype_digit((string) get_option('pmir_last_asked', '')), 'kick records when work was last asked for');
pmir_check(get_option('pmir_last_run', null) === null, 'blocked self-request does not run a worker');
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

// Clean up test rows and restore options.
foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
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

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
