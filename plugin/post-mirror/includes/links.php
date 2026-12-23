<?php

/**
 * Shortened link expansion and page titles, with the Python version's safety rules.
 */

if (!defined('ABSPATH')) {
    exit;
}

const PMIR_TRACKING_PATTERN = '^(?:utm_.*|fbclid|gclid|dclid|msclkid|mc_cid|mc_eid)$';
const PMIR_LINK_TIMEOUT = 5.0;
const PMIR_POST_LINK_BUDGET = 30.0;
const PMIR_REDIRECT_READ_BYTES = 256000;
const PMIR_MAX_HTML_BYTES = 512000;
const PMIR_PAGE_TITLE_LIMIT = 300;
const PMIR_ERROR_PAGE_TITLES = [
    'error',
    'an error has occurred',
    'not found',
    'page not found',
    '404',
    '403',
    'forbidden',
    'access denied',
    'sign in',
    'log in',
    'just a moment',
    'attention required',
];

/** Remove tracking parameters and add https:// before www. links. */
function pmir_clean_url($value)
{
    $value = (string) $value;
    $candidate = stripos($value, 'www.') === 0 ? 'https://' . $value : $value;
    $parts = wp_parse_url($candidate);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
        || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return $value;
    }
    $pairs = pmir_url_pairs($parts['query'] ?? null);
    $retained = [];
    foreach ($pairs as $pair) {
        if (!preg_match('~' . PMIR_TRACKING_PATTERN . '~Di', (string) $pair[0])) {
            $retained[] = $pair;
        }
    }
    if ($retained === $pairs) {
        return $candidate;
    }
    $url = strtolower($parts['scheme']) . '://';
    if (isset($parts['user'])) {
        $url .= $parts['user'];
        if (isset($parts['pass'])) {
            $url .= ':' . $parts['pass'];
        }
        $url .= '@';
    }
    $url .= $parts['host'];
    if (isset($parts['port'])) {
        $url .= ':' . $parts['port'];
    }
    if (isset($parts['path']) && $parts['path'] !== '') {
        $url .= $parts['path'];
    }
    $query = pmir_url_encode_pairs($retained);
    if ($query !== '') {
        $url .= '?' . $query;
    }
    if (isset($parts['fragment']) && $parts['fragment'] !== '') {
        $url .= '#' . $parts['fragment'];
    }
    return $url;
}

function pmir_is_shortened_link($value)
{
    return (bool) preg_match('~^https?://lnkd\.in/~i', (string) $value);
}

/** Resolve a relative URL against a base, like Python's urllib.parse.urljoin. */
function pmir_urljoin($base, $relative)
{
    $relative = (string) $relative;
    if ($relative === '') {
        return $base;
    }
    if ($relative[0] === '#') {
        $hash = strpos($base, '#');
        return ($hash === false ? $base : substr($base, 0, $hash)) . $relative;
    }
    $parts = wp_parse_url($relative);
    if (is_array($parts) && !empty($parts['scheme'])) {
        return $relative;
    }
    $absolute = WP_Http::make_absolute_url($relative, $base);
    return $absolute !== '' ? $absolute : $relative;
}

