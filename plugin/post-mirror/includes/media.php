<?php

/**
 * Image download and Media Library import.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

function pmir_valid_download_url($url)
{
    $parts = is_string($url) ? wp_parse_url($url) : false;
    $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
    return $parts && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && in_array($parts['port'] ?? null, [null, 443], true)
        && ($parts['user'] ?? '') === '' && ($parts['pass'] ?? '') === ''
        && preg_match('/\.licdn(-ei)?\.com$/D', $host);
}

const PMIR_IMAGE_URL_MIN_LIFETIME = 30;
const PMIR_IMAGE_URL_MAX_LIFETIME = 365 * 24 * 60 * 60;
const PMIR_IMAGE_URL_DEFAULT_LIFETIME = 600;

/** A status value as Python's f-string prints it. */
function pmir_scalar_text($value)
{
    if (is_bool($value)) {
        return $value ? 'True' : 'False';
    }
    if (is_float($value)) {
        if (!is_finite($value)) {
            return is_nan($value) ? 'nan' : ($value > 0 ? 'inf' : '-inf');
        }
        if (floor($value) === $value && abs($value) < 1e16) {
            return sprintf('%.1f', $value);
        }
        return (string) $value;
    }
    if (is_int($value) || is_string($value)) {
        return (string) $value;
    }
    if ($value === []) {
        return '[]';
    }
    return '';
}

/** The status as LinkedIn's reason text prints it. */
function pmir_image_status_text($status)
{
    if ($status === null || $status === false || $status === '' || $status === 0 || $status === 0.0 || $status === []) {
        return 'UNKNOWN';
    }
    $text = pmir_scalar_text($status);
    return $text !== '' ? $text : 'UNKNOWN';
}

/** Convert LinkedIn's millisecond expiry to seconds, or null when invalid. */
function pmir_image_expiry($value, $now)
{
    $now = (int) $now;
    if ($value === null) {
        return $now + PMIR_IMAGE_URL_DEFAULT_LIFETIME;
    }
    if (is_bool($value) || (!is_int($value) && !is_float($value))) {
        return null;
    }
    if (is_float($value) && (!is_finite($value) || $value >= PHP_INT_MAX || $value <= PHP_INT_MIN)) {
        return null;
    }
    $expires = intdiv((int) $value, 1000);
    if (!($expires > $now + PMIR_IMAGE_URL_MIN_LIFETIME && $expires <= $now + PMIR_IMAGE_URL_MAX_LIFETIME)) {
        return null;
    }
    return $expires;
}

/** Whether an image status asks for a later retry rather than blocking the post. */
function pmir_transient_image_status($status)
{
    if ($status === null) {
        return true;
    }
    if (is_bool($status)) {
        return false;
    }
    if (is_int($status)) {
        $code = $status;
    } elseif (is_float($status)) {
        if (!is_finite($status)) {
            return false;
        }
        $code = (int) $status;
    } elseif (is_string($status)) {
        $trimmed = trim($status);
        if (!preg_match('/^[+-]?\d(?:_?\d)*$/D', $trimmed)) {
            return false;
        }
        $code = (int) str_replace('_', '', $trimmed);
    } else {
        return false;
    }
    return $code === 429 || ($code >= 500 && $code <= 599);
}

/** Defer every pending post waiting for this image instead of counting a strike. */
function pmir_defer_transient_image($urn, $status, $now)
{
    global $wpdb;
    $reason = 'image: ' . $urn . ' is temporarily unavailable (LinkedIn status '
        . pmir_image_status_text($status) . ')';
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_jobs SET
            error = CASE WHEN error IS NULL OR error LIKE %s THEN %s ELSE error END,
            retry_at = GREATEST(retry_at, %d)
         WHERE state = 'pending' AND urn IN (
            SELECT post_urn FROM {$wpdb->prefix}pmir_images
            WHERE urn = %s AND attachment_id IS NULL AND url IS NULL
         )",
        'image: % is temporarily unavailable (LinkedIn status %',
        $reason,
        (int) $now + 60,
        (string) $urn,
    ));
}

function pmir_find($type, $meta)
{
    $query = [];
    foreach ($meta as $key => $value) {
        $query[] = ['key' => $key, 'value' => $value];
    }
    $ids = get_posts([
        'post_type' => $type, 'post_status' => $type === 'attachment' ? 'inherit' : ['publish', 'pending', 'draft', 'future', 'private'],
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Lookup is by the plugin's own source URN on a small set of posts.
        'meta_query' => $query,
        'fields' => 'ids',
        'numberposts' => 5,
        'orderby' => 'ID',
        'order' => 'ASC',
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- The importer must find the posts and attachments it created even when other plugins filter queries.
        'suppress_filters' => true,
    ]);
    foreach ($ids as $id) {
        foreach ($meta as $key => $value) {
            if (get_post_meta($id, $key, true) !== $value) {
                continue 2;
            }
        }
        return (int) $id;
    }
    return 0;
}

function pmir_import_image($image)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $source = ['_linkedin_mirror_image_source' => $image->urn, '_linkedin_mirror_post_source' => $image->post_urn];
    $id = pmir_find('attachment', $source);
    if ($id) {
        // A killed request can leave the file saved but its sizes unfinished.
        $file = get_attached_file($id);
        if (!$file || !is_readable($file)) {
            throw new RuntimeException("Attachment $id has no readable file"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
        wp_update_image_subsizes($id);
        return $id;
    }
    if (!pmir_valid_download_url($image->url)) {
        throw new RuntimeException('Image URL is outside the permitted LinkedIn hosts');
    }
    $path = wp_tempnam('pmir');
    try {
        $response = wp_safe_remote_get($image->url, [
            'timeout' => 20, 'redirection' => 0, 'stream' => true, 'filename' => $path,
            'limit_response_size' => PMIR_IMAGE_LIMIT + 1,
        ]);
        if (is_wp_error($response)) {
            throw new RuntimeException('Image download failed: ' . $response->get_error_message());
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException('Image download returned status ' . wp_remote_retrieve_response_code($response));
        }
        clearstatcache(true, $path);
        if (filesize($path) > PMIR_IMAGE_LIMIT) {
            throw new RuntimeException('Image is larger than the download limit');
        }
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];
        $extension = $extensions[(string) wp_get_image_mime($path)] ?? null;
        if (!$extension) {
            throw new RuntimeException('Unsupported image format');
        }
        $title = 'linkedin-' . str_replace(':', '-', $image->post_urn) . '-' . $image->position;
        $id = media_handle_sideload(['name' => "$title.$extension", 'tmp_name' => $path], 0, null, [
            'post_title' => $title, 'meta_input' => $source,
        ]);
        if (is_wp_error($id)) {
            throw new RuntimeException('Media upload failed: ' . $id->get_error_message());
        }
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $image->alt));
        return (int) $id;
    } finally {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
    }
}
