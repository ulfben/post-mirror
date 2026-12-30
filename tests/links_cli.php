<?php

/**
 * Unit checks for link expansion, page titles and URL safety.
 * Run with `wp eval-file /tests/links_cli.php`.
 */

$GLOBALS['pmir_checks'] = 0;

function pmir_check($condition, $message)
{
    $GLOBALS['pmir_checks']++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function pmir_check_same($actual, $expected, $message)
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $message\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    pmir_check(true, $message);
}

// --- clean_url --------------------------------------------------------------
$clean_cases = [
    'www.example.org/Path' => 'https://www.example.org/Path',
    'https://example.org/page?a=1&utm_source=li&b=2' => 'https://example.org/page?a=1&b=2',
    'https://example.org/page?utm_source=li' => 'https://example.org/page',
    'https://example.org/page?' => 'https://example.org/page?',
    'HTTPS://Example.ORG/Path?utm_medium=x&z=1' => 'https://Example.ORG/Path?z=1',
    'https://example.org/a%20b?x=a%20b&utm_source=1' => 'https://example.org/a%20b?x=a+b',
    'https://example.org/a?x=1+2&utm_source=1' => 'https://example.org/a?x=1+2',
    'https://example.org/x?UTM_SOURCE=1&a=1' => 'https://example.org/x?a=1',
    'https://example.org/x?fbclid=1&a=1' => 'https://example.org/x?a=1',
    'https://example.org/page?utm_source=li#frag' => 'https://example.org/page#frag',
    'not a url' => 'not a url',
    'ftp://example.org/x?utm_source=1' => 'ftp://example.org/x?utm_source=1',
];
foreach ($clean_cases as $input => $expected) {
    pmir_check_same(pmir_clean_url($input), $expected, "clean_url($input)");
}

// --- URL validation ---------------------------------------------------------
pmir_check(pmir_valid_fetch_url('https://example.test/page'), 'https default');
pmir_check(pmir_valid_fetch_url('http://example.test/page'), 'http default');
pmir_check(pmir_valid_fetch_url('https://example.test:443/page'), 'https explicit default');
pmir_check(!pmir_valid_fetch_url('ftp://example.test/page'), 'ftp refused');
pmir_check(!pmir_valid_fetch_url('https://example.test:8443/page'), 'other port refused');
pmir_check(!pmir_valid_fetch_url('https://user:pass@example.test/page'), 'credentials refused');
pmir_check(!pmir_valid_fetch_url('not a url'), 'invalid url refused');