function pmir_normalize_space($value)
{
    $parts = preg_split('~(*UCP)\s+~u', pmir_trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
    return implode(' ', is_array($parts) ? $parts : []);
}

/** Whether a page title looks like an error or access gate rather than content. */
function pmir_is_error_page_title($title)
{
    $normalized = pmir_normalize_space($title);
    $parts = preg_split('~(*UCP)\s+[-\x{2013}\x{2014}|]\s+~u', $normalized, 2);
    $headline = $parts[0] ?? '';
    $headline = preg_replace('~(*UCP)[ .!?:;,\x{2026}]+\z~u', '', $headline);
    return in_array(mb_strtolower((string) $headline, 'UTF-8'), PMIR_ERROR_PAGE_TITLES, true);
}

const PMIR_HTML_RAW_ELEMENTS = ['script', 'style', 'xmp', 'iframe', 'noembed', 'noframes'];
const PMIR_HTML_RCDATA_ELEMENTS = ['textarea', 'title'];
// Python's html5 table also contains these legacy names without a semicolon.
const PMIR_HTML_LEGACY_ENTITIES = 'AElig AMP Aacute Acirc Agrave Aring Atilde Auml COPY Ccedil ETH Eacute Ecirc Egrave Euml GT Iacute Icirc Igrave Iuml LT Ntilde Oacute Ocirc Ograve Oslash Otilde Ouml QUOT REG THORN Uacute Ucirc Ugrave Uuml Yacute aacute acirc acute aelig agrave amp aring atilde auml brvbar ccedil cedil cent copy curren deg divide eacute ecirc egrave eth euml frac12 frac14 frac34 gt iacute icirc iexcl igrave iquest iuml laquo lt macr micro middot nbsp not ntilde oacute ocirc ograve ordf ordm oslash otilde ouml para plusmn pound quot raquo reg sect shy sup1 sup2 sup3 szlig thorn times uacute ucirc ugrave uml uuml yacute yen yuml';
const PMIR_HTML_TAGEND_PATTERN = '~\G[a-zA-Z][^\t\n\r\f />]*[\t\n\r\f /]*(?:(?<=[\'"\t\n\r\f /])[^\t\n\r\f />][^\t\n\r\f /=>]*(?:[\t\n\r\f ]*=[\t\n\r\f ]*(?:\'[^\']*\'|"[^"]*"|(?![\'"])[^>\t\n\r\f ]*))?[\t\n\r\f /]*)*>?~';
const PMIR_HTML_TAGFIND_PATTERN = '~\G([a-zA-Z][^\t\n\r\f />]*)(?:[\t\n\r\f ]|/(?!>))*~';
const PMIR_HTML_ATTRFIND_PATTERN = '~\G(?<=[\'"\t\n\r\f /])([^\t\n\r\f />][^\t\n\r\f /=>]*)((?:[\t\n\r\f ]*=[\t\n\r\f ]*(?:\'[^\']*\'|"[^"]*"|(?![\'"])[^>\t\n\r\f ]*))?)(?:[\t\n\r\f ]|/(?!>))*~';

function pmir_html_letter($char)
{
    return ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z');
}

/** Python's html.unescape(), including semicolonless legacy entities and invalid numeric refs. */
function pmir_html_unescape($text)
{
    $text = (string) $text;
    if (strpos($text, '&') === false) {
        return $text;
    }
    static $legacy = null;
    if ($legacy === null) {
        $legacy = [];
        foreach (explode(' ', PMIR_HTML_LEGACY_ENTITIES) as $name) {
            $legacy[$name] = html_entity_decode('&' . $name . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    $invalid = [
        0x00 => "\u{FFFD}", 0x0d => "\r",
        0x80 => "\u{20AC}", 0x81 => "\u{81}", 0x82 => "\u{201A}", 0x83 => "\u{0192}",
        0x84 => "\u{201E}", 0x85 => "\u{2026}", 0x86 => "\u{2020}", 0x87 => "\u{2021}",
        0x88 => "\u{02C6}", 0x89 => "\u{2030}", 0x8A => "\u{0160}", 0x8B => "\u{2039}",
        0x8C => "\u{0152}", 0x8D => "\u{8D}", 0x8E => "\u{017D}", 0x8F => "\u{8F}",
        0x90 => "\u{90}", 0x91 => "\u{2018}", 0x92 => "\u{2019}", 0x93 => "\u{201C}",
        0x94 => "\u{201D}", 0x95 => "\u{2022}", 0x96 => "\u{2013}", 0x97 => "\u{2014}",
        0x98 => "\u{02DC}", 0x99 => "\u{2122}", 0x9A => "\u{0161}", 0x9B => "\u{203A}",
        0x9C => "\u{0153}", 0x9D => "\u{9D}", 0x9E => "\u{017E}", 0x9F => "\u{0178}",
    ];
    return preg_replace_callback(
        '~&(#[0-9]+;?|#[xX][0-9a-fA-F]+;?|[^\t\n\f <&#;]{1,32};?)~',
        static function ($match) use ($legacy, $invalid) {
            $value = $match[1];
            if ($value[0] === '#') {
                $digits = rtrim(substr($value, 2), ';');
                $is_hex = $value[1] === 'x' || $value[1] === 'X';
                if (strlen($digits) > ($is_hex ? 6 : 7)) {
                    return "\u{FFFD}";
                }
                $number = $is_hex ? hexdec($digits) : (int) substr($value, 1);
                if (isset($invalid[$number])) {
                    return $invalid[$number];
                }
                if (($number >= 0xD800 && $number <= 0xDFFF) || $number > 0x10FFFF) {
                    return "\u{FFFD}";
                }
                if (($number >= 0x01 && $number <= 0x08) || $number === 0x0B
                    || ($number >= 0x0E && $number <= 0x1F) || $number === 0x7F
                    || ($number >= 0xFDD0 && $number <= 0xFDEF)
                    || ($number & 0xFFFF) === 0xFFFE || ($number & 0xFFFF) === 0xFFFF) {
                    return '';
                }
                return html_entity_decode('&#' . $number . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $semicolon = substr($value, -1) === ';';
            $name = $semicolon ? substr($value, 0, -1) : $value;
            if ($semicolon) {
                $decoded = html_entity_decode('&' . $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($decoded !== '&' . $value) {
                    return $decoded;
                }
            } elseif (isset($legacy[$name])) {
                return $legacy[$name];
            }
            for ($length = strlen($name) - 1; $length >= 2; $length--) {
                $prefix = substr($name, 0, $length);
                if (isset($legacy[$prefix])) {
                    return $legacy[$prefix] . substr($value, $length);
                }
            }
            return '&' . $value;
        },
        $text,
    );
}

/** Parse attributes from an opening tag into lowercased names with decoded values. */
function pmir_parse_attributes($raw)
{
    $raw = ' ' . ltrim((string) $raw, "\t\n\r\f /");
    $attributes = [];
    $position = 1;
    $length = strlen($raw);
    while ($position < $length) {
        if (!preg_match(PMIR_HTML_ATTRFIND_PATTERN, $raw, $match, 0, $position)) {
            break;
        }
        $name = strtolower($match[1]);
        $rest = $match[2];
        $value = '';
        if ($rest !== '') {
            $equals = strpos($rest, '=');
            if ($equals !== false) {
                $value = ltrim(substr($rest, $equals + 1), "\t\n\r\f ");
                $first = $value[0] ?? '';
                if ($first === "'" || $first === '"') {
                    $value = substr($value, 1, -1);
                }
                if ($value !== '') {
                    $value = pmir_html_unescape($value);
                }
            }
        }
        $attributes[$name] = $value;
        $position += strlen($match[0]);
    }
    return $attributes;
}

/** End of a tag matched like Python's locatetagend, or -1. */
function pmir_html_locatetag_end($html, $start)
{
    if (!preg_match(PMIR_HTML_TAGEND_PATTERN, $html, $match, 0, $start)) {
        return -1;
    }
    return $start + strlen($match[0]);
}

/** Parse a start tag at $i like HTMLParser.parse_starttag(). */
function pmir_html_start_tag($html, $i)
{
    $endpos = pmir_html_locatetag_end($html, $i + 1);
    if ($endpos < 0 || $html[$endpos - 1] !== '>') {
        return null;
    }
    if (!preg_match(PMIR_HTML_TAGFIND_PATTERN, $html, $tag_match, 0, $i + 1)) {
        return null;
    }
    $tag = strtolower($tag_match[1]);
    $position = $i + 1 + strlen($tag_match[0]);
    $attributes = [];
    while ($position < $endpos) {
        if (!preg_match(PMIR_HTML_ATTRFIND_PATTERN, $html, $match, 0, $position)) {
            break;
        }
        $name = strtolower($match[1]);
        $rest = $match[2];
        $value = '';
        if ($rest !== '') {
            $equals = strpos($rest, '=');
            if ($equals !== false) {
                $value = ltrim(substr($rest, $equals + 1), "\t\n\r\f ");
                $first = $value[0] ?? '';
                if ($first === "'" || $first === '"') {
                    $value = substr($value, 1, -1);
                }
                if ($value !== '') {
                    $value = pmir_html_unescape($value);
                }
            }
        }
        $attributes[$name] = $value;
        $position += strlen($match[0]);
    }
    $end = trim(substr($html, $position, $endpos - $position));
    if ($end !== '>' && $end !== '/>') {
        return ['data' => substr($html, $i, $endpos - $i), 'end' => $endpos];
    }
    return [
        'tag' => $tag,
        'attrs' => $attributes,
        'self_closing' => $end === '/>',
        'end' => $endpos,
    ];
}

/** Parse an end tag at $i like HTMLParser.parse_endtag(). */
function pmir_html_end_tag($html, $i)
{
    $gt = strpos($html, '>', $i + 2);
    if ($gt === false) {
        return null;
    }
    $after_slash = $html[$i + 2] ?? '';
    if (!pmir_html_letter($after_slash)) {
        if ($after_slash === '>') {
            return ['ignored_until' => $i + 3];
        }
        return ['ignored_until' => $gt + 1];
    }
    $end = pmir_html_locatetag_end($html, $i + 2);
    if ($end < 0 || $html[$end - 1] !== '>') {
        return null;
    }
    $position = $i + 2;
    $length = strlen($html);
    $name_end = $position + 1;
    while ($name_end < $length && strpos("\t\n\r\f />", $html[$name_end]) === false) {
        $name_end++;
    }
    return ['name' => strtolower(substr($html, $position, $name_end - $position)), 'end' => $end];
}

function pmir_html_comment_end($html, $i)
{
    $position = $i + 4;
    $length = strlen($html);
    $search = $position;
    while (($p = strpos($html, '--', $search)) !== false) {
        $q = $p + 2;
        if (($html[$q] ?? '') === '!') {
            $q++;
        }
        if (($html[$q] ?? '') === '>') {
            return $q + 1;
        }
        $search = $p + 1;
    }
    $abrupt = preg_match('~\G-?>~', $html, $match, 0, $position);
    return $abrupt ? $position + strlen($match[0]) : -1;
}

function pmir_html_decl_end($html, $i)
{
    if (substr($html, $i, 9) === '<![CDATA[') {
        $end = strpos($html, ']]>', $i + 9);
        return $end === false ? -1 : $end + 3;
    }
    if (strncasecmp(substr($html, $i, 9), '<!doctype', 9) === 0) {
        $end = strpos($html, '>', $i + 9);
        return $end === false ? -1 : $end + 1;
    }
    if (substr($html, $i, 3) === '<![') {
        $end = strpos($html, '>', $i + 3);
        return $end === false ? -1 : $end + 1;
    }
    $end = strpos($html, '>', $i + 2);
    return $end === false ? -1 : $end + 1;
}

/** Walk the tags and text of an HTML fragment like Python's HTMLParser. */
function pmir_html_events($html)
{
    $html = (string) $html;
    $length = strlen($html);
    $i = 0;
    $cdata = null;
    $escapable = false;
    while ($i < $length) {
        if ($cdata !== null) {
            if ($cdata === 'plaintext') {
                yield ['type' => 'data', 'text' => substr($html, $i)];
                break;
            }
            $found = false;
            $search = $i;
            $needle = '</' . $cdata;
            while (($p = stripos($html, $needle, $search)) !== false) {
                $after = $p + strlen($needle);
                $next = $html[$after] ?? '';
                if ($next !== '' && strpos("\t\n\r\f />", $next) !== false) {
                    $found = true;
                    break;
                }
                $search = $p + 2;
            }
            if (!$found) {
                $text = substr($html, $i);
                yield ['type' => 'data', 'text' => $escapable ? pmir_html_unescape($text) : $text];
                break;
            }
            if ($p > $i) {
                $text = substr($html, $i, $p - $i);
                yield ['type' => 'data', 'text' => $escapable ? pmir_html_unescape($text) : $text];
            }
            $end = pmir_html_end_tag($html, $p);
            if ($end === null || !isset($end['name'])) {
                break;
            }
            yield ['type' => 'end', 'name' => $end['name']];
            $cdata = null;
            $escapable = false;
            $i = $end['end'];
            continue;
        }
        $lt = strpos($html, '<', $i);
        if ($lt === false) {
            yield ['type' => 'data', 'text' => pmir_html_unescape(substr($html, $i))];
            break;
        }
        if ($lt > $i) {
            yield ['type' => 'data', 'text' => pmir_html_unescape(substr($html, $i, $lt - $i))];
        }
        $i = $lt;
        $next = $html[$i + 1] ?? '';
        if (pmir_html_letter($next)) {
            $tag = pmir_html_start_tag($html, $i);
            if ($tag === null) {
                break;
            }
            if (isset($tag['data'])) {
                yield ['type' => 'data', 'text' => $tag['data']];
                $i = $tag['end'];
                continue;
            }
            yield ['type' => 'start', 'name' => $tag['tag'], 'attrs' => $tag['attrs']];
            if ($tag['self_closing']) {
                yield ['type' => 'end', 'name' => $tag['tag']];
            } elseif (in_array($tag['tag'], PMIR_HTML_RAW_ELEMENTS, true) || $tag['tag'] === 'plaintext') {
                $cdata = $tag['tag'];
                $escapable = false;
            } elseif (in_array($tag['tag'], PMIR_HTML_RCDATA_ELEMENTS, true)) {
                $cdata = $tag['tag'];
                $escapable = true;
            }
            $i = $tag['end'];
        } elseif ($next === '/') {
            $end = pmir_html_end_tag($html, $i);
            if ($end === null) {
                if ($i + 2 === $length) {
                    yield ['type' => 'data', 'text' => '</'];
                }
                break;
            }
            if (isset($end['name'])) {
                yield ['type' => 'end', 'name' => $end['name']];
            }
            $i = $end['end'] ?? $end['ignored_until'];
        } elseif (substr($html, $i, 4) === '<!--') {
            $end = pmir_html_comment_end($html, $i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        } elseif ($next === '?') {
            $end = strpos($html, '>', $i + 2);
            if ($end === false) {
                break;
            }
            $i = $end + 1;
        } elseif ($next === '!') {
            $end = pmir_html_decl_end($html, $i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        } else {
            yield ['type' => 'data', 'text' => '<'];
            $i++;
        }
    }
}

/** The page headline: first h1, then og:title, then title. */
function pmir_page_headline($html)
{
    $social_title = '';
    $heading = '';
    $document_title = '';
    $active = null;
    $text = [];
    foreach (pmir_html_events($html) as $event) {
        if ($event['type'] === 'start') {
            $name = $event['name'];
            if ($name === 'meta' && strtolower((string) ($event['attrs']['property'] ?? '')) === 'og:title') {
                $social_title = (string) ($event['attrs']['content'] ?? '');
            } elseif (in_array($name, ['h1', 'title'], true) && $active === null) {
                $active = $name;
                $text = [];
            }
        } elseif ($event['type'] === 'data') {
            if ($active !== null) {
                $text[] = $event['text'];
            }
        } elseif ($event['type'] === 'end') {
            if ($event['name'] === $active) {
                $value = pmir_trim(implode('', $text));
                if ($event['name'] === 'h1' && $heading === '') {
                    $heading = $value;
                } elseif ($event['name'] === 'title') {
                    $document_title = $value;
                }
                $active = null;
                $text = [];
            }
        }
    }
    foreach ([$heading, $social_title, $document_title] as $value) {
        $normalized = pmir_normalize_space($value);
        if ($normalized !== '' && mb_strlen($normalized, 'UTF-8') <= PMIR_PAGE_TITLE_LIMIT) {
            return $normalized;
        }
    }
    return '';
}

/** Destination embedded in a LinkedIn or other interstitial page. */
function pmir_interstitial_target($html)
{
    $destination = null;
    $refresh = null;
    foreach (pmir_html_events($html) as $event) {
        if ($event['type'] !== 'start') {
            continue;
        }
        $attrs = $event['attrs'];
        if ($event['name'] === 'a' && ($attrs['data-tracking-control-name'] ?? '') === 'external_url_click') {
            $destination = $attrs['href'] ?? null;
        }
        if ($event['name'] === 'meta' && strtolower((string) ($attrs['http-equiv'] ?? '')) === 'refresh') {
            if (preg_match('~(*UCP)\burl\s*=\s*(.+)~iu', (string) ($attrs['content'] ?? ''), $match)) {
                $refresh = trim($match[1], " '\"");
            }
        }
    }
    if (is_string($destination) && $destination !== '') {
        return $destination;
    }
    if (is_string($refresh) && $refresh !== '') {
        return $refresh;
    }
    return null;
}

function pmir_interstitial_js_target($body)
{
    if (preg_match(
        '~(?:window\.)?location(?:\.href)?\s*=\s*[\'"]([^\'"]+)[\'"]|(?:window\.)?location\.(?:replace|assign)\s*\(\s*[\'"]([^\'"]+)[\'"]~iu',
        (string) $body,
        $match,
    )) {
        if (!empty($match[1])) {
            return $match[1];
        }
        if (!empty($match[2])) {
            return $match[2];
        }
    }
    return null;
}

/** Whether an IP address is a public destination (mirrors page_titles.public_address). */
function pmir_public_address($address)
{
    $packed = @inet_pton((string) $address);
    if ($packed === false) {
        return false;
    }
    if (strlen($packed) === 16) {
        if (substr($packed, 0, 10) === str_repeat("\0", 10) && substr($packed, 10, 2) === "\xff\xff") {
            $packed = substr($packed, 12);
        } elseif (substr($packed, 0, 12) === str_repeat("\0", 12)) {
            return false;
        } else {
            foreach ([
                ['64:ff9b::', 96],
                ['64:ff9b:1::', 48],
                ['100::', 64],
                ['2001::', 23],
                ['2001:db8::', 32],
                ['2002::', 16],
                ['fc00::', 7],
                ['fe80::', 10],
                ['ff00::', 8],
            ] as $network) {
                if (pmir_ip_in_network($packed, $network[0], $network[1])) {
                    return false;
                }
            }
            return true;
        }
    }
    if (strlen($packed) !== 4) {
        return false;
    }
    foreach ([
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ] as $network) {
        if (pmir_ip_in_network($packed, $network[0], $network[1])) {
            return false;
        }
    }
    return true;
}

function pmir_ip_in_network($packed, $network, $bits)
{
    $net = @inet_pton($network);
    if ($net === false || strlen($net) !== strlen($packed)) {
        return false;
    }
    $full = intdiv((int) $bits, 8);
    $remaining = (int) $bits % 8;
    if ($full > 0 && substr($packed, 0, $full) !== substr($net, 0, $full)) {
        return false;
    }
    if ($remaining > 0) {
        $mask = (0xff << (8 - $remaining)) & 0xff;
        if ((ord($packed[$full]) & $mask) !== (ord($net[$full]) & $mask)) {
            return false;
        }
    }
    return true;
}

/** Resolve a hostname to its A and AAAA addresses. Filterable for tests. */
function pmir_resolve_host($host)
{
    $host = trim((string) $host, '[]');
    $filtered = apply_filters('pmir_resolve_host', null, $host);
    if (is_array($filtered)) {
        return array_values(array_unique($filtered));
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return [$host];
    }
    if (preg_match('~[^\x20-\x7e]~', $host) && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $host = $ascii;
        }
    }
    $addresses = [];
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (is_array($records)) {
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $addresses[] = $record['ip'];
            }
            if (!empty($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }
    }
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        foreach ($v4 as $ip) {
            $addresses[] = $ip;
        }
    }
    if (!$addresses) {
        $ip = @gethostbyname($host);
        if ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP)) {
            $addresses[] = $ip;
        }
    }
    return array_values(array_unique($addresses));
}

/** Resolve a host and return its addresses only when all of them are public. */
function pmir_public_addresses($host)
{
    $addresses = pmir_resolve_host($host);
    if (!$addresses) {
        return [];
    }
    foreach ($addresses as $address) {
        if (!pmir_public_address($address)) {
            return [];
        }
    }
    return $addresses;
}

function pmir_check_public_host($host)
{
    return !empty(pmir_public_addresses($host));
}

/** CURLOPT_RESOLVE entries pinning a hostname to the addresses that were checked. */
function pmir_curl_resolve_entries($host, $port, $addresses)
{
    $host = trim((string) $host, '[]');
    if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
        return [];
    }
    $pinned = [];
    foreach ($addresses as $address) {
        $packed = @inet_pton((string) $address);
        if ($packed === false) {
            continue;
        }
        $pinned[] = strlen($packed) === 16 ? '[' . $address . ']' : $address;
    }
    if (!$pinned) {
        return [];
    }
    $hosts = [$host];
    if (preg_match('~[^\x20-\x7e]~', $host) && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $hosts[] = $ascii;
        }
    }
    $entries = [];
    foreach (array_unique($hosts) as $name) {
        $entries[] = $name . ':' . (int) $port . ':' . implode(',', $pinned);
    }
    return array_values(array_unique($entries));
}

function pmir_valid_fetch_url($url)
{
    $parts = wp_parse_url((string) $url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $default = $scheme === 'https' ? 443 : 80;
    return !isset($parts['port']) || (int) $parts['port'] === $default;
}

/** One bounded HTTP GET of a public address, pinned to the checked addresses. */
function pmir_http_get_public($url, $timeout, $limit, $accept_html = false)
{
    if (!pmir_valid_fetch_url($url)) {
        throw new InvalidArgumentException('Invalid page URL');
    }
    $parts = wp_parse_url($url);
    $host = (string) ($parts['host'] ?? '');
    $addresses = pmir_public_addresses($host);
    if (!$addresses) {
        throw new RuntimeException('Refused non-public page address');
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    $entries = pmir_curl_resolve_entries($host, $port, $addresses);
    if ($entries && !defined('CURLOPT_RESOLVE')) {
        throw new RuntimeException('Page request could not be pinned to a checked address');
    }
    $pinned = false;
    $pin_callback = static function ($handle, $request_args, $request_url) use ($entries, $url, &$pinned) {
        if ($request_url !== $url) {
            return;
        }
        if ($entries) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- DNS pinning needs CURLOPT_RESOLVE; the request itself uses wp_safe_remote_get().
            if (!defined('CURLOPT_RESOLVE') || @curl_setopt($handle, CURLOPT_RESOLVE, $entries) === false) {
                return;
            }
        }
        $pinned = true;
    };
    add_action('http_api_curl', $pin_callback, 10, 3);
    try {
        $response = wp_safe_remote_get($url, [
            'timeout' => max(0.001, min(PMIR_LINK_TIMEOUT, (float) $timeout)),
            'redirection' => 0,
            'limit_response_size' => $limit,
            'user-agent' => 'LinkedInWordPressMirror/0.1',
            'headers' => ['Accept' => $accept_html ? 'text/html,application/xhtml+xml' : '*/*'],
        ]);
    } finally {
        remove_action('http_api_curl', $pin_callback, 10);
    }
    if (is_wp_error($response)) {
        throw new RuntimeException('Page request failed: ' . $response->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; the caller keeps the short link and stores no message.
    }
    if (!$pinned) {
        throw new RuntimeException('Page request could not be pinned to a checked address');
    }
    return $response;
}

function pmir_remote_header($response, $name)
{
    $value = wp_remote_retrieve_header($response, $name);
    if (is_array($value)) {
        $value = end($value);
    }
    return is_string($value) ? $value : '';
}

/** Decode a response body using its declared charset, falling back to UTF-8. */
function pmir_decode_body($body, $content_type = '')
{
    $encoding = 'UTF-8';
    if (preg_match('~charset\s*=\s*["\']?([^\s;"\']+)~i', (string) $content_type, $match)) {
        $encoding = strtoupper(trim($match[1]));
    }
    if ($encoding === 'UTF-8' || $encoding === 'UTF8') {
        return function_exists('mb_scrub') ? mb_scrub((string) $body, 'UTF-8') : (string) $body;
    }
    try {
        $converted = @mb_convert_encoding((string) $body, 'UTF-8', $encoding);
        return is_string($converted) ? $converted : (string) $body;
    } catch (Throwable $e) {
        return function_exists('mb_scrub') ? mb_scrub((string) $body, 'UTF-8') : (string) $body;
    }
}

/** Fetch redirect/interstitial content without following redirects. */
function pmir_redirect_fetch($url, $timeout)
{
    $response = pmir_http_get_public($url, $timeout, PMIR_REDIRECT_READ_BYTES, false);
    $status = (int) wp_remote_retrieve_response_code($response);
    if ($status >= 300 && $status < 400) {
        return [pmir_remote_header($response, 'location'), ''];
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Redirect request returned status ' . $status); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; the caller keeps the short link and stores no message.
    }
    return [null, pmir_decode_body(wp_remote_retrieve_body($response))];
}

/** Fetch an HTML page without following redirects, enforcing public addresses and byte limits. */
function pmir_fetch_html($url, $timeout)
{
    $response = pmir_http_get_public($url, $timeout, PMIR_MAX_HTML_BYTES, true);
    $status = (int) wp_remote_retrieve_response_code($response);
    if ($status >= 300 && $status < 400) {
        return [pmir_remote_header($response, 'location'), ''];
    }
    $content_type = pmir_remote_header($response, 'content-type');
    $media_type = strtolower(trim(explode(';', $content_type)[0]));
    if ($status !== 200 || !in_array($media_type, ['text/html', 'application/xhtml+xml'], true)) {
        return [null, ''];
    }
    return [null, pmir_decode_body(wp_remote_retrieve_body($response), $content_type)];
}

/** Expand an lnkd.in link, following redirects and interstitials one at a time. */
function pmir_resolve_url($value, $fetch = null, $deadline = null)
{
    $value = (string) $value;
    if (!pmir_is_shortened_link($value)) {
        return pmir_clean_url($value);
    }
    $deadline = $deadline === null ? microtime(true) + 15.0 : (float) $deadline;
    $fetch = $fetch ?? 'pmir_redirect_fetch';
    $current = $value;
    try {
        for ($i = 0; $i < 5; $i++) {
            $parts = wp_parse_url($current);
            if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
                || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                break;
            }
            $host = strtolower($parts['host']);
            $path = $parts['path'] ?? '';
            $safety = in_array($host, ['linkedin.com', 'www.linkedin.com'], true)
                && strpos($path, '/safety/go') === 0;
            if ($host !== 'lnkd.in' && !$safety) {
                return pmir_clean_url($current);
            }
            if (isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)) {
                break;
            }
            if ($safety) {
                $target = null;
                foreach (pmir_url_pairs($parts['query'] ?? '') as $pair) {
                    if ($pair[0] === 'url') {
                        $target = $pair[1];
                    }
                }
                if ($target !== null && $target !== '') {
                    $current = $target;
                    continue;
                }
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            [$location, $body] = call_user_func($fetch, $current, min(PMIR_LINK_TIMEOUT, $remaining));
            if (is_string($location) && $location !== '') {
                $current = pmir_urljoin($current, $location);
                continue;
            }
            $target = pmir_interstitial_target((string) $body);
            if ($target === null) {
                $target = pmir_interstitial_js_target((string) $body);
            }
            if ($target === null || $target === '') {
                break;
            }
            $current = pmir_urljoin(
                $current,
                html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            );
        }
    } catch (Throwable $e) {
        // A failed lookup keeps the shortened link.
    }
    return $value;
}

/** Resolve the destination and page-title label of a link. */
function pmir_resolve_link($value, $fetch = null, $page_fetch = null, $deadline = null)
{
    $value = (string) $value;
    $deadline = $deadline === null ? microtime(true) + 15.0 : (float) $deadline;
    $destination = pmir_resolve_url($value, $fetch, $deadline);
    if (!pmir_is_shortened_link($value) || $destination === $value) {
        return [$destination, $value];
    }
    $page_fetch = $page_fetch ?? 'pmir_fetch_html';
    $current = $destination;
    try {
        for ($i = 0; $i < 5; $i++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            [$location, $body] = call_user_func($page_fetch, $current, min(PMIR_LINK_TIMEOUT, $remaining));
            if (is_string($location) && $location !== '') {
                $current = pmir_urljoin($current, $location);
                continue;
            }
            if (!is_string($body) || $body === '') {
                break;
            }
            $destination = pmir_clean_url($current);
            $headline = pmir_page_headline($body);
            if (pmir_is_error_page_title($headline)) {
                $headline = '';
            }
            return [$destination, $headline !== '' ? $headline : $destination];
        }
    } catch (Throwable $e) {
        // The destination is still a useful label when its page is unavailable.
    }
    return [$destination, $destination];
}

/** Distinct links in a post's own text, in the order the renderer meets them. */
function pmir_extract_links($commentary, $omit_trailing_people = true)
{
    [, $token_paragraphs] = pmir_split_commentary($commentary, $omit_trailing_people);
    $urls = [];
    foreach ($token_paragraphs as $tokens) {
        foreach ($tokens as $token) {
            if (!is_string($token)) {
                continue;
            }
            foreach (explode("\n", $token) as $line) {
                foreach (pmir_line_links($line) as $link) {
                    if (!in_array($link['url'], $urls, true)) {
                        $urls[] = $link['url'];
                    }
                }
            }
        }
    }
    return $urls;
}
