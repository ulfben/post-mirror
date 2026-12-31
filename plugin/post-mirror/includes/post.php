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
 * Find the WordPress post that already holds a LinkedIn source, by source
 * metadata, or an interrupted draft by its placeholder slug and configured
 * author when no post carries the metadata.
 * Returns ['id' => int|null, 'complete' => bool] or throws when ambiguous.
 *
 * @return array{id: int|null, complete: bool}
 */
function pmir_find_post(string $urn): array
{
    if (preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    $ids = pmir_find_post_ids($urn);
    if (count($ids) > 1) {
        throw new InvalidArgumentException(__('Multiple WordPress posts match this LinkedIn source', 'post-mirror'));
    }
    if ($ids === []) {
        return ['id' => null, 'complete' => false];
    }
    $id = (int) $ids[0];
    return ['id' => $id, 'complete' => pmir_post_is_complete($id, $urn)];
}

/**
 * Source metadata identifies an import. When no post has it, accept only a
 * draft by the configured author carrying the reserved placeholder slug, as
 * left behind by an interrupted request.
 *
 * @return list<string>
 */
function pmir_find_post_ids(string $urn): array
{
    global $wpdb;
    $ids = pmir_db_col(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
         JOIN {$wpdb->postmeta} m ON m.post_id=p.ID
           AND m.meta_key='_linkedin_mirror_source' AND m.meta_value=%s
         WHERE p.post_type='post' AND p.post_status NOT IN ('trash','auto-draft')
         ORDER BY p.ID LIMIT 2",
        [$urn],
    );
    if ($ids !== []) {
        return $ids;
    }
    $author = (int) get_option('pmir_author', 0);
    if ($author <= 0) {
        return [];
    }
    return pmir_db_col(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_type='post' AND post_status='draft' AND post_author=%d AND post_name=%s
         ORDER BY ID LIMIT 2",
        [$author, pmir_pending_slug($urn)],
    );
}

function pmir_post_is_complete(int $id, string $urn): bool
{
    if (get_post_status($id) !== 'draft') {
        return true;
    }
    // Only a draft this importer can prove it started may still be
    // unfinished: the reserved placeholder slug, or source metadata
    // without the completion mark. Anything else is finished.
    $name = get_post_field('post_name', $id);
    $owned = $name === pmir_pending_slug($urn)
        || (get_post_meta($id, '_linkedin_mirror_source', true) === $urn
            && get_post_meta($id, '_linkedin_mirror_complete', true) !== '1');
    return !$owned;
}

/**
 * Save or finish the draft for one LinkedIn post from its rendered pieces.
 * An unfinished draft this importer can prove it started is reused, new drafts
 * get the reserved placeholder slug, and completion clears the slug and marks
 * the post Pending Review.
 */
function pmir_save_post(
    string $urn,
    string $title,
    string $content,
    string $date_gmt,
    int $featured,
    int $author,
    int $category,
    int $tag,
    ?int $existing = null,
): int {
    if (preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    if ($existing === null) {
        $found = pmir_find_post($urn);
        if ($found['id'] !== null && $found['complete']) {
            return (int) $found['id'];
        }
        $existing = $found['id'] ?? 0;
    }
    pmir_save_validate($author, $category, $tag, $featured);
    $data = [
        'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $author,
        'post_title' => $title, 'post_content' => $content,
        'post_date_gmt' => $date_gmt, 'post_date' => get_date_from_gmt($date_gmt),
        'post_name' => pmir_pending_slug($urn),
        'meta_input' => ['_linkedin_mirror_source' => $urn],
    ];
    if ($existing > 0) {
        // Keep the existing row; its placeholder (or, from an older version,
        // its final slug) is cleared when the draft is marked complete.
        $data['ID'] = $existing;
        unset($data['post_name']);
    }
    // The block editor treats identical publication and modification dates as
    // an unset ("Immediately") publication date for a draft.
    $stamp_modified = static function (mixed $post_data, mixed $postarr) use ($urn): mixed {
        return pmir_stamp_draft_modified($post_data, $postarr, $urn);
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
    pmir_save_apply_terms($id, $category, $tag);
    pmir_save_featured_image($id, $featured);
    pmir_complete_draft($id);
    return (int) $id;
}

function pmir_save_validate(int $author, int $category, int $tag, int $featured): void
{
    if ($author <= 0 || get_userdata($author) === false) {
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
}

function pmir_stamp_draft_modified(mixed $post_data, mixed $postarr, string $urn): mixed
{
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
}

function pmir_save_apply_terms(int $id, int $category, int $tag): void
{
    if ($category !== 0) {
        pmir_save_set_term(
            $id,
            $category,
            'category',
            /* translators: %s: WordPress error message. */
            __('Could not set the post category: %s', 'post-mirror'),
        );
    }
    if ($tag !== 0) {
        pmir_save_set_term(
            $id,
            $tag,
            'post_tag',
            /* translators: %s: WordPress error message. */
            __('Could not set the post tag: %s', 'post-mirror'),
        );
    }
}

function pmir_save_set_term(int $id, int $term, string $taxonomy, string $message): void
{
    $set = wp_set_post_terms($id, [$term], $taxonomy);
    if (is_wp_error($set)) {
        throw new RuntimeException(sprintf(
            $message,
            $set->get_error_message(),
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
}

function pmir_save_featured_image(int $id, int $featured): void
{
    if ($featured !== 0) {
        set_post_thumbnail($id, $featured);
    } else {
        delete_post_thumbnail($id);
    }
    if ((int) get_post_thumbnail_id($id) !== $featured) {
        throw new RuntimeException(__('Could not set the post featured image', 'post-mirror'));
    }
}

function pmir_complete_draft(int $id): void
{
    // Clear the placeholder, mark the import finished and move it to Pending
    // Review in the same update. An empty slug lets WordPress generate the
    // permalink from the final title when the post is published.
    $done = wp_update_post(wp_slash([
        'ID' => $id,
        'post_status' => 'pending',
        'post_name' => '',
        'meta_input' => ['_linkedin_mirror_complete' => '1'],
    ]), true);
    if (is_wp_error($done) || get_post_meta($id, '_linkedin_mirror_complete', true) !== '1') {
        throw new RuntimeException(__('Could not mark the LinkedIn draft complete', 'post-mirror'));
    }
}

function pmir_create_post(stdClass $job, ?int $existing = null): int
{
    $urn = (string) $job->urn;
    if ($existing === null) {
        $found = pmir_find_post($urn);
        if ($found['id'] !== null && $found['complete']) {
            return (int) $found['id'];
        }
        $existing = $found['id'] ?? 0;
    }
    $raw = pmir_decode_job_payload($job->payload);
    $post = pmir_parse_job_post($raw);
    [$post, $attachments] = pmir_job_images($urn, $post);
    $resolver = pmir_job_resolver(pmir_job_link_map($urn));
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    [$title, $content, $featured] = pmir_render_post($post, $attachments, $resolver, $omit_trailing_people);
    $date = gmdate('Y-m-d H:i:s', intdiv((int) $job->published_ms, 1000));
    [$author, $category, $tag] = pmir_post_options();
    return pmir_save_post($urn, $title, $content, $date, (int) $featured, $author, $category, $tag, $existing);
}

function pmir_decode_job_payload(mixed $payload): mixed
{
    $raw = json_decode((string) $payload, true);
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
    return $raw;
}

function pmir_parse_job_post(mixed $raw): PmirParsedPost
{
    $organization = (string) get_option('pmir_organization');
    try {
        $post = pmir_parse_post($raw, $organization);
    } catch (InvalidArgumentException $e) {
        throw new PmirPermanentImportException($e->getMessage()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    if ($post === null) {
        throw new PmirPermanentImportException(pmir_skip_reason($raw, $organization)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
    }
    return $post;
}

/**
 * @return array{0: PmirParsedPost, 1: list<array{urn: string, id: int, url: string}>}
 */
function pmir_job_images(string $urn, PmirParsedPost $post): array
{
    global $wpdb;
    $rows = pmir_db_results(
        "SELECT * FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s ORDER BY position",
        [$urn],
    );
    if (count($post->images) !== count($rows)) {
        throw new RuntimeException(__('Imported images are incomplete or out of order', 'post-mirror'));
    }
    $images = [];
    $attachments = [];
    foreach ($rows as $index => $row) {
        $url = wp_get_attachment_url((int) $row->attachment_id);
        if (!is_string($url) || $url === '') {
            throw new RuntimeException(sprintf(
                /* translators: %d: attachment ID. */
                __('Attachment %d is missing', 'post-mirror'),
                (int) $row->attachment_id,
            )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; stored for the admin page, which escapes it.
        }
        $ref = $post->images[$index];
        if ($ref['urn'] !== (string) $row->urn) {
            throw new RuntimeException(__('Imported images are incomplete or out of order', 'post-mirror'));
        }
        $alt = $ref['alt'] !== '' ? $ref['alt'] : (string) $row->alt;
        $images[] = ['urn' => $ref['urn'], 'alt' => $alt];
        $attachments[] = ['urn' => $ref['urn'], 'id' => (int) $row->attachment_id, 'url' => $url];
    }
    return [new PmirParsedPost($post->urn, $post->commentary, $post->published_ms, $post->is_reshare, $images), $attachments];
}

/** @return array<string, array{0: string, 1: string}> */
function pmir_job_link_map(string $urn): array
{
    global $wpdb;
    $link_map = [];
    $link_rows = pmir_db_results(
        "SELECT url, destination, label FROM {$wpdb->prefix}pmir_links WHERE post_urn = %s ORDER BY position",
        [$urn],
    );
    foreach ($link_rows as $row) {
        $link_map[(string) $row->url] = [(string) $row->destination, (string) $row->label];
    }
    return $link_map;
}

/**
 * @param array<string, array{0: string, 1: string}> $link_map
 * @return callable(string): array{0: string, 1: string}
 */
function pmir_job_resolver(array $link_map): callable
{
    return static function (string $url) use ($link_map): array {
        if (isset($link_map[$url])) {
            return $link_map[$url];
        }
        return [pmir_clean_url($url), $url];
    };
}

/** @return array{0: int, 1: int, 2: int} */
function pmir_post_options(): array
{
    return [
        (int) get_option('pmir_author', 0),
        (int) get_option('pmir_category', 0),
        (int) get_option('pmir_tag', 0),
    ];
}
