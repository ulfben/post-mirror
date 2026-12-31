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

/** Whether this WordPress refuses link-local and other internal addresses in HTTP requests. */
function pmir_links_can_look_up(): bool
{
    return wp_http_validate_url('http://169.254.169.254/') === false;
}

/** Remove tracking parameters and add https:// before www. links. */
function pmir_clean_url(mixed $value): string
{
    $value = (string) $value;
    $candidate = stripos($value, 'www.') === 0 ? 'https://' . $value : $value;
    $parts = wp_parse_url($candidate);
    $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
    $host = is_array($parts) ? ($parts['host'] ?? null) : null;
    if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)
        || !is_string($host) || in_array($host, ['', '0'], true)) {
        return $value;
    }
    $query = $parts['query'] ?? null;
    if (!is_string($query) || $query === '') {
        return $candidate;
    }
    $new_query = pmir_clean_query($query);
    if ($new_query === null) {
        return $candidate;
    }
    $query_start = strpos($candidate, '?');
    if ($query_start === false) {
        return $candidate;
    }
    $fragment_start = strpos($candidate, '#', $query_start);
    $base = substr($candidate, 0, $query_start);
    if (stripos($base, 'http://') === 0) {
        $base = 'http://' . substr($base, 7);
    } elseif (stripos($base, 'https://') === 0) {
        $base = 'https://' . substr($base, 8);
    }
    $fragment = $fragment_start === false ? '' : substr($candidate, $fragment_start);
    return $base . ($new_query === '' ? '' : '?' . $new_query) . $fragment;
}

