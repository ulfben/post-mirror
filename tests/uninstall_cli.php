<?php

/**
 * Uninstall removes options, scheduled work and queue tables, and leaves posts and media.
 * Run with `wp eval-file /tests/uninstall_cli.php`.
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
$saved = [];
foreach (['pmir_worker_key', 'pmir_token_hash', 'pmir_organization', 'pmir_author', 'pmir_category', 'pmir_tag', 'pmir_omit_trailing_people', 'pmir_last_make_contact'] as $name) {
    $saved[$name] = get_option($name, null);
}
$urn = 'urn:li:share:6601';
$image_urn = 'urn:li:image:W6601-1';
$post_id = wp_insert_post([
    'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Uninstall test post',
    'post_content' => 'Synthetic imported post.', 'meta_input' => ['_linkedin_mirror_source' => $urn],
], true);
pmir_check(!is_wp_error($post_id), 'test post created');
$upload = wp_upload_dir();
$path = trailingslashit($upload['basedir']) . 'pmir-uninstall-test.jpg';
copy(WP_CONTENT_DIR . '/uploads/fixtures/photo.jpg', $path);
$filetype = wp_check_filetype($path);
$attachment_id = wp_insert_attachment([
    'post_mime_type' => $filetype['type'], 'post_title' => 'Post Mirror uninstall test', 'post_status' => 'inherit',
], $path, 0, true);
pmir_check(!is_wp_error($attachment_id), 'test attachment created');
update_post_meta($attachment_id, '_linkedin_mirror_image_source', $image_urn);
update_post_meta($attachment_id, '_linkedin_mirror_post_source', $urn);

$restore = function () use ($saved) {
    global $wpdb;
    foreach ($saved as $name => $value) {
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value, false);
        }
    }
    if (!wp_next_scheduled('pmir_tick')) {
        wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
    }
};
register_shutdown_function(function () use ($restore) {
    global $wpdb;
    $jobs = $wpdb->prefix . 'pmir_jobs';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($jobs))) === null) {
        if (function_exists('pmir_install_schema')) {
            pmir_install_schema();
        }
    }
    $restore();
});

// Put work in every queue table and a short-lived transient.
$wpdb->insert(pmir_table('jobs'), ['urn' => $urn, 'payload' => '{}', 'published_ms' => 1, 'state' => 'pending']);
$wpdb->insert(pmir_table('images'), ['post_urn' => $urn, 'position' => 1, 'urn' => $image_urn]);
$wpdb->insert(pmir_table('links'), ['post_urn' => $urn, 'position' => 1, 'url' => 'https://example.org/']);
$wpdb->insert(pmir_table('seen_posts'), ['urn' => 'urn:li:share:6602', 'outcome' => 'skipped', 'reason' => 'test', 'first_seen' => 1, 'last_seen' => 2]);
$wpdb->insert(pmir_table('requests'), ['urn' => 'urn:li:share:6603', 'requested_at' => 1]);
set_transient('pmir_fetch_results_1', ['kind' => 'success', 'messages' => ['test']], 60);
update_option('pmir_last_make_contact', 1700000000, false);
if (!wp_next_scheduled('pmir_tick')) {
    wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
}
wp_schedule_single_event(time() + 60, 'pmir_worker');

if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', 'post-mirror/post-mirror.php');
}
include WP_PLUGIN_DIR . '/post-mirror/uninstall.php';
wp_cache_flush();

foreach (['pmir_worker_key', 'pmir_token_hash', 'pmir_organization', 'pmir_author', 'pmir_category', 'pmir_tag', 'pmir_omit_trailing_people', 'pmir_last_run', 'pmir_last_asked', 'pmir_last_make_contact', 'pmir_schema_version'] as $name) {
    pmir_check_same(get_option($name, false), false, "uninstall removes the $name option");
}
pmir_check_same(wp_next_scheduled('pmir_tick'), false, 'uninstall clears the scheduled tick');
pmir_check_same(wp_next_scheduled('pmir_worker'), false, 'uninstall clears the single worker event');
pmir_check_same(get_transient('pmir_fetch_results_1'), false, 'uninstall removes plugin transients');
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = $wpdb->prefix . 'pmir_' . $name;
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    pmir_check($exists === null, "uninstall drops the $name table");
}
$post = get_post($post_id);
pmir_check($post instanceof WP_Post && $post->post_status === 'pending', 'uninstall leaves the imported post');
pmir_check_same(get_post_meta($post_id, '_linkedin_mirror_source', true), $urn, 'uninstall leaves the post source meta');
$attachment = get_post($attachment_id);
pmir_check($attachment instanceof WP_Post, 'uninstall leaves the imported attachment');
pmir_check_same(get_post_meta($attachment_id, '_linkedin_mirror_image_source', true), $image_urn, 'uninstall leaves the attachment source meta');
pmir_check(is_readable(get_attached_file($attachment_id)), 'uninstall leaves the attachment file');

// Restore the lab and remove the test post and file.
pmir_install_schema();
$restore();
wp_delete_post($post_id, true);
wp_delete_attachment($attachment_id, true);
if (file_exists($path)) {
    wp_delete_file($path);
}

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
