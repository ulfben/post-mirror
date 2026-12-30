<?php

/**
 * Render a parsed LinkedIn post as Gutenberg blocks.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text, stored for the admin page, which escapes them.

function pmir_linkedin_post_url(string $urn): string
{
    return 'https://www.linkedin.com/feed/update/' . $urn . '/';
}

function pmir_reshare_note(string $urn): string
{
    return 'Reshare: see <a href="' . pmir_linkedin_post_url($urn) . '">the shared post on LinkedIn</a>. '
        . 'Remove this line and "Reshare:" in the title before publishing.';
}

/**
 * Serialize one block with the newlines the plugin has always written around its HTML.
 *
 * @param array<string, mixed> $attrs
 */
function pmir_serialize_block(string $name, array $attrs, string $inner): string
{
    $content = $inner === '' ? '' : "\n" . $inner . "\n";
    return serialize_block([
        'blockName' => $name,
        'attrs' => $attrs,
        'innerBlocks' => [],
        'innerHTML' => $content,
        'innerContent' => [$content],
    ]);
}

function pmir_paragraph_block(string $html): string
{
    return pmir_serialize_block('paragraph', [], '<p>' . $html . '</p>');
}

/**
 * Convert a YouTube URL to the canonical watch URL, or null when it is not a
 * supported YouTube video address.
 */
function pmir_youtube_video_url(mixed $value): ?string
{
    $parts = wp_parse_url((string) $value);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass'])
        || array_key_exists('port', $parts)) {
        return null;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '') {
        return null;
    }
    $params = [];
    parse_str((string) ($parts['query'] ?? ''), $params);
    $path = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
    $video = pmir_youtube_video_id($host, $path, $params);
    if (!is_string($video) || preg_match('~^[A-Za-z0-9_-]{11}$~D', $video) !== 1) {
        return null;
    }
    return 'https://www.youtube.com/watch?' . build_query(pmir_youtube_playback_params($video, $params));
}

/**
 * @param list<string> $path
 * @param array<int|string, array<mixed>|string> $params
 */
function pmir_youtube_video_id(string $host, array $path, array $params): mixed
{
    $video = null;
    if ($host === 'youtu.be' && count($path) === 1) {
        $video = $path[0];
    } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
        if ($path === ['watch'] || (count($path) === 2 && in_array($path[0], ['shorts', 'live', 'embed'], true))) {
            $video = $path === ['watch'] ? ($params['v'] ?? null) : $path[1];
        }
    }
    return $video;
}

/**
 * @param array<int|string, array<mixed>|string> $params
 * @return array<string, mixed>
 */
function pmir_youtube_playback_params(string $video, array $params): array
{
    $playback = ['v' => $video];
    foreach ($params as $key => $value) {
        if (in_array($key, ['t', 'start', 'end', 'list', 'index'], true)) {
            $playback[$key] = $value;
        }
    }
    return $playback;
}

function pmir_youtube_embed_block(string $url): string
{
    $aspect = 'wp-embed-aspect-16-9 wp-has-aspect-ratio';
    $attrs = [
        'url' => $url,
        'type' => 'video',
        'providerNameSlug' => 'youtube',
        'responsive' => true,
        'className' => $aspect,
    ];
    $inner = '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube ' . $aspect . '">'
        . '<div class="wp-block-embed__wrapper">' . "\n"
        . pmir_html_inline($url) . "\n"
        . '</div></figure>';
    return pmir_serialize_block('embed', $attrs, $inner);
}

function pmir_boundary_trim(mixed $value): string
{
    $value = (string) preg_replace('~(*UCP)^(?:\s|<br\s*/?>)+~i', '', (string) $value);
    return (string) preg_replace('~(*UCP)(?:\s|<br\s*/?>)+$~i', '', $value);
}

