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
    $urn = $raw['id'] ?? '';
    if (!is_string($urn) || preg_match(PMIR_POST_URN, $urn) !== 1) {
        throw new InvalidArgumentException(__('Invalid LinkedIn post URN', 'post-mirror'));
    }
    if (($raw['author'] ?? null) !== $organization) {
        return null;
    }
    if (($raw['visibility'] ?? null) !== 'PUBLIC' || ($raw['lifecycleState'] ?? null) !== 'PUBLISHED') {
        return null;
    }
    $published = $raw['publishedAt'] ?? null;
    if ((!is_int($published) && !is_float($published)) || (is_float($published) && !is_finite($published))) {
        throw new InvalidArgumentException(__('LinkedIn post is missing its publication date', 'post-mirror'));
    }
    $seconds = $published / 1000;
    if (!is_finite($seconds) || $seconds < -62135596800 || $seconds > 253402300799) {
        throw new InvalidArgumentException(__('Invalid LinkedIn publication date', 'post-mirror'));
    }
    $commentary = array_key_exists('commentary', $raw) ? $raw['commentary'] : '';
    if (!is_string($commentary)) {
        throw new InvalidArgumentException(__('LinkedIn commentary must be text', 'post-mirror'));
    }
    $content = array_key_exists('content', $raw) ? $raw['content'] : [];
    if (!$content) {
        $content = [];
    }
    if (!is_array($content) || (array_is_list($content) && $content !== [])) {
        throw new InvalidArgumentException(__('Invalid LinkedIn content metadata', 'post-mirror'));
    }
    if (array_key_exists('multiImage', $content)) {
        $multi = $content['multiImage'];
        if ($multi === null) {
            $media = [];
        } elseif (!is_array($multi) || (array_is_list($multi) && $multi !== [])) {
            throw new InvalidArgumentException(__('Invalid LinkedIn multi-image metadata', 'post-mirror'));
        } else {
            $raw_media = $multi['images'] ?? null;
            if ($raw_media === null) {
                $media = [];
            } elseif (!is_array($raw_media) || !array_is_list($raw_media)) {
                throw new InvalidArgumentException(__('LinkedIn image list must be an array', 'post-mirror'));
            } else {
                $media = $raw_media;
            }
        }
    } else {
        $media = [$content['media'] ?? null];
    }
    $images = [];
    foreach ($media as $item) {
        if ($item === null) {
            continue;
        }
        if (!is_array($item) || (array_is_list($item) && $item !== [])) {
            throw new InvalidArgumentException(__('Invalid LinkedIn media item', 'post-mirror'));
        }
        $image_urn = $item['id'] ?? '';
        if (is_string($image_urn) && preg_match(PMIR_IMAGE_URN, $image_urn) === 1) {
            $alt = $item['altText'] ?? '';
            if (!$alt) {
                $alt = '';
            }
            if (!is_string($alt)) {
                throw new InvalidArgumentException(__('Image alternative text must be text', 'post-mirror'));
            }
            $images[] = ['urn' => $image_urn, 'alt' => $alt];
        }
    }
    return [
        'urn' => $urn,
        'commentary' => $commentary,
        'published_ms' => $published,
        'is_reshare' => array_key_exists('reshareContext', $raw) && $raw['reshareContext'] !== null,
        'images' => $images,
    ];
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