// --- page titles and interstitials -----------------------------------------
pmir_check_same(pmir_page_headline('<title>Site title</title><meta property="og:title" content="Social &amp; title"><h1>Games &amp; <span>Innovation 2026</span></h1>'), 'Games & Innovation 2026', 'h1 wins');
pmir_check_same(pmir_page_headline('<meta property="og:title" content="Shared &amp; useful">'), 'Shared & useful', 'og:title fallback');
pmir_check_same(pmir_page_headline('<title>Document   title</title>'), 'Document title', 'title fallback and whitespace');
pmir_check_same(pmir_page_headline('<h1></h1><h1>Second</h1>'), 'Second', 'first non-empty h1');
pmir_check_same(pmir_page_headline('<h1>' . str_repeat('a', 301) . '</h1><title>Short title</title>'), 'Short title', 'overlong h1 falls through');
pmir_check_same(pmir_page_headline('<h1>' . str_repeat('a', 301) . '</h1>'), '', 'overlong only title');
pmir_check(pmir_is_error_page_title('An error has occurred - Example'), 'error title with site suffix');
pmir_check(pmir_is_error_page_title('Page not found | Example'), 'page not found title');
pmir_check(pmir_is_error_page_title('Just a moment...'), 'gate title');
pmir_check(!pmir_is_error_page_title('Error Handling in Unity'), 'article title mentioning error');
pmir_check_same(pmir_page_headline("<meta property='og:title' content='Right'>"), 'Right', 'single-quoted og:title');
pmir_check_same(pmir_page_headline('<meta property=og:title content=Right>'), 'Right', 'unquoted og:title');
pmir_check_same(pmir_page_headline('<script>var x = "<h1>Fake</h1>";</script><h1>Real</h1>'), 'Real', 'h1 inside script is not markup');
pmir_check_same(pmir_page_headline('<style>.x{content:"<h1>Fake</h1>"}</style><title>Real</title>'), 'Real', 'h1 inside style is not markup');
pmir_check_same(pmir_page_headline('<title>A<script><h1>X</h1></title><h1>Real</h1>'), 'Real', 'title is RCDATA');
pmir_check_same(pmir_page_headline('<title>A<script><h1>X</h1></title>'), 'A<script><h1>X</h1>', 'RCDATA title keeps markup as text');
pmir_check_same(pmir_page_headline('<!-- <h1>Fake</h1> --><title>Real</title>'), 'Real', 'comment is ignored');
pmir_check_same(pmir_page_headline('<textarea><h1>Fake</h1></textarea><title>Real</title>'), 'Real', 'h1 inside textarea is not markup');
pmir_check_same(pmir_page_headline('<h1>1 &lt; 2 &amp;amp; 3</h1>'), '1 < 2 &amp; 3', 'entities decode once');
pmir_check_same(
    pmir_page_headline('<title>Real title</title><body><svg><title>Menu icon</title></svg><p>Body</p></body>'),
    'Real title',
    'an svg title does not replace the document title',
);
pmir_check_same(
    pmir_page_headline('<h1><svg><title>Menu icon</title></svg> Real heading</h1>'),
    'Real heading',
    'an svg title inside h1 is skipped',
);
pmir_check_same(
    pmir_page_headline('<title>Document</title><table>text<h1>Heading</h1></table>'),
    'Heading',
    'h1 is read after text straight inside a table',
);
pmir_check_same(
    pmir_page_headline('<title>Document</title><b><p>x</b>y</p><h1>Heading</h1>'),
    'Heading',
    'h1 is read after misnested tags',
);
pmir_check_same(pmir_interstitial_target('<a href="https://example.test/go?utm_source=x" data-tracking-control-name="external_url_click">Continue</a>'), 'https://example.test/go?utm_source=x', 'interstitial anchor');
pmir_check_same(pmir_interstitial_target('<a data-tracking-control-name=external_url_click href=https://example.test/unquoted>Go</a>'), 'https://example.test/unquoted', 'unquoted interstitial anchor');
pmir_check_same(pmir_interstitial_target('<a data-tracking-control-name="external_url_click" href="https://example.test/a?x=1&amp;y=2">Go</a>'), 'https://example.test/a?x=1&y=2', 'interstitial anchor entities decoded');
pmir_check_same(pmir_interstitial_target('<meta http-equiv="refresh" content="0; URL=\'https://example.test/next\'">'), 'https://example.test/next', 'meta refresh');
pmir_check_same(pmir_interstitial_target('<meta http-equiv="refresh" content="0; url=https://example.test/first' . "\n" . 'second">'), 'https://example.test/first', 'meta refresh stops at a newline');
pmir_check_same(pmir_interstitial_target('<script>var s = \'<a data-tracking-control-name="external_url_click" href="https://evil.example/">\';</script><meta http-equiv="refresh" content="0;url=https://real.example/">'), 'https://real.example/', 'script is ignored in interstitial');
pmir_check_same(pmir_interstitial_target('<!-- <a data-tracking-control-name="external_url_click" href="https://evil.example/"> --><meta http-equiv="refresh" content="0;url=https://real.example/">'), 'https://real.example/', 'comment is ignored in interstitial');
pmir_check_same(pmir_interstitial_target('<a data-tracking-control-name="external_url_click" href=""><meta http-equiv="refresh" content="0;url=https://fallback.example/">'), 'https://fallback.example/', 'empty anchor falls back to refresh');
pmir_check_same(pmir_interstitial_target('<A DATA-TRACKING-CONTROL-NAME="external_url_click" HREF="https://example.test/upper">'), 'https://example.test/upper', 'uppercase anchor attributes');
pmir_check_same(
    pmir_interstitial_target('<table>text<a data-tracking-control-name="external_url_click" href="https://example.test/after">Go</a></table>'),
    'https://example.test/after',
    'interstitial anchor is read after text straight inside a table',
);
pmir_check_same(
    pmir_interstitial_target('<b><p>x</b>y</p><meta http-equiv="refresh" content="0;url=https://example.test/after">'),
    'https://example.test/after',
    'interstitial refresh is read after misnested tags',
);
pmir_check_same(pmir_interstitial_js_target("<script>window.location.replace('https://example.test/js');</script>"), 'https://example.test/js', 'js location.replace');
pmir_check_same(pmir_interstitial_js_target('<script>location.href = "https://example.test/js2";</script>'), 'https://example.test/js2', 'js location.href');