/** The end of a link that is at the end of a line, or null when it is inline. */
function pmir_line_end_at(string $html, int $offset): ?int
{
    if (preg_match('~(*UCP)\s*(?:[.,!?;:]\s*)?(?=<br\s*/?>|$)~', $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1
        && $match[0][1] === $offset) {
        return $offset + strlen($match[0][0]);
    }
    return null;
}

/**
 * Build a paragraph's blocks, lifting line-end YouTube links into embed blocks.
 *
 * @param list<string|array{text: string, urn: string}> $tokens
 * @return list<string>
 */
function pmir_paragraph_blocks(array $tokens, callable $resolver): array
{
    $anchor_specs = [];
    $html = pmir_render_tokens($tokens, $resolver, $anchor_specs);
    $anchors = pmir_paragraph_anchors($html, $anchor_specs ?? []);
    $blocks = [];
    $embedded = [];
    $inline = [];
    $cursor = 0;
    foreach ($anchors as $anchor) {
        $url = $anchor['url'];
        $trailing_end = pmir_line_end_at($html, $anchor['end']);
        if ($trailing_end === null) {
            $inline[] = $url;
            continue;
        }
        $text = pmir_boundary_trim(substr($html, $cursor, $anchor['start'] - $cursor));
        if ($text !== '') {
            $blocks[] = pmir_paragraph_block($text);
        }
        if (!isset($embedded[$url])) {
            $blocks[] = pmir_youtube_embed_block($url);
            $embedded[$url] = true;
        }
        $cursor = $trailing_end;
    }
    return array_merge($blocks, pmir_paragraph_tail_blocks($html, $cursor, $inline, $embedded));
}

/**
 * @param list<array{markup: string, href: string}> $anchor_specs
 * @return list<array{url: string, start: int, end: int}>
 */
function pmir_paragraph_anchors(string $html, array $anchor_specs): array
{
    $anchors = [];
    $position = 0;
    foreach ($anchor_specs as $spec) {
        $start = strpos($html, $spec['markup'], $position);
        if ($start === false) {
            continue;
        }
        $end = $start + strlen($spec['markup']);
        $position = $end;
        $url = pmir_youtube_video_url($spec['href']);
        if ($url === null || $url === '' || $url === '0') {
            continue;
        }
        $anchors[] = ['url' => $url, 'start' => $start, 'end' => $end];
    }
    return $anchors;
}

/**
 * @param list<string> $inline
 * @param array<string, true> $embedded
 * @return list<string>
 */
function pmir_paragraph_tail_blocks(string $html, int $cursor, array $inline, array $embedded): array
{
    $blocks = [];
    if ($cursor !== 0) {
        $remaining = pmir_boundary_trim(substr($html, $cursor));
        if ($remaining !== '') {
            $blocks[] = pmir_paragraph_block($remaining);
        }
    } else {
        $blocks[] = pmir_paragraph_block($html);
    }
    $seen_inline = [];
    foreach ($inline as $url) {
        if (isset($seen_inline[$url]) || isset($embedded[$url])) {
            continue;
        }
        $seen_inline[$url] = true;
        $blocks[] = pmir_youtube_embed_block($url);
    }
    return $blocks;
}

/**
 * @param array<string, mixed> $attachment
 */
function pmir_image_block(array $attachment, mixed $alt): string
{
    $id = (int) ($attachment['id'] ?? 0);
    $raw_url = (string) ($attachment['url'] ?? '');
    if ($id <= 0 || preg_match('~^https?://[^\s]+\z~iu', $raw_url) !== 1) {
        throw new RuntimeException(__('Invalid WordPress media response', 'post-mirror'));
    }
    $url = pmir_html_url($raw_url);
    $inner = '<figure class="wp-block-image size-full"><a href="' . $url . '"><img src="' . $url . '" '
        . 'alt="' . pmir_html_inline($alt) . '" class="wp-image-' . $id . '"/></a></figure>';
    return pmir_serialize_block('image', [
        'id' => $id,
        'sizeSlug' => 'full',
        'linkDestination' => 'media',
    ], $inner);
}

/**
 * Find the links on one line, applying the Python punctuation rules.
 *
 * @return list<array{url: string, start: int, end: int, trailing: string}>
 */
function pmir_line_links(string $line): array
{
    $pattern = pmir_url_pattern();
    $links = [];
    $count = preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE);
    if ($count === false) {
        return $links;
    }
    foreach ($matches[0] as $match) {
        $start = $match[1];
        if (!pmir_link_has_valid_prefix($line, $start)) {
            continue;
        }
        $trimmed = pmir_trim_link_punctuation($match[0]);
        if ($trimmed['url'] === '') {
            continue;
        }
        $links[] = [
            'url' => $trimmed['url'],
            'start' => $start,
            'end' => $start + strlen($match[0]),
            'trailing' => $trimmed['trailing'],
        ];
    }
    return $links;
}

