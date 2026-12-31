<?php

/**
 * Image download and Media Library import.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** An image download that stopped because this round ran out of time. */
class PmirImageTimeLimitException extends RuntimeException {}

/** Whether a WordPress HTTP error is a timeout rather than a refusal or network failure. */
function pmir_is_timeout_error(WP_Error $error): bool
{
    $message = strtolower($error->get_error_message());
    return strpos($message, 'timed out') !== false
        || strpos($message, 'timeout') !== false
        || strpos($message, 'curl error 28') !== false;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text, stored for the admin page, which escapes them.

function pmir_valid_download_url(mixed $url): bool
{
    $parts = is_string($url) ? wp_parse_url($url) : false;
    $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
    return is_array($parts) && $parts !== [] && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && in_array($parts['port'] ?? null, [null, 443], true)
        && ($parts['user'] ?? '') === '' && ($parts['pass'] ?? '') === ''
        && preg_match('/\.licdn(-ei)?\.com$/D', $host) === 1;
}

const PMIR_IMAGE_URL_MIN_LIFETIME = 30;
const PMIR_IMAGE_URL_MAX_LIFETIME = 365 * 24 * 60 * 60;
const PMIR_IMAGE_URL_DEFAULT_LIFETIME = 600;

/** The status as LinkedIn's reason text prints it. */
function pmir_image_status_text(mixed $status): string
{
    if ($status === null || $status === false || $status === '' || $status === 0 || $status === 0.0 || $status === []
        || ($status instanceof stdClass && get_object_vars($status) === [])) {
        return 'UNKNOWN';
    }
    $text = is_scalar($status) ? (string) $status : (string) wp_json_encode($status);
    return $text !== '' ? $text : 'UNKNOWN';
}

/** Convert LinkedIn's millisecond expiry to seconds, or null when invalid. */
function pmir_image_expiry(mixed $value, int $now): ?int
{
    $now = (int) $now;
    if ($value === null) {
        return $now + PMIR_IMAGE_URL_DEFAULT_LIFETIME;
    }
    if (!is_int($value) && !is_float($value)) {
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

/** Whether a status asks for a later retry: 429 and 5xx, with null decided by the caller. */
function pmir_transient_status(mixed $status, bool $null_is_transient): bool
{
    if ($status === null) {
        return $null_is_transient;
    }
    if (is_int($status)) {
        $code = $status;
    } elseif (is_float($status) && is_finite($status)) {
        $code = (int) $status;
    } elseif (is_string($status) && is_numeric($status)) {
        $code = (int) $status;
    } else {
        return false;
    }
    return $code === 429 || ($code >= 500 && $code <= 599);
}

/** Whether an image status asks for a later retry rather than blocking the post. */
function pmir_transient_image_status(mixed $status): bool
{
    return pmir_transient_status($status, true);
}

/** Whether a post status asks for a later retry; no status at all stays rejected. */
function pmir_transient_post_status(mixed $status): bool
{
    return pmir_transient_status($status, false);
}

/** Defer every pending post waiting for this image instead of counting a strike. */
function pmir_defer_transient_image(mixed $urn, mixed $status, int $now): void
{
    global $wpdb;
    $reason = 'image: ' . $urn . ' is temporarily unavailable (LinkedIn status '
        . pmir_image_status_text($status) . ')';
    pmir_db_write($wpdb->prepare(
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

/** The deterministic slug older imports used for a LinkedIn post. */
function pmir_post_slug(mixed $urn): string
{
    $lower = strtolower((string) $urn);
    $slug = preg_replace('/urn:li:/', 'linkedin-', $lower, 1);
    return str_replace(':', '-', (string) $slug);
}

/** The reserved placeholder slug for an unfinished draft. */
function pmir_pending_slug(mixed $urn): string
{
    return 'linkedin-mirror-pending-' . substr(hash('sha256', (string) $urn), 0, 20);
}

/** The Media Library title for an imported LinkedIn image. */
function pmir_media_title(mixed $post_urn, mixed $image_urn, mixed $position): string
{
    if (!is_string($post_urn) || preg_match(PMIR_POST_URN, $post_urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    if (!is_string($image_urn) || preg_match(PMIR_IMAGE_URN, $image_urn) !== 1 || (int) $position < 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn image identity', 'post-mirror'));
    }
    return 'linkedin-' . str_replace(':', '-', $post_urn) . '-' . (int) $position . '-'
        . substr(hash('sha256', $image_urn), 0, 12);
}

/**
 * Find an imported image by both source metadata keys or by its unique
 * attachment title, repairing metadata left missing by an interrupted upload.
 * Returns ['id' => int|null, 'url' => string] or throws when ambiguous or broken.
 *
 * @return array{id: int|null, url?: string}
 */
function pmir_find_media(mixed $post_urn, mixed $image_urn, ?int $position = null, ?string $alt = null): array
{
    global $wpdb;
    if (!is_string($post_urn) || preg_match(PMIR_POST_URN, $post_urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    if (!is_string($image_urn) || preg_match(PMIR_IMAGE_URN, $image_urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn image identity', 'post-mirror'));
    }
    $ids = array_values(array_unique(array_map('intval', pmir_db_col($wpdb->prepare(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
         JOIN {$wpdb->postmeta} m1 ON m1.post_id=p.ID
           AND m1.meta_key='_linkedin_mirror_image_source' AND m1.meta_value=%s
         JOIN {$wpdb->postmeta} m2 ON m2.post_id=p.ID
           AND m2.meta_key='_linkedin_mirror_post_source' AND m2.meta_value=%s
         WHERE p.post_type='attachment' AND p.post_status='inherit'
         ORDER BY p.ID",
        $image_urn,
        $post_urn,
    )))));
    $title_prefix = 'linkedin-' . str_replace(':', '-', $post_urn) . '-';
    $title_suffix = '-' . substr(hash('sha256', $image_urn), 0, 12);
    if ($position !== null && $position > 0) {
        $title_ids = pmir_db_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type='attachment' AND post_status='inherit' AND post_title=%s
             ORDER BY ID",
            pmir_media_title($post_urn, $image_urn, $position),
        ));
    } else {
        $title_ids = pmir_db_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type='attachment' AND post_status='inherit' AND post_title LIKE %s
             ORDER BY ID",
            $wpdb->esc_like($title_prefix) . '%' . $wpdb->esc_like($title_suffix),
        ));
        $pattern = '/^' . preg_quote($title_prefix, '/') . '[1-9][0-9]*' . preg_quote($title_suffix, '/') . '$/D';
        $title_ids = array_values(array_filter($title_ids, static function (string $id) use ($pattern): bool {
            return preg_match($pattern, (string) get_post_field('post_title', (int) $id)) === 1;
        }));
    }
    $ids = array_values(array_unique(array_merge($ids, array_map('intval', $title_ids))));
    if (count($ids) > 1) {
        throw new InvalidArgumentException(__('Multiple WordPress attachments match this LinkedIn image', 'post-mirror'));
    }
    if ($ids === []) {
        return ['id' => null];
    }
    $id = (int) $ids[0];
    pmir_repair_media($id, $post_urn, $image_urn, $alt);
    $file = get_attached_file($id);
    if (!is_string($file) || pmir_is_falsy($file) || !is_readable($file) || !wp_attachment_is_image($id)) {
        throw new InvalidArgumentException(__('Existing LinkedIn attachment does not have a readable local image', 'post-mirror'));
    }
    return ['id' => $id, 'url' => (string) wp_get_attachment_url($id)];
}

/** Fill in attachment metadata left missing by an interrupted media upload. */
function pmir_repair_media(int $id, string $post_urn, string $image_urn, ?string $alt = null): void
{
    if (get_post_meta($id, '_linkedin_mirror_image_source', true) !== $image_urn) {
        update_post_meta($id, '_linkedin_mirror_image_source', wp_slash($image_urn));
    }
    if (get_post_meta($id, '_linkedin_mirror_post_source', true) !== $post_urn) {
        update_post_meta($id, '_linkedin_mirror_post_source', wp_slash($post_urn));
    }
    pmir_repair_media_file($id);
    if ($alt !== null && $alt !== '' && (string) get_post_meta($id, '_wp_attachment_image_alt', true) === '') {
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt));
    }
}

/** Derive an attachment's stored file path from its GUID when the upload was interrupted. */
function pmir_repair_media_file(int $id): void
{
    if ((string) get_post_meta($id, '_wp_attached_file', true) !== '') {
        return;
    }
    $guid = (string) get_post_field('guid', $id);
    $uploads = wp_get_upload_dir();
    $baseurl = rtrim($uploads['baseurl'], '/') . '/';
    $basedir = rtrim($uploads['basedir'], '/');
    if (strpos($guid, $baseurl) !== 0) {
        return;
    }
    $relative = ltrim(substr($guid, strlen($baseurl)), '/');
    if ($relative !== '' && is_readable($basedir . '/' . $relative)) {
        update_post_meta($id, '_wp_attached_file', wp_slash($relative));
    }
}

function pmir_import_image(stdClass $image, ?float $deadline = null): int
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $source = ['_linkedin_mirror_image_source' => $image->urn, '_linkedin_mirror_post_source' => $image->post_urn];
    $existing = pmir_find_media(
        (string) $image->post_urn,
        (string) $image->urn,
        (int) $image->position,
        (string) ($image->alt ?? ''),
    );
    if ($existing['id'] !== null && $existing['id'] !== 0) {
        $id = (int) $existing['id'];
        // A killed request can leave the file saved but its sizes unfinished.
        wp_update_image_subsizes($id);
        return $id;
    }
    if (!pmir_valid_download_url($image->url)) {
        throw new RuntimeException(__('Image URL is outside the permitted LinkedIn hosts', 'post-mirror'));
    }
    $timeout = (float) PMIR_IMAGE_TIMEOUT;
    if ($deadline !== null) {
        $timeout = min($timeout, max(0.001, $deadline - microtime(true)));
    }
    $limited = $timeout < (float) PMIR_IMAGE_TIMEOUT;
    $path = wp_tempnam('pmir');
    try {
        $response = wp_safe_remote_get((string) $image->url, [
            'timeout' => $timeout, 'redirection' => 0, 'stream' => true, 'filename' => $path,
            'limit_response_size' => PMIR_IMAGE_LIMIT + 1,
        ]);
        if (is_wp_error($response)) {
            if ($limited && pmir_is_timeout_error($response)) {
                throw new PmirImageTimeLimitException(__('Image download ran out of time for this round', 'post-mirror'));
            }
            throw new RuntimeException(sprintf(
                /* translators: %s: HTTP error message. */
                __('Image download failed: %s', 'post-mirror'),
                $response->get_error_message(),
            ));
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException(sprintf(
                /* translators: %d: HTTP status code. */
                __('Image download returned status %d', 'post-mirror'),
                wp_remote_retrieve_response_code($response),
            ));
        }
        clearstatcache(true, $path);
        if (filesize($path) > PMIR_IMAGE_LIMIT) {
            throw new RuntimeException(__('Image is larger than the download limit', 'post-mirror'));
        }
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];
        $extension = $extensions[(string) wp_get_image_mime($path)] ?? null;
        if ($extension === null) {
            throw new RuntimeException(__('Unsupported image format', 'post-mirror'));
        }
        $title = pmir_media_title((string) $image->post_urn, (string) $image->urn, (int) $image->position);
        $id = media_handle_sideload(['name' => "$title.$extension", 'tmp_name' => $path], 0, null, [
            'post_title' => $title, 'meta_input' => $source,
        ]);
        if (is_wp_error($id)) {
            throw new RuntimeException(sprintf(
                /* translators: %s: WordPress media error message. */
                __('Media upload failed: %s', 'post-mirror'),
                $id->get_error_message(),
            ));
        }
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $image->alt));
        return (int) $id;
    } finally {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
    }
}
