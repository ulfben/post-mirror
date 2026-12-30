<?php

/**
 * Real HTTP checks through WordPress's HTTP API, against a local server on a
 * temporary public-subnet network; see tests/links_test.py.
 */

require '/var/www/html/wp-load.php';

$GLOBALS['checks'] = 0;
function pmir_http_check($condition, $message)
{
    $GLOBALS['checks']++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

$GLOBALS['sent'] = [];
// Requests fires this for every hop, including redirects, before the transport
// opens a connection. A blocked or timed-out attempt still appears here.
add_action('requests-requests.before_request', static function ($url) {
    $GLOBALS['sent'][] = is_string($url) ? $url : '';
}, 10, 5);

function pmir_http_reset_sent(): void
{
    $GLOBALS['sent'] = [];
}

/** @return list<string> */
function pmir_http_sent(): array
{
    return $GLOBALS['sent'];
}

function pmir_http_check_refused($url, $message, array $expected_sent = []): void
{
    pmir_http_reset_sent();
    $refused = true;
    try {
        pmir_fetch_html($url, 3);
        $refused = false;
    } catch (Throwable $e) {
    }
    pmir_http_check($refused, $message);
    pmir_http_check(
        pmir_http_sent() === $expected_sent,
        $message . ' (requests sent: ' . json_encode(pmir_http_sent()) . ')',
    );
}

if (wp_http_validate_url('http://169.254.169.254/') === false) {
    [$final, $body] = pmir_fetch_html('http://93.184.216.2/page', 3);
    pmir_http_check($final === 'http://93.184.216.2/page', 'public page returns its URL');
    pmir_http_check(pmir_page_headline($body) === 'Public & page', 'public page headline is read');
    pmir_http_check(pmir_http_sent() === ['http://93.184.216.2/page'], 'public page sent one request');

    [$final, $body] = pmir_fetch_html('http://93.184.216.2/redirect', 3);
    pmir_http_check($final === 'http://93.184.216.2/final', 'relative redirect is followed to the final URL');
    pmir_http_check(pmir_page_headline($body) === 'Final page', 'redirected page headline is read');

    [$final, $body] = pmir_fetch_html('http://93.184.216.2/two-hops', 3);
    pmir_http_check($final === 'http://93.184.216.2/final', 'redirect chain is followed to the final URL');
    pmir_http_check(pmir_page_headline($body) === 'Final page', 'redirect chain page headline is read');

    [$final, $body] = pmir_redirect_fetch('http://93.184.216.2/redirect-absolute', 3);
    pmir_http_check($final === 'http://93.184.216.2/final', 'absolute redirect is reported by its Location');
    pmir_http_check($body === '', 'redirect fetch does not follow the redirect');

    [$final, $body] = pmir_resolve_link('https://lnkd.in/http-test', static function () {
        return ['http://93.184.216.2/redirect', ''];
    });
    pmir_http_check($final === 'http://93.184.216.2/final', 'page title lookup uses the final URL after redirects');
    pmir_http_check($body === 'Final page', 'page title label comes from the final page');

    [$final, $body] = pmir_redirect_fetch('http://93.184.216.2/to-403', 3);
    pmir_http_check($final === 'http://93.184.216.2/forbidden', 'redirect fetch reports the Location without following it');
    pmir_http_check($body === '', 'redirect fetch does not fetch the redirect target');

    $short_redirect = function ($url, $timeout) {
        $paths = [
            'https://lnkd.in/http-403' => '/to-403',
            'https://lnkd.in/http-slow' => '/to-slow',
            'https://lnkd.in/http-pdf' => '/to-pdf',
            'https://lnkd.in/http-ordinary' => '/to-final',
        ];
        if (!isset($paths[$url])) {
            return [$url, ''];
        }
        return pmir_redirect_fetch('http://93.184.216.2' . $paths[$url], $timeout);
    };
    pmir_http_check(
        pmir_resolve_link('https://lnkd.in/http-403', $short_redirect) === ['http://93.184.216.2/forbidden', 'http://93.184.216.2/forbidden'],
        '403 article keeps the destination and uses it as the label',
    );
    pmir_http_check(
        pmir_resolve_link('https://lnkd.in/http-slow', $short_redirect, null, microtime(true) + 0.5)
            === ['http://93.184.216.2/slow', 'http://93.184.216.2/slow'],
        'slow article keeps the destination and uses it as the label',
    );
    pmir_http_check(
        pmir_resolve_link('https://lnkd.in/http-pdf', $short_redirect) === ['http://93.184.216.2/doc.pdf', 'http://93.184.216.2/doc.pdf'],
        'PDF keeps the destination and uses it as the label',
    );
    pmir_http_check(
        pmir_resolve_link('https://lnkd.in/http-ordinary', $short_redirect) === ['http://93.184.216.2/final', 'Final page'],
        'ordinary page follows its redirects for the title',
    );

    pmir_http_check_refused('http://10.0.0.1/page', 'private IPv4 address refused');
    pmir_http_check_refused('http://169.254.169.254/latest', 'link-local address refused');
    pmir_http_check_refused('http://192.168.1.1/page', 'LAN address refused');
    pmir_http_check_refused('http://127.0.0.2/page', 'loopback address refused');
    pmir_http_check_refused('http://93.184.216.2/to-private', 'redirect to a private address refused', ['http://93.184.216.2/to-private']);
    pmir_http_check_refused('http://93.184.216.2/to-loopback', 'redirect to loopback refused', ['http://93.184.216.2/to-loopback']);
    pmir_http_check_refused('http://93.184.216.2/to-ipv6', 'redirect to an IPv6 literal refused', ['http://93.184.216.2/to-ipv6']);
    pmir_http_check_refused('http://93.184.216.2/to-link-local', 'redirect to a link-local address refused', ['http://93.184.216.2/to-link-local']);
    pmir_http_check_refused('http://93.184.216.2:8443/page', 'other port refused');
    pmir_http_check_refused('http://user:pass@93.184.216.2/page', 'credentials refused');

    pmir_http_reset_sent();
    $resolved = pmir_resolve_link('https://lnkd.in/private-target', static function () {
        return ['http://10.0.0.1/secret', ''];
    });
    pmir_http_check($resolved === ['http://10.0.0.1/secret', 'http://10.0.0.1/secret'], 'short link to a private address keeps the destination as its label');
    pmir_http_check(pmir_http_sent() === [], 'page title lookup sends no request to a private address');

    pmir_http_reset_sent();
    $resolved = pmir_resolve_link('https://lnkd.in/private-redirect', static function () {
        return ['http://93.184.216.2/to-private', ''];
    });
    pmir_http_check($resolved === ['http://93.184.216.2/to-private', 'http://93.184.216.2/to-private'], 'short link to a public page that redirects to a private address keeps the destination as its label');
    pmir_http_check(pmir_http_sent() === ['http://93.184.216.2/to-private'], 'page title lookup sends no request to a private redirect target');
}

// A WordPress that cannot tell internal addresses apart must make no lookup at
// all. This is the real state on older releases and is simulated here with the
// filter WordPress itself uses to allow those addresses.
add_filter('http_request_host_is_external', '__return_true');
pmir_http_check(wp_http_validate_url('http://169.254.169.254/') !== false, 'simulated WordPress cannot tell internal addresses');

foreach (['http://93.184.216.2/page', 'http://10.0.0.1/page', 'http://169.254.169.254/latest'] as $url) {
    pmir_http_reset_sent();
    $refused = true;
    try {
        pmir_fetch_html($url, 3);
        $refused = false;
    } catch (Throwable $e) {
    }
    pmir_http_check($refused, "no page fetch when WordPress cannot check addresses: $url");
    pmir_http_check(pmir_http_sent() === [], "no request is sent when WordPress cannot check addresses: $url");
}
pmir_http_reset_sent();
$refused = true;
try {
    pmir_redirect_fetch('http://93.184.216.2/to-private', 3);
    $refused = false;
} catch (Throwable $e) {
}
pmir_http_check($refused, 'no redirect fetch when WordPress cannot check addresses');
pmir_http_check(pmir_http_sent() === [], 'no redirect request is sent when WordPress cannot check addresses');
pmir_http_check(pmir_resolve_url('https://lnkd.in/http-test') === 'https://lnkd.in/http-test', 'a short link stays as written without lookups');
pmir_http_check(
    pmir_resolve_link('https://lnkd.in/http-test') === ['https://lnkd.in/http-test', 'https://lnkd.in/http-test'],
    'a short link keeps destination and label without lookups',
);
pmir_http_check(pmir_http_sent() === [], 'resolving a short link sends no request without lookups');
remove_filter('http_request_host_is_external', '__return_true');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['checks']]), "\n";