function pmir_link_has_valid_prefix(string $line, int $start): bool
{
    if ($start <= 0) {
        return true;
    }
    $previous = mb_substr(substr($line, 0, $start), -1, 1, 'UTF-8');
    return $previous !== '_' && $previous !== '@' && preg_match('~^[\p{L}\p{N}]$~u', $previous) !== 1;
}

/** @return array{url: string, trailing: string} */
function pmir_trim_link_punctuation(string $url): array
{
    $trailing = '';
    while ($url !== '') {
        $last = mb_substr($url, -1, 1, 'UTF-8');
        $unbalanced = $last === ')' && substr_count($url, ')') > substr_count($url, '(');
        if (in_array($last, ['.', ',', '!', '?', ';', ':'], true) || $unbalanced) {
            $trailing = $last . $trailing;
            $url = mb_substr($url, 0, -1, 'UTF-8');
            continue;
        }
        break;
    }
    return ['url' => $url, 'trailing' => $trailing];
}

/**
 * Turn one line into HTML links, applying the Python punctuation rules.
 *
 * @param list<array{markup: string, href: string}>|null $anchors
 */
function pmir_linkify(string $line, callable $resolver, ?array &$anchors = null): string
{
    $parts = [];
    $cursor = 0;
    foreach (pmir_line_links($line) as $link) {
        $url = $link['url'];
        $parts[] = pmir_html_inline(substr($line, $cursor, $link['start'] - $cursor));
        $resolved = call_user_func($resolver, $url);
        if (is_array($resolved) && count($resolved) >= 2) {
            $destination = (string) $resolved[0];
            $label = (string) $resolved[1];
        } elseif (is_string($resolved)) {
            $destination = $resolved;
            $label = $url;
        } else {
            $destination = $url;
            $label = $url;
        }
        $anchor = '<a href="' . pmir_html_url($destination) . '">' . pmir_html_inline($label) . '</a>';
        if ($anchors !== null) {
            $anchors[] = ['markup' => $anchor, 'href' => $destination];
        }
        $parts[] = $anchor . pmir_html_inline($link['trailing']);
        $cursor = $link['end'];
    }
    $parts[] = pmir_html_inline(substr($line, $cursor));
    return implode('', $parts);
}

/**
 * @param list<string|array{text: string, urn: string}> $tokens
 * @param list<array{markup: string, href: string}>|null $anchors
 */
function pmir_render_tokens(array $tokens, callable $resolver, ?array &$anchors = null): string
{
    if ($anchors === null) {
        $anchors = [];
    }
    $lines = pmir_token_lines($tokens);
    $html_lines = [];
    foreach ($lines as $line) {
        $parts = [];
        foreach ($line as $segment) {
            if ($segment[0] === 'text') {
                $parts[] = pmir_linkify($segment[1], $resolver, $anchors);
            } else {
                $parts[] = pmir_render_plain_segment($segment);
            }
        }
        $html_lines[] = implode('', $parts);
    }
    return implode('<br />', $html_lines);
}

/**
 * @param list<string|array{text: string, urn: string}> $tokens
 * @return list<list<array{0: string, 1: string, 2?: string}>>
 */
function pmir_token_lines(array $tokens): array
{
    $lines = [[]];
    foreach ($tokens as $token) {
        if (is_string($token)) {
            $lines = pmir_append_text_lines($lines, $token);
        } elseif (preg_match('~^urn:li:organization:([0-9]+)$~D', $token['urn'], $match) === 1) {
            $lines[count($lines) - 1][] = ['organization', $token['text'], $match[1]];
        } else {
            $lines[count($lines) - 1][] = ['plain', $token['text']];
        }
    }
    return $lines;
}

/**
 * @param list<list<array{0: string, 1: string, 2?: string}>> $lines
 * @return list<list<array{0: string, 1: string, 2?: string}>>
 */
function pmir_append_text_lines(array $lines, string $text): array
{
    $parts = explode("\n", $text);
    $last = count($parts) - 1;
    foreach ($parts as $index => $part) {
        if ($part !== '') {
            $lines[count($lines) - 1][] = ['text', $part];
        }
        if ($index < $last) {
            $lines[] = [];
        }
    }
    return $lines;
}

