<?php

/**
 * Image response handling: transient statuses, error maps, expiry and shared images.
 * Run with `wp eval-file /tests/images_cli.php`.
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
function pmir_images_post($body)
{
    $request = new WP_REST_Request('POST', '/post-mirror/v1/images');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($body));
    require_once '/tests/rest_route_helper.php';
    return pmir_test_route_images($request);
}
function pmir_images_seed($post_urn, $image_urn, $alt = '')
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $wpdb->delete($images, ['post_urn' => $post_urn]);
    $wpdb->delete($jobs, ['urn' => $post_urn]);
    $wpdb->insert($jobs, ['urn' => $post_urn, 'payload' => null, 'published_ms' => 1, 'state' => 'pending']);
    $wpdb->insert($images, ['post_urn' => $post_urn, 'position' => 1, 'urn' => $image_urn, 'alt' => $alt]);
}
function pmir_images_row($post_urn)
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM " . pmir_table('images') . " WHERE post_urn = %s AND position = 1",
        $post_urn,
    ));
}
function pmir_images_job($post_urn)
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s",
        $post_urn,
    ));
}

global $wpdb;
add_filter('pmir_inline_work', '__return_false');
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_http', [], false);
$test_urns = [
    'urn:li:share:6801', 'urn:li:share:6802', 'urn:li:share:6803',
    'urn:li:share:6804', 'urn:li:share:6805', 'urn:li:share:6806',
    'urn:li:share:6807', 'urn:li:share:6808', 'urn:li:share:6809',
    'urn:li:share:6810', 'urn:li:share:6811', 'urn:li:share:6812',
    'urn:li:share:6813', 'urn:li:share:6814', 'urn:li:share:6815',
    'urn:li:share:6816', 'urn:li:share:6817', 'urn:li:share:6818',
    'urn:li:share:6819', 'urn:li:share:6820', 'urn:li:share:6821',
];
register_shutdown_function(function () use ($test_urns) {
    global $wpdb;
    foreach ($test_urns as $urn) {
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
    }
    delete_option('pmir_test_no_loopback');
    update_option('pmir_test_http', [], false);
});

// Temporary image errors defer instead of counting towards blocking.
$transient_cases = [
    ['urn:li:share:6801', 'urn:li:image:Z6801-1', ['id' => 'urn:li:image:Z6801-1', 'status' => 503], '503'],
    ['urn:li:share:6802', 'urn:li:image:Z6802-1', ['id' => 'urn:li:image:Z6802-1', 'status' => 429], '429'],
    ['urn:li:share:6803', 'urn:li:image:Z6803-1', ['id' => 'urn:li:image:Z6803-1'], 'UNKNOWN'],
];
foreach ($transient_cases as [$post_urn, $image_urn, $image, $label]) {
    pmir_images_seed($post_urn, $image_urn);
    for ($i = 1; $i <= 3; $i++) {
        $reply = pmir_images_post(['results' => [$image_urn => $image]]);
        pmir_check_same($reply['unavailable_images'], 1, "$label is still counted in unavailable_images");
        pmir_check_same($reply['supplied_references'], 0, "$label supplies no reference");
        pmir_check_same($reply['rejected'][0]['reason'], "LinkedIn reported status $label", "$label rejection reason");
    }
    $job = pmir_images_job($post_urn);
    $row = pmir_images_row($post_urn);
    pmir_check_same($job->state, 'pending', "$label does not block the post");
    pmir_check_same((int) $row->unavailable, 0, "$label never counts towards blocking");
    pmir_check(strpos((string) $job->error, 'temporarily unavailable') !== false, "$label tells the administrator it is temporary");
    pmir_check((int) $job->retry_at > time() + 30, "$label defers the next attempt");
    pmir_check_same((int) $job->attempts, 0, "$label leaves attempts at zero for the deferred state");
}

// A pending job whose step failed has attempts > 0, so a transient image answer
// leaves its own error alone and an available image does not clear it.
$failed_post = 'urn:li:share:6821';
$failed_image = 'urn:li:image:Z6821-1';
pmir_images_seed($failed_post, $failed_image);
$wpdb->update(pmir_table('jobs'), ['attempts' => 1, 'error' => 'HTTP 500 from the import'], ['urn' => $failed_post]);
pmir_images_post(['results' => [$failed_image => ['id' => $failed_image, 'status' => 503]]]);
$job = pmir_images_job($failed_post);
pmir_check_same($job->error, 'HTTP 500 from the import', 'a transient image answer leaves a failed step error alone');
pmir_check((int) $job->retry_at > time() + 30, 'a transient image answer still defers a failed job');
pmir_images_post(['results' => [$failed_image => [
    'id' => $failed_image, 'status' => 'AVAILABLE',
    'downloadUrl' => 'https://fake.licdn.com/valid/failed',
    'downloadUrlExpiresAt' => (time() + 3600) * 1000,
]]]);
$job = pmir_images_job($failed_post);
pmir_check_same($job->error, 'HTTP 500 from the import', 'supplying the image leaves a failed step error alone');
pmir_check((int) $job->retry_at > time() + 30, 'supplying the image leaves the failed job backoff alone');

// An image answered only in LinkedIn's error map still counts and blocks.
$image_6804 = 'urn:li:image:Z6804-1';
pmir_images_seed('urn:li:share:6804', $image_6804);
for ($i = 1; $i <= 4; $i++) {
    $reply = pmir_images_post(['results' => (object) [], 'errors' => [$image_6804 => ['status' => 404]]]);
    pmir_check_same($reply['unavailable_images'], 1, "error-map 404 answer $i is counted in unavailable_images");
    pmir_check_same($reply['supplied_references'], 0, "error-map 404 answer $i supplies nothing");
    pmir_check_same($reply['rejected'], [['id' => $image_6804, 'reason' => 'LinkedIn reported status 404']], "error-map 404 answer $i is rejected");
    $row = pmir_images_row('urn:li:share:6804');
    pmir_check_same((int) $row->unavailable, min($i, 3), "error-map 404 answer $i counts one strike until blocked");
}
$job = pmir_images_job('urn:li:share:6804');
pmir_check_same($job->state, 'blocked', 'three error-map 404 answers block the post');
pmir_check($job->error !== null && $job->error !== '', 'a blocked post has an error for the administrator');
$status = pmir_route_status();
$blocked_problem = array_values(array_filter($status['problems'], fn($p) => $p->urn === 'urn:li:share:6804'));
pmir_check(count($blocked_problem) === 1, 'the blocked post appears in status problems');
pmir_check($status['health']['blocked'] >= 1 && $status['health']['messages'] !== [], 'the status health tells the administrator about the blocked post');

// Error-map-only 503 and missing status defer without a strike.
$image_6805 = 'urn:li:image:Z6805-1';
pmir_images_seed('urn:li:share:6805', $image_6805);
for ($i = 1; $i <= 3; $i++) {
    $reply = pmir_images_post(['results' => (object) [], 'errors' => [$image_6805 => ['status' => 503]]]);
    pmir_check_same($reply['unavailable_images'], 1, 'error-map 503 is counted in unavailable_images');
    pmir_check_same($reply['rejected'], [['id' => $image_6805, 'reason' => 'LinkedIn reported status 503']], 'error-map 503 rejection names the status');
}
$job = pmir_images_job('urn:li:share:6805');
pmir_check_same($job->state, 'pending', 'error-map 503 does not block the post');
pmir_check_same((int) pmir_images_row('urn:li:share:6805')->unavailable, 0, 'error-map 503 never strikes');
pmir_check(strpos((string) $job->error, 'temporarily unavailable') !== false, 'error-map 503 defers the post');
pmir_check((int) $job->retry_at > time() + 30, 'error-map 503 sets a retry time');

$image_6806 = 'urn:li:image:Z6806-1';
pmir_images_seed('urn:li:share:6806', $image_6806);
$reply = pmir_images_post(['results' => (object) [], 'errors' => [$image_6806 => []]]);
pmir_check_same($reply['rejected'], [['id' => $image_6806, 'reason' => 'LinkedIn image lookup failed']], 'an error without a status says the lookup failed');
pmir_check_same((int) pmir_images_row('urn:li:share:6806')->unavailable, 0, 'an error without a status is transient');
pmir_check_same(pmir_images_job('urn:li:share:6806')->state, 'pending', 'an error without a status does not block');

// Like parse_images(), the response counts all error-map entries, but rejects an image once.
$image_6807 = 'urn:li:image:Z6807-1';
pmir_images_seed('urn:li:share:6807', $image_6807);
$reply = pmir_images_post([
    'results' => [$image_6807 => ['id' => $image_6807, 'status' => 404]],
    'errors' => [$image_6807 => ['status' => 404]],
]);
pmir_check_same($reply['unavailable_images'], 2, 'error-map entries are added to unavailable_images even when the image was also a result');
pmir_check_same($reply['rejected'], [['id' => $image_6807, 'reason' => 'LinkedIn reported status 404']], 'an image in both results and errors is rejected once');
pmir_check_same((int) pmir_images_row('urn:li:share:6807')->unavailable, 1, 'an image in both maps gets one strike');

// An error-map key that is not an image URN is listed but never counts towards an image.
pmir_images_seed('urn:li:share:6808', 'urn:li:image:Z6808-1');
$reply = pmir_images_post(['results' => (object) [], 'errors' => ['urn:li:share:6809' => ['status' => 404]]]);
pmir_check_same($reply['unavailable_images'], 1, 'an error-map entry for a non-image URN is still counted in unavailable_images');
pmir_check_same($reply['rejected'], [['id' => 'urn:li:share:6809', 'reason' => 'LinkedIn reported status 404']], 'a non-image error-map URN is rejected');
pmir_check_same((int) pmir_images_row('urn:li:share:6808')->unavailable, 0, 'a non-image error-map URN causes no image strike');

// Expiry follows image_expiry(): default 600s, 30s minimum, 365 days maximum, numbers only.
$image_6810 = 'urn:li:image:Z6810-1';
pmir_images_seed('urn:li:share:6810', $image_6810);
$before = time();
$reply = pmir_images_post(['results' => [$image_6810 => [
    'id' => $image_6810, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://fake.licdn.com/valid/a', 'altText' => 'From response',
]]]);
$after = time();
pmir_check_same($reply['supplied_references'], 1, 'an AVAILABLE image with no expiry uses the default lifetime');
$row = pmir_images_row('urn:li:share:6810');
pmir_check((int) $row->expires >= $before + 590 && (int) $row->expires <= $after + 610, 'the default expiry is now plus 600 seconds');
pmir_check_same($row->alt, 'From response', 'the response alt text is stored');

$expiry_cases = [
    ['urn:li:share:6811', 'urn:li:image:Z6811-1', (time() + 10) * 1000, 'too-soon expiry is rejected'],
    ['urn:li:share:6812', 'urn:li:image:Z6812-1', (time() + 366 * 24 * 60 * 60) * 1000, 'expiry over 365 days is rejected'],
    ['urn:li:share:6813', 'urn:li:image:Z6813-1', (string) ((time() + 3600) * 1000), 'string expiry is rejected'],
    ['urn:li:share:6814', 'urn:li:image:Z6814-1', true, 'boolean expiry is rejected'],
];
foreach ($expiry_cases as [$post_urn, $image_urn, $expires_value, $label]) {
    pmir_images_seed($post_urn, $image_urn);
    $reply = pmir_images_post(['results' => [$image_urn => [
        'id' => $image_urn, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://fake.licdn.com/valid/b',
        'downloadUrlExpiresAt' => $expires_value,
    ]]]);
    pmir_check_same($reply['supplied_references'], 0, $label);
    pmir_check_same($reply['rejected'][0]['reason'], 'Image download URL is invalid or expired', "$label with the right reason");
    pmir_check_same((int) pmir_images_row($post_urn)->unavailable, 1, "$label counts a strike");
}

$image_6815 = 'urn:li:image:Z6815-1';
pmir_images_seed('urn:li:share:6815', $image_6815);
$reply = pmir_images_post(['results' => [$image_6815 => [
    'id' => $image_6815, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://fake.licdn.com/valid/c',
    'downloadUrlExpiresAt' => (time() + 60) * 1000,
]]]);
pmir_check_same($reply['supplied_references'], 1, 'an expiry above 30 seconds is accepted');

$image_6816 = 'urn:li:image:Z6816-1';
pmir_images_seed('urn:li:share:6816', $image_6816);
$reply = pmir_images_post(['results' => [$image_6816 => [
    'id' => $image_6816, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://fake.licdn.com/valid/d',
    'downloadUrlExpiresAt' => null,
]]]);
pmir_check_same($reply['supplied_references'], 1, 'a null expiry uses the default lifetime');

$image_6817 = 'urn:li:image:Z6817-1';
pmir_images_seed('urn:li:share:6817', $image_6817);
$reply = pmir_images_post(['results' => [$image_6817 => [
    'id' => $image_6817, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://evil.example.com/image',
    'downloadUrlExpiresAt' => (time() + 3600) * 1000,
]]]);
pmir_check_same($reply['supplied_references'], 0, 'an image URL outside the LinkedIn CDN is refused');
pmir_check_same($reply['rejected'][0]['reason'], 'Image download URL is invalid or expired', 'a non-CDN image URL uses the Python reason');

// One image used by two pending posts clears the wait and error for both.
$shared_image = 'urn:li:image:Z6818-1';
pmir_images_seed('urn:li:share:6818', $shared_image);
pmir_images_seed('urn:li:share:6819', $shared_image);
$reply = pmir_images_post(['results' => [$shared_image => ['id' => $shared_image, 'status' => 503]]]);
foreach (['urn:li:share:6818', 'urn:li:share:6819'] as $shared_post) {
    $job = pmir_images_job($shared_post);
    pmir_check(strpos((string) $job->error, 'temporarily unavailable') !== false, "shared image defers $shared_post");
    pmir_check((int) $job->retry_at > time() + 30, "shared image sets retry_at for $shared_post");
}
$reply = pmir_images_post(['results' => [$shared_image => [
    'id' => $shared_image, 'status' => 'AVAILABLE',
    'downloadUrl' => 'https://fake.licdn.com/shared/photo',
    'downloadUrlExpiresAt' => (time() + 3600) * 1000,
]]]);
pmir_check_same($reply['supplied_references'], 2, 'one AVAILABLE answer supplies both posts');
foreach (['urn:li:share:6818', 'urn:li:share:6819'] as $shared_post) {
    $job = pmir_images_job($shared_post);
    pmir_check_same((int) $job->retry_at, 0, "shared image clears retry_at for $shared_post");
    pmir_check_same($job->error, null, "shared image clears error for $shared_post");
    pmir_check_same(pmir_images_row($shared_post)->url, 'https://fake.licdn.com/shared/photo', "shared image stores the URL for $shared_post");
}

// The post's own description survives an answer without one, or with another.
$described_image = 'urn:li:image:Z6820-1';
pmir_images_seed('urn:li:share:6820', $described_image, 'From the post');
foreach ([[], ['altText' => 'From response']] as $extra) {
    pmir_images_post(['results' => [$described_image => $extra + [
        'id' => $described_image, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://fake.licdn.com/valid/e',
        'downloadUrlExpiresAt' => (time() + 3600) * 1000,
    ]]]);
    pmir_check_same(pmir_images_row('urn:li:share:6820')->alt, 'From the post', 'the description in the post wins');
}

// Malformed error and result maps are refused like parse_images().
$bad = pmir_images_post(['results' => (object) [], 'errors' => 'not-a-map']);
pmir_check($bad instanceof WP_REST_Response && $bad->get_status() === 400, 'a non-map errors value is refused');
$bad = pmir_images_post(['results' => ['not-a-map']]);
pmir_check($bad instanceof WP_REST_Response && $bad->get_status() === 400, 'a list results value is refused');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