// --- resolve_url with stubbed fetches --------------------------------------
$calls = [];
$fetch = function ($url, $timeout) use (&$calls) {
    $calls[] = [$url, $timeout];
    if (strpos($url, 'lnkd.in/chain') !== false) {
        return ['https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/registration?utm_source=li&event=42'), ''];
    }
    if (strpos($url, 'lnkd.in/alpha') !== false) {
        return ['https://example.test/registration?utm_source=li&event=42', ''];
    }
    if (strpos($url, 'lnkd.in/anchor') !== false) {
        return [$url, '<a href="https://example.test/reg?utm_source=li&amp;event=42" data-tracking-control-name="external_url_click">Continue</a>'];
    }
    if (strpos($url, 'lnkd.in/meta') !== false) {
        return [$url, '<meta http-equiv="refresh" content="0; url=https://example.test/meta?utm_source=li">'];
    }
    if (strpos($url, 'lnkd.in/js') !== false) {
        return [$url, "<script>window.location.href = 'https://example.test/js?utm_source=li';</script>"];
    }
    if (strpos($url, 'lnkd.in/failed') !== false) {
        throw new RuntimeException('offline');
    }
    return [$url, ''];
};

pmir_check_same(pmir_resolve_url('https://lnkd.in/chain', $fetch), 'https://example.test/registration?event=42', 'redirect chain resolves and cleans');
pmir_check_same($calls[0][0], 'https://lnkd.in/chain', 'first fetch is the shortened link');
pmir_check_same(pmir_resolve_url('https://lnkd.in/alpha', $fetch), 'https://example.test/registration?event=42', 'redirected final URL is cleaned');
pmir_check_same(pmir_resolve_url('https://lnkd.in/anchor', $fetch), 'https://example.test/reg?event=42', 'interstitial anchor resolves');
pmir_check_same(pmir_resolve_url('https://lnkd.in/meta', $fetch), 'https://example.test/meta', 'meta refresh resolves');
pmir_check_same(pmir_resolve_url('https://lnkd.in/js', $fetch), 'https://example.test/js', 'js redirect resolves');
pmir_check_same(pmir_resolve_url('https://lnkd.in/failed', $fetch), 'https://lnkd.in/failed', 'failed lookup keeps short link');
pmir_check_same(pmir_resolve_url('https://example.test/direct?utm_source=li&a=1', $fetch), 'https://example.test/direct?a=1', 'direct link only cleaned');
$past_calls = 0;
pmir_check_same(pmir_resolve_url('https://lnkd.in/past', function () use (&$past_calls) {
    $past_calls++;
    return ['https://example.test/x', ''];
}, microtime(true) - 1), 'https://lnkd.in/past', 'expired deadline makes no fetch');
pmir_check_same($past_calls, 0, 'expired deadline fetch is not called');

