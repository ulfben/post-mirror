<?php

/**
 * Remove Post Mirror's options, queue tables and scheduled work.
 * Imported posts, attachments and their files are left alone.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$pmir_options = [
    'pmir_worker_key',
    'pmir_token_hash',
    'pmir_organization',
    'pmir_author',
    'pmir_category',
    'pmir_tag',
    'pmir_omit_trailing_people',
    'pmir_last_run',
    'pmir_last_asked',
    'pmir_schema_version',
];
foreach ($pmir_options as $pmir_option) {
    delete_option($pmir_option);
}

wp_clear_scheduled_hook('pmir_tick');

global $wpdb;
$pmir_table_names = [
    $wpdb->prefix . 'pmir_jobs',
    $wpdb->prefix . 'pmir_images',
    $wpdb->prefix . 'pmir_links',
    $wpdb->prefix . 'pmir_seen_posts',
];
foreach ($pmir_table_names as $pmir_table_name) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes the plugin's own tables.
    $wpdb->query("DROP TABLE IF EXISTS $pmir_table_name"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix and a fixed list.
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall removes short-lived admin transients.
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('_transient_pmir_') . '%',
    $wpdb->esc_like('_transient_timeout_pmir_') . '%',
));
