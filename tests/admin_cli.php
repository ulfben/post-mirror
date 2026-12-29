<?php

/**
 * Settings, token, reachability, retry and status page checks.
 * Run with `wp eval-file /tests/admin_cli.php`.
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
function pmir_test_wp_die_handler()
{
    return function ($message) {
        $text = is_wp_error($message) ? $message->get_error_message() : (string) $message;
        throw new RuntimeException($text);
    };
}
function pmir_test_throw_redirect($location)
{
    throw new RuntimeException('redirect:' . $location);
}
function pmir_test_delete_imported($urn)
{
    foreach (get_posts([
        'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]) as $id) {
        wp_delete_post($id, true);
    }
    foreach (get_posts([
        'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]) as $id) {
        wp_delete_attachment($id, true);
    }
}

global $wpdb;
$user_id = 1;
wp_set_current_user($user_id);
delete_transient('pmir_new_token_' . $user_id);
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$seen = pmir_table('seen_posts');
$test_urns = ['urn:li:share:6501', 'urn:li:share:6502', 'urn:li:share:6503', 'urn:li:share:6504', 'urn:li:share:6505', 'urn:li:share:6506', 'urn:li:share:6507', 'urn:li:share:6508', 'urn:li:share:6598', 'urn:li:share:6599'];
foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($seen, ['urn' => $urn]);
    pmir_test_delete_imported($urn);
}
$saved = [];
foreach (['pmir_organization', 'pmir_author', 'pmir_category', 'pmir_tag', 'pmir_omit_trailing_people', 'pmir_token_hash', 'pmir_test_http'] as $name) {
    $saved[$name] = get_option($name, null);
}
delete_transient('pmir_reachability_' . $user_id);
register_shutdown_function(function () use ($saved, $test_urns, $user_id) {
    global $wpdb;
    foreach ($test_urns as $urn) {
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('seen_posts'), ['urn' => $urn]);
    }
    delete_transient('pmir_reachability_' . $user_id);
    delete_option('pmir_test_no_loopback');
    foreach ($saved as $name => $value) {
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value, false);
        }
    }
});
$wpdb->query("DELETE FROM $seen WHERE outcome = 'rejected' AND reason = '<script>alert(1)</script>'");

// Organisation input.
pmir_check_same(pmir_normalize_organization('123'), 'urn:li:organization:123', 'a number becomes a full organization URN');
pmir_check_same(pmir_normalize_organization('urn:li:organization:456'), 'urn:li:organization:456', 'a full organization URN is kept');
pmir_check_same(pmir_normalize_organization(' urn:li:organization:789 '), 'urn:li:organization:789', 'whitespace around an organization URN is trimmed');
pmir_check_same(pmir_normalize_organization('URN:LI:ORGANIZATION:321'), 'urn:li:organization:321', 'the organization prefix is normalized to lower case');
pmir_check_same(pmir_normalize_organization(''), null, 'an empty organization is refused');
pmir_check_same(pmir_normalize_organization('abc'), null, 'a non-numeric organization is refused');
pmir_check_same(pmir_normalize_organization('urn:li:person:123'), null, 'a person URN is refused');

// Settings API sanitizers.
$category = wp_insert_term('Post Mirror Test Category ' . uniqid(), 'category');
$tag = wp_insert_term('Post Mirror Test Tag ' . uniqid(), 'post_tag');
pmir_check(!is_wp_error($category) && !is_wp_error($tag), 'test terms created');
$category_id = (int) $category['term_id'];
$tag_id = (int) $tag['term_id'];
update_option('pmir_organization', 'urn:li:organization:111111');
update_option('pmir_author', 1);
update_option('pmir_category', 0);
update_option('pmir_tag', 0);
update_option('pmir_omit_trailing_people', '1');

$GLOBALS['wp_settings_errors'] = [];
pmir_check_same(pmir_sanitize_organization(' 222222 '), 'urn:li:organization:222222', 'a number is saved as a full organization URN');
pmir_check_same(pmir_sanitize_organization('urn:li:organization:456'), 'urn:li:organization:456', 'a full organization URN is kept');
pmir_check_same(pmir_sanitize_organization('not-an-org'), 'urn:li:organization:111111', 'an invalid organization keeps the saved value');
$settings_errors = get_settings_errors('post-mirror');
pmir_check(count($settings_errors) === 1 && strpos($settings_errors[0]['message'], 'Organisation must be') !== false, 'an invalid organization reports a settings error');

$GLOBALS['wp_settings_errors'] = [];
pmir_check_same(pmir_sanitize_author('1'), 1, 'a valid author is accepted');
pmir_check_same(pmir_sanitize_author('999999'), 1, 'an invalid author keeps the saved value');
$settings_errors = get_settings_errors('post-mirror');
pmir_check(count($settings_errors) === 1 && strpos($settings_errors[0]['message'], 'Choose an author') !== false, 'an invalid author reports a settings error');

$GLOBALS['wp_settings_errors'] = [];
pmir_check_same(pmir_sanitize_category((string) $category_id), $category_id, 'a valid category is accepted');
pmir_check_same(pmir_sanitize_category('0'), 0, 'an empty category is accepted');
pmir_check_same(pmir_sanitize_category('999999'), 0, 'an invalid category keeps the saved value');
$settings_errors = get_settings_errors('post-mirror');
pmir_check(count($settings_errors) === 1 && strpos($settings_errors[0]['message'], 'category does not exist') !== false, 'an invalid category reports a settings error');

$GLOBALS['wp_settings_errors'] = [];
pmir_check_same(pmir_sanitize_tag((string) $tag_id), $tag_id, 'a valid tag is accepted');
pmir_check_same(pmir_sanitize_tag('0'), 0, 'an empty tag is accepted');
pmir_check_same(pmir_sanitize_tag('999999'), 0, 'an invalid tag keeps the saved value');
$settings_errors = get_settings_errors('post-mirror');
pmir_check(count($settings_errors) === 1 && strpos($settings_errors[0]['message'], 'tag does not exist') !== false, 'an invalid tag reports a settings error');

pmir_check_same(pmir_sanitize_omit_trailing_people('0'), '0', 'keeping trailing people turns omission off');
pmir_check_same(pmir_sanitize_omit_trailing_people('1'), '1', 'unchecked keep-trailing turns omission back on');
pmir_check_same(pmir_sanitize_omit_trailing_people(''), '1', 'an empty checkbox value omits trailing people');
$GLOBALS['wp_settings_errors'] = [];

// Token generation: only the hash is stored and the old token stops working.
$token_a = pmir_generate_token();
pmir_check(strlen($token_a) === 48, 'a new token has 48 characters');
$hash_a = (string) get_option('pmir_token_hash');
pmir_check(strpos($hash_a, '$generic$') === 0, 'the token is stored as a WordPress fast hash');
pmir_check(wp_verify_fast_hash($token_a, $hash_a), 'the stored fast hash verifies the token');
pmir_check($hash_a !== $token_a, 'the plain token is not stored');
pmir_check_same(get_transient('pmir_new_token_' . $user_id), false, 'the new token is not held in a transient');
$request = new WP_REST_Request('GET', '/post-mirror/v1/status');
$request->set_header('Authorization', 'Bearer ' . $token_a);
pmir_check(pmir_authorized($request) === true, 'the new token authorizes Make requests');
$request_x = new WP_REST_Request('GET', '/post-mirror/v1/status');
$request_x->set_header('X-Post-Mirror-Token', $token_a);
pmir_check(pmir_authorized($request_x) === true, 'the new token works in the fallback header');
$legacy = 'legacy-token-value';
update_option('pmir_token_hash', hash('sha256', $legacy), false);
$legacy_request = new WP_REST_Request('GET', '/post-mirror/v1/status');
$legacy_request->set_header('Authorization', 'Bearer ' . $legacy);
pmir_check(pmir_authorized($legacy_request) === true, 'an existing sha256 token keeps working');
$new_against_legacy = new WP_REST_Request('GET', '/post-mirror/v1/status');
$new_against_legacy->set_header('Authorization', 'Bearer ' . $token_a);
$wrong = pmir_authorized($new_against_legacy);
pmir_check(is_wp_error($wrong) && ($wrong->get_error_data()['status'] ?? 0) === 401, 'a fast-hashed token does not match a legacy hash');
$token_b = pmir_generate_token();
$request_a = new WP_REST_Request('GET', '/post-mirror/v1/status');
$request_a->set_header('Authorization', 'Bearer ' . $token_a);
$denied = pmir_authorized($request_a);
pmir_check(is_wp_error($denied) && ($denied->get_error_data()['status'] ?? 0) === 401, 'the old token stops working');
$empty_request = new WP_REST_Request('GET', '/post-mirror/v1/status');
$empty = pmir_authorized($empty_request);
pmir_check(is_wp_error($empty) && ($empty->get_error_data()['status'] ?? 0) === 401, 'an empty token is refused');
ob_start();
pmir_render_settings_page();
$page1 = ob_get_clean();
pmir_check(strpos($page1, $token_b) === false, 'a normal settings page load does not show the new token');
ob_start();
pmir_render_settings_page($token_b);
$page_shown = ob_get_clean();
pmir_check(strpos($page_shown, $token_b) !== false, 'the new-token response shows the token');
pmir_check(strpos($page_shown, (string) get_option('pmir_token_hash')) === false, 'the new-token response shows the token, not its hash');
ob_start();
pmir_render_settings_page();
$page2 = ob_get_clean();
pmir_check(strpos($page2, $token_b) === false, 'a later settings page load does not show the token again');

// Every form handler requires a capability and a nonce.
add_filter('wp_die_handler', 'pmir_test_wp_die_handler');
add_filter('wp_redirect', 'pmir_test_throw_redirect', 1);
$hash_before = get_option('pmir_token_hash');
$_POST = [];
$_REQUEST = [];
$died = false;
try {
    pmir_handle_new_token();
} catch (RuntimeException $e) {
    $died = true;
}
pmir_check($died, 'new-token handler refuses a request without a nonce');
pmir_check_same(get_option('pmir_token_hash'), $hash_before, 'a nonce failure does not change the token');

$_POST = [];
$_REQUEST = [];
$died = false;
try {
    pmir_handle_check_reachability();
} catch (RuntimeException $e) {
    $died = true;
}
pmir_check($died, 'reachability handler refuses a request without a nonce');
pmir_check(get_transient('pmir_reachability_' . $user_id) === false, 'a nonce failure does not store a reachability result');

wp_set_current_user(0);
$_POST = ['pmir_new_token_nonce' => wp_create_nonce('pmir_new_token')];
$_REQUEST = $_POST;
$died = false;
try {
    pmir_handle_new_token();
} catch (RuntimeException $e) {
    $died = strpos($e->getMessage(), 'not allowed') !== false;
}
pmir_check($died, 'a handler refuses a user without manage_options');
wp_set_current_user($user_id);

// Reachability: 200 and 401 are reachable; errors and 5xx are not.
$status_url = set_url_scheme(rest_url('post-mirror/v1/status'), wp_parse_url(get_option('home'), PHP_URL_SCHEME));
update_option('pmir_test_http', [$status_url => ['code' => 401, 'body' => '']], false);
$result = pmir_check_reachability();
pmir_check($result['ok'] === true && $result['code'] === 401, 'a 401 answer means the site can reach itself');
pmir_check(strpos($result['message'], 'Reachable') !== false && strpos($result['message'], 'no token') !== false, '401 is explained in plain words');
update_option('pmir_test_http', [$status_url => ['code' => 200, 'body' => '{}']], false);
$result = pmir_check_reachability();
pmir_check($result['ok'] === true && $result['code'] === 200, 'a 200 answer means the site can reach itself');
update_option('pmir_test_http', [$status_url => ['code' => 500, 'body' => '']], false);
$result = pmir_check_reachability();
pmir_check($result['ok'] === false && $result['code'] === 500, 'a 500 answer is reported as not reachable');
update_option('pmir_test_http', [$status_url => ['error' => 'connection refused']], false);
$result = pmir_check_reachability();
pmir_check($result['ok'] === false && strpos($result['message'], 'Not reachable') !== false, 'a transport error is reported as not reachable');

$_POST = ['pmir_check_reachability_nonce' => wp_create_nonce('pmir_check_reachability')];
$_REQUEST = $_POST;
$location = '';
try {
    pmir_handle_check_reachability();
} catch (RuntimeException $e) {
    $location = $e->getMessage();
}
pmir_check(strpos($location, 'pmir_notice=reachability') !== false, 'the reachability handler redirects back to settings');
$stored_reachability = get_transient('pmir_reachability_' . $user_id);
pmir_check(is_array($stored_reachability) && isset($stored_reachability['ok']), 'the reachability handler stores its result');
delete_transient('pmir_reachability_' . $user_id);

if ($saved['pmir_test_http'] === null) {
    delete_option('pmir_test_http');
} else {
    update_option('pmir_test_http', $saved['pmir_test_http'], false);
}

// Retry resets a failed or blocked job, not an imported one.
$wpdb->insert($jobs, ['urn' => 'urn:li:share:6501', 'payload' => null, 'published_ms' => 1, 'state' => 'failed', 'attempts' => 5, 'error' => 'boom', 'retry_at' => 123]);
$wpdb->insert($images, ['post_urn' => 'urn:li:share:6501', 'position' => 1, 'urn' => 'urn:li:image:X6501-1', 'unavailable' => 2]);
pmir_check(pmir_retry_job('urn:li:share:6501') === true, 'retry accepts a failed job');
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6501'");
pmir_check_same($job->state, 'pending', 'retry makes the job pending');
pmir_check_same((int) $job->attempts, 0, 'retry resets the attempts');
pmir_check($job->error === null, 'retry clears the error');
pmir_check_same((int) $job->retry_at, 0, 'retry clears the back-off');
$image = $wpdb->get_row("SELECT * FROM $images WHERE post_urn = 'urn:li:share:6501'");
pmir_check_same((int) $image->unavailable, 0, 'retry clears the image unavailable count');

$wpdb->insert($jobs, ['urn' => 'urn:li:share:6502', 'payload' => null, 'published_ms' => 1, 'state' => 'blocked', 'attempts' => 1, 'error' => 'LinkedIn keeps reporting an image as unavailable']);
$wpdb->insert($images, ['post_urn' => 'urn:li:share:6502', 'position' => 1, 'urn' => 'urn:li:image:X6502-1', 'unavailable' => 3]);
pmir_check(pmir_retry_job('urn:li:share:6502') === true, 'retry accepts a blocked job');
$wpdb->insert($jobs, ['urn' => 'urn:li:share:6503', 'payload' => null, 'published_ms' => 1, 'state' => 'imported']);
pmir_check(pmir_retry_job('urn:li:share:6503') === false, 'retry ignores an imported post');
pmir_check_same($wpdb->get_var("SELECT state FROM $jobs WHERE urn = 'urn:li:share:6503'"), 'imported', 'an imported post is unchanged');

$wpdb->update($jobs, ['state' => 'blocked', 'attempts' => 1, 'error' => 'again'], ['urn' => 'urn:li:share:6502']);
update_option('pmir_test_no_loopback', 1, false);
add_filter('pmir_inline_work', '__return_false');
$list_referer = admin_url('options-general.php?page=post-mirror-lists&view=problems');
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
$_POST = [
    'urn' => 'urn:li:share:6502',
    '_wpnonce' => wp_create_nonce('pmir_retry_urn:li:share:6502'),
    '_wp_http_referer' => $list_referer,
];
$_REQUEST = $_POST;
$location = '';
try {
    pmir_handle_retry();
} catch (RuntimeException $e) {
    $location = $e->getMessage();
}
pmir_check_same($location, 'redirect:' . $list_referer, 'the retry handler returns to the list page');
$flash = get_transient('pmir_fetch_results_' . $user_id);
pmir_check(is_array($flash) && ($flash['kind'] ?? '') === 'success'
    && in_array('The post was queued for retry.', (array) ($flash['messages'] ?? []), true), 'the retry handler stores its result for the list');
delete_transient('pmir_fetch_results_' . $user_id);
pmir_check_same($wpdb->get_var("SELECT state FROM $jobs WHERE urn = 'urn:li:share:6502'"), 'pending', 'the retry handler resets the job');

$_POST = [
    'urn' => 'urn:li:share:6503',
    '_wpnonce' => wp_create_nonce('pmir_retry_urn:li:share:6503'),
    '_wp_http_referer' => $list_referer,
];
$_REQUEST = $_POST;
$location = '';
try {
    pmir_handle_retry();
} catch (RuntimeException $e) {
    $location = $e->getMessage();
}
pmir_check_same($location, 'redirect:' . $list_referer, 'a retry for a finished post returns to the list');
$flash = get_transient('pmir_fetch_results_' . $user_id);
pmir_check(is_array($flash) && ($flash['kind'] ?? '') === 'error'
    && in_array('That post is no longer failed or blocked.', (array) ($flash['messages'] ?? []), true), 'a retry for a finished post explains why');
delete_transient('pmir_fetch_results_' . $user_id);
pmir_check_same($wpdb->get_var("SELECT state FROM $jobs WHERE urn = 'urn:li:share:6503'"), 'imported', 'a retry for a finished post changes nothing');

$_POST = ['urn' => 'urn:li:share:6503', '_wpnonce' => wp_create_nonce('pmir_retry_urn:li:share:6502')];
$_REQUEST = $_POST;
$died = false;
try {
    pmir_handle_retry();
} catch (RuntimeException $e) {
    $died = true;
}
pmir_check($died, 'retry refuses a nonce issued for another post');
pmir_check_same($wpdb->get_var("SELECT state FROM $jobs WHERE urn = 'urn:li:share:6503'"), 'imported', 'a nonce for another post changes nothing');
delete_option('pmir_test_no_loopback');
remove_all_filters('pmir_inline_work');

// Creating a post applies the configured category and tag.
$import_category = wp_insert_term('Post Mirror Import Category ' . uniqid(), 'category');
$import_tag = wp_insert_term('Post Mirror Import Tag ' . uniqid(), 'post_tag');
pmir_check(!is_wp_error($import_category) && !is_wp_error($import_tag), 'import test terms created');
update_option('pmir_organization', 'urn:li:organization:123456');
update_option('pmir_author', 1);
update_option('pmir_category', (int) $import_category['term_id']);
update_option('pmir_tag', (int) $import_tag['term_id']);
update_option('pmir_omit_trailing_people', '1');
$payload = wp_json_encode([
    'id' => 'urn:li:share:6504',
    'author' => 'urn:li:organization:123456',
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000065040,
    'commentary' => "Category and tag test\n\nBody.",
    'content' => [],
]);
$wpdb->insert($jobs, ['urn' => 'urn:li:share:6504', 'payload' => $payload, 'published_ms' => 1600000065040, 'state' => 'pending', 'links_ready' => 1]);
$job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6504'");
$post_id = pmir_create_post($job);
pmir_check($post_id > 0, 'a post is created for the term check');
pmir_check(in_array((int) $import_category['term_id'], array_map('intval', wp_get_post_categories($post_id)), true), 'the imported post gets the configured category');
$tag_ids = array_map('intval', wp_get_post_tags($post_id, ['fields' => 'ids']));
pmir_check(in_array((int) $import_tag['term_id'], $tag_ids, true), 'the imported post gets the configured tag');

// A missing author stops creation with a clear message instead of an orphan post.
$payload_author = wp_json_encode([
    'id' => 'urn:li:share:6506',
    'author' => 'urn:li:organization:123456',
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000065060,
    'commentary' => "Author check\n\nBody.",
    'content' => [],
]);
$wpdb->insert($jobs, ['urn' => 'urn:li:share:6506', 'payload' => $payload_author, 'published_ms' => 1600000065060, 'state' => 'pending', 'links_ready' => 1]);
$job_author = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:6506'");
update_option('pmir_author', 999999);
$author_error = '';
try {
    pmir_create_post($job_author);
} catch (RuntimeException $e) {
    $author_error = $e->getMessage();
}
pmir_check(strpos($author_error, 'post author') !== false && strpos($author_error, 'Settings > Post Mirror') !== false, 'missing author refuses post creation with setup guidance');
pmir_check_same(pmir_find_post('urn:li:share:6506', pmir_post_slug('urn:li:share:6506'))['id'], null, 'missing author creates no post');
update_option('pmir_author', 1);
$post_author_id = pmir_create_post($job_author);
pmir_check($post_author_id > 0 && (int) get_post_field('post_author', $post_author_id) === 1, 'a retry with a valid author creates the post');

// A category or tag failure leaves the draft unfinished, and a retry applies the terms.
$fail_term_order = false;
$term_query_filter = function ($query) use (&$fail_term_order) {
    if ($fail_term_order && stripos($query, 'term_order') !== false && stripos($query, 'INSERT INTO') !== false) {
        return false;
    }
    return $query;
};
add_filter('query', $term_query_filter);

foreach ([
    ['urn:li:share:6507', 'category', (int) $import_category['term_id'], 'Could not set the post category'],
    ['urn:li:share:6508', 'post_tag', (int) $import_tag['term_id'], 'Could not set the post tag'],
] as [$term_urn, $taxonomy, $term_id, $error_text]) {
    update_option('pmir_category', $taxonomy === 'category' ? $term_id : 0);
    update_option('pmir_tag', $taxonomy === 'post_tag' ? $term_id : 0);
    $term_payload = wp_json_encode([
        'id' => $term_urn,
        'author' => 'urn:li:organization:123456',
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000065070,
        'commentary' => "Term retry test\n\nBody.",
        'content' => [],
    ]);
    $wpdb->insert($jobs, ['urn' => $term_urn, 'payload' => $term_payload, 'published_ms' => 1600000065070, 'state' => 'pending', 'links_ready' => 1]);
    $term_job = $wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE urn = %s", $term_urn));
    $taxonomy_object = get_taxonomy($taxonomy);
    $saved_sort = $taxonomy_object->sort ?? null;
    $taxonomy_object->sort = true;
    $fail_term_order = true;
    $term_error = '';
    try {
        pmir_create_post($term_job);
    } catch (RuntimeException $e) {
        $term_error = $e->getMessage();
    } finally {
        $fail_term_order = false;
        $taxonomy_object->sort = $saved_sort;
    }
    pmir_check(strpos($term_error, $error_text) !== false, "$taxonomy failure throws a retryable error");
    $term_post = pmir_find_post($term_urn, pmir_post_slug($term_urn))['id'];
    pmir_check($term_post > 0, "$taxonomy failure leaves a draft for retry");
    pmir_check_same(get_post_status($term_post), 'draft', "$taxonomy failure leaves the post as a draft");
    pmir_check_same(get_post_meta($term_post, '_linkedin_mirror_complete', true), '', "$taxonomy failure does not mark the post complete");
    $retried = pmir_create_post($term_job);
    pmir_check_same($retried, $term_post, "$taxonomy retry reuses the unfinished draft");
    pmir_check_same(get_post_status($retried), 'pending', "$taxonomy retry moves the post to pending");
    pmir_check_same(get_post_meta($retried, '_linkedin_mirror_complete', true), '1', "$taxonomy retry marks the post complete");
    if ($taxonomy === 'category') {
        pmir_check(in_array($term_id, array_map('intval', wp_get_post_categories($retried)), true), 'category retry applies the configured category');
    } else {
        pmir_check(in_array($term_id, array_map('intval', wp_get_post_tags($retried, ['fields' => 'ids'])), true), 'tag retry applies the configured tag');
    }
}
remove_filter('query', $term_query_filter);
update_option('pmir_category', (int) $import_category['term_id']);
update_option('pmir_tag', (int) $import_tag['term_id']);

// The status page carries nonces on every form and links to the lists.
pmir_register_settings();
$registered = get_registered_settings();
foreach (['pmir_organization', 'pmir_author', 'pmir_category', 'pmir_tag', 'pmir_omit_trailing_people'] as $name) {
    pmir_check(isset($registered[$name]['sanitize_callback']) && is_string($registered[$name]['sanitize_callback']), "the Settings API registers $name with a sanitizer");
}
$wpdb->insert($jobs, ['urn' => 'urn:li:share:6505', 'payload' => null, 'published_ms' => 1, 'state' => 'failed', 'attempts' => 5, 'error' => '<script>alert(1)</script>']);
$wpdb->insert($seen, ['urn' => 'urn:li:share:6598', 'outcome' => 'skipped', 'reason' => PMIR_SHORT_RESHARE_REASON, 'first_seen' => 1700000000, 'last_seen' => 1700003600, 'seen' => 2]);
$wpdb->insert($seen, ['urn' => 'urn:li:share:6599', 'outcome' => 'rejected', 'reason' => '<script>alert(1)</script>', 'first_seen' => 1700000000, 'last_seen' => 1700003600, 'seen' => 2]);
ob_start();
pmir_render_settings_page();
$page = ob_get_clean();
pmir_check(strpos($page, "name='option_page' value='post-mirror'") !== false, 'the settings form uses the Settings API');
pmir_check(strpos($page, 'name="_wpnonce"') !== false, 'the settings form has a nonce');
pmir_check(strpos($page, 'name="pmir_organization"') !== false && strpos($page, 'name="pmir_omit_trailing_people"') !== false, 'the settings form renders its fields');
pmir_check(strpos($page, 'pmir_new_token_nonce') !== false, 'the token form has a nonce');
pmir_check(strpos($page, 'pmir_check_reachability_nonce') !== false, 'the reachability form has a nonce');
pmir_check(strpos($page, 'page=post-mirror-lists') !== false, 'the status page links to the lists');
pmir_check(strpos($page, '/post-mirror/v1/prepare') !== false, 'the page shows the Make prepare address');
pmir_check(strpos($page, '/post-mirror/v1/images') !== false, 'the page shows the Make images address');

// The lists page escapes output, carries nonces on row links and links to LinkedIn.
$_GET = ['view' => 'problems'];
$_REQUEST = $_GET;
ob_start();
pmir_render_lists_page();
$problems_page = ob_get_clean();
pmir_check(strpos($problems_page, '<script>alert(1)</script>') === false, 'the problems list escapes a malicious reason');
pmir_check(strpos($problems_page, '&lt;script&gt;') !== false, 'the escaped malicious reason is shown');
pmir_check(strpos($problems_page, 'action=pmir_retry') !== false && strpos($problems_page, '_wpnonce') !== false, 'the retry link has a nonce');
$_GET = ['view' => 'skipped'];
$_REQUEST = $_GET;
ob_start();
pmir_render_lists_page();
$skipped_page = ob_get_clean();
pmir_check(strpos($skipped_page, 'https://www.linkedin.com/feed/update/urn:li:share:6598/') !== false, 'a skipped reshare links to its LinkedIn post');
$_GET = ['view' => 'rejected'];
$_REQUEST = $_GET;
ob_start();
pmir_render_lists_page();
$rejected_page = ob_get_clean();
pmir_check(strpos($rejected_page, '<script>alert(1)</script>') === false, 'the rejected list escapes a malicious reason');
pmir_check(strpos($rejected_page, '&lt;script&gt;') !== false, 'the escaped rejected reason is shown');
pmir_check(strpos($rejected_page, 'action=pmir_fetch_urn') !== false && strpos($rejected_page, '_wpnonce') !== false, 'the fetch link has a nonce');
$_GET = [];
$_REQUEST = [];

wp_set_current_user(0);
$died = false;
try {
    pmir_render_settings_page();
} catch (RuntimeException $e) {
    $died = strpos($e->getMessage(), 'not allowed') !== false;
}
pmir_check($died, 'the settings page refuses a user without manage_options');
wp_set_current_user($user_id);

// Clean up and restore the lab.
foreach ($test_urns as $urn) {
    $wpdb->delete($jobs, ['urn' => $urn]);
    $wpdb->delete($images, ['post_urn' => $urn]);
    $wpdb->delete($seen, ['urn' => $urn]);
    pmir_test_delete_imported($urn);
}
wp_delete_term($category_id, 'category');
wp_delete_term($tag_id, 'post_tag');
wp_delete_term((int) $import_category['term_id'], 'category');
wp_delete_term((int) $import_tag['term_id'], 'post_tag');
delete_transient('pmir_reachability_' . $user_id);
foreach ($saved as $name => $value) {
    if ($value === null) {
        delete_option($name);
    } else {
        update_option($name, $value, false);
    }
}
remove_filter('wp_die_handler', 'pmir_test_wp_die_handler');
remove_filter('wp_redirect', 'pmir_test_throw_redirect', 1);

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