/** Remove tracking parameters from a query string, keeping the rest as written. */
function pmir_clean_query(string $query): ?string
{
    $kept = [];
    $dropped = false;
    foreach (explode('&', $query) as $part) {
        $name = explode('=', $part, 2)[0];
        if (preg_match('~' . PMIR_TRACKING_PATTERN . '~Di', urldecode($name)) === 1) {
            $dropped = true;
            continue;
        }
        $kept[] = $part;
    }
    return $dropped ? implode('&', $kept) : null;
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

/**
 * Yield once for each HTML token outside an <svg> subtree.
 *
 * @return Generator<int, null, mixed, void>
 */
function pmir_html_tokens_outside_svg(WP_HTML_Tag_Processor $processor): Generator
{
    $svg_depth = 0;
    while ($processor->next_token()) {
        $was_in_svg = $svg_depth > 0;
        $svg_depth = pmir_svg_depth_after_token($svg_depth, $processor);
        if ($was_in_svg || $svg_depth > 0 || $processor->get_tag() === 'SVG') {
            continue;
        }
        yield null;
    }
}

function pmir_svg_depth_after_token(int $depth, WP_HTML_Tag_Processor $processor): int
{
    if ($processor->get_tag() !== 'SVG') {
        return $depth;
    }
    if ($processor->is_tag_closer()) {
        return $depth > 0 ? $depth - 1 : 0;
    }
    if ($processor->has_self_closing_flag()) {
        return $depth;
    }
    return $depth + 1;
}

/**
 * @param array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string} $state
 * @return array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string}
 */
function pmir_headline_finish_h1(array $state): array
{
    if (!$state['in_h1']) {
        return $state;
    }
    $value = pmir_normalize_space($state['h1_text']);
    if ($value !== '' && $state['heading'] === '') {
        $state['heading'] = $value;
    }
    return $state;
}

/**
 * @param array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string} $state
 * @return array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string}
 */
function pmir_headline_h1_token(array $state, WP_HTML_Tag_Processor $processor): array
{
    if (!$processor->is_tag_closer()) {
        $state = pmir_headline_finish_h1($state);
        $state['in_h1'] = true;
        $state['h1_text'] = '';
        return $state;
    }
    if (!$state['in_h1']) {
        return $state;
    }
    $state = pmir_headline_finish_h1($state);
    $state['in_h1'] = false;
    $state['h1_text'] = '';
    return $state;
}

/**
 * @param array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string} $state
 * @return array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string}
 */
function pmir_headline_meta_token(array $state, WP_HTML_Tag_Processor $processor): array
{
    $property = $processor->get_attribute('property');
    if (is_string($property) && strtolower(trim($property)) === 'og:title') {
        $content = $processor->get_attribute('content');
        if (is_string($content)) {
            $state['social_title'] = $content;
        }
    }
    return $state;
}

/**
 * @param array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string} $state
 * @return array{social_title: string, heading: string, document_title: string, title_seen: bool, in_h1: bool, h1_text: string}
 */
function pmir_headline_token(array $state, WP_HTML_Tag_Processor $processor): array
{
    $tag = $processor->get_tag();
    if ($processor->get_token_type() === '#text') {
        if ($state['in_h1']) {
            $state['h1_text'] .= (string) $processor->get_modifiable_text();
        }
        return $state;
    }
    if ($tag === 'H1') {
        return pmir_headline_h1_token($state, $processor);
    }
    if ($tag === 'META' && !$processor->is_tag_closer()) {
        return pmir_headline_meta_token($state, $processor);
    }
    if ($tag === 'TITLE' && !$processor->is_tag_closer() && !$state['title_seen']) {
        $state['title_seen'] = true;
        $state['document_title'] = (string) $processor->get_modifiable_text();
    }
    return $state;
}

/** @param list<string> $candidates */
function pmir_first_page_title(array $candidates): string
{
    foreach ($candidates as $value) {
        $normalized = pmir_normalize_space($value);
        if ($normalized !== '' && mb_strlen($normalized, 'UTF-8') <= PMIR_PAGE_TITLE_LIMIT) {
            return $normalized;
        }
    }
    return '';
}

/** The page headline: first h1, then og:title, then title. */
function pmir_page_headline(mixed $html): string
{
    $state = [
        'social_title' => '',
        'heading' => '',
        'document_title' => '',
        'title_seen' => false,
        'in_h1' => false,
        'h1_text' => '',
    ];
    $processor = new WP_HTML_Tag_Processor((string) $html);
    foreach (pmir_html_tokens_outside_svg($processor) as $_) {
        $state = pmir_headline_token($state, $processor);
    }
    return pmir_first_page_title([$state['heading'], $state['social_title'], $state['document_title']]);
}

function pmir_interstitial_link_target(WP_HTML_Tag_Processor $processor): ?string
{
    if ($processor->get_attribute('data-tracking-control-name') !== 'external_url_click') {
        return null;
    }
    $href = $processor->get_attribute('href');
    return is_string($href) ? $href : null;
}

function pmir_interstitial_refresh_target(WP_HTML_Tag_Processor $processor): ?string
{
    $equiv = $processor->get_attribute('http-equiv');
    if (!is_string($equiv) || strtolower(trim($equiv)) !== 'refresh') {
        return null;
    }
    $content = $processor->get_attribute('content');
    if (!is_string($content) || preg_match('~(*UCP)\burl\s*=\s*(.+)~iu', $content, $match) !== 1) {
        return null;
    }
    return trim($match[1], " '\"");
}

/**
 * @param array{destination: string|null, refresh: string|null} $state
 * @return array{destination: string|null, refresh: string|null}
 */
function pmir_interstitial_token(array $state, WP_HTML_Tag_Processor $processor): array
{
    if ($processor->get_token_type() !== '#tag') {
        return $state;
    }
    $tag = $processor->get_tag();
    if ($tag === 'A' && !$processor->is_tag_closer()) {
        $target = pmir_interstitial_link_target($processor);
        if ($target !== null) {
            $state['destination'] = $target;
        }
    } elseif ($tag === 'META' && !$processor->is_tag_closer()) {
        $target = pmir_interstitial_refresh_target($processor);
        if ($target !== null) {
            $state['refresh'] = $target;
        }
    }
    return $state;
}

/** Destination embedded in a LinkedIn or other interstitial page. */
function pmir_interstitial_target(mixed $html): ?string
{
    $state = ['destination' => null, 'refresh' => null];
    $processor = new WP_HTML_Tag_Processor((string) $html);
    foreach (pmir_html_tokens_outside_svg($processor) as $_) {
        $state = pmir_interstitial_token($state, $processor);
    }
    if (is_string($state['destination']) && $state['destination'] !== '') {
        return $state['destination'];
    }
    if (is_string($state['refresh']) && $state['refresh'] !== '') {
        return $state['refresh'];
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
        if (is_string($match[1]) && $match[1] !== '0') {
            return $match[1];
        }
        if (is_string($match[2] ?? null) && $match[2] !== '0') {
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
    if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)
        || !is_string($host) || in_array($host, ['', '0'], true)
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $default = strtolower($scheme) === 'https' ? 443 : 80;
    return !isset($parts['port']) || (int) $parts['port'] === $default;
}

/**
 * The URL a response ended at, after any redirects WordPress followed.
 *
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
    if (!pmir_links_can_look_up()) {
        throw new RuntimeException(__('This WordPress cannot check link addresses', 'post-mirror'));
    }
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

/**
 * @return array{host: string, path: string, port: int|null, query: string}|null
 */
function pmir_link_url_parts(string $url): ?array
{
    $parts = wp_parse_url($url);
    $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
    $host = is_array($parts) ? ($parts['host'] ?? null) : null;
    if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)
        || !is_string($host) || in_array($host, ['', '0'], true)
        || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    return [
        'host' => strtolower($host),
        'path' => (string) ($parts['path'] ?? ''),
        'port' => isset($parts['port']) ? (int) $parts['port'] : null,
        'query' => (string) ($parts['query'] ?? ''),
    ];
}

function pmir_is_safety_url(string $host, string $path): bool
{
    return in_array($host, ['linkedin.com', 'www.linkedin.com'], true)
        && strpos($path, '/safety/go') === 0;
}

function pmir_safety_url_target(string $query): ?string
{
    $params = [];
    wp_parse_str($query, $params);
    $target = isset($params['url']) && is_string($params['url']) ? $params['url'] : '';
    return $target !== '' ? $target : null;
}

/** @return array{0: string, 1: string} */
function pmir_host_and_path(string $url): array
{
    $parts = wp_parse_url($url);
    $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
    $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
    return [$host, $path];
}

/** @return array{action: string, current: string, value?: string} */
function pmir_advance_redirect(string $current, mixed $final, mixed $body): array
{
    if (!is_string($final) || $final === '') {
        return ['action' => 'search', 'current' => $current];
    }
    $next = WP_Http::make_absolute_url($final, $current);
    if ($next === $current) {
        return ['action' => 'search', 'current' => $current];
    }
    [$next_host, $next_path] = pmir_host_and_path($next);
    if ($next_host !== 'lnkd.in' && !pmir_is_safety_url($next_host, $next_path)) {
        return ['action' => 'return', 'current' => $next, 'value' => pmir_clean_url($next)];
    }
    if ($body === '') {
        return ['action' => 'continue', 'current' => $next];
    }
    return ['action' => 'search', 'current' => $next];
}

function pmir_interstitial_body_target(mixed $body): ?string
{
    $target = pmir_interstitial_target((string) $body);
    if ($target === null) {
        $target = pmir_interstitial_js_target((string) $body);
    }
    return $target === null || $target === '' ? null : $target;
}

/** @return array{action: string, current: string, value?: string} */
function pmir_resolve_fetch_once(string $current, callable $fetch, float $deadline): array
{
    $remaining = $deadline - microtime(true);
    if ($remaining <= 0) {
        return ['action' => 'break', 'current' => $current];
    }
    /** @var array{0: mixed, 1: mixed} $result */
    $result = call_user_func($fetch, $current, min(PMIR_LINK_TIMEOUT, $remaining));
    [$final, $body] = $result;
    $advanced = pmir_advance_redirect($current, $final, $body);
    if ($advanced['action'] !== 'search') {
        return $advanced;
    }
    $target = pmir_interstitial_body_target($body);
    if ($target === null) {
        return ['action' => 'break', 'current' => $advanced['current']];
    }
    $next = WP_Http::make_absolute_url(
        html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        $advanced['current'],
    );
    return ['action' => 'continue', 'current' => $next];
}

/** @return array{action: string, current: string, value?: string} */
function pmir_resolve_url_once(string $current, callable $fetch, float $deadline): array
{
    $parts = pmir_link_url_parts($current);
    if ($parts === null) {
        return ['action' => 'break', 'current' => $current];
    }
    $safety = pmir_is_safety_url($parts['host'], $parts['path']);
    if ($parts['host'] !== 'lnkd.in' && !$safety) {
        return ['action' => 'return', 'current' => $current, 'value' => pmir_clean_url($current)];
    }
    if ($parts['port'] !== null && !in_array($parts['port'], [80, 443], true)) {
        return ['action' => 'break', 'current' => $current];
    }
    if ($safety) {
        $target = pmir_safety_url_target($parts['query']);
        if ($target !== null) {
            return ['action' => 'continue', 'current' => $target];
        }
    }
    return pmir_resolve_fetch_once($current, $fetch, $deadline);
}

/** Expand an lnkd.in link, following redirects and interstitials through WordPress. */
function pmir_resolve_url(mixed $value, ?callable $fetch = null, float|int|null $deadline = null): string
{
    $value = (string) $value;
    if (!pmir_is_shortened_link($value)) {
        return pmir_clean_url($value);
    }
    if ($fetch === null && !pmir_links_can_look_up()) {
        return $value;
    }
    $deadline = $deadline === null ? microtime(true) + 15.0 : (float) $deadline;
    $fetch = $fetch ?? 'pmir_redirect_fetch';
    $current = $value;
    try {
        for ($i = 0; $i < 5; $i++) {
            $step = pmir_resolve_url_once($current, $fetch, $deadline);
            $current = $step['current'];
            if ($step['action'] === 'return') {
                return (string) ($step['value'] ?? '');
            }
            if ($step['action'] === 'break') {
                break;
            }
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
 * @param list<string> $urls
 * @return list<string>
 */
function pmir_add_line_links(string $line, array $urls): array
{
    foreach (pmir_line_links($line) as $link) {
        if (!in_array($link['url'], $urls, true)) {
            $urls[] = $link['url'];
        }
    }
    return $urls;
}

/**
 * @param list<string> $urls
 * @return list<string>
 */
function pmir_add_token_links(string $token, array $urls): array
{
    foreach (explode("\n", $token) as $line) {
        $urls = pmir_add_line_links($line, $urls);
    }
    return $urls;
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
            $urls = pmir_add_token_links($token, $urls);
        }
    }
    return $urls;
}
