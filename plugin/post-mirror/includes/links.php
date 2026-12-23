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
function pmir_clean_url($value) {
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

function pmir_is_shortened_link($value) {
    return (bool) preg_match('~^https?://lnkd\.in/~i', (string) $value);
}

/** Resolve a relative URL against a base, like Python's urllib.parse.urljoin. */
function pmir_urljoin($base, $relative) {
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
    return is_string($absolute) && $absolute !== '' ? $absolute : $relative;
}

function pmir_normalize_space($value) {
    $parts = preg_split('~(*UCP)\s+~u', pmir_trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
    return implode(' ', is_array($parts) ? $parts : []);
}

/** Whether a page title looks like an error or access gate rather than content. */
function pmir_is_error_page_title($title) {
    $normalized = pmir_normalize_space($title);
    $parts = preg_split('~(*UCP)\s+[-\x{2013}\x{2014}|]\s+~u', $normalized, 2);
    $headline = $parts[0] ?? '';
    $headline = preg_replace('~(*UCP)[ .!?:;,\x{2026}]+\z~u', '', $headline);
    return in_array(mb_strtolower((string) $headline, 'UTF-8'), PMIR_ERROR_PAGE_TITLES, true);
}

/** Parse attributes from an opening tag into lowercased names with decoded values. */
function pmir_parse_attributes($raw) {
    $attributes = [];
    if (preg_match_all('~([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~s', (string) $raw, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            $value = $match[2] ?? ($match[3] ?? ($match[4] ?? ''));
            $attributes[$name] = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $attributes;
}

/** Walk the tags and text of an HTML fragment without a DOM extension. */
function pmir_html_events($html) {
    $html = (string) $html;
    $events = [];
    $pattern = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<![^>]*>|<\s*(/?)\s*([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']+|"[^"]*"|\'[^\']*\')*)>~s';
    $offset = 0;
    if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($matches as $match) {
            $start = $match[0][1];
            if ($start > $offset) {
                $events[] = ['type' => 'data', 'text' => substr($html, $offset, $start - $offset)];
            }
            $raw = $match[0][0];
            $offset = $start + strlen($raw);
            if (strlen($raw) > 1 && ($raw[1] === '!' || $raw[1] === '?')) {
                continue;
            }
            $closing = trim($match[1][0] ?? '') === '/';
            $name = strtolower($match[2][0] ?? '');
            $attrs_raw = $match[3][0] ?? '';
            if ($closing) {
                $events[] = ['type' => 'end', 'name' => $name];
            } else {
                $self_closing = (bool) preg_match('~/\s*\z~', $attrs_raw);
                $events[] = [
                    'type' => 'start',
                    'name' => $name,
                    'attrs' => pmir_parse_attributes($attrs_raw),
                    'self_closing' => $self_closing,
                ];
            }
        }
    }
    if ($offset < strlen($html)) {
        $events[] = ['type' => 'data', 'text' => substr($html, $offset)];
    }
    return $events;
}

/** The page headline: first h1, then og:title, then title. */
function pmir_page_headline($html) {
    $social_title = '';
    $heading = '';
    $document_title = '';
    $active = null;
    $text = [];
    foreach (pmir_html_events($html) as $event) {
        if ($event['type'] === 'start') {
            $name = $event['name'];
            if ($name === 'meta' && strtolower($event['attrs']['property'] ?? '') === 'og:title') {
                $social_title = $event['attrs']['content'] ?? '';
            } elseif (in_array($name, ['h1', 'title'], true) && $active === null) {
                $active = $name;
                $text = [];
                if (!empty($event['self_closing'])) {
                    $active = null;
                }
            }
        } elseif ($event['type'] === 'data') {
            if ($active !== null) {
                $text[] = $event['text'];
            }
        } elseif ($event['type'] === 'end') {
            if ($event['name'] === $active) {
                $value = pmir_trim(html_entity_decode(implode('', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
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
function pmir_interstitial_target($html) {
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
        if ($event['name'] === 'meta' && strtolower($attrs['http-equiv'] ?? '') === 'refresh') {
            if (preg_match('~(*UCP)\burl\s*=\s*(.+)$~iu', $attrs['content'] ?? '', $match)) {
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

function pmir_interstitial_js_target($body) {
    if (preg_match(
        '~(?:window\.)?location(?:\.href)?\s*=\s*[\'"]([^\'"]+)[\'"]|(?:window\.)?location\.(?:replace|assign)\s*\(\s*[\'"]([^\'"]+)[\'"]~iu',
        (string) $body,
        $match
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
function pmir_public_address($address) {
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

function pmir_ip_in_network($packed, $network, $bits) {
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
function pmir_resolve_host($host) {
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

function pmir_check_public_host($host) {
    $addresses = pmir_resolve_host($host);
    if (!$addresses) {
        return false;
    }
    foreach ($addresses as $address) {
        if (!pmir_public_address($address)) {
            return false;
        }
    }
    return true;
}

function pmir_valid_fetch_url($url) {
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

/** One bounded HTTP GET of a public address, using WordPress's HTTP API. */
function pmir_http_get_public($url, $timeout, $limit, $accept_html = false) {
    if (!pmir_valid_fetch_url($url)) {
        throw new InvalidArgumentException('Invalid page URL');
    }
    $parts = wp_parse_url($url);
    if (!pmir_check_public_host($parts['host'] ?? '')) {
        throw new RuntimeException('Refused non-public page address');
    }
    $response = wp_safe_remote_get($url, [
        'timeout' => max(0.001, min(PMIR_LINK_TIMEOUT, (float) $timeout)),
        'redirection' => 0,
        'limit_response_size' => $limit,
        'user-agent' => 'LinkedInWordPressMirror/0.1',
        'headers' => ['Accept' => $accept_html ? 'text/html,application/xhtml+xml' : '*/*'],
    ]);
    if (is_wp_error($response)) {
        throw new RuntimeException('Page request failed: ' . $response->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; the caller keeps the short link and stores no message.
    }
    return $response;
}

function pmir_remote_header($response, $name) {
    $value = wp_remote_retrieve_header($response, $name);
    if (is_array($value)) {
        $value = end($value);
    }
    return is_string($value) ? $value : '';
}

/** Decode a response body using its declared charset, falling back to UTF-8. */
function pmir_decode_body($body, $content_type = '') {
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
function pmir_redirect_fetch($url, $timeout) {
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
function pmir_fetch_html($url, $timeout) {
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
function pmir_resolve_url($value, $fetch = null, $deadline = null) {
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
                html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            );
        }
    } catch (Throwable $e) {
        // A failed lookup keeps the shortened link.
    }
    return $value;
}

/** Resolve the destination and page-title label of a link. */
function pmir_resolve_link($value, $fetch = null, $page_fetch = null, $deadline = null) {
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
function pmir_extract_links($commentary, $omit_trailing_people = true) {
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
