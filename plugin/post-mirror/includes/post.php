<?php

/**
 * Create the WordPress post from a stored job.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text, stored for the admin page, which escapes them.

/**
 * Find the WordPress post that already holds a LinkedIn source, by metadata,
 * deterministic slug, or the older attribution paragraph.
 * Returns ['id' => int|null, 'complete' => bool] or throws when ambiguous.
 *
 * @return array{id: int|null, complete: bool}
 */
function pmir_find_post(mixed $urn, string $slug): array
{
    global $wpdb;
    if (!is_string($urn) || preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    $url = 'https://www.linkedin.com/feed/update/';
    $candidates = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_linkedin_mirror_source'
         WHERE p.post_type='post' AND p.post_status NOT IN ('trash','auto-draft')
           AND (m.meta_value=%s OR p.post_name=%s)
         ORDER BY p.ID LIMIT 2",
        $urn,
        $slug,
    ));
    if (!$candidates) {
        // Earlier imports may only carry the source link at the end of the text.
        $candidates = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type='post' AND p.post_status NOT IN ('trash','auto-draft')
               AND p.post_name<>%s
               AND (p.post_name=%s OR p.post_content LIKE %s OR p.post_content LIKE %s)
             ORDER BY p.ID",
            'test-' . $slug,
            $slug,
            '%' . $wpdb->esc_like($url . $urn . '/') . '%',
            '%' . $wpdb->esc_like($url . rawurlencode($urn) . '/') . '%',
        ));
    }
    $ids = [];
    foreach ($candidates as $candidate) {
        $post = get_post((int) $candidate);
        if ($post === null) {
            // It was deleted after the query found it.
            continue;
        }
        if ($post->post_name === $slug || get_post_meta($post->ID, '_linkedin_mirror_source', true) === $urn) {
            $ids[] = (int) $post->ID;
            continue;
        }
        // A reference to the source anywhere in another article is not an import marker.
        foreach (array_reverse(parse_blocks($post->post_content)) as $block) {
            if (pmir_is_falsy($block['blockName'] ?? null) && pmir_is_falsy(trim($block['innerHTML']))) {
                continue;
            }
            // Older importers placed the attribution immediately before their media.
            if (in_array($block['blockName'], ['core/image', 'core/gallery'], true)) {
                continue;
            }
            if ($block['blockName'] === 'core/paragraph'
                && trim(wp_strip_all_tags($block['innerHTML'])) === 'Originally posted on LinkedIn'
                && preg_match('/href=["\']([^"\']+)["\']/', $block['innerHTML'], $match) === 1
                && rawurldecode(html_entity_decode($match[1])) === $url . $urn . '/') {
                $ids[] = (int) $post->ID;
            }
            break;
        }
    }
    if (count($ids) > 1) {
        throw new InvalidArgumentException(__('Multiple WordPress posts match this LinkedIn source', 'post-mirror'));
    }
    if ($ids === []) {
        return ['id' => null, 'complete' => false];
    }
    $id = (int) $ids[0];
    $complete = true;
    if (get_post_status($id) === 'draft') {
        // Only a draft this importer can prove it started may still be
        // unfinished: the reserved placeholder slug, or source metadata
        // without the completion mark. Anything else is finished.
        $name = get_post_field('post_name', $id);
        $owned = $name === pmir_pending_slug($urn)
            || (get_post_meta($id, '_linkedin_mirror_source', true) === $urn
                && get_post_meta($id, '_linkedin_mirror_complete', true) !== '1');
        $complete = !$owned;
    }
    return ['id' => $id, 'complete' => $complete];
}

/**
 * Save or finish the draft for one LinkedIn post from its rendered pieces.
 * An unfinished draft this importer can prove it started is reused, new drafts
 * get the reserved placeholder slug, and completion clears the slug and marks
 * the post Pending Review.
 */
