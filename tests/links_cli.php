<?php

/**
 * Unit checks for link expansion, page titles and address safety.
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

// --- public_address ---------------------------------------------------------
$public = [
    '8.8.8.8' => true,
    '2606:4700:4700::1111' => true,
    '::ffff:8.8.8.8' => true,
    '192.88.99.1' => true,
    '2001:4860:4860::8888' => true,
    '127.0.0.1' => false,
    '192.168.1.1' => false,
    '169.254.169.254' => false,
    '10.0.0.1' => false,
    '100.64.0.1' => false,
    '192.0.0.1' => false,
    '192.0.2.1' => false,
    '198.18.0.1' => false,
    '198.51.100.1' => false,
    '203.0.113.1' => false,
    '224.0.0.1' => false,
    '240.0.0.1' => false,
    '0.0.0.0' => false,
    '::1' => false,
    '::' => false,
    '::8.8.8.8' => false,
    '::ffff:10.0.0.1' => false,
    'fe80::1' => false,
    'fc00::1' => false,
    'ff02::1' => false,
    '2002:808:808::1' => false,
    '2001:0:4136:e378:8000:63bf:3fff:fdd2' => false,
    '64:ff9b::808:808' => false,
    '64:ff9b:1::808:808' => false,
    '100::1' => false,
    '2001:db8::1' => false,
];
foreach ($public as $address => $expected) {
    pmir_check_same(pmir_public_address($address), $expected, "public_address($address)");
}
pmir_check_same(pmir_curl_resolve_entries('example.test', 443, ['93.184.216.34']), ['example.test:443:93.184.216.34'], 'curl resolve entry');
pmir_check_same(pmir_curl_resolve_entries('example.test', 80, ['93.184.216.34', '2606:4700:4700::1111']), ['example.test:80:93.184.216.34,[2606:4700:4700::1111]'], 'curl resolve entries list v4 and v6');
pmir_check_same(pmir_curl_resolve_entries('93.184.216.34', 80, ['93.184.216.34']), [], 'ip literal needs no resolve entry');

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
pmir_check_same(pmir_page_headline('<h1>' . str_repeat('a', 301) . '</h1><title>Short title</title>'), 'Short title', 'overlong h1 falls through');
pmir_check_same(pmir_page_headline('<h1>' . str_repeat('a', 301) . '</h1>'), '', 'overlong only title');
pmir_check(pmir_is_error_page_title('An error has occurred - Example'), 'error title with site suffix');
pmir_check(pmir_is_error_page_title('Page not found | Example'), 'page not found title');
pmir_check(pmir_is_error_page_title('Just a moment...'), 'gate title');
pmir_check(!pmir_is_error_page_title('Error Handling in Unity'), 'article title mentioning error');
$parsed_attrs = pmir_parse_attributes(" property='og:title' content='Right' hidden data-x=plain");
pmir_check_same($parsed_attrs['property'] ?? null, 'og:title', 'single-quoted attribute parses');
pmir_check_same($parsed_attrs['content'] ?? null, 'Right', 'single-quoted attribute value parses');
pmir_check_same($parsed_attrs['hidden'] ?? null, '', 'boolean attribute parses as empty');
pmir_check_same($parsed_attrs['data-x'] ?? null, 'plain', 'unquoted attribute parses');
pmir_check_same(pmir_page_headline("<meta property='og:title' content='Right'>"), 'Right', 'single-quoted og:title');
pmir_check_same(pmir_page_headline('<meta property=og:title content=Right>'), 'Right', 'unquoted og:title');
pmir_check_same(pmir_page_headline('<script>var x = "<h1>Fake</h1>";</script><h1>Real</h1>'), 'Real', 'h1 inside script is not markup');
pmir_check_same(pmir_page_headline('<style>.x{content:"<h1>Fake</h1>"}</style><title>Real</title>'), 'Real', 'h1 inside style is not markup');
pmir_check_same(pmir_page_headline('<title>A<script><h1>X</h1></title><h1>Real</h1>'), 'Real', 'title is RCDATA');
pmir_check_same(pmir_page_headline('<title>A<script><h1>X</h1></title>'), 'A<script><h1>X</h1>', 'RCDATA title keeps markup as text');
pmir_check_same(pmir_page_headline('<!-- unclosed <h1>Fake</h1> <h1>After</h1>'), '', 'unclosed comment hides the rest');
pmir_check_same(pmir_page_headline('</3 <h1>Fake</h1>> <title>Real</title>'), 'Real', 'bogus comment hides the rest of its tag');
pmir_check_same(pmir_page_headline('<h1>Hi</h1'), '', 'cut-off end tag leaves h1 unfinished');
pmir_check_same(pmir_page_headline('<h1>Hi</h1 foo="bar">'), 'Hi', 'end tag with attributes closes h1');
pmir_check_same(pmir_page_headline('<h1>1 &lt; 2 &amp;amp; 3</h1>'), '1 < 2 &amp; 3', 'entities decode once');
pmir_check_same(pmir_page_headline('<h1>&#x41;&#66&#67; &amp</h1>'), 'ABC &', 'semicolonless entities decode like Python');
pmir_check_same(pmir_interstitial_target('<a href="https://example.test/go?utm_source=x" data-tracking-control-name="external_url_click">Continue</a>'), 'https://example.test/go?utm_source=x', 'interstitial anchor');
pmir_check_same(pmir_interstitial_target('<a data-tracking-control-name=external_url_click href=https://example.test/unquoted>Go</a>'), 'https://example.test/unquoted', 'unquoted interstitial anchor');
pmir_check_same(pmir_interstitial_target('<meta http-equiv="refresh" content="0; URL=\'https://example.test/next\'">'), 'https://example.test/next', 'meta refresh');
pmir_check_same(pmir_interstitial_target('<meta http-equiv="refresh" content="0; url=https://example.test/first' . "\n" . 'second">'), 'https://example.test/first', 'meta refresh stops at a newline');
pmir_check_same(pmir_interstitial_js_target("<script>window.location.replace('https://example.test/js');</script>"), 'https://example.test/js', 'js location.replace');
pmir_check_same(pmir_interstitial_js_target("<script>location.href = \"https://example.test/js2\";</script>"), 'https://example.test/js2', 'js location.href');

// --- resolve_url with stubbed fetches --------------------------------------
$calls = [];
$fetch = function ($url, $timeout) use (&$calls) {
    $calls[] = [$url, $timeout];
    if (strpos($url, 'lnkd.in/chain') !== false) {
        return ['/next', ''];
    }
    if (strpos($url, 'lnkd.in/next') !== false) {
        return ['https://example.test/registration?utm_source=li&event=42', ''];
    }
    if (strpos($url, 'lnkd.in/anchor') !== false) {
        return [null, '<a href="https://example.test/reg?utm_source=li&amp;event=42" data-tracking-control-name="external_url_click">Continue</a>'];
    }
    if (strpos($url, 'lnkd.in/meta') !== false) {
        return [null, '<meta http-equiv="refresh" content="0; url=https://example.test/meta?utm_source=li">'];
    }
    if (strpos($url, 'lnkd.in/js') !== false) {
        return [null, "<script>window.location.href = 'https://example.test/js?utm_source=li';</script>"];
    }
    if (strpos($url, 'lnkd.in/failed') !== false) {
        throw new RuntimeException('offline');
    }
    return [null, ''];
};

pmir_check_same(pmir_resolve_url('https://lnkd.in/chain', $fetch), 'https://example.test/registration?event=42', 'redirect chain resolves and cleans');
pmir_check_same($calls[0][0], 'https://lnkd.in/chain', 'first fetch is the shortened link');
pmir_check_same($calls[1][0], 'https://lnkd.in/next', 'second fetch follows one Location');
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

// Safety URL loop: safety/go redirects without a fetch; bad ports/credentials stop.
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
    return [null, ''];
};
pmir_check_same(pmir_resolve_url('https://lnkd.in/port', $redirect_fetch), 'https://lnkd.in/port', 'other port refused');
pmir_check_same(pmir_resolve_url('https://lnkd.in/creds', $redirect_fetch), 'https://lnkd.in/creds', 'credentials refused');

// --- resolve_link with stubbed fetch/page_fetch ----------------------------
$page_calls = [];
$page_fetch = function ($url, $timeout) use (&$page_calls) {
    $page_calls[] = $url;
    if ($url === 'https://example.test/old') {
        return ['/article?item=2&utm_source=redirect', ''];
    }
    if ($url === 'https://example.test/article?item=2&utm_source=redirect') {
        return [null, '<title>Site title</title><meta property="og:title" content="Social title"><h1>Games &amp; Innovation <span>2026</span></h1>'];
    }
    if ($url === 'https://example.test/error') {
        return [null, '<title>Page not found | Example</title>'];
    }
    if ($url === 'https://example.test/og') {
        return [null, '<meta property="og:title" content="Shared &amp; useful">'];
    }
    if ($url === 'https://example.test/doc') {
        return [null, '<title>Document title</title>'];
    }
    if ($url === 'https://example.test/badredirect') {
        return ['file:///etc/passwd', ''];
    }
    return [null, ''];
};
$one_fetch = function ($url, $timeout) {
    return ['https://example.test/old?utm_source=linkedin', ''];
};
pmir_check_same(
    pmir_resolve_link('https://lnkd.in/test', $one_fetch, $page_fetch),
    ['https://example.test/article?item=2', 'Games & Innovation 2026'],
    'expanded link uses headline and clean final URL',
);
pmir_check_same(
    $page_calls,
    ['https://example.test/old', 'https://example.test/article?item=2&utm_source=redirect'],
    'page redirects followed one at a time',
);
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
$hosts = [
    'public.example.test' => ['93.184.216.34'],
    'private.example.test' => ['127.0.0.1'],
    'mixed.example.test' => ['93.184.216.34', '10.0.0.1'],
    'v6private.example.test' => ['::1'],
];
add_filter('pmir_resolve_host', function ($filtered, $host) use ($hosts) {
    return $hosts[$host] ?? null;
}, 10, 2);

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
    $captured[] = [$url, $args];
    if (!isset($responses[$url])) {
        return new WP_Error('offline', 'no stub');
    }
    // Emulate the cURL transport, including its http_api_curl hook.
    $handle = curl_init();
    if ($handle !== false) {
        do_action_ref_array('http_api_curl', [&$handle, $args, $url]);
        curl_close($handle);
    }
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

[$location, $body] = pmir_fetch_html('https://public.example.test/redirect', 3);
pmir_check_same($location, 'https://public.example.test/final', 'fetch_html returns Location without following');
pmir_check_same($body, '', 'redirect has empty body');
$last = end($captured);
pmir_check_same($last[1]['redirection'], 0, 'fetch_html does not follow redirects itself');
pmir_check_same($last[1]['reject_unsafe_urls'], true, 'fetch_html rejects unsafe URLs');
pmir_check($last[1]['timeout'] <= 5.0, 'fetch_html caps timeout at five seconds');
pmir_check_same($last[1]['limit_response_size'], 512000, 'fetch_html byte limit');

[$location, $body] = pmir_fetch_html('https://public.example.test/page', 99);
pmir_check_same($location, null, 'page has no redirect');
pmir_check(strpos($body, 'Café') !== false, 'declared ISO-8859-1 charset is decoded');
pmir_check(end($captured)[1]['timeout'] <= 5.0, 'page timeout capped at five seconds');

[, $body] = pmir_fetch_html('https://public.example.test/big', 5);
pmir_check_same(strlen($body), 512000, 'fetch_html reads at most 512000 bytes');

[, $body] = pmir_redirect_fetch('https://public.example.test/redirbig', 5);
pmir_check_same(strlen($body), 256000, 'redirect fetch reads at most 256000 bytes');
pmir_check_same(end($captured)[1]['limit_response_size'], 256000, 'redirect byte limit');

pmir_check_same(pmir_fetch_html('https://public.example.test/json', 5), [null, ''], 'non-html page is ignored');

$refused = true;
try {
    pmir_fetch_html('https://private.example.test/page', 5);
    $refused = false;
} catch (Throwable $e) {
}
pmir_check($refused, 'loopback page address refused');
$refused = true;
try {
    pmir_fetch_html('https://mixed.example.test/page', 5);
    $refused = false;
} catch (Throwable $e) {
}
pmir_check($refused, 'mixed public/private addresses refused');
$refused = true;
try {
    pmir_fetch_html('https://v6private.example.test/page', 5);
    $refused = false;
} catch (Throwable $e) {
}
pmir_check($refused, 'IPv6 loopback refused');
$refused = true;
try {
    pmir_fetch_html('https://public.example.test:8443/page', 5);
    $refused = false;
} catch (Throwable $e) {
}
pmir_check($refused, 'other page port refused');
$refused = true;
try {
    pmir_fetch_html('https://user:pass@public.example.test/page', 5);
    $refused = false;
} catch (Throwable $e) {
}
pmir_check($refused, 'page credentials refused');

// --- link extraction --------------------------------------------------------
$extracted = pmir_extract_links(
    "First https://lnkd.in/demo. Second https://lnkd.in/demo and https://example.org/a_b?x=1&y=2.\n\n"
    . "@[Alice](urn:li:person:abc)",
    true,
);
pmir_check_same($extracted, ['https://lnkd.in/demo', 'https://example.org/a_b?x=1&y=2'], 'extract links in order without duplicates');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