// Safety URL loop: safety/go resolves from its query; bad ports/credentials stop.
$safety_calls = 0;
$safety_fetch = function ($url, $timeout) use (&$safety_calls) {
    $safety_calls++;
    return ['https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/safety?utm_source=li&x=1'), ''];
};
pmir_check_same(
    pmir_resolve_url('https://lnkd.in/safety', $safety_fetch),
    'https://example.test/safety?x=1',
    'safety/go resolves from query',
);
pmir_check_same($safety_calls, 1, 'safety/go does not fetch the target itself');
pmir_check_same(pmir_resolve_url('https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/x'), $safety_fetch), 'https://www.linkedin.com/safety/go?url=https%3A%2F%2Fexample.test%2Fx', 'non-lnkd.in start is only cleaned');
$redirect_fetch = function ($url, $timeout) {
    if ($url === 'https://lnkd.in/port') {
        return ['https://lnkd.in:8443/x', ''];
    }
    if ($url === 'https://lnkd.in/creds') {
        return ['https://user:pass@lnkd.in/x', ''];
    }
    return [$url, ''];
};
pmir_check_same(pmir_resolve_url('https://lnkd.in/port', $redirect_fetch), 'https://lnkd.in/port', 'other port refused');
pmir_check_same(pmir_resolve_url('https://lnkd.in/creds', $redirect_fetch), 'https://lnkd.in/creds', 'credentials refused');

// --- resolve_link with stubbed fetch/page_fetch ----------------------------
$page_calls = [];
$page_fetch = function ($url, $timeout) use (&$page_calls) {
    $page_calls[] = $url;
    if ($url === 'https://example.test/old') {
        return ['https://example.test/article?item=2&utm_source=redirect', '<title>Site title</title><meta property="og:title" content="Social title"><h1>Games &amp; Innovation <span>2026</span></h1>'];
    }
    if ($url === 'https://example.test/error') {
        return [$url, '<title>Page not found | Example</title>'];
    }
    if ($url === 'https://example.test/og') {
        return [$url, '<meta property="og:title" content="Shared &amp; useful">'];
    }
    if ($url === 'https://example.test/doc') {
        return [$url, '<title>Document title</title>'];
    }
    if ($url === 'https://example.test/badredirect') {
        return ['file:///etc/passwd', ''];
    }
    return [$url, ''];
};
$one_fetch = function ($url, $timeout) {
    return ['https://example.test/old?utm_source=linkedin', ''];
};
pmir_check_same(
    pmir_resolve_link('https://lnkd.in/test', $one_fetch, $page_fetch),
    ['https://example.test/article?item=2', 'Games & Innovation 2026'],
    'expanded link uses headline and clean final URL',
);
pmir_check_same($page_calls, ['https://example.test/old'], 'page title fetch follows the final URL in one call');
pmir_check_same(pmir_resolve_link('https://lnkd.in/error', function () {
    return ['https://example.test/error', ''];
}, $page_fetch), ['https://example.test/error', 'https://example.test/error'], 'error page uses destination label');
pmir_check_same(pmir_resolve_link('https://lnkd.in/og', function () {
    return ['https://example.test/og', ''];
}, $page_fetch), ['https://example.test/og', 'Shared & useful'], 'og:title label');
pmir_check_same(pmir_resolve_link('https://lnkd.in/doc', function () {
    return ['https://example.test/doc', ''];
}, $page_fetch), ['https://example.test/doc', 'Document title'], 'title label');
pmir_check_same(pmir_resolve_link('https://lnkd.in/bad', function () {
    return ['https://example.test/badredirect', ''];
}, $page_fetch), ['https://example.test/badredirect', 'https://example.test/badredirect'], 'invalid page redirect falls back to destination');
pmir_check_same(pmir_resolve_link('https://lnkd.in/empty', function () {
    return ['https://example.test/empty', ''];
}, $page_fetch), ['https://example.test/empty', 'https://example.test/empty'], 'empty page falls back to destination');
pmir_check_same(pmir_resolve_link('https://lnkd.in/fail', function () {
    throw new RuntimeException('offline');
}), ['https://lnkd.in/fail', 'https://lnkd.in/fail'], 'failed short link keeps short URL');
pmir_check_same(pmir_resolve_link('https://example.test/direct?utm_source=li&a=1', $one_fetch, $page_fetch), ['https://example.test/direct?a=1', 'https://example.test/direct?utm_source=li&a=1'], 'direct link cleaned without page fetch');

