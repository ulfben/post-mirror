<?php

/**
 * LinkedIn's "little" markup, paragraph rules and small HTML helpers.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * PHP's falsy values, written out because options, meta and JSON can hold any type.
 * Includes "0" and [] exactly as empty() and loose checks did.
 */
function pmir_is_falsy(mixed $value): bool
{
    return $value === null
        || $value === false
        || $value === 0
        || $value === 0.0
        || $value === ''
        || $value === '0'
        || $value === [];
}

function pmir_html_text(mixed $value): string
{
    $escaped = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return str_replace('&#039;', '&#39;', $escaped);
}

/** Text inside HTML: square brackets must not become a WordPress shortcode. */
function pmir_html_inline(mixed $value): string
{
    return str_replace(['[', ']'], ['&#91;', '&#93;'], pmir_html_text($value));
}

/** An HTML attribute value: brackets are percent-encoded first. */
function pmir_html_url(mixed $value): string
{
    return pmir_html_text(str_replace(['[', ']'], ['%5B', '%5D'], (string) $value));
}

function pmir_trim(mixed $value): string
{
    return (string) preg_replace('~(*UCP)\A[\s\p{Z}]+|[\s\p{Z}]+\z~u', '', (string) $value);
}

function pmir_rtrim(mixed $value): string
{
    return (string) preg_replace('~(*UCP)\s+\z~u', '', (string) $value);
}

/** Undo the backslash escapes LinkedIn puts in little markup. */
function pmir_unescape_little(mixed $value): string
{
    return (string) preg_replace('!\\\\([|{}@\[\]()<>#\\\\*_~])!u', '$1', (string) $value);
}

/**
 * LinkedIn's little markup as plain strings and ['text' => ..., 'urn' => ...] mentions.
 *
 * @return list<string|array{text: string, urn: string}>
 */
function pmir_little_tokens(mixed $value): array
{
    $value = (string) $value;
    $pattern = '!\\\\([|{}@\[\]()<>#\\\\*_~])|@(?:\[((?:\\\\.|[^\\\\\]])*)\]\s*)?\((urn:li:[^)]+)\)|\{hashtag\|\\\\?([#＃])\|((?:\\\\.|[^\\\\}])*)\}!u';
    $tokens = [];
    $text = '';
    $cursor = 0;
    $count = preg_match_all($pattern, $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
    if ($count === false) {
        return [$value];
    }
    foreach ($matches as $match) {
        $text .= substr($value, $cursor, $match[0][1] - $cursor);
        if ($match[1][0] !== null) {
            $text .= $match[1][0];
        } elseif ($match[3][0] !== null && $match[2][0] !== null) {
            if ($text !== '') {
                $tokens[] = $text;
                $text = '';
            }
            $tokens[] = [
                'text' => pmir_unescape_little($match[2][0]),
                'urn' => pmir_unescape_little($match[3][0]),
            ];
        } elseif ($match[3][0] !== null) {
            $text .= $match[0][0];
        } else {
            $text .= $match[4][0] . pmir_unescape_little($match[5][0]);
        }
        $cursor = $match[0][1] + strlen((string) $match[0][0]);
    }
    $text .= substr($value, $cursor);
    if ($text !== '') {
        $tokens[] = $text;
    }
    return $tokens;
}

function pmir_parse_little(mixed $value): string
{
    $plain = '';
    foreach (pmir_little_tokens($value) as $token) {
        $plain .= is_array($token) ? $token['text'] : $token;
    }
    return $plain;
}

/**
 * Only a standalone paragraph of recognized person mentions and whitespace.
 *
 * @param list<string|array{text: string, urn: string}> $tokens
 */
function pmir_person_tag_list(array $tokens): bool
{
    $mentions = 0;
    foreach ($tokens as $token) {
        if (is_array($token)) {
            if (preg_match('~^urn:li:person:[A-Za-z0-9_-]+$~D', $token['urn']) !== 1) {
                return false;
            }
            $mentions++;
        } elseif (pmir_trim($token) !== '') {
            return false;
        }
    }
    return $mentions > 0;
}

/**
 * Split commentary into paragraphs and little-format token lists.
 *
 * With $omit_trailing_people, drop trailing paragraphs that only tag people.
 */
/**
 * @return array{0: list<string>, 1: list<list<string|array{text: string, urn: string}>>}
 */
function pmir_split_commentary(mixed $commentary, bool $omit_trailing_people = true): array
{
    $normalized = str_replace(["\r\n", "\r"], "\n", (string) $commentary);
    $raw = preg_split('~(*UCP)\n(?:[^\S\n]*\n)+~u', $normalized);
    $paragraphs = [];
    foreach (is_array($raw) ? $raw : [] as $paragraph) {
        if (pmir_trim($paragraph) !== '') {
            $paragraphs[] = $paragraph;
        }
    }
    $tokens = array_map('pmir_little_tokens', $paragraphs);
    if ($omit_trailing_people) {
        while ($tokens !== [] && pmir_person_tag_list($tokens[count($tokens) - 1])) {
            array_pop($tokens);
            array_pop($paragraphs);
        }
    }
    return [$paragraphs, $tokens];
}

/** The text a reader sees, without trailing paragraphs that only tag people. */
function pmir_visible_text(mixed $commentary): string
{
    [$paragraphs] = pmir_split_commentary($commentary, true);
    $visible = [];
    foreach ($paragraphs as $paragraph) {
        $visible[] = pmir_trim(pmir_parse_little($paragraph));
    }
    return pmir_trim(implode("\n\n", $visible));
}

function pmir_url_pattern(): string
{
    return '~(*UCP)(?:https?://|www\.)[^\s<>"\']+~iu';
}
