<?php

/**
 * Create the WordPress post from a stored job.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

function pmir_create_post($job)
{
    global $wpdb;
    $existing = pmir_find('post', ['_linkedin_mirror_source' => $job->urn]);
    if ($existing && (get_post_status($existing) !== 'draft' || get_post_meta($existing, '_linkedin_mirror_complete', true) === '1')) {
        return $existing;
    }
    $raw = json_decode((string) $job->payload, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new PmirPermanentImportException('stored payload is not valid JSON: ' . json_last_error_msg()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($raw === null) {
        throw new PmirPermanentImportException('stored LinkedIn post payload is empty');
    }
    $organization = (string) get_option('pmir_organization');
    try {
        $post = pmir_parse_post($raw, $organization);
    } catch (InvalidArgumentException $e) {
        throw new PmirPermanentImportException($e->getMessage()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($post === null) {
        throw new PmirPermanentImportException(pmir_skip_reason($raw, $organization)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s ORDER BY position",
        $job->urn,
    ));
    if (count($post['images']) !== count($rows)) {
        throw new RuntimeException('Imported images are incomplete or out of order');
    }
    $images = [];
    $attachments = [];
    foreach ($rows as $index => $row) {
        $url = wp_get_attachment_url((int) $row->attachment_id);
        if (!$url) {
            throw new RuntimeException("Attachment {$row->attachment_id} is missing"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
        $ref = $post['images'][$index];
        if ($ref['urn'] !== (string) $row->urn) {
            throw new RuntimeException('Imported images are incomplete or out of order');
        }
        $alt = $ref['alt'] !== '' ? $ref['alt'] : (string) $row->alt;
        $images[] = ['urn' => $ref['urn'], 'alt' => $alt];
        $attachments[] = ['urn' => $ref['urn'], 'id' => (int) $row->attachment_id, 'url' => $url];
    }
    $post['images'] = $images;
    $link_map = [];
    $link_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT url, destination, label FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s ORDER BY position",
        $job->urn,
    ));
    foreach ($link_rows as $row) {
        $link_map[(string) $row->url] = [(string) $row->destination, (string) $row->label];
    }
    $resolver = static function ($url) use ($link_map) {
        if (isset($link_map[$url])) {
            return $link_map[$url];
        }
        return [pmir_clean_url($url), $url];
    };
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    [$title, $content, $featured] = pmir_render_post($post, $attachments, $resolver, $omit_trailing_people);
    $date = gmdate('Y-m-d H:i:s', intdiv((int) $job->published_ms, 1000));
    $author = (int) get_option('pmir_author', 0);
    if ($author <= 0 || !get_userdata($author)) {
        throw new RuntimeException('Post Mirror is not set up: set an existing post author in Settings > Post Mirror before importing.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    $data = [
        'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $author,
        'post_title' => $title, 'post_content' => $content,
        'post_date_gmt' => $date, 'post_date' => get_date_from_gmt($date),
        'meta_input' => ['_linkedin_mirror_source' => $job->urn],
    ];
    if ($existing) {
        $data['ID'] = $existing;
    }
    $id = wp_insert_post(wp_slash($data), true);
    if (is_wp_error($id)) {
        throw new RuntimeException('Post creation failed: ' . $id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($featured) {
        set_post_thumbnail($id, $featured);
    } else {
        delete_post_thumbnail($id);
    }
    $category = (int) get_option('pmir_category', 0);
    if ($category > 0 && term_exists($category, 'category')) {
        $set = wp_set_post_categories($id, [$category]);
        if (is_wp_error($set)) {
            throw new RuntimeException('Could not set the post category: ' . $set->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
    }
    $tag = (int) get_option('pmir_tag', 0);
    if ($tag > 0 && term_exists($tag, 'post_tag')) {
        $set = wp_set_object_terms($id, [$tag], 'post_tag', false);
        if (is_wp_error($set)) {
            throw new RuntimeException('Could not set the post tag: ' . $set->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
    }
    // Finished and Pending Review in one update, so an unfinished draft is recognisable.
    $done = wp_update_post(['ID' => $id, 'post_status' => 'pending', 'meta_input' => ['_linkedin_mirror_complete' => '1']], true);
    if (is_wp_error($done)) {
        throw new RuntimeException('Could not finish the post: ' . $done->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    return (int) $id;
}
