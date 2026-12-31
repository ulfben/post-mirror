<?php

namespace PostMirror\Tests\Fast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WpOrg\Requests\Response;

final class LinksTest extends TestCase
{
    #[DataProvider('cleanUrlProvider')]
    public function testCleansTrackingParametersAndAddsHttpsToWwwLinks(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_clean_url($value));
    }

    public static function cleanUrlProvider(): array
    {
        return [
            'www' => ['www.example.org/Path', 'https://www.example.org/Path'],
            'tracking removed' => ['https://example.org/page?a=1&utm_source=li&b=2', 'https://example.org/page?a=1&b=2'],
            'only tracking removed' => ['https://example.org/page?utm_source=li', 'https://example.org/page'],
            'trailing question kept' => ['https://example.org/page?', 'https://example.org/page?'],
            'uppercase scheme and host kept' => ['HTTPS://Example.ORG/Path?utm_medium=x&z=1', 'https://Example.ORG/Path?z=1'],
            'percent encoding kept' => ['https://example.org/a%20b?x=a%20b&utm_source=1', 'https://example.org/a%20b?x=a%20b'],
            'query parts kept as written' => [
                'https://example.org/p?a=1&a=2&x.y=3&q=a%20b&empty=&flag&utm_source=li',
                'https://example.org/p?a=1&a=2&x.y=3&q=a%20b&empty=&flag',
            ],
            'encoded tracking key' => ['https://example.org/x?utm%5Fsource=1&a=1', 'https://example.org/x?a=1'],
            'plus kept' => ['https://example.org/a?x=1+2&utm_source=1', 'https://example.org/a?x=1+2'],
            'uppercase tracking key' => ['https://example.org/x?UTM_SOURCE=1&a=1', 'https://example.org/x?a=1'],
            'fbclid' => ['https://example.org/x?fbclid=1&a=1', 'https://example.org/x?a=1'],
            'gclid' => ['https://example.org/x?gclid=1&a=1', 'https://example.org/x?a=1'],
            'dclid' => ['https://example.org/x?dclid=1&a=1', 'https://example.org/x?a=1'],
            'msclkid' => ['https://example.org/x?msclkid=1&a=1', 'https://example.org/x?a=1'],
            'mc_cid' => ['https://example.org/x?mc_cid=1&a=1', 'https://example.org/x?a=1'],
            'mc_eid' => ['https://example.org/x?mc_eid=1&a=1', 'https://example.org/x?a=1'],
            'tracking with fragment' => ['https://example.org/page?utm_source=li#frag', 'https://example.org/page#frag'],
            'any utm parameter is tracking' => ['https://example.org/x?utm_source_extra=1&a=1', 'https://example.org/x?a=1'],
            'not a url' => ['not a url', 'not a url'],
            'ftp kept' => ['ftp://example.org/x?utm_source=1', 'ftp://example.org/x?utm_source=1'],
            'no host' => ['https:///x?utm_source=1', 'https:///x?utm_source=1'],
            'null' => [null, ''],
            'integer' => [123, '123'],
        ];
    }

    public function testRecognisesShortenedLinks(): void
    {
        $this->assertTrue(\pmir_is_shortened_link('https://lnkd.in/demo'));
        $this->assertTrue(\pmir_is_shortened_link('http://LNKD.IN/demo'));
        $this->assertFalse(\pmir_is_shortened_link('https://lnkd.in.evil.example/demo'));
        $this->assertFalse(\pmir_is_shortened_link('https://example.org/lnkd.in/demo'));
        $this->assertFalse(\pmir_is_shortened_link(null));
    }

    #[DataProvider('normalizeSpaceProvider')]
    public function testNormalizesWhitespace(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_normalize_space($value));
    }

    public static function normalizeSpaceProvider(): array
    {
        return [
            'plain' => ['Hello world', 'Hello world'],
            'tabs and newlines' => ["  Hello\t\n world  ", 'Hello world'],
            'unicode whitespace' => ["\u{00A0}Hello\u{2003}world\u{00A0}", 'Hello world'],
            'empty' => ['', ''],
            'whitespace only' => [" \t\n ", ''],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('errorPageTitleProvider')]
    public function testRecognisesErrorAndAccessGateTitles(mixed $title, bool $expected): void
    {
        $this->assertSame($expected, \pmir_is_error_page_title($title));
    }

    public static function errorPageTitleProvider(): array
    {
        return [
            'error' => ['Error', true],
            'error with site' => ['An error has occurred - Example', true],
            'not found with pipe' => ['Page not found | Example', true],
            'not found with en dash' => ["Not found \u{2013} Example", true],
            'not found with em dash' => ["Not found \u{2014} Example", true],
            '404' => ['404', true],
            '403 with punctuation' => ['403!', true],
            'forbidden' => ['Forbidden', true],
            'access denied' => ['Access denied.', true],
            'sign in' => ['Sign in - Example', true],
            'log in' => ['Log in', true],
            'just a moment' => ['Just a moment...', true],
            'attention required' => ['Attention Required! | Cloudflare', true],
            'case insensitive' => ['PAGE NOT FOUND', true],
            'article title mentioning error' => ['Error Handling in Unity', false],
            'article title mentioning 404' => ['404 ways to improve your game', false],
            'empty' => ['', false],
            'null' => [null, false],
            'no separator' => ['Error Example', false],
        ];
    }

    #[DataProvider('pageHeadlineProvider')]
    public function testReadsThePageHeadline(mixed $html, string $expected): void
    {
        $this->assertSame($expected, \pmir_page_headline($html));
    }

    public static function pageHeadlineProvider(): array
    {
        return [
            'h1 wins' => [
                '<title>Site title</title><meta property="og:title" content="Social &amp; title"><h1>Games &amp; <span>Innovation 2026</span></h1>',
                'Games & Innovation 2026',
            ],
            'og fallback' => ['<meta property="og:title" content="Shared &amp; useful">', 'Shared & useful'],
            'title fallback' => ['<title>Document   title</title>', 'Document title'],
            'first non-empty h1' => ['<h1></h1><h1>Second</h1>', 'Second'],
            'first of two h1' => ['<h1>First</h1><h1>Second</h1>', 'First'],
            'first of two titles' => ['<title>First</title><title>Second</title>', 'First'],
            'h1 whitespace normalized' => ['<h1>  Hello   <span>World</span>  </h1>', 'Hello World'],
            'overlong h1 falls through' => [
                '<h1>' . str_repeat('a', 301) . '</h1><title>Short title</title>',
                'Short title',
            ],
            'overlong only title' => ['<h1>' . str_repeat('a', 301) . '</h1>', ''],
            'exactly limit kept' => ['<h1>' . str_repeat('a', 300) . '</h1>', str_repeat('a', 300)],
            'single quoted og' => ["<meta property='og:title' content='Right'>", 'Right'],
            'unquoted og' => ['<meta property=og:title content=Right>', 'Right'],
            'og property case' => ['<meta property=" OG:TITLE " content="Right">', 'Right'],
            'script h1 ignored' => ['<script>var x = "<h1>Fake</h1>";</script><h1>Real</h1>', 'Real'],
            'style h1 ignored' => ['<style>.x{content:"<h1>Fake</h1>"}</style><title>Real</title>', 'Real'],
            'title rcdata' => ['<title>A<script><h1>X</h1></title><h1>Real</h1>', 'Real'],
            'title keeps markup as text' => ['<title>A<script><h1>X</h1></title>', 'A<script><h1>X</h1>'],
            'comment ignored' => ['<!-- <h1>Fake</h1> --><title>Real</title>', 'Real'],
            'textarea h1 ignored' => ['<textarea><h1>Fake</h1></textarea><title>Real</title>', 'Real'],
            'entities decode once' => ['<h1>1 &lt; 2 &amp;amp; 3</h1>', '1 < 2 &amp; 3'],
            'svg title skipped' => ['<title>Real title</title><body><svg><title>Menu icon</title></svg><p>Body</p></body>', 'Real title'],
            'svg inside h1 skipped' => ['<h1><svg><title>Menu icon</title></svg> Real heading</h1>', 'Real heading'],
            'self-closing svg ignored' => ['<svg/><title>Real</title>', 'Real'],
            'table h1' => ['<title>Document</title><table>text<h1>Heading</h1></table>', 'Heading'],
            'misnested h1' => ['<title>Document</title><b><p>x</b>y</p><h1>Heading</h1>', 'Heading'],
            'og with title only' => ['<meta property="og:title" content=""><title>Doc</title>', 'Doc'],
            'empty h1 falls to title' => ['<h1>  </h1><title>Fallback</title>', 'Fallback'],
            'no headline' => ['<p>Body</p>', ''],
            'empty html' => ['', ''],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('interstitialTargetProvider')]
    public function testFindsAnInterstitialDestination(mixed $html, ?string $expected): void
    {
        $this->assertSame($expected, \pmir_interstitial_target($html));
    }

    public static function interstitialTargetProvider(): array
    {
        return [
            'anchor' => [
                '<a href="https://example.test/go?utm_source=x" data-tracking-control-name="external_url_click">Continue</a>',
                'https://example.test/go?utm_source=x',
            ],
            'unquoted anchor' => [
                '<a data-tracking-control-name=external_url_click href=https://example.test/unquoted>Go</a>',
                'https://example.test/unquoted',
            ],
            'anchor entities' => [
                '<a data-tracking-control-name="external_url_click" href="https://example.test/a?x=1&amp;y=2">Go</a>',
                'https://example.test/a?x=1&y=2',
            ],
            'meta refresh' => [
                '<meta http-equiv="refresh" content="0; URL=\'https://example.test/next\'">',
                'https://example.test/next',
            ],
            'meta refresh newline' => [
                '<meta http-equiv="refresh" content="0; url=https://example.test/first' . "\n" . 'second">',
                'https://example.test/first',
            ],
            'script ignored' => [
                '<script>var s = \'<a data-tracking-control-name="external_url_click" href="https://evil.example/">\';</script><meta http-equiv="refresh" content="0;url=https://real.example/">',
                'https://real.example/',
            ],
            'comment ignored' => [
                '<!-- <a data-tracking-control-name="external_url_click" href="https://evil.example/"> --><meta http-equiv="refresh" content="0;url=https://real.example/">',
                'https://real.example/',
            ],
            'empty anchor falls back' => [
                '<a data-tracking-control-name="external_url_click" href=""><meta http-equiv="refresh" content="0;url=https://fallback.example/">',
                'https://fallback.example/',
            ],
            'uppercase attributes' => [
                '<A DATA-TRACKING-CONTROL-NAME="external_url_click" HREF="https://example.test/upper">',
                'https://example.test/upper',
            ],
            'table anchor' => [
                '<table>text<a data-tracking-control-name="external_url_click" href="https://example.test/after">Go</a></table>',
                'https://example.test/after',
            ],
            'misnested refresh' => [
                '<b><p>x</b>y</p><meta http-equiv="refresh" content="0;url=https://example.test/after">',
                'https://example.test/after',
            ],
            'javascript href returned' => [
                '<a data-tracking-control-name="external_url_click" href="javascript:alert(1)">Go</a>',
                'javascript:alert(1)',
            ],
            'meta without url' => ['<meta http-equiv="refresh" content="0">', null],
            'no target' => ['<p>Nothing</p>', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('interstitialJsProvider')]
    public function testFindsAJavaScriptInterstitialDestination(mixed $body, ?string $expected): void
    {
        $this->assertSame($expected, \pmir_interstitial_js_target($body));
    }

    public static function interstitialJsProvider(): array
    {
        return [
            'location.replace' => ["<script>window.location.replace('https://example.test/js');</script>", 'https://example.test/js'],
            'location.href' => ['<script>location.href = "https://example.test/js2";</script>', 'https://example.test/js2'],
            'location assign' => ['<script>location.assign("https://example.test/js3")</script>', 'https://example.test/js3'],
            'case insensitive' => ["<script>WINDOW.LOCATION = 'https://example.test/js4';</script>", 'https://example.test/js4'],
            'empty assignment' => ["<script>location.href = '';</script>", null],
            'no assignment' => ['<script>const x = 1;</script>', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('validFetchUrlProvider')]
    public function testValidatesFetchAddresses(mixed $url, bool $expected): void
    {
        $this->assertSame($expected, \pmir_valid_fetch_url($url));
    }

    public static function validFetchUrlProvider(): array
    {
        return [
            'https default' => ['https://example.test/page', true],
            'http default' => ['http://example.test/page', true],
            'https explicit default' => ['https://example.test:443/page', true],
            'http explicit default' => ['http://example.test:80/page', true],
            'https wrong default' => ['https://example.test:80/page', false],
            'http wrong default' => ['http://example.test:443/page', false],
            'ftp refused' => ['ftp://example.test/page', false],
            'other port refused' => ['https://example.test:8443/page', false],
            'credentials refused' => ['https://user:pass@example.test/page', false],
            'user only refused' => ['https://user@example.test/page', false],
            'not a url' => ['not a url', false],
            'missing host' => ['https:///path', false],
            'null' => [null, false],
            'integer' => [123, false],
        ];
    }

    public function testReadsTheFinalResponseUrlFromWordPress(): void
    {
        $response = new Response();
        $response->url = 'https://final.example.test/page';
        $wrapped = new \WP_HTTP_Requests_Response($response, '');
        $this->assertSame(
            'https://final.example.test/page',
            \pmir_response_url(['http_response' => $wrapped], 'https://fallback.example.test/'),
        );
        $response->url = '';
        $this->assertSame(
            'https://fallback.example.test/',
            \pmir_response_url(['http_response' => $wrapped], 'https://fallback.example.test/'),
        );
        $this->assertSame('https://fallback.example.test/', \pmir_response_url([], 'https://fallback.example.test/'));
    }

    #[DataProvider('decodeBodyProvider')]
    public function testDecodesResponseBodies(mixed $body, mixed $contentType, string $expected): void
    {
        $this->assertSame($expected, \pmir_decode_body($body, $contentType));
    }

    public static function decodeBodyProvider(): array
    {
        return [
            'utf8 default' => ['Café', '', 'Café'],
            'utf8 declared' => ['Café', 'text/html; charset=UTF-8', 'Café'],
            'utf8 without dash' => ['Café', 'text/html; charset=UTF8', 'Café'],
            'latin1 declared' => ["Caf\xe9", 'text/html; charset=ISO-8859-1', 'Café'],
            'quoted charset' => ["Caf\xe9", "text/html; charset='windows-1252'", 'Café'],
            'charset lowercase' => ["Caf\xe9", 'text/html; CHARSET=iso-8859-1', 'Café'],
            'unknown charset keeps valid bytes' => ['A', 'text/html; charset=bad-charset', 'A'],
            'null body' => [null, '', ''],
            'integer body' => [65, '', '65'],
        ];
    }

    public function testFetchesHtmlThroughWordPressWithLimitsAndDecodesIt(): void
    {
        $captured = [];
        $responses = [
            'https://public.example.test/page' => [
                'code' => 200,
                'headers' => ['content-type' => 'text/html; charset=ISO-8859-1'],
                'body' => "<title>Caf\xe9</title>",
            ],
            'https://public.example.test/big' => [
                'code' => 200,
                'headers' => ['content-type' => 'text/html'],
                'body' => str_repeat('a', 600000),
            ],
            'https://public.example.test/json' => [
                'code' => 200,
                'headers' => ['content-type' => 'application/json'],
                'body' => '{}',
            ],
            'https://public.example.test/404' => [
                'code' => 404,
                'headers' => ['content-type' => 'text/html'],
                'body' => '<h1>Not found</h1>',
            ],
        ];
        $filter = static function (mixed $pre, array $args, string $url) use (&$captured, $responses): mixed {
            $captured[] = [$url, $args];
            if (!isset($responses[$url])) {
                return $pre;
            }
            $response = $responses[$url];
            $limit = $args['limit_response_size'] ?? null;
            if (is_int($limit)) {
                $response['body'] = substr($response['body'], 0, $limit);
            }
            return [
                'headers' => $response['headers'],
                'body' => $response['body'],
                'response' => ['code' => $response['code'], 'message' => 'Stub'],
                'cookies' => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $filter, 10, 3);
        try {
            [$final, $body] = \pmir_fetch_html('https://public.example.test/page', 3);
            $this->assertSame('https://public.example.test/page', $final);
            $this->assertSame('<title>Café</title>', $body);
            $args = $captured[0][1];
            $this->assertSame(3.0, (float) $args['timeout']);
            $this->assertSame(5, $args['redirection']);
            $this->assertSame(512000, $args['limit_response_size']);
            $this->assertTrue($args['reject_unsafe_urls']);
            $this->assertSame('LinkedInWordPressMirror/0.1', $args['user-agent']);
            $this->assertSame('text/html,application/xhtml+xml', $args['headers']['Accept']);

            [, $body] = \pmir_fetch_html('https://public.example.test/page', 99);
            $this->assertSame(5.0, (float) $captured[1][1]['timeout']);

            [$final, $body] = \pmir_fetch_html('https://public.example.test/big', 5);
            $this->assertSame('https://public.example.test/big', $final);
            $this->assertSame(512000, strlen($body));

            $this->assertSame(['https://public.example.test/json', ''], \pmir_fetch_html('https://public.example.test/json', 5));
            $this->assertSame(['https://public.example.test/404', ''], \pmir_fetch_html('https://public.example.test/404', 5));
        } finally {
            remove_filter('pre_http_request', $filter, 10);
        }
    }

    public function testRedirectFetchReadsLocationAndLimitsTheBody(): void
    {
        $captured = [];
        $responses = [
            'https://public.example.test/redirect' => [
                'code' => 302,
                'headers' => ['location' => 'https://public.example.test/final'],
                'body' => '',
            ],
            'https://public.example.test/relative' => [
                'code' => 301,
                'headers' => ['location' => '/final'],
                'body' => '',
            ],
            'https://public.example.test/nolocation' => [
                'code' => 302,
                'headers' => [],
                'body' => '',
            ],
            'https://public.example.test/redirbig' => [
                'code' => 200,
                'headers' => ['content-type' => 'text/html'],
                'body' => str_repeat('b', 300000),
            ],
            'https://public.example.test/404' => [
                'code' => 404,
                'headers' => ['content-type' => 'text/html'],
                'body' => 'missing',
            ],
        ];
        $filter = static function (mixed $pre, array $args, string $url) use (&$captured, $responses): mixed {
            $captured[] = [$url, $args];
            if (!isset($responses[$url])) {
                return $pre;
            }
            $response = $responses[$url];
            $limit = $args['limit_response_size'] ?? null;
            if (is_int($limit)) {
                $response['body'] = substr($response['body'], 0, $limit);
            }
            return [
                'headers' => $response['headers'],
                'body' => $response['body'],
                'response' => ['code' => $response['code'], 'message' => 'Stub'],
                'cookies' => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $filter, 10, 3);
        try {
            $this->assertSame(
                ['https://public.example.test/final', ''],
                \pmir_redirect_fetch('https://public.example.test/redirect', 5),
            );
            $args = $captured[0][1];
            $this->assertSame(0, $args['redirection']);
            $this->assertSame(256000, $args['limit_response_size']);
            $this->assertSame('*/*', $args['headers']['Accept']);

            $this->assertSame(
                ['https://public.example.test/final', ''],
                \pmir_redirect_fetch('https://public.example.test/relative', 5),
            );
            $this->assertSame(
                ['https://public.example.test/nolocation', ''],
                \pmir_redirect_fetch('https://public.example.test/nolocation', 5),
            );
            [$final, $body] = \pmir_redirect_fetch('https://public.example.test/redirbig', 5);
            $this->assertSame('https://public.example.test/redirbig', $final);
            $this->assertSame(256000, strlen($body));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Redirect request returned status 404');
            \pmir_redirect_fetch('https://public.example.test/404', 5);
        } finally {
            remove_filter('pre_http_request', $filter, 10);
        }
    }

    #[DataProvider('refusedUrlProvider')]
    public function testRefusesUnsafeOrInvalidPageAddresses(string $url, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        \pmir_fetch_html($url, 5);
    }

    public static function refusedUrlProvider(): array
    {
        return [
            'private IPv4' => ['http://10.0.0.1/page', 'Page request failed'],
            'link-local' => ['http://169.254.169.254/latest', 'Page request failed'],
            'LAN' => ['http://192.168.1.1/page', 'Page request failed'],
            'loopback' => ['http://127.0.0.2/page', 'Page request failed'],
            'IPv6 literal' => ['http://[2606:4700:4700::1111]/page', 'Page request failed'],
        ];
    }

    #[DataProvider('invalidPageUrlProvider')]
    public function testRejectsInvalidPageAddressesBeforeARequest(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid page URL');
        \pmir_fetch_html($url, 5);
    }

    public static function invalidPageUrlProvider(): array
    {
        return [
            'other port' => ['https://public.example.test:8443/page'],
            'credentials' => ['https://user:pass@public.example.test/page'],
            'ftp' => ['ftp://public.example.test/page'],
        ];
    }

    public function testKeepsShortLinksWhenWordPressCannotCheckAddresses(): void
    {
        $attempts = [];
        $filter = static function (mixed $pre, array $args, string $url) use (&$attempts): mixed {
            $attempts[] = $url;
            return $pre;
        };
        add_filter('http_request_host_is_external', '__return_true');
        add_filter('pre_http_request', $filter, 0, 3);
        try {
            $this->assertFalse(\pmir_links_can_look_up());
            foreach ([
                'https://public.example.test/page',
                'http://10.0.0.1/page',
                'https://public.example.test:8443/page',
            ] as $url) {
                try {
                    \pmir_fetch_html($url, 5);
                    $this->fail('Fetch should be refused for ' . $url);
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('cannot check link addresses', $exception->getMessage());
                }
            }
            try {
                \pmir_redirect_fetch('https://public.example.test/redirect', 5);
                $this->fail('Redirect fetch should be refused');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('cannot check link addresses', $exception->getMessage());
            }
            $this->assertSame('https://lnkd.in/chain', \pmir_resolve_url('https://lnkd.in/chain'));
            $this->assertSame(['https://lnkd.in/chain', 'https://lnkd.in/chain'], \pmir_resolve_link('https://lnkd.in/chain'));
            $this->assertSame('https://example.test/direct?a=1', \pmir_resolve_url('https://example.test/direct?utm_source=li&a=1'));
            $this->assertSame([], $attempts);
        } finally {
            remove_filter('pre_http_request', $filter, 0);
            remove_filter('http_request_host_is_external', '__return_true');
        }
    }

    public function testResolvesShortLinksThroughRedirectsAndInterstitials(): void
    {
        $calls = [];
        $fetch = static function (string $url, float $timeout) use (&$calls): array {
            $calls[] = [$url, $timeout];
            return match ($url) {
                'https://lnkd.in/chain' => ['https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/registration?utm_source=li&event=42'), ''],
                'https://lnkd.in/alpha' => ['https://example.test/registration?utm_source=li&event=42', ''],
                'https://lnkd.in/anchor' => ['https://lnkd.in/anchor', '<a href="https://example.test/reg?utm_source=li&amp;event=42" data-tracking-control-name="external_url_click">Continue</a>'],
                'https://lnkd.in/meta' => ['https://lnkd.in/meta', '<meta http-equiv="refresh" content="0; url=https://example.test/meta?utm_source=li">'],
                'https://lnkd.in/js' => ['https://lnkd.in/js', "<script>window.location.href = 'https://example.test/js?utm_source=li';</script>"],
                'https://lnkd.in/relative' => ['https://lnkd.in/relative', '<meta http-equiv="refresh" content="0; url=/next?utm_source=li">'],
                'https://lnkd.in/next?utm_source=li' => ['https://example.test/final?utm_source=li', ''],
                'https://lnkd.in/failed' => throw new RuntimeException('offline'),
                default => [$url, ''],
            };
        };
        try {
            $this->assertSame('https://example.test/registration?event=42', \pmir_resolve_url('https://lnkd.in/chain', $fetch));
            $this->assertSame('https://lnkd.in/chain', $calls[0][0]);
            $this->assertSame('https://example.test/registration?event=42', \pmir_resolve_url('https://lnkd.in/alpha', $fetch));
            $this->assertSame('https://example.test/reg?event=42', \pmir_resolve_url('https://lnkd.in/anchor', $fetch));
            $this->assertSame('https://example.test/meta', \pmir_resolve_url('https://lnkd.in/meta', $fetch));
            $this->assertSame('https://example.test/js', \pmir_resolve_url('https://lnkd.in/js', $fetch));
            $this->assertSame('https://example.test/final', \pmir_resolve_url('https://lnkd.in/relative', $fetch));
            $this->assertSame('https://lnkd.in/failed', \pmir_resolve_url('https://lnkd.in/failed', $fetch));
        } finally {
            $this->assertNotEmpty($calls);
        }
    }

    public function testResolveUrlCleansDirectLinksWithoutFetching(): void
    {
        $calls = 0;
        $fetch = static function () use (&$calls): array {
            $calls++;
            return ['https://example.test/x', ''];
        };
        $this->assertSame('https://example.test/direct?a=1', \pmir_resolve_url('https://example.test/direct?utm_source=li&a=1', $fetch));
        $this->assertSame(0, $calls);
        $this->assertSame('https://example.test/direct?a=1', \pmir_resolve_url('https://example.test/direct?utm_source=li&a=1'));
        $this->assertSame('https://example.test/direct?a=1', \pmir_resolve_url('https://example.test/direct?utm_source=li&a=1', null, microtime(true) - 1));
    }

    public function testResolveUrlStopsAfterFiveRedirectSteps(): void
    {
        $calls = [];
        $fetch = static function (string $url) use (&$calls): array {
            $calls[] = $url;
            $number = (int) substr($url, strrpos($url, 'step') + 4);
            return ['https://lnkd.in/step' . ($number + 1), ''];
        };
        $this->assertSame('https://lnkd.in/step0', \pmir_resolve_url('https://lnkd.in/step0', $fetch));
        $this->assertSame(
            [
                'https://lnkd.in/step0',
                'https://lnkd.in/step1',
                'https://lnkd.in/step2',
                'https://lnkd.in/step3',
                'https://lnkd.in/step4',
            ],
            $calls,
        );
    }

    public function testResolveUrlResolvesSafetyRedirectsAndRefusesBadPortsAndCredentials(): void
    {
        $safety_calls = 0;
        $safety_fetch = static function (string $url) use (&$safety_calls): array {
            $safety_calls++;
            return ['https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/safety?utm_source=li&x=1'), ''];
        };
        $this->assertSame('https://example.test/safety?x=1', \pmir_resolve_url('https://lnkd.in/safety', $safety_fetch));
        $this->assertSame(1, $safety_calls);
        $this->assertSame(
            'https://www.linkedin.com/safety/go?url=https%3A%2F%2Fexample.test%2Fx',
            \pmir_resolve_url('https://www.linkedin.com/safety/go?url=' . rawurlencode('https://example.test/x'), $safety_fetch),
        );
        $redirect_fetch = static function (string $url): array {
            return match ($url) {
                'https://lnkd.in/port' => ['https://lnkd.in:8443/x', ''],
                'https://lnkd.in/creds' => ['https://user:pass@lnkd.in/x', ''],
                default => [$url, ''],
            };
        };
        $this->assertSame('https://lnkd.in/port', \pmir_resolve_url('https://lnkd.in/port', $redirect_fetch));
        $this->assertSame('https://lnkd.in/creds', \pmir_resolve_url('https://lnkd.in/creds', $redirect_fetch));
    }

    #[DataProvider('redirectTargetProvider')]
    public function testFollowsOnlyLinkedInRedirectAddresses(string $target, string $expected): void
    {
        $fetch = static fn(string $url): array => [$url === 'https://lnkd.in/start' ? $target : 'https://example.test/end', ''];
        $this->assertSame($expected, \pmir_resolve_url('https://lnkd.in/start', $fetch));
    }

    public static function redirectTargetProvider(): array
    {
        return [
            'standard https port' => ['https://lnkd.in:443/next', 'https://example.test/end'],
            'standard http port' => ['http://lnkd.in:80/next', 'https://example.test/end'],
            'other LinkedIn page' => ['https://www.linkedin.com/posts/one?url=x', 'https://www.linkedin.com/posts/one?url=x'],
            'same path on another site' => ['https://example.test/safety/go?url=x', 'https://example.test/safety/go?url=x'],
        ];
    }

    public function testReadsThePageTitleWithinTheTimeThatIsLeft(): void
    {
        $timeout = null;
        \pmir_resolve_link(
            'https://lnkd.in/one',
            static fn(): array => ['https://example.test/one', ''],
            static function (string $url, float $seconds) use (&$timeout): array {
                $timeout = $seconds;
                return [$url, ''];
            },
            microtime(true) + 2,
        );
        $this->assertGreaterThan(0.0, $timeout);
        $this->assertLessThanOrEqual(2.0, $timeout);
    }

    public function testResolveUrlDoesNotFetchAfterTheDeadline(): void
    {
        $calls = 0;
        $fetch = static function () use (&$calls): array {
            $calls++;
            return ['https://example.test/x', ''];
        };
        $this->assertSame('https://lnkd.in/past', \pmir_resolve_url('https://lnkd.in/past', $fetch, microtime(true) - 1));
        $this->assertSame(0, $calls);
    }

    public function testResolveLinkUsesTheFinalPageHeadlineAndCleanedAddress(): void
    {
        $page_calls = [];
        $page_fetch = static function (string $url, float $timeout) use (&$page_calls): array {
            $page_calls[] = [$url, $timeout];
            return match ($url) {
                'https://example.test/old' => [
                    'https://example.test/article?item=2&utm_source=redirect',
                    '<title>Site title</title><meta property="og:title" content="Social title"><h1>Games &amp; Innovation <span>2026</span></h1>',
                ],
                'https://example.test/error' => [$url, '<title>Page not found | Example</title>'],
                'https://example.test/og' => [$url, '<meta property="og:title" content="Shared &amp; useful">'],
                'https://example.test/doc' => [$url, '<title>Document title</title>'],
                'https://example.test/badredirect' => ['file:///etc/passwd', '<title>Still a title</title>'],
                'https://example.test/relative' => ['/article?utm_source=redirect', '<title>Relative title</title>'],
                'https://example.test/empty' => [$url, ''],
                'https://example.test/badbody' => [$url, null],
                default => [$url, ''],
            };
        };
        $one_fetch = static fn(): array => ['https://example.test/old?utm_source=linkedin', ''];
        $this->assertSame(
            ['https://example.test/article?item=2', 'Games & Innovation 2026'],
            \pmir_resolve_link('https://lnkd.in/test', $one_fetch, $page_fetch),
        );
        $this->assertSame('https://example.test/old', $page_calls[0][0]);
        $this->assertLessThanOrEqual(5.0, $page_calls[0][1]);
        $this->assertSame(
            ['https://example.test/error', 'https://example.test/error'],
            \pmir_resolve_link('https://lnkd.in/error', static fn(): array => ['https://example.test/error', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/og', 'Shared & useful'],
            \pmir_resolve_link('https://lnkd.in/og', static fn(): array => ['https://example.test/og', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/doc', 'Document title'],
            \pmir_resolve_link('https://lnkd.in/doc', static fn(): array => ['https://example.test/doc', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/badredirect', 'Still a title'],
            \pmir_resolve_link('https://lnkd.in/bad', static fn(): array => ['https://example.test/badredirect', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/article', 'Relative title'],
            \pmir_resolve_link('https://lnkd.in/relative', static fn(): array => ['https://example.test/relative', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/empty', 'https://example.test/empty'],
            \pmir_resolve_link('https://lnkd.in/empty', static fn(): array => ['https://example.test/empty', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://example.test/badbody', 'https://example.test/badbody'],
            \pmir_resolve_link('https://lnkd.in/badbody', static fn(): array => ['https://example.test/badbody', ''], $page_fetch),
        );
        $this->assertSame(
            ['https://lnkd.in/fail', 'https://lnkd.in/fail'],
            \pmir_resolve_link('https://lnkd.in/fail', static function (): array {
                throw new RuntimeException('offline');
            }),
        );
        $this->assertSame(
            ['https://example.test/pagetrouble', 'https://example.test/pagetrouble'],
            \pmir_resolve_link(
                'https://lnkd.in/pagetrouble',
                static fn(): array => ['https://example.test/pagetrouble', ''],
                static function (): array {
                    throw new RuntimeException('offline');
                },
            ),
        );
        $page_calls_before = count($page_calls);
        $this->assertSame(
            ['https://example.test/direct?a=1', 'https://example.test/direct?utm_source=li&a=1'],
            \pmir_resolve_link('https://example.test/direct?utm_source=li&a=1', $one_fetch, $page_fetch),
        );
        $this->assertSame($page_calls_before, count($page_calls));
    }

    public function testResolveLinkUsesTheDestinationWhenNoPageTimeRemains(): void
    {
        $calls = 0;
        $page_fetch = static function () use (&$calls): array {
            $calls++;
            return ['https://example.test/page', '<title>Title</title>'];
        };
        $this->assertSame(
            ['https://lnkd.in/past', 'https://lnkd.in/past'],
            \pmir_resolve_link(
                'https://lnkd.in/past',
                static function (string $url) use (&$calls): array {
                    $calls++;
                    return ['https://example.test/page', ''];
                },
                $page_fetch,
                microtime(true) - 1,
            ),
        );
        $this->assertSame(0, $calls);
    }

    public function testExtractsDistinctLinksInRenderedOrder(): void
    {
        $commentary = "First https://lnkd.in/demo. Second https://lnkd.in/demo and https://example.org/a_b?x=1&y=2.\n\n"
            . '@[Alice](urn:li:person:abc)';
        $this->assertSame(
            ['https://lnkd.in/demo', 'https://example.org/a_b?x=1&y=2'],
            \pmir_extract_links($commentary, true),
        );
        $this->assertSame(
            ['https://lnkd.in/demo', 'https://example.org/a_b?x=1&y=2'],
            \pmir_extract_links($commentary, false),
        );
        $this->assertSame(
            ['https://example.org/one', 'https://example.org/two'],
            \pmir_extract_links("_https://example.org/under\nhttps://example.org/one, https://example.org/two; https://example.org/one"),
        );
        $this->assertSame(
            ['https://example.org/after'],
            \pmir_extract_links('With @[Company](urn:li:organization:123456): https://example.org/after'),
        );
        $this->assertSame([], \pmir_extract_links('No links here.'));
        $this->assertSame([], \pmir_extract_links(null));
        $this->assertSame(
            ['https://example.org/a', 'https://example.org/b'],
            \pmir_extract_links('See https://example.org/a and https://example.org/b.'),
        );
    }

    public function testParsesALargePageWithinTheTimeAndMemoryLimits(): void
    {
        $chunk = '<div class="item">Some &amp; text</div>';
        $tail = '<script>var x = "<h1>Fake</h1>";</script><h1>Final &amp; Real Headline</h1>';
        $repeat = intdiv(512000 - strlen($tail), strlen($chunk));
        $pad = 512000 - (strlen($chunk) * $repeat + strlen($tail));
        $big = str_repeat($chunk, $repeat) . $tail . str_repeat(' ', $pad);
        $before = memory_get_usage(false);
        $started = microtime(true);
        $headline = \pmir_page_headline($big);
        $seconds = microtime(true) - $started;
        $peak = memory_get_peak_usage(false);
        $this->assertSame(512000, strlen($big));
        $this->assertSame('Final & Real Headline', $headline);
        $this->assertLessThan(5.0, $seconds);
        $this->assertLessThan(64 * 1048576, $peak - $before);
    }
}