// --- HTTP safety, limits and redirects through WordPress filters -----------
if (wp_http_validate_url('http://169.254.169.254/') === false) {
    $captured = [];
    $responses = [
        'https://public.example.test/redirect' => ['code' => 302, 'headers' => ['location' => 'https://public.example.test/final'], 'body' => ''],
        'https://public.example.test/page' => [
            'code' => 200,
            'headers' => ['content-type' => 'text/html; charset=ISO-8859-1'],
            'body' => "<title>Caf\xe9</title>",
        ],
        'https://public.example.test/big' => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => str_repeat('a', 600000)],
        'https://public.example.test/redirbig' => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => str_repeat('b', 300000)],
        'https://public.example.test/json' => ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => '{}'],
    ];
    add_filter('pre_http_request', function ($pre, $args, $url) use (&$captured, $responses) {
        if (!isset($responses[$url])) {
            return $pre;
        }
        $captured[] = [$url, $args];
        $r = $responses[$url];
        $body = $r['body'];
        $limit = $args['limit_response_size'] ?? null;
        if (is_int($limit)) {
            $body = substr($body, 0, $limit);
        }
        return [
            'headers' => $r['headers'],
            'body' => $body,
            'response' => ['code' => $r['code'], 'message' => 'Stub'],
            'cookies' => [],
            'filename' => null,
        ];
    }, 10, 3);

    [$final, $body] = pmir_fetch_html('https://public.example.test/redirect', 3);
    pmir_check_same($final, 'https://public.example.test/redirect', 'fetch_html uses the response URL when no redirect metadata exists');
    pmir_check_same($body, '', 'redirect stub has empty body');
    $last = end($captured);
    pmir_check_same($last[1]['redirection'], 5, 'fetch_html lets WordPress follow redirects');
    pmir_check_same($last[1]['reject_unsafe_urls'], true, 'fetch_html rejects unsafe URLs');
    pmir_check($last[1]['timeout'] <= 5.0, 'fetch_html caps timeout at five seconds');
    pmir_check_same($last[1]['limit_response_size'], 512000, 'fetch_html byte limit');

    [$final, $body] = pmir_fetch_html('https://public.example.test/page', 99);
    pmir_check_same($final, 'https://public.example.test/page', 'page has its own URL');
    pmir_check(strpos($body, 'Café') !== false, 'declared ISO-8859-1 charset is decoded');
    pmir_check(end($captured)[1]['timeout'] <= 5.0, 'page timeout capped at five seconds');

    [, $body] = pmir_fetch_html('https://public.example.test/big', 5);
    pmir_check_same(strlen($body), 512000, 'fetch_html reads at most 512000 bytes');

    [$final, $body] = pmir_redirect_fetch('https://public.example.test/redirbig', 5);
    pmir_check_same($final, 'https://public.example.test/redirbig', 'redirect fetch reports its final URL');
    pmir_check_same(strlen($body), 256000, 'redirect fetch reads at most 256000 bytes');
    pmir_check_same(end($captured)[1]['limit_response_size'], 256000, 'redirect byte limit');
    pmir_check_same(end($captured)[1]['redirection'], 0, 'redirect fetch does not follow redirects');
    pmir_check_same(pmir_redirect_fetch('https://public.example.test/redirect', 5), ['https://public.example.test/final', ''], 'transport-level redirect fallback returns Location');

    pmir_check_same(pmir_fetch_html('https://public.example.test/json', 5), ['https://public.example.test/json', ''], 'non-html page is ignored');

    foreach ([
        'http://10.0.0.1/page' => 'private IPv4 address refused',
        'http://169.254.169.254/latest' => 'link-local address refused',
        'http://192.168.1.1/page' => 'LAN address refused',
        'http://127.0.0.2/page' => 'loopback address refused',
        'http://[2606:4700:4700::1111]/page' => 'IPv6 literal refused',
    ] as $url => $message) {
        $refused = true;
        try {
            pmir_fetch_html($url, 5);
            $refused = false;
        } catch (Throwable $e) {
        }
        pmir_check($refused, $message);
    }
    foreach ([
        'https://public.example.test:8443/page' => 'other page port refused',
        'https://user:pass@public.example.test/page' => 'page credentials refused',
    ] as $url => $message) {
        $refused = true;
        try {
            pmir_fetch_html($url, 5);
            $refused = false;
        } catch (Throwable $e) {
        }
        pmir_check($refused, $message);
    }
} else {
    $attempted = [];
    $block = static function ($pre, $args, $url) use (&$attempted) {
        $attempted[] = $url;
        return new WP_Error('test_blocked', 'blocked');
    };
    add_filter('pre_http_request', $block, 0, 3);
    foreach ([
        'https://public.example.test/page',
        'http://10.0.0.1/page',
        'http://169.254.169.254/latest',
        'http://192.168.1.1/page',
        'http://127.0.0.2/page',
        'http://[2606:4700:4700::1111]/page',
        'https://public.example.test:8443/page',
        'https://user:pass@public.example.test/page',
    ] as $url) {
        $refused = true;
        try {
            pmir_fetch_html($url, 5);
            $refused = false;
        } catch (Throwable $e) {
            pmir_check(strpos($e->getMessage(), 'cannot check link addresses') !== false, "lookups are off for $url");
        }
        pmir_check($refused, "fetch is refused when WordPress cannot check addresses: $url");
    }
    $redirect_refused = true;
    try {
        pmir_redirect_fetch('https://public.example.test/redirbig', 5);
        $redirect_refused = false;
    } catch (Throwable $e) {
    }
    pmir_check($redirect_refused, 'redirect fetch is refused when WordPress cannot check addresses');
    pmir_check_same(pmir_resolve_url('https://lnkd.in/chain'), 'https://lnkd.in/chain', 'short links stay as written without lookups');
    pmir_check_same(pmir_resolve_link('https://lnkd.in/chain'), ['https://lnkd.in/chain', 'https://lnkd.in/chain'], 'short links keep destination and label without lookups');
    pmir_check_same(pmir_resolve_url('https://example.test/direct?utm_source=li&a=1'), 'https://example.test/direct?a=1', 'direct links are still cleaned without lookups');
    pmir_check_same($attempted, [], 'no HTTP request is attempted when WordPress cannot check addresses');
    remove_filter('pre_http_request', $block, 0);
}

