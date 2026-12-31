<?php

/**
 * Plugin Name: Post Mirror
 * Plugin URI: https://github.com/ulfben/post-mirror
 * Description: Receives LinkedIn posts from Make and imports them as Pending Review posts, without a separate server.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: Ulf Benjaminsson
 * Author URI: https://github.com/ulfben
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: post-mirror
 *
 * Receives LinkedIn posts from Make, with no separate server. Work is done in
 * small steps. Every step is saved, so a request the host kills costs one step
 * at most.
 */

if (!defined('ABSPATH')) {
    exit;
}

const PMIR_MAX_ATTEMPTS = 5;
const PMIR_REQUEST_ATTEMPTS = 14; // Failed fetches before a request ends: two weeks of nightly runs.
const PMIR_ROUND_BUDGET = 25.0;  // Seconds one worker round may take, in all.
const PMIR_IMAGE_TIMEOUT = 20.0; // Longest wait for one image download.
const PMIR_IMAGE_LIMIT = 25 * 1024 * 1024;
const PMIR_POST_URN = '/^urn:li:(share|ugcPost):[0-9]+$/D';
const PMIR_IMAGE_URN = '/^urn:li:image:[A-Za-z0-9_-]+$/D';

require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/types.php';
require_once __DIR__ . '/includes/text.php';
require_once __DIR__ . '/includes/model.php';
require_once __DIR__ . '/includes/render.php';
require_once __DIR__ . '/includes/links.php';
require_once __DIR__ . '/includes/media.php';
require_once __DIR__ . '/includes/post.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/queue.php';
require_once __DIR__ . '/includes/commands.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/rest-posts.php';
require_once __DIR__ . '/includes/rest-images.php';
require_once __DIR__ . '/includes/doctor.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/admin-commands.php';

register_activation_hook(__FILE__, function (): void {
    pmir_install_schema();
    delete_option('pmir_worker_key');
    $next = wp_next_scheduled('pmir_tick');
    if ($next === false || $next === 0) {
        wp_schedule_event(time() + 60, 'pmir_minute', 'pmir_tick');
    }
});

add_action('plugins_loaded', 'pmir_maybe_upgrade_schema');

register_deactivation_hook(__FILE__, function (): void {
    wp_clear_scheduled_hook('pmir_tick');
    wp_clear_scheduled_hook('pmir_worker');
    delete_option('pmir_worker_key');
});

/**
 * @param mixed $schedules
 * @return array<string, mixed>
 */
add_filter('cron_schedules', function (mixed $schedules): array {
    if (!is_array($schedules)) {
        $schedules = [];
    }
    $schedules['pmir_minute'] = ['interval' => 60, 'display' => __('Every minute (Post Mirror)', 'post-mirror')];
    return $schedules;
});

// The safety net and the single-event worker requested by Make and wp-admin.
add_action('pmir_tick', 'pmir_work');
add_action('pmir_worker', 'pmir_work');
add_action('shutdown', 'pmir_cron_on_shutdown');

add_action('rest_api_init', 'pmir_register_routes');
add_filter('rest_pre_dispatch', 'pmir_rest_pre_dispatch', 10, 3);
add_filter('rest_request_after_callbacks', 'pmir_rest_validation_response', 10, 3);
add_filter('site_status_tests', 'pmir_site_status_tests');
add_filter('debug_information', 'pmir_debug_information');

add_action('admin_menu', 'pmir_admin_menu');
add_action('admin_menu', 'pmir_register_command_pages');
add_action('admin_init', 'pmir_register_settings');
add_action('admin_init', 'pmir_handle_list_bulk');
add_action('admin_notices', 'pmir_admin_notice');
add_action('admin_post_pmir_new_token', 'pmir_handle_new_token');
add_action('admin_post_pmir_retry', 'pmir_handle_retry');
add_action('admin_post_pmir_retry_all', 'pmir_handle_retry_all');
add_action('admin_post_pmir_fetch_input', 'pmir_handle_fetch_input');
add_action('admin_post_pmir_fetch_urn', 'pmir_handle_fetch_urn');
