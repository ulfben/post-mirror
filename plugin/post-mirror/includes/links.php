<?php

/**
 * Shortened link expansion and page titles.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text, kept for the caller or caught and discarded.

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
function pmir_clean_url(mixed $value): string
{
    $value = (string) $value;
    $candidate = stripos($value, 'www.') === 0 ? 'https://' . $value : $value;
    $parts = wp_parse_url($candidate);
    $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
    $host = is_array($parts) ? ($parts['host'] ?? null) : null;
    if (!is_string($scheme) || pmir_is_falsy($scheme) || !is_string($host) || pmir_is_falsy($host)
        || !in_array(strtolower($scheme), ['http', 'https'], true)) {
        return $value;
    }
    $params = [];
    wp_parse_str((string) ($parts['query'] ?? ''), $params);
    $tracking = [];
    foreach (array_keys($params) as $key) {
        if (preg_match('~' . PMIR_TRACKING_PATTERN . '~Di', (string) $key) === 1) {
            $tracking[] = (string) $key;
        }
    }
    if ($tracking === []) {
        return $candidate;
    }
    return remove_query_arg($tracking, $candidate);
}

function pmir_is_shortened_link(mixed $value): bool
{
    return (bool) preg_match('~^https?://lnkd\.in/~i', (string) $value);
}

function pmir_normalize_space(mixed $value): string
{
    $parts = preg_split('~(*UCP)\s+~u', pmir_trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
    return implode(' ', is_array($parts) ? $parts : []);
}

/** Whether a page title looks like an error or access gate rather than content. */
function pmir_is_error_page_title(mixed $title): bool
{
    $normalized = pmir_normalize_space($title);
    $parts = preg_split('~(*UCP)\s+[-\x{2013}\x{2014}|]\s+~u', $normalized, 2);
    $headline = $parts[0] ?? '';
    $headline = preg_replace('~(*UCP)[ .!?:;,\x{2026}]+\z~u', '', $headline);
    return in_array(mb_strtolower((string) $headline, 'UTF-8'), PMIR_ERROR_PAGE_TITLES, true);
}

