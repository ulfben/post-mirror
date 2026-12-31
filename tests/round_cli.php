<?php

/**
 * Worker round budget: capped downloads, cut-short URLs and step admission.
 * Run with `wp eval-file /tests/round_cli.php`.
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
$urns = ['urn:li:share:6301', 'urn:li:share:6302', 'urn:li:share:6303', 'urn:li:share:6304', 'urn:li:share:6399'];
$saved_options = [
    'pmir_test_http' => get_option('pmir_test_http', null),
    'pmir_test_http_log' => get_option('pmir_test_http_log', null),
    'pmir_test_no_loopback' => get_option('pmir_test_no_loopback', null),
    'pmir_last_run' => get_option('pmir_last_run', null),
    'pmir_last_asked' => get_option('pmir_last_asked', null),
];
$saved_cron = _get_cron_array();

$cleanup = function () use ($wpdb, $jobs, $images, $links, $urns) {
    foreach ($urns as $urn) {
        $wpdb->delete($jobs, ['urn' => $urn]);
        $wpdb->delete($images, ['post_urn' => $urn]);
        $wpdb->delete($links, ['post_urn' => $urn]);
        foreach (get_posts([
            'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
        ]) as $id) {
            wp_delete_attachment((int) $id, true);
        }
    }
};
$cleanup();
register_shutdown_function(function () use ($cleanup, $saved_options, $saved_cron, $jobs, $wpdb) {
    $cleanup();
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
    $wpdb->update($jobs, ['state' => 'pending'], ['state' => 'test_paused']);
});

$timeouts = [];
add_filter('http_request_args', function ($args, $url) use (&$timeouts) {
    $timeouts[$url] = (float) ($args['timeout'] ?? 0);
    return $args;
}, 10, 2);

function pmir_round_job($urn, $published_ms)
{
    global $wpdb;
    $wpdb->insert(pmir_table('jobs'), [
        'urn' => $urn,
        'payload' => null,
        'published_ms' => $published_ms,
        'state' => 'pending',
        'attempts' => 0,
        'retry_at' => 0,
    ]);
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s", $urn));
}

function pmir_round_image($urn, $position, $url)
{
    global $wpdb;
    $wpdb->insert(pmir_table('images'), [
        'post_urn' => $urn,
        'position' => $position,
        'urn' => 'urn:li:image:' . str_replace(':', '-', $urn) . '-round' . $position,
        'url' => $url,
        'expires' => time() + 3600,
        'alt' => '',
    ]);
}

update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_http_log', [], false);

// A download cut short by the round limit keeps its URL and counts one attempt.
$image_url = 'https://fake.licdn.com/photo/round1?sig=secret';
pmir_round_job('urn:li:share:6301', 100);
pmir_round_image('urn:li:share:6301', 1, $image_url);
update_option('pmir_test_http', [
    $image_url => ['error' => 'cURL error 28: Operation timed out after 1000 milliseconds with 0 bytes received'],
], false);
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6301'");
pmir_step($job, microtime(true) + 2.0);
pmir_check(isset($timeouts[$image_url]) && $timeouts[$image_url] > 0.0 && $timeouts[$image_url] <= 2.0, 'download timeout is never longer than the time left');
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6301'");
$image = $wpdb->get_row("SELECT * FROM $images WHERE post_urn = 'urn:li:share:6301' AND position = 1");
pmir_check_same((int) $job->attempts, 1, 'a cut-short download counts one attempt');
pmir_check_same($job->state, 'pending', 'a cut-short download leaves the post pending');
pmir_check($job->error !== null && $job->error !== '', 'a cut-short download records why it stopped');
pmir_check_same($image->url, $image_url, 'a cut-short download keeps the image address');
pmir_check((int) $image->expires > time(), 'a cut-short download keeps the image expiry');
pmir_check_same($image->attachment_id, null, 'a cut-short download links no attachment');

// The next try downloads normally with the full timeout.
update_option('pmir_test_http', [], false);
$wpdb->update($jobs, ['retry_at' => 0], ['urn' => 'urn:li:share:6301']);
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6301'");
pmir_step($job);
pmir_check_same($timeouts[$image_url], PMIR_IMAGE_TIMEOUT, 'an ordinary image download uses the full timeout');
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6301'");
$image = $wpdb->get_row("SELECT * FROM $images WHERE post_urn = 'urn:li:share:6301' AND position = 1");
pmir_check((int) $image->attachment_id > 0, 'the retry imports the image');
pmir_check_same($image->url, null, 'the imported image drops its download address');
pmir_check_same((int) $job->attempts, 0, 'a successful retry resets attempts');
pmir_check_same($job->error, null, 'a successful retry clears the error');
pmir_check((int) $job->last_progress > 0, 'a successful step records when the job last progressed');

// An ordinary failed download still asks Make for a fresh address.
$failed_url = 'https://fake.licdn.com/photo/round2?sig=secret';
pmir_round_job('urn:li:share:6302', 200);
pmir_round_image('urn:li:share:6302', 1, $failed_url);
update_option('pmir_test_http', [$failed_url => ['error' => 'offline']], false);
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6302'");
pmir_step($job);
$image = $wpdb->get_row("SELECT * FROM $images WHERE post_urn = 'urn:li:share:6302' AND position = 1");
pmir_check_same($image->url, null, 'a failed download drops its address');
pmir_check_same($image->expires, null, 'a failed download drops its expiry');

// A long step leaves too little time for an image step, so the round stops.
$slow_url = 'https://media.licdn.com/photo/round3?sig=secret';
pmir_round_job('urn:li:share:6303', 300);
pmir_round_image('urn:li:share:6303', 1, $slow_url);
$waiting_url = 'https://fake.licdn.com/photo/round4?sig=secret';
pmir_round_job('urn:li:share:6304', 400);
pmir_round_image('urn:li:share:6304', 1, $waiting_url);
update_option('pmir_test_http', [], false);
update_option('pmir_test_http_log', [], false);
$wpdb->query("UPDATE $jobs SET state = 'test_paused' WHERE state = 'pending' AND urn NOT IN ('urn:li:share:6303','urn:li:share:6304')");
$slow_filter = function ($pre, $args, $url) use ($slow_url) {
    if ($url === $slow_url) {
        sleep(6);
        return new WP_Error('slow', 'offline');
    }
    return $pre;
};
add_filter('pre_http_request', $slow_filter, 0, 3);
pmir_work();
remove_filter('pre_http_request', $slow_filter, 0);
$first = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6303'");
pmir_check_same((int) $first->attempts, 1, 'the first step of the round always starts and counts its attempt');
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6304'");
$image = $wpdb->get_row("SELECT * FROM $images WHERE post_urn = 'urn:li:share:6304' AND position = 1");
pmir_check_same((int) $job->attempts, 0, 'a step whose longest wait does not fit never starts');
pmir_check_same($image->url, $waiting_url, 'the waiting image keeps its address');
pmir_check_same($image->attachment_id, null, 'the waiting image is not linked');
$last_run = get_option('pmir_last_run', null);
pmir_check(is_array($last_run) && (int) ($last_run['steps'] ?? -1) === 1, 'the round records only the one step it started');
$wpdb->update($jobs, ['state' => 'pending'], ['state' => 'test_paused']);

// The longest-wait helper matches the step a job will take.
$probe = static fn(array $fields): stdClass => (object) ($fields + ['urn' => 'urn:li:share:6399']);
pmir_check_same(pmir_step_longest_wait($probe([])), 0.0, 'a post-creation step waits for nothing');
$wpdb->insert($links, [
    'post_urn' => 'urn:li:share:6399', 'position' => 1,
    'url' => 'https://lnkd.in/probe', 'resolved' => 0,
]);
pmir_check_same(pmir_step_longest_wait($probe(['links_spent_ms' => 0])), 5.0, 'a link step waits at most the link timeout');
pmir_check_same(pmir_step_longest_wait($probe(['links_spent_ms' => 28000])), 2.0, 'a link step waits only what the post budget has left');
pmir_check_same(pmir_step_longest_wait($probe(['links_spent_ms' => 30000])), 0.0, 'a spent post budget makes a link step wait for nothing');
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6304'");
pmir_check_same(pmir_step_longest_wait($job), PMIR_IMAGE_TIMEOUT, 'an image step waits for the image timeout');
pmir_check_same(PMIR_ROUND_BUDGET, 25.0, 'one worker round is budgeted for 25 seconds');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