function pmir_save_post(
    mixed $urn,
    string $title,
    string $content,
    string $date_gmt,
    int $featured,
    int $author,
    int $category,
    int $tag,
): int {
    if (!is_string($urn) || preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    $found = pmir_find_post($urn, pmir_post_slug($urn));
    $existing = $found['id'];
    if (!pmir_is_falsy($existing) && $found['complete']) {
        return (int) $existing;
    }
    $author = (int) $author;
    $category = (int) $category;
    $tag = (int) $tag;
    $featured = (int) $featured;
    if ($author === 0 || get_userdata($author) === false) {
        throw new RuntimeException(__('Post Mirror is not set up: set an existing post author in Settings > Post Mirror before importing.', 'post-mirror'));
    }
    if ($category !== 0 && term_exists($category, 'category') === null) {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text exception message; not printed as HTML.
        throw new RuntimeException(sprintf(
            /* translators: %d: category term ID. */
            __('The configured category no longer exists (term %d)', 'post-mirror'),
            $category,
        ));
    }
    if ($tag !== 0 && term_exists($tag, 'post_tag') === null) {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text exception message; not printed as HTML.
        throw new RuntimeException(sprintf(
            /* translators: %d: tag term ID. */
            __('The configured tag no longer exists (term %d)', 'post-mirror'),
            $tag,
        ));
    }
    if ($featured !== 0 && !wp_attachment_is_image($featured)) {
        throw new RuntimeException(__('Invalid featured media ID', 'post-mirror'));
    }
    $data = [
        'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $author,
        'post_title' => $title, 'post_content' => $content,
        'post_date_gmt' => $date_gmt, 'post_date' => get_date_from_gmt($date_gmt),
        'post_name' => pmir_pending_slug($urn),
        'meta_input' => ['_linkedin_mirror_source' => $urn],
    ];
    if (!pmir_is_falsy($existing)) {
        // Keep the existing row; its placeholder (or, from an older version,
        // its final slug) is cleared when the draft is marked complete.
        $data['ID'] = (int) $existing;
        unset($data['post_name']);
    }
    // The block editor treats identical publication and modification dates as
    // an unset ("Immediately") publication date for a draft.
    $stamp_modified = static function (mixed $post_data, mixed $postarr) use ($urn): mixed {
        if (!is_array($post_data) || !is_array($postarr)) {
            return $post_data;
        }
        $meta = $postarr['meta_input'] ?? null;
        if (($post_data['post_type'] ?? '') === 'post' && ($post_data['post_status'] ?? '') === 'draft'
            && is_array($meta) && ($meta['_linkedin_mirror_source'] ?? null) === $urn) {
            $post_data['post_modified_gmt'] = current_time('mysql', true);
            $post_data['post_modified'] = get_date_from_gmt($post_data['post_modified_gmt']);
        }
        return $post_data;
    };
    add_filter('wp_insert_post_data', $stamp_modified, 10, 2);
    try {
        $id = wp_insert_post(wp_slash($data), true);
    } finally {
        remove_filter('wp_insert_post_data', $stamp_modified);
    }
    if (is_wp_error($id)) {
        throw new RuntimeException(sprintf(
            /* translators: %s: WordPress error message. */
            __('Post creation failed: %s', 'post-mirror'),
            $id->get_error_message(),
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($category !== 0) {
        $set = wp_set_post_terms($id, [$category], 'category');
        if (is_wp_error($set)) {
            throw new RuntimeException(sprintf(
                /* translators: %s: WordPress error message. */
                __('Could not set the post category: %s', 'post-mirror'),
                $set->get_error_message(),
            )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
    }
    if ($tag !== 0) {
        $set = wp_set_post_terms($id, [$tag], 'post_tag');
        if (is_wp_error($set)) {
            throw new RuntimeException(sprintf(
                /* translators: %s: WordPress error message. */
                __('Could not set the post tag: %s', 'post-mirror'),
                $set->get_error_message(),
            )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
    }
    if ($featured !== 0) {
        set_post_thumbnail($id, $featured);
    } else {
        delete_post_thumbnail($id);
    }
    if ((int) get_post_thumbnail_id($id) !== $featured) {
        throw new RuntimeException(__('Could not set the post featured image', 'post-mirror'));
    }
    // Clear the placeholder, mark the import finished and move it to Pending
    // Review in the same update. An empty slug lets WordPress generate the
    // permalink from the final title when the post is published.
    $done = wp_update_post(wp_slash([
        'ID' => (int) $id,
        'post_status' => 'pending',
        'post_name' => '',
        'meta_input' => ['_linkedin_mirror_complete' => '1'],
    ]), true);
    if (is_wp_error($done) || get_post_meta($id, '_linkedin_mirror_complete', true) !== '1') {
        throw new RuntimeException(__('Could not mark the LinkedIn draft complete', 'post-mirror'));
    }
    return (int) $id;
}

function pmir_create_post(stdClass $job): int
{
    global $wpdb;
    $urn = (string) $job->urn;
    $found = pmir_find_post($urn, pmir_post_slug($urn));
    if (!pmir_is_falsy($found['id']) && $found['complete']) {
        return (int) $found['id'];
    }
    $raw = json_decode((string) $job->payload, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new PmirPermanentImportException(sprintf(
            /* translators: %s: JSON error message. */
            __('stored payload is not valid JSON: %s', 'post-mirror'),
            json_last_error_msg(),
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($raw === null) {
        throw new PmirPermanentImportException(__('stored LinkedIn post payload is empty', 'post-mirror'));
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
        $urn,
    ));
    if (count($post['images']) !== count($rows)) {
        throw new RuntimeException(__('Imported images are incomplete or out of order', 'post-mirror'));
    }
    $images = [];
    $attachments = [];
    foreach ($rows as $index => $row) {
        $url = wp_get_attachment_url((int) $row->attachment_id);
        if (!is_string($url) || pmir_is_falsy($url)) {
            throw new RuntimeException(sprintf(
                /* translators: %d: attachment ID. */
                __('Attachment %d is missing', 'post-mirror'),
                (int) $row->attachment_id,
            )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
        $ref = $post['images'][$index];
        if ($ref['urn'] !== (string) $row->urn) {
            throw new RuntimeException(__('Imported images are incomplete or out of order', 'post-mirror'));
        }
        $alt = $ref['alt'] !== '' ? $ref['alt'] : (string) $row->alt;
        $images[] = ['urn' => $ref['urn'], 'alt' => $alt];
        $attachments[] = ['urn' => $ref['urn'], 'id' => (int) $row->attachment_id, 'url' => $url];
    }
    $post['images'] = $images;
    $link_map = [];
    $link_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT url, destination, label FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s ORDER BY position",
        $urn,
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
    if ($author <= 0 || get_userdata($author) === false) {
        throw new RuntimeException(__('Post Mirror is not set up: set an existing post author in Settings > Post Mirror before importing.', 'post-mirror')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    $category = (int) get_option('pmir_category', 0);
    if ($category > 0 && term_exists($category, 'category') === null) {
        throw new RuntimeException(sprintf(
            /* translators: %d: category term ID. */
            __('The configured category no longer exists (term %d)', 'post-mirror'),
            $category,
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    $tag = (int) get_option('pmir_tag', 0);
    if ($tag > 0 && term_exists($tag, 'post_tag') === null) {
        throw new RuntimeException(sprintf(
            /* translators: %d: tag term ID. */
            __('The configured tag no longer exists (term %d)', 'post-mirror'),
            $tag,
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    return pmir_save_post($urn, $title, $content, $date, (int) $featured, $author, $category, $tag);
}
