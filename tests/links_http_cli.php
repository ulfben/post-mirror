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

function pmir_http_check_refused($url, $message)
{
    $refused = true;
    try {
        pmir_fetch_html($url, 3);
        $refused = false;
    } catch (Throwable $e) {
    }
    pmir_http_check($refused, $message);
}

[$final, $body] = pmir_fetch_html('http://93.184.216.2/page', 3);
pmir_http_check($final === 'http://93.184.216.2/page', 'public page returns its URL');
pmir_http_check(pmir_page_headline($body) === 'Public & page', 'public page headline is read');

[$final, $body] = pmir_fetch_html('http://93.184.216.2/redirect', 3);
pmir_http_check($final === 'http://93.184.216.2/final', 'relative redirect is followed to the final URL');
pmir_http_check(pmir_page_headline($body) === 'Final page', 'redirected page headline is read');

[$final, $body] = pmir_fetch_html('http://93.184.216.2/two-hops', 3);
pmir_http_check($final === 'http://93.184.216.2/final', 'redirect chain is followed to the final URL');
pmir_http_check(pmir_page_headline($body) === 'Final page', 'redirect chain page headline is read');

[$final, $body] = pmir_redirect_fetch('http://93.184.216.2/redirect-absolute', 3);
pmir_http_check($final === 'http://93.184.216.2/final', 'absolute redirect is followed to the final URL');
pmir_http_check(strpos($body, 'Final page') !== false, 'redirected page body is returned');

[$final, $body] = pmir_resolve_link('https://lnkd.in/http-test', static function () {
    return ['http://93.184.216.2/redirect', ''];
});
pmir_http_check($final === 'http://93.184.216.2/final', 'page title lookup uses the final URL after redirects');
pmir_http_check($body === 'Final page', 'page title label comes from the final page');

pmir_http_check_refused('http://10.0.0.1/page', 'private IPv4 address refused');
pmir_http_check_refused('http://169.254.169.254/latest', 'link-local address refused');
pmir_http_check_refused('http://192.168.1.1/page', 'LAN address refused');
pmir_http_check_refused('http://127.0.0.2/page', 'loopback address refused');
pmir_http_check_refused('http://93.184.216.2/to-private', 'redirect to a private address refused');
pmir_http_check_refused('http://93.184.216.2/to-loopback', 'redirect to loopback refused');
pmir_http_check_refused('http://93.184.216.2/to-ipv6', 'redirect to an IPv6 literal refused');
pmir_http_check_refused('http://93.184.216.2:8443/page', 'other port refused');
pmir_http_check_refused('http://user:pass@93.184.216.2/page', 'credentials refused');

echo json_encode(['ok' => true, 'checks' => $GLOBALS['checks']]), "\n";