/** @param array{0: string, 1: string, 2?: string} $segment */
function pmir_render_plain_segment(array $segment): string
{
    if ($segment[0] === 'organization') {
        return '<a href="https://www.linkedin.com/company/' . ($segment[2] ?? '') . '/">'
            . pmir_html_inline($segment[1]) . '</a>';
    }
    return pmir_html_inline($segment[1]);
}

/**
 * @return array{0: string, 1: string}
 */
function pmir_default_link_resolver(string $url): array
{
    if (function_exists('pmir_clean_url')) {
        return [pmir_clean_url($url), $url];
    }
    return [$url, $url];
}

/**
 * @param list<string> $paragraphs
 */
function pmir_post_title(array $paragraphs, string $prefix = ''): string
{
    $title = pmir_post_title_base($paragraphs);
    return $prefix . pmir_truncate_title($title, 100 - mb_strlen($prefix, 'UTF-8'));
}

/** @param list<string> $paragraphs */
function pmir_post_title_base(array $paragraphs): string
{
    if ($paragraphs === []) {
        return 'LinkedIn post';
    }
    $plain = pmir_parse_little($paragraphs[0]);
    $lines = [];
    foreach (explode("\n", $plain) as $line) {
        $line = pmir_trim($line);
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    if ($lines === []) {
        return 'LinkedIn post';
    }
    return pmir_title_from_lines($lines);
}

/** @param non-empty-list<string> $lines */
function pmir_title_from_lines(array $lines): string
{
    $title = $lines[0];
    $starts_with_url = preg_match(pmir_url_pattern(), $lines[1] ?? '', $match, PREG_OFFSET_CAPTURE) === 1
        && $match[0][1] === 0;
    $words = preg_split('~(*UCP)\s+~u', $title, -1, PREG_SPLIT_NO_EMPTY);
    $word_count = is_array($words) ? count($words) : 0;
    if ($word_count <= 3 && count($lines) > 1 && mb_strlen($lines[1], 'UTF-8') >= 20 && !$starts_with_url) {
        $title .= ' – ' . $lines[1];
    }
    return $title;
}

function pmir_truncate_title(string $title, int $limit): string
{
    if (mb_strlen($title, 'UTF-8') <= $limit) {
        return $title;
    }
    $short = mb_substr($title, 0, $limit, 'UTF-8');
    $space = strrpos($short, ' ');
    if ($space !== false) {
        $short = substr($short, 0, $space);
    }
    return pmir_rtrim($short) . '…';
}

/**
 * @param array{urn: string, commentary: string, published_ms: int|float, is_reshare?: mixed, images: list<array{urn: string, alt: string}>} $post
 * @param list<array{urn: string, id: int, url: string}> $attachments
 * @return array{0: string, 1: string, 2: int|null}
 */
function pmir_render_post(array $post, array $attachments, ?callable $resolver = null, bool $omit_trailing_people = true): array
{
    $image_urns = array_map(static fn($image) => $image['urn'], $post['images']);
    $attachment_urns = array_map(static fn($attachment) => $attachment['urn'], $attachments);
    if ($image_urns !== $attachment_urns) {
        throw new RuntimeException(__('Imported images are incomplete or out of order', 'post-mirror'));
    }
    [$paragraphs, $token_paragraphs] = pmir_split_commentary($post['commentary'], $omit_trailing_people);
    if ($resolver === null) {
        $resolver = 'pmir_default_link_resolver';
    }
    $blocks = [];
    $is_reshare = !pmir_is_falsy($post['is_reshare'] ?? null);
    if ($is_reshare) {
        $blocks[] = pmir_paragraph_block(pmir_reshare_note($post['urn']));
    }
    foreach ($token_paragraphs as $tokens) {
        foreach (pmir_paragraph_blocks($tokens, $resolver) as $block) {
            $blocks[] = $block;
        }
    }
    foreach ($attachments as $index => $attachment) {
        $blocks[] = pmir_image_block($attachment, $post['images'][$index]['alt'] ?? '');
    }
    $blocks[] = pmir_paragraph_block('<em><a href="' . pmir_linkedin_post_url($post['urn']) . '">'
        . 'Originally posted on LinkedIn</a></em>');
    $title = pmir_post_title($paragraphs, $is_reshare ? 'Reshare: ' : '');
    return [$title, implode("\n\n", $blocks), $attachments !== [] ? (int) $attachments[0]['id'] : null];
}