/** The page headline: first h1, then og:title, then title. */
function pmir_page_headline(mixed $html): string
{
    $social_title = '';
    $heading = '';
    $document_title = '';
    $title_seen = false;
    $in_h1 = false;
    $h1_text = '';
    $svg_depth = 0;
    $processor = new WP_HTML_Tag_Processor((string) $html);
    while ($processor->next_token()) {
        if ($svg_depth > 0) {
            if ($processor->get_tag() === 'SVG') {
                if ($processor->is_tag_closer()) {
                    $svg_depth--;
                } elseif (!$processor->has_self_closing_flag()) {
                    $svg_depth++;
                }
            }
            continue;
        }
        $tag = $processor->get_tag();
        if ($tag === 'SVG') {
            if (!$processor->is_tag_closer() && !$processor->has_self_closing_flag()) {
                $svg_depth = 1;
            }
            continue;
        }
        if ($processor->get_token_type() === '#text') {
            if ($in_h1) {
                $h1_text .= (string) $processor->get_modifiable_text();
            }
            continue;
        }
        if ($tag === 'H1') {
            if ($processor->is_tag_closer()) {
                if ($in_h1) {
                    $value = pmir_normalize_space($h1_text);
                    if ($value !== '' && $heading === '') {
                        $heading = $value;
                    }
                    $in_h1 = false;
                    $h1_text = '';
                }
            } else {
                if ($in_h1) {
                    $value = pmir_normalize_space($h1_text);
                    if ($value !== '' && $heading === '') {
                        $heading = $value;
                    }
                }
                $in_h1 = true;
                $h1_text = '';
            }
        } elseif ($tag === 'META' && !$processor->is_tag_closer()) {
            $property = $processor->get_attribute('property');
            if (is_string($property) && strtolower(trim($property)) === 'og:title') {
                $content = $processor->get_attribute('content');
                if (is_string($content)) {
                    $social_title = $content;
                }
            }
        } elseif ($tag === 'TITLE' && !$processor->is_tag_closer() && !$title_seen) {
            $title_seen = true;
            $document_title = (string) $processor->get_modifiable_text();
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
function pmir_interstitial_target(mixed $html): ?string
{
    $destination = null;
    $refresh = null;
    $svg_depth = 0;
    $processor = new WP_HTML_Tag_Processor((string) $html);
    while ($processor->next_token()) {
        if ($svg_depth > 0) {
            if ($processor->get_tag() === 'SVG') {
                if ($processor->is_tag_closer()) {
                    $svg_depth--;
                } elseif (!$processor->has_self_closing_flag()) {
                    $svg_depth++;
                }
            }
            continue;
        }
        $tag = $processor->get_tag();
        if ($tag === 'SVG') {
            if (!$processor->is_tag_closer() && !$processor->has_self_closing_flag()) {
                $svg_depth = 1;
            }
            continue;
        }
        if ($processor->get_token_type() !== '#tag') {
            continue;
        }
        if ($tag === 'A' && !$processor->is_tag_closer()) {
            if ($processor->get_attribute('data-tracking-control-name') === 'external_url_click') {
                $href = $processor->get_attribute('href');
                if (is_string($href)) {
                    $destination = $href;
                }
            }
        } elseif ($tag === 'META' && !$processor->is_tag_closer()) {
            $equiv = $processor->get_attribute('http-equiv');
            if (is_string($equiv) && strtolower(trim($equiv)) === 'refresh') {
                $content = $processor->get_attribute('content');
                if (is_string($content) && preg_match('~(*UCP)\burl\s*=\s*(.+)~iu', $content, $match) === 1) {
                    $refresh = trim($match[1], " '\"");
                }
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

function pmir_interstitial_js_target(mixed $body): ?string
{
    if (preg_match(
        '~(?:window\.)?location(?:\.href)?\s*=\s*[\'"]([^\'"]+)[\'"]|(?:window\.)?location\.(?:replace|assign)\s*\(\s*[\'"]([^\'"]+)[\'"]~iu',
        (string) $body,
        $match,
        PREG_UNMATCHED_AS_NULL,
    ) === 1) {
        if (is_string($match[1]) && !pmir_is_falsy($match[1])) {
            return $match[1];
        }
        if (is_string($match[2] ?? null) && !pmir_is_falsy($match[2])) {
            return $match[2];
        }
    }
    return null;
}

function pmir_valid_fetch_url(mixed $url): bool
{
    $parts = wp_parse_url((string) $url);
    $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
    $host = is_array($parts) ? ($parts['host'] ?? null) : null;
    if (!is_string($scheme) || pmir_is_falsy($scheme) || !is_string($host) || pmir_is_falsy($host)
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $scheme = strtolower($scheme);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $default = $scheme === 'https' ? 443 : 80;
    return !isset($parts['port']) || (int) $parts['port'] === $default;
}

/** The URL a response ended at, after any redirects WordPress followed. */
/**
 * @param array<string, mixed> $response
 */
function pmir_response_url(array $response, mixed $fallback): string
{
    if (isset($response['http_response']) && $response['http_response'] instanceof WP_HTTP_Requests_Response) {
        $url = $response['http_response']->get_response_object()->url;
        if ($url !== '') {
            return $url;
        }
    }
    return (string) $fallback;
}

/**
 * One bounded HTTP GET through WordPress's safe HTTP API.
 *
 * @return array<string, mixed>
 */
function pmir_http_get_public(mixed $url, float|int $timeout, int $limit, bool $accept_html = false, int $redirection = 0): array
{
    if (!pmir_valid_fetch_url($url)) {
        throw new InvalidArgumentException(__('Invalid page URL', 'post-mirror'));
    }
    $response = wp_safe_remote_get((string) $url, [
        'timeout' => max(0.001, min(PMIR_LINK_TIMEOUT, (float) $timeout)),
        'redirection' => max(0, (int) $redirection),
        'limit_response_size' => $limit,
        'user-agent' => 'LinkedInWordPressMirror/0.1',
        'headers' => ['Accept' => $accept_html ? 'text/html,application/xhtml+xml' : '*/*'],
    ]);
    if (is_wp_error($response)) {
        throw new RuntimeException(sprintf(
            /* translators: %s: HTTP error message. */
            __('Page request failed: %s', 'post-mirror'),
            $response->get_error_message(),
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; the caller keeps the short link and stores no message.
    }
    return $response;
}

/**
 * @param array<string, mixed> $response
 */
function pmir_remote_header(array $response, string $name): string
{
    $value = wp_remote_retrieve_header($response, $name);
    if (is_array($value)) {
        $value = end($value);
    }
    return is_string($value) ? $value : '';
}

/** Decode a response body using its declared charset, falling back to UTF-8. */
function pmir_decode_body(mixed $body, mixed $content_type = ''): string
{
    $encoding = 'UTF-8';
    if (preg_match('~charset\s*=\s*["\']?([^\s;"\']+)~i', (string) $content_type, $match) === 1) {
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

/**
 * Fetch redirect or interstitial content without following redirects.
 *
 * @return array{0: string, 1: string}
 */
function pmir_redirect_fetch(mixed $url, float|int $timeout): array
{
    $response = pmir_http_get_public($url, $timeout, PMIR_REDIRECT_READ_BYTES, false, 0);
    $status = (int) wp_remote_retrieve_response_code($response);
    $final = pmir_response_url($response, $url);
    if ($status >= 300 && $status < 400) {
        $location = pmir_remote_header($response, 'location');
        if ($location !== '') {
            return [WP_Http::make_absolute_url($location, $final), ''];
        }
        return [$final, ''];
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException(sprintf(
            /* translators: %d: HTTP status code. */
            __('Redirect request returned status %d', 'post-mirror'),
            $status,
        )); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error; the caller keeps the short link and stores no message.
    }
    return [$final, pmir_decode_body(wp_remote_retrieve_body($response))];
}

/**
 * Fetch an HTML page, following redirects through WordPress and enforcing byte limits.
 *
 * @return array{0: string, 1: string}
 */
function pmir_fetch_html(mixed $url, float|int $timeout): array
{
    $response = pmir_http_get_public($url, $timeout, PMIR_MAX_HTML_BYTES, true, 5);
    $status = (int) wp_remote_retrieve_response_code($response);
    $final = pmir_response_url($response, $url);
    $content_type = pmir_remote_header($response, 'content-type');
    $media_type = strtolower(trim(explode(';', $content_type)[0]));
    if ($status !== 200 || !in_array($media_type, ['text/html', 'application/xhtml+xml'], true)) {
        return [$final, ''];
    }
    return [$final, pmir_decode_body(wp_remote_retrieve_body($response), $content_type)];
}

/** Expand an lnkd.in link, following redirects and interstitials through WordPress. */
function pmir_resolve_url(mixed $value, ?callable $fetch = null, float|int|null $deadline = null): string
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
            $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
            $host_part = is_array($parts) ? ($parts['host'] ?? null) : null;
            if (!is_string($scheme) || pmir_is_falsy($scheme) || !is_string($host_part) || pmir_is_falsy($host_part)
                || !in_array(strtolower($scheme), ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                break;
            }
            $host = strtolower($host_part);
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
                $query = [];
                wp_parse_str((string) ($parts['query'] ?? ''), $query);
                $target = isset($query['url']) && is_string($query['url']) ? $query['url'] : '';
                if ($target !== '') {
                    $current = $target;
                    continue;
                }
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            /** @var array{0: mixed, 1: mixed} $result */
            $result = call_user_func($fetch, $current, min(PMIR_LINK_TIMEOUT, $remaining));
            [$final, $body] = $result;
            if (is_string($final) && $final !== '') {
                $next = WP_Http::make_absolute_url($final, $current);
                if ($next !== $current) {
                    $current = $next;
                    $next_parts = wp_parse_url($current);
                    $next_host = is_array($next_parts) ? strtolower((string) ($next_parts['host'] ?? '')) : '';
                    $next_path = is_array($next_parts) ? (string) ($next_parts['path'] ?? '') : '';
                    $next_safety = in_array($next_host, ['linkedin.com', 'www.linkedin.com'], true)
                        && strpos($next_path, '/safety/go') === 0;
                    if ($next_host !== 'lnkd.in' && !$next_safety) {
                        return pmir_clean_url($current);
                    }
                    if ($body === '') {
                        continue;
                    }
                }
            }
            $target = pmir_interstitial_target((string) $body);
            if ($target === null) {
                $target = pmir_interstitial_js_target((string) $body);
            }
            if ($target === null || $target === '') {
                break;
            }
            $current = WP_Http::make_absolute_url(
                html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                $current,
            );
        }
    } catch (Throwable $e) {
        // A failed lookup keeps the shortened link.
    }
    return $value;
}

/**
 * Resolve the destination and page-title label of a link.
 *
 * @return array{0: string, 1: string}
 */
function pmir_resolve_link(mixed $value, ?callable $fetch = null, ?callable $page_fetch = null, float|int|null $deadline = null): array
{
    $value = (string) $value;
    $deadline = $deadline === null ? microtime(true) + 15.0 : (float) $deadline;
    $destination = pmir_resolve_url($value, $fetch, $deadline);
    if (!pmir_is_shortened_link($value) || $destination === $value) {
        return [$destination, $value];
    }
    $page_fetch = $page_fetch ?? 'pmir_fetch_html';
    $remaining = $deadline - microtime(true);
    if ($remaining <= 0) {
        return [$destination, $destination];
    }
    try {
        /** @var array{0: mixed, 1: mixed} $result */
        $result = call_user_func($page_fetch, $destination, min(PMIR_LINK_TIMEOUT, $remaining));
        [$final, $body] = $result;
        if (!is_string($body) || $body === '') {
            return [$destination, $destination];
        }
        if (is_string($final) && $final !== '') {
            $final = WP_Http::make_absolute_url($final, $destination);
            if (pmir_valid_fetch_url($final)) {
                $destination = pmir_clean_url($final);
            }
        }
        $headline = pmir_page_headline($body);
        if (pmir_is_error_page_title($headline)) {
            $headline = '';
        }
        return [$destination, $headline !== '' ? $headline : $destination];
    } catch (Throwable $e) {
        // The destination is still a useful label when its page is unavailable.
    }
    return [$destination, $destination];
}

/**
 * Distinct links in a post's own text, in the order the renderer meets them.
 *
 * @return list<string>
 */
function pmir_extract_links(mixed $commentary, bool $omit_trailing_people = true): array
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