// --- large page parsing -----------------------------------------------------
$chunk = '<div class="item">Some &amp; text</div>';
$tail = '<script>var x = "<h1>Fake</h1>";</script><h1>Final &amp; Real Headline</h1>';
$repeat = intdiv(512000 - strlen($tail), strlen($chunk));
$pad = 512000 - (strlen($chunk) * $repeat + strlen($tail));
$big = str_repeat($chunk, $repeat) . $tail . str_repeat(' ', $pad);
$before = memory_get_usage(false);
$started = microtime(true);
$big_headline = pmir_page_headline($big);
$seconds = microtime(true) - $started;
$peak = memory_get_peak_usage(false);
pmir_check_same(strlen($big), 512000, 'large page is 512000 bytes');
pmir_check_same($big_headline, 'Final & Real Headline', 'large page headline');
pmir_check($seconds < 2.0, 'large page parses in under two seconds');
pmir_check(($peak - $before) / 1048576 < 64, 'large page uses under 64 MB');

// --- link extraction --------------------------------------------------------
$extracted = pmir_extract_links(
    "First https://lnkd.in/demo. Second https://lnkd.in/demo and https://example.org/a_b?x=1&y=2.\n\n"
    . '@[Alice](urn:li:person:abc)',
    true,
);
pmir_check_same($extracted, ['https://lnkd.in/demo', 'https://example.org/a_b?x=1&y=2'], 'extract links in order without duplicates');

echo json_encode([
    'ok' => true,
    'checks' => $GLOBALS['pmir_checks'],
    'big' => ['seconds' => $seconds, 'memory_mb' => ($peak - $before) / 1048576],
]), "\n";
