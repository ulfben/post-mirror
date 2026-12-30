<?php

/**
 * LinkedIn post validation and extraction, following the Python model rules.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text, stored as rejected reasons and escaped for display.

const PMIR_RESHARE_MIN_CHARS = 200;
const PMIR_SHORT_RESHARE_REASON = 'reshare with under 200 characters of its own text';
const PMIR_LEGACY_RESHARE_REASON = 'post became a reshare';

/** A stored job that can never succeed on retry. */
class PmirPermanentImportException extends RuntimeException {}

/**
 * Return a public organization post or reshare, or null when another author or
 * visibility makes it ineligible. Throws InvalidArgumentException for payloads
 * that cannot be parsed.
 *
 * @return array{urn: string, commentary: string, published_ms: int|float, is_reshare: bool, images: list<array{urn: string, alt: string}>}|null
 */
function pmir_parse_post(mixed $raw, mixed $organization): ?array
{
    if (!is_array($raw)) {
        throw new InvalidArgumentException(__('LinkedIn post must be an object', 'post-mirror'));
    }
    $urn = pmir_parse_post_urn($raw);
    if (($raw['author'] ?? null) !== $organization) {
        return null;
    }
    if (($raw['visibility'] ?? null) !== 'PUBLIC' || ($raw['lifecycleState'] ?? null) !== 'PUBLISHED') {
        return null;
    }
    $published = pmir_parse_post_published($raw);
    $commentary = pmir_parse_post_commentary($raw);
    $media = pmir_parse_post_media($raw);
    $images = pmir_parse_post_images($media);
    return [
        'urn' => $urn,
        'commentary' => $commentary,
        'published_ms' => $published,
        'is_reshare' => array_key_exists('reshareContext', $raw) && $raw['reshareContext'] !== null,
        'images' => $images,
    ];
}

/** @param array<mixed> $raw */
function pmir_parse_post_urn(array $raw): string
{
    $urn = $raw['id'] ?? '';
    if (!is_string($urn) || preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    return $urn;
}

/** @param array<mixed> $raw */
function pmir_parse_post_published(array $raw): int|float
{
    $published = $raw['publishedAt'] ?? null;
    if ((!is_int($published) && !is_float($published)) || (is_float($published) && !is_finite($published))) {
        throw new InvalidArgumentException(__('LinkedIn post is missing its publication date', 'post-mirror'));
    }
    $seconds = $published / 1000;
    if (!is_finite($seconds) || $seconds < -62135596800 || $seconds > 253402300799) {
        throw new InvalidArgumentException(__('Invalid LinkedIn publication date', 'post-mirror'));
    }
    return $published;
}

/** @param array<mixed> $raw */
function pmir_parse_post_commentary(array $raw): string
{
    $commentary = array_key_exists('commentary', $raw) ? $raw['commentary'] : '';
    if (!is_string($commentary)) {
        throw new InvalidArgumentException(__('LinkedIn commentary must be text', 'post-mirror'));
    }
    return $commentary;
}

/**
 * @param array<mixed> $raw
 * @return list<mixed>
 */
function pmir_parse_post_media(array $raw): array
{
    $content = array_key_exists('content', $raw) ? $raw['content'] : [];
    if (pmir_is_falsy($content)) {
        $content = [];
    }
    if (!is_array($content) || (array_is_list($content) && $content !== [])) {
        throw new InvalidArgumentException(__('Invalid LinkedIn content metadata', 'post-mirror'));
    }
    if (!array_key_exists('multiImage', $content)) {
        return [$content['media'] ?? null];
    }
    return pmir_parse_multi_image_media($content['multiImage']);
}

/** @return list<mixed> */
function pmir_parse_multi_image_media(mixed $multi): array
{
    if ($multi === null) {
        return [];
    }
    if (!is_array($multi) || (array_is_list($multi) && $multi !== [])) {
        throw new InvalidArgumentException(__('Invalid LinkedIn multi-image metadata', 'post-mirror'));
    }
    $raw_media = $multi['images'] ?? null;
    if ($raw_media === null) {
        return [];
    }
    if (!is_array($raw_media) || !array_is_list($raw_media)) {
        throw new InvalidArgumentException(__('LinkedIn image list must be an array', 'post-mirror'));
    }
    return $raw_media;
}

/**
 * @param list<mixed> $media
 * @return list<array{urn: string, alt: string}>
 */
function pmir_parse_post_images(array $media): array
{
    $images = [];
    foreach ($media as $item) {
        if ($item === null) {
            continue;
        }
        if (!is_array($item) || (array_is_list($item) && $item !== [])) {
            throw new InvalidArgumentException(__('Invalid LinkedIn media item', 'post-mirror'));
        }
        $image_urn = $item['id'] ?? '';
        if (!is_string($image_urn) || preg_match(PMIR_IMAGE_URN, $image_urn) !== 1) {
            continue;
        }
        $alt = $item['altText'] ?? '';
        if (pmir_is_falsy($alt)) {
            $alt = '';
        }
        if (!is_string($alt)) {
            throw new InvalidArgumentException(__('Image alternative text must be text', 'post-mirror'));
        }
        $images[] = ['urn' => $image_urn, 'alt' => $alt];
    }
    return $images;
}

/** Why a stored or fetched post is not eligible for the mirror. */
function pmir_skip_reason(mixed $raw, mixed $organization): string
{
    if (!is_array($raw)) {
        return 'stored LinkedIn post payload is empty';
    }
    if (($raw['author'] ?? null) !== $organization) {
        return 'post author is no longer the configured organization';
    }
    return 'post is no longer public and published';
}
