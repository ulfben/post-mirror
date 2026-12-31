<?php

namespace PostMirror\Tests\Fast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RenderTest extends TestCase
{
    private const URN = 'urn:li:share:1001';

    public function testBuildsTheLinkedInPostAddress(): void
    {
        $this->assertSame(
            'https://www.linkedin.com/feed/update/urn:li:share:1001/',
            \pmir_linkedin_post_url(self::URN),
        );
    }

    public function testDescribesAReshareWithARemovableNote(): void
    {
        $this->assertSame(
            'Reshare: see <a href="https://www.linkedin.com/feed/update/urn:li:share:1001/">the shared post on LinkedIn</a>. '
            . 'Remove this line and "Reshare:" in the title before publishing.',
            \pmir_reshare_note(self::URN),
        );
    }

    public function testSerialisesABlockWithTheExpectedNewlines(): void
    {
        $this->assertSame(
            "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->",
            \pmir_serialize_block('paragraph', [], '<p>Hello</p>'),
        );
        $this->assertSame(
            '<!-- wp:paragraph /-->',
            \pmir_serialize_block('paragraph', [], ''),
        );
        $this->assertSame(
            "<!-- wp:heading {\"level\":2} -->\n<h2>Title</h2>\n<!-- /wp:heading -->",
            \pmir_serialize_block('heading', ['level' => 2], '<h2>Title</h2>'),
        );
    }

    public function testBuildsAParagraphBlock(): void
    {
        $this->assertSame(
            "<!-- wp:paragraph -->\n<p>Hello &amp; welcome</p>\n<!-- /wp:paragraph -->",
            \pmir_paragraph_block('Hello &amp; welcome'),
        );
    }

    #[DataProvider('youtubeUrlProvider')]
    public function testConvertsSupportedYouTubeAddressesToCanonicalWatchUrls(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, \pmir_youtube_video_url($value));
    }

    public static function youtubeUrlProvider(): array
    {
        $watch = 'https://www.youtube.com/watch?v=Example0123';
        return [
            'youtu.be' => ['https://youtu.be/Example0123', $watch],
            'youtu.be with time' => ['https://youtu.be/Example0123?t=42', $watch . '&t=42'],
            'youtu.be trailing slash' => ['https://youtu.be/Example0123/', $watch],
            'watch' => ['https://www.youtube.com/watch?v=Example0123', $watch],
            'watch with http' => ['http://www.youtube.com/watch?v=Example0123', $watch],
            'watch with playback params' => [
                'https://www.youtube.com/watch?v=Example0123&t=42&feature=share&start=10&end=20&list=PL1&index=2',
                $watch . '&t=42&start=10&end=20&list=PL1&index=2',
            ],
            'watch without www' => ['https://youtube.com/watch?v=Example0123', $watch],
            'mobile watch' => ['https://m.youtube.com/watch?v=Example0123', $watch],
            'uppercase host' => ['https://WWW.YOUTUBE.COM/watch?v=Example0123', $watch],
            'uppercase scheme' => ['HTTPS://www.youtube.com/watch?v=Example0123', $watch],
            'shorts' => ['https://www.youtube.com/shorts/Example0123', $watch],
            'live' => ['https://www.youtube.com/live/Example0123', $watch],
            'embed' => ['https://www.youtube.com/embed/Example0123', $watch],
            'embed with query' => ['https://www.youtube.com/embed/Example0123?start=5&ignored=1', $watch . '&start=5'],
            'invalid host' => ['https://example.org/watch?v=Example0123', null],
            'ftp scheme' => ['ftp://www.youtube.com/watch?v=Example0123', null],
            'credentials' => ['https://user@www.youtube.com/watch?v=Example0123', null],
            'password' => ['https://user:pass@www.youtube.com/watch?v=Example0123', null],
            'port' => ['https://www.youtube.com:443/watch?v=Example0123', null],
            'empty host' => ['https:///watch?v=Example0123', null],
            'watch without video' => ['https://www.youtube.com/watch', null],
            'watch with short id' => ['https://www.youtube.com/watch?v=short', null],
            'watch with long id' => ['https://www.youtube.com/watch?v=Example01234', null],
            'watch with bad character' => ['https://www.youtube.com/watch?v=Example012!', null],
            'watch with array video' => ['https://www.youtube.com/watch?v[]=Example0123', null],
            'two path segments on youtu.be' => ['https://youtu.be/Example0123/extra', null],
            'youtu.be no video' => ['https://youtu.be/', null],
            'shorts extra segment' => ['https://www.youtube.com/shorts/Example0123/extra', null],
            'other youtube path' => ['https://www.youtube.com/channel/Example0123', null],
            'not a url' => ['not a url', null],
            'null' => [null, null],
            'integer' => [12345, null],
            'trailing question mark' => ['https://www.youtube.com/watch?v=Example0123?', null],
        ];
    }

    public function testYoutubeVideoIdReadsWatchShortsLiveEmbedAndShortLinks(): void
    {
        $this->assertSame('Example0123', \pmir_youtube_video_id('youtu.be', ['Example0123'], []));
        $this->assertNull(\pmir_youtube_video_id('youtu.be', ['Example0123', 'extra'], []));
        $this->assertSame('Example0123', \pmir_youtube_video_id('www.youtube.com', ['watch'], ['v' => 'Example0123']));
        $this->assertSame('Example0123', \pmir_youtube_video_id('youtube.com', ['shorts', 'Example0123'], []));
        $this->assertSame('Example0123', \pmir_youtube_video_id('m.youtube.com', ['live', 'Example0123'], []));
        $this->assertSame('Example0123', \pmir_youtube_video_id('www.youtube.com', ['embed', 'Example0123'], []));
        $this->assertNull(\pmir_youtube_video_id('www.youtube.com', ['watch', 'Example0123'], []));
        $this->assertNull(\pmir_youtube_video_id('example.org', ['watch'], ['v' => 'Example0123']));
    }

    public function testYoutubePlaybackParamsKeepsOnlySupportedParameters(): void
    {
        $this->assertSame(
            ['v' => 'Example0123', 't' => '42', 'start' => '5', 'end' => '10', 'list' => 'PL1', 'index' => '2'],
            \pmir_youtube_playback_params('Example0123', [
                't' => '42',
                'feature' => 'share',
                'start' => '5',
                'end' => '10',
                'list' => 'PL1',
                'index' => '2',
                'si' => 'abc',
            ]),
        );
        $this->assertSame(['v' => 'Example0123'], \pmir_youtube_playback_params('Example0123', []));
        $this->assertSame(['v' => 'Example0123', 't' => ['1', '2']], \pmir_youtube_playback_params('Example0123', ['t' => ['1', '2']]));
    }

    public function testBuildsAYoutubeEmbedBlock(): void
    {
        $url = 'https://www.youtube.com/watch?v=Example0123&t=42';
        $expected = "<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=Example0123\\u0026t=42\",\"type\":\"video\",\"providerNameSlug\":\"youtube\",\"responsive\":true,\"className\":\"wp-embed-aspect-16-9 wp-has-aspect-ratio\"} -->\n"
            . '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">' . "\n"
            . "https://www.youtube.com/watch?v=Example0123&amp;t=42\n"
            . '</div></figure>' . "\n"
            . '<!-- /wp:embed -->';
        $this->assertSame($expected, \pmir_youtube_embed_block($url));
        $this->assertStringContainsString('https://www.youtube.com/watch?v=Example0123&amp;t=42', \pmir_youtube_embed_block($url));
    }

    #[DataProvider('boundaryTrimProvider')]
    public function testTrimsBlockBoundariesAndLineBreaks(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_boundary_trim($value));
    }

    public static function boundaryTrimProvider(): array
    {
        return [
            'plain' => ['hello', 'hello'],
            'spaces' => ['  hello  ', 'hello'],
            'line breaks' => ["\nhello\n", 'hello'],
            'br' => ['<br>hello<br/>', 'hello'],
            'br with space' => ['<br />hello<BR />', 'hello'],
            'br case insensitive' => ['<Br>hello<br>', 'hello'],
            'inner br kept' => ['a<br>b', 'a<br>b'],
            'only br' => ['<br /><br>', ''],
            'null' => [null, ''],
        ];
    }

    public function testTrimsUnicodeWhitespaceAtBlockBoundaries(): void
    {
        $this->assertSame('hello', \pmir_boundary_trim("\u{00A0}hello\u{00A0}"));
        $this->assertSame('hello', \pmir_boundary_trim(" \u{00A0}<br>hello<br>\n"));
    }

    #[DataProvider('lastLetterProvider')]
    public function testKeepsTheLastLetterBeforeAYouTubeLink(string $text): void
    {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $blocks = \pmir_paragraph_blocks([$text . "\n" . $url], static fn(string $link): array => [$link, $link]);
        $this->assertSame([\pmir_paragraph_block($text), \pmir_youtube_embed_block($url)], $blocks);
    }

    /** In UTF-8 these letters end in a byte that is a space on its own: A0 or 85. */
    public static function lastLetterProvider(): array
    {
        return [
            'a with grave' => ['Voilà'],
            'A with ring' => ['SMÅ'],
        ];
    }

    public function testLiftsAYouTubeLinkFollowedByANonBreakingSpace(): void
    {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $blocks = \pmir_paragraph_blocks([$url . "\u{00A0}\nAfter"], static fn(string $link): array => [$link, $link]);
        $this->assertSame([\pmir_youtube_embed_block($url), \pmir_paragraph_block('After')], $blocks);
    }

    #[DataProvider('severalLinksProvider')]
    public function testEmbedsEveryVideoInAParagraph(string $text, array $expected): void
    {
        $blocks = \pmir_paragraph_blocks([$text], static fn(string $link): array => [$link, $link]);
        $this->assertSame($expected, $blocks);
    }

    public static function severalLinksProvider(): array
    {
        $one = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $two = 'https://www.youtube.com/watch?v=aaaaaaaaaaa';
        $link = static fn(string $url): string => '<a href="' . $url . '">' . $url . '</a>';
        return [
            'text between two videos' => [
                "Before\n$one\nBetween\n$two\nAfter",
                [
                    \pmir_paragraph_block('Before'),
                    \pmir_youtube_embed_block($one),
                    \pmir_paragraph_block('Between'),
                    \pmir_youtube_embed_block($two),
                    \pmir_paragraph_block('After'),
                ],
            ],
            'another link before the video' => [
                "See https://example.org/page now\n$one",
                [
                    \pmir_paragraph_block('See ' . $link('https://example.org/page') . ' now'),
                    \pmir_youtube_embed_block($one),
                ],
            ],
            'a video in the text before one at the end of a line' => [
                "See $one first\n$two",
                [
                    \pmir_paragraph_block('See ' . $link($one) . ' first'),
                    \pmir_youtube_embed_block($two),
                    \pmir_youtube_embed_block($one),
                ],
            ],
            'the same video twice in the text, then another' => [
                "See $one and $one and $two today",
                [
                    \pmir_paragraph_block('See ' . $link($one) . ' and ' . $link($one) . ' and ' . $link($two) . ' today'),
                    \pmir_youtube_embed_block($one),
                    \pmir_youtube_embed_block($two),
                ],
            ],
        ];
    }

    #[DataProvider('lineEndProvider')]
    public function testFindsWhetherALinkEndsItsLine(string $html, int $offset, ?int $expected): void
    {
        $this->assertSame($expected, \pmir_line_end_at($html, $offset));
    }

    public static function lineEndProvider(): array
    {
        return [
            'at end' => ['Link https://example.org/x', 26, 26],
            'before br' => ['Link https://example.org/x<br>More', 26, 26],
            'period before br' => ['Link https://example.org/x.<br>', 26, 27],
            'comma before br' => ['Link https://example.org/x,<br>', 26, 27],
            'space before br' => ['Link https://example.org/x <br>', 26, 27],
            'space and period before br' => ['Link https://example.org/x. <br>', 26, 28],
            'punctuation then space then end' => ['Link https://example.org/x! ', 26, 28],
            'inline text' => ['Link https://example.org/x more', 26, null],
            'offset not at boundary' => ['https://example.org/x', 0, null],
            'empty html' => ['', 0, 0],
            'unicode before' => ['Se https://example.org/x 🎮', 24, null],
            'semicolon and colon' => ['a https://example.org/x;: ', 23, null],
        ];
    }

    public function testImageBlockEscapesAddressesAndAlternativeText(): void
    {
        $block = \pmir_image_block(
            ['id' => 42, 'url' => 'https://example.org/a[gallery].jpg?x=1&y=2'],
            'A [photo] & "caption"',
        );
        $this->assertSame(
            "<!-- wp:image {\"id\":42,\"sizeSlug\":\"full\",\"linkDestination\":\"media\"} -->\n"
            . '<figure class="wp-block-image size-full"><a href="https://example.org/a%5Bgallery%5D.jpg?x=1&amp;y=2">'
            . '<img src="https://example.org/a%5Bgallery%5D.jpg?x=1&amp;y=2" alt="A &#91;photo&#93; &amp; &quot;caption&quot;" class="wp-image-42"/></a></figure>'
            . "\n<!-- /wp:image -->",
            $block,
        );
    }

    #[DataProvider('invalidImageBlockProvider')]
    public function testRejectsInvalidAttachmentDetailsForAnImageBlock(array $attachment, mixed $alt): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid WordPress media response');
        \pmir_image_block($attachment, $alt);
    }

    public static function invalidImageBlockProvider(): array
    {
        return [
            'zero id' => [['id' => 0, 'url' => 'https://example.org/a.jpg'], ''],
            'negative id' => [['id' => -1, 'url' => 'https://example.org/a.jpg'], ''],
            'missing id' => [['url' => 'https://example.org/a.jpg'], ''],
            'missing url' => [['id' => 5], ''],
            'relative url' => [['id' => 5, 'url' => '/a.jpg'], ''],
            'ftp url' => [['id' => 5, 'url' => 'ftp://example.org/a.jpg'], ''],
            'url with space' => [['id' => 5, 'url' => 'https://example.org/a b.jpg'], ''],
            'url with newline' => [['id' => 5, 'url' => "https://example.org/a\n.jpg"], ''],
        ];
    }

    #[DataProvider('lineLinksProvider')]
    public function testFindsLinksOnALineWithPunctuationRules(string $line, array $expected): void
    {
        $this->assertSame($expected, \pmir_line_links($line));
    }

    public static function lineLinksProvider(): array
    {
        return [
            'plain url' => ['See https://example.org/x', [['url' => 'https://example.org/x', 'start' => 4, 'end' => 25, 'trailing' => '']]],
            'trailing period' => ['See https://example.org/x.', [['url' => 'https://example.org/x', 'start' => 4, 'end' => 26, 'trailing' => '.']]],
            'trailing punctuation' => ['https://example.org/x!?', [['url' => 'https://example.org/x', 'start' => 0, 'end' => 23, 'trailing' => '!?']]],
            'balanced brackets kept' => ['https://example.org/wiki/Topic_(game)', [['url' => 'https://example.org/wiki/Topic_(game)', 'start' => 0, 'end' => 37, 'trailing' => '']]],
            'unbalanced closing bracket' => ['https://example.org/x)', [['url' => 'https://example.org/x', 'start' => 0, 'end' => 22, 'trailing' => ')']]],
            'dot and bracket' => ['https://example.org/x).', [['url' => 'https://example.org/x', 'start' => 0, 'end' => 23, 'trailing' => ').']]],
            'parenthesised url' => ['(https://example.org/page?a=1&b=2)!', [['url' => 'https://example.org/page?a=1&b=2', 'start' => 1, 'end' => 35, 'trailing' => ')!']]],
            'www link' => ['www.example.org/Path,', [['url' => 'www.example.org/Path', 'start' => 0, 'end' => 21, 'trailing' => ',']]],
            'uppercase scheme' => ['HTTPS://Example.ORG/Path', [['url' => 'HTTPS://Example.ORG/Path', 'start' => 0, 'end' => 24, 'trailing' => '']]],
            'after underscore ignored' => ['_https://example.org/under', []],
            'after at ignored' => ['@https://example.org/at', []],
            'after letter ignored' => ['wordhttps://example.org/nope', []],
            'after unicode letter ignored' => ['åhttps://example.org/nope', []],
            'after digit ignored' => ['1https://example.org/nope', []],
            'after dash allowed' => ['-https://example.org/yes', [['url' => 'https://example.org/yes', 'start' => 1, 'end' => 24, 'trailing' => '']]],
            'two links' => [
                'https://example.org/a and https://example.org/b.',
                [
                    ['url' => 'https://example.org/a', 'start' => 0, 'end' => 21, 'trailing' => ''],
                    ['url' => 'https://example.org/b', 'start' => 26, 'end' => 48, 'trailing' => '.'],
                ],
            ],
            'quoted' => ['"https://example.org/x"', [['url' => 'https://example.org/x', 'start' => 1, 'end' => 22, 'trailing' => '']]],
            'angle bracket' => ['<https://example.org/x>', [['url' => 'https://example.org/x', 'start' => 1, 'end' => 22, 'trailing' => '']]],
            'empty' => ['', []],
            'no links' => ['just text', []],
            'query with colon' => ['https://example.org/a?x=1:2', [['url' => 'https://example.org/a?x=1:2', 'start' => 0, 'end' => 27, 'trailing' => '']]],
            'only punctuation after url' => ['https://example.org/x...', [['url' => 'https://example.org/x', 'start' => 0, 'end' => 24, 'trailing' => '...']]],
            'nested parentheses' => ['https://example.org/a(b)c)', [['url' => 'https://example.org/a(b)c', 'start' => 0, 'end' => 26, 'trailing' => ')']]],
            'unclosed opening parenthesis kept' => ['https://example.org/a(b', [['url' => 'https://example.org/a(b', 'start' => 0, 'end' => 23, 'trailing' => '']]],
        ];
    }

    #[DataProvider('trimPunctuationProvider')]
    public function testTrimsUrlPunctuation(string $url, string $expectedUrl, string $expectedTrailing): void
    {
        $this->assertSame(
            ['url' => $expectedUrl, 'trailing' => $expectedTrailing],
            \pmir_trim_link_punctuation($url),
        );
    }

    public static function trimPunctuationProvider(): array
    {
        return [
            'plain' => ['https://example.org/x', 'https://example.org/x', ''],
            'period' => ['https://example.org/x.', 'https://example.org/x', '.'],
            'comma exclamation' => ['https://example.org/x,!', 'https://example.org/x', ',!'],
            'question semicolon colon' => ['https://example.org/x?;:', 'https://example.org/x', '?;:'],
            'balanced parentheses' => ['https://example.org/x(y)', 'https://example.org/x(y)', ''],
            'extra closing parenthesis' => ['https://example.org/x)', 'https://example.org/x', ')'],
            'two closing parentheses' => ['https://example.org/x))', 'https://example.org/x', '))'],
            'unbalanced with trailing dot' => ['https://example.org/x).', 'https://example.org/x', ').'],
            'parens and punctuation' => ['https://example.org/x(y).', 'https://example.org/x(y)', '.'],
            'empty' => ['', '', ''],
            'only punctuation' => ['...', '', '...'],
            'unicode letter is not punctuation' => ['https://example.org/xå', 'https://example.org/xå', ''],
        ];
    }

    public function testLinkifyUsesResolversAndEscapesTextAndAnchors(): void
    {
        $anchors = [];
        $resolver = static function (string $url): array {
            if ($url === 'https://lnkd.in/demo') {
                return ['https://example.org/article?a=1&b=2', 'Games & Innovation'];
            }
            return [$url, $url];
        };
        $html = \pmir_linkify('Read [this] https://lnkd.in/demo. Or www.example.org/x', $resolver, $anchors);
        $this->assertSame(
            'Read &#91;this&#93; <a href="https://example.org/article?a=1&amp;b=2">Games &amp; Innovation</a>. Or '
            . '<a href="www.example.org/x">www.example.org/x</a>',
            $html,
        );
        $this->assertSame([
            [
                'markup' => '<a href="https://example.org/article?a=1&amp;b=2">Games &amp; Innovation</a>',
                'href' => 'https://example.org/article?a=1&b=2',
            ],
            [
                'markup' => '<a href="www.example.org/x">www.example.org/x</a>',
                'href' => 'www.example.org/x',
            ],
        ], $anchors);
    }

    #[DataProvider('resolverShapeProvider')]
    public function testLinkifyAcceptsTheResolverReturnShapes(mixed $resolved, string $expectedAnchor): void
    {
        $html = \pmir_linkify('x https://example.org/a', static function () use ($resolved): mixed {
            return $resolved;
        });
        $this->assertSame('x ' . $expectedAnchor, $html);
    }

    public static function resolverShapeProvider(): array
    {
        return [
            'destination and label' => [['https://example.org/dest', 'Label'], '<a href="https://example.org/dest">Label</a>'],
            'extra array values ignored' => [['https://example.org/dest', 'Label', 'extra'], '<a href="https://example.org/dest">Label</a>'],
            'single value array falls back' => [['https://example.org/dest'], '<a href="https://example.org/a">https://example.org/a</a>'],
            'string destination' => ['https://example.org/dest', '<a href="https://example.org/dest">https://example.org/a</a>'],
            'null falls back' => [null, '<a href="https://example.org/a">https://example.org/a</a>'],
            'integer falls back' => [5, '<a href="https://example.org/a">https://example.org/a</a>'],
            'empty array falls back' => [[], '<a href="https://example.org/a">https://example.org/a</a>'],
        ];
    }

    public function testLinkifyEscapesTrailingPunctuationAndRecordsAnchors(): void
    {
        $anchors = [];
        $html = \pmir_linkify('Go https://example.org/a[1].', static fn(string $url): array => [$url, $url], $anchors);
        $this->assertSame(
            'Go <a href="https://example.org/a%5B1%5D">https://example.org/a&#91;1&#93;</a>.',
            $html,
        );
        $this->assertSame([
            ['markup' => '<a href="https://example.org/a%5B1%5D">https://example.org/a&#91;1&#93;</a>', 'href' => 'https://example.org/a[1]'],
        ], $anchors);
    }

    public function testRenderTokensSplitsLinesAndLinksOrganizations(): void
    {
        $tokens = [
            'First & <line>',
            ['text' => 'Acme & Co', 'urn' => 'urn:li:organization:123'],
            ['text' => 'Alice', 'urn' => 'urn:li:person:abc'],
        ];
        $anchors = [];
        $html = \pmir_render_tokens($tokens, static fn(string $url): array => [$url, $url], $anchors);
        $this->assertSame(
            'First &amp; &lt;line&gt;<a href="https://www.linkedin.com/company/123/">Acme &amp; Co</a>Alice',
            $html,
        );
        $this->assertSame([], $anchors);
    }

    public function testRenderTokensTurnsNewlinesInTextIntoLineBreaks(): void
    {
        $html = \pmir_render_tokens(["One\nTwo\n\nThree"], static fn(string $url): array => [$url, $url]);
        $this->assertSame('One<br />Two<br /><br />Three', $html);
    }

    public function testTokenLinesKeepsEmptyLinesForTrailingNewlines(): void
    {
        $this->assertSame([[]], \pmir_token_lines([]));
        $this->assertSame([[['text', 'One']], [], [['text', 'Two']], []], \pmir_token_lines(["One\n\nTwo\n"]));
        $this->assertSame(
            [[['organization', 'Acme', '123'], ['plain', 'Alice']]],
            \pmir_token_lines([
                ['text' => 'Acme', 'urn' => 'urn:li:organization:123'],
                ['text' => 'Alice', 'urn' => 'urn:li:person:abc'],
            ]),
        );
    }

    public function testAppendTextLinesAddsEachLineToTheLastLine(): void
    {
        $lines = [[['text', 'existing']]];
        $this->assertSame(
            [[['text', 'existing'], ['text', 'one']], [['text', 'two']], []],
            \pmir_append_text_lines($lines, "one\ntwo\n"),
        );
        $this->assertSame([[], [], []], \pmir_append_text_lines([[]], "\n\n"));
        $this->assertSame([[]], \pmir_append_text_lines([[]], ''));
    }

    public function testRenderPlainSegmentLinksOrganizationsAndEscapesText(): void
    {
        $this->assertSame(
            '<a href="https://www.linkedin.com/company/123/">Acme &amp; &#91;Co&#93;</a>',
            \pmir_render_plain_segment(['organization', 'Acme & [Co]', '123']),
        );
        $this->assertSame(
            '<a href="https://www.linkedin.com/company//">Acme</a>',
            \pmir_render_plain_segment(['organization', 'Acme']),
        );
        $this->assertSame('Alice &amp; &#91;Bob&#93;', \pmir_render_plain_segment(['plain', 'Alice & [Bob]']));
    }

    public function testDefaultLinkResolverCleansLinksAndKeepsTheirLabel(): void
    {
        $this->assertSame(
            ['https://example.org/a?b=1', 'https://example.org/a?b=1&utm_source=li'],
            \pmir_default_link_resolver('https://example.org/a?b=1&utm_source=li'),
        );
        $this->assertSame(['https://www.example.org/x', 'www.example.org/x'], \pmir_default_link_resolver('www.example.org/x'));
    }

    #[DataProvider('postTitleProvider')]
    public function testBuildsAPostTitleFromTheFirstParagraph(array $paragraphs, string $prefix, string $expected): void
    {
        $this->assertSame($expected, \pmir_post_title($paragraphs, $prefix));
    }

    public static function postTitleProvider(): array
    {
        $longWord = str_repeat('a', 150);
        $twoHundred = str_repeat('b', 20);
        return [
            'empty' => [[], '', 'LinkedIn post'],
            'whitespace paragraph' => [['   '], '', 'LinkedIn post'],
            'single line' => [['Hello world'], '', 'Hello world'],
            'blank lines within paragraph' => [["\n\nHello\n\nWorld\n"], '', 'Hello'],
            'short title joins long second line' => [["Join us!\n$twoHundred"], '', "Join us! – $twoHundred"],
            'three words still join' => [["Join us now\n$twoHundred"], '', "Join us now – $twoHundred"],
            'four words do not join' => [["Join us right now\n$twoHundred"], '', 'Join us right now'],
            'short second line does not join' => [['Join us!'], '', 'Join us!'],
            'second line starting with url does not join' => [["Join us!\nhttps://example.org/long-news-address"], '', 'Join us!'],
            'second paragraph not used for title' => [['First line', 'Second paragraph long enough to join'], '', 'First line'],
            'little markup parsed in title' => [['Hi @[Alice](urn:li:person:1)'], '', 'Hi Alice'],
            'trims title lines' => [['  Hello world  '], '', 'Hello world'],
            'long title truncates at space' => [[implode(' ', array_fill(0, 30, 'heading'))], '', implode(' ', array_fill(0, 12, 'heading')) . '…'],
            'long one word truncates hard' => [[$longWord], '', str_repeat('a', 100) . '…'],
            'exact limit kept' => [[str_repeat('a', 100)], '', str_repeat('a', 100)],
            'prefix truncates to remaining space' => [[implode(' ', array_fill(0, 30, 'heading'))], 'Reshare: ', 'Reshare: ' . implode(' ', array_fill(0, 11, 'heading')) . '…'],
            'prefix on short title' => [['Join us!'], 'Reshare: ', 'Reshare: Join us!'],
        ];
    }

    #[DataProvider('titleFromLinesProvider')]
    public function testBuildsTitleFromNonEmptyLines(array $lines, string $expected): void
    {
        $this->assertSame($expected, \pmir_title_from_lines($lines));
    }

    public static function titleFromLinesProvider(): array
    {
        return [
            'one line' => [['Hello'], 'Hello'],
            'short plus long' => [['Hello', 'A long second line here'], 'Hello – A long second line here'],
            'short plus exactly twenty chars' => [['Hello', '12345678901234567890'], 'Hello – 12345678901234567890'],
            'short plus nineteen chars' => [['Hello', '1234567890123456789'], 'Hello'],
            'long first line' => [['One two three four', 'A long second line here'], 'One two three four'],
            'second starts with http' => [['Hello', 'https://example.org/long'], 'Hello'],
            'second starts with www' => [['Hello', 'www.example.org/somewhere'], 'Hello'],
            'unicode length counts characters' => [['Hello', str_repeat('å', 20)], 'Hello – ' . str_repeat('å', 20)],
            'unicode word split' => [['åäö öåä', 'Second line long enough'], 'åäö öåä – Second line long enough'],
        ];
    }

    #[DataProvider('truncateTitleProvider')]
    public function testTruncatesTitlesToALimit(string $title, int $limit, string $expected): void
    {
        $this->assertSame($expected, \pmir_truncate_title($title, $limit));
    }

    public static function truncateTitleProvider(): array
    {
        return [
            'short' => ['Hello', 10, 'Hello'],
            'exact' => ['Hello', 5, 'Hello'],
            'cuts at last space' => ['Hello wonderful world', 12, 'Hello…'],
            'no space cuts hard' => ['abcdefghij', 5, 'abcde…'],
            'space exactly at limit' => ['abc def', 3, 'abc…'],
            'trailing space trimmed' => ['abc def ghi', 8, 'abc def…'],
            'multibyte counts characters' => ['åäöåäöåäö', 5, 'åäöåä…'],
            'multibyte with space' => ['Hej alla älsklingar', 9, 'Hej alla…'],
            'limit zero' => ['Hello', 0, '…'],
            'empty' => ['', 5, ''],
        ];
    }

    /**
     * @param array{urn: string, commentary: string, published_ms: int|float, is_reshare?: mixed, images: list<array{urn: string, alt: string}>} $post
     * @param list<array{urn: string, id: int, url: string}> $attachments
     * @param callable(string): array{0: string, 1: string} $resolver
     */
    private static function render(array $post, array $attachments, callable $resolver, bool $omitPeople = true): array
    {
        return \pmir_render_post($post, $attachments, $resolver, $omitPeople);
    }

    /**
     * @return array{urn: string, commentary: string, published_ms: int|float, is_reshare?: mixed, images: list<array{urn: string, alt: string}>}
     */
    private static function post(string $commentary, array $images = [], bool $reshare = false): array
    {
        return [
            'urn' => self::URN,
            'commentary' => $commentary,
            'published_ms' => 1669550430000,
            'is_reshare' => $reshare,
            'images' => $images,
        ];
    }

    public function testRenderPostWritesParagraphsAndAttribution(): void
    {
        [$title, $content, $featured] = self::render(
            self::post("First paragraph.\n\nSecond paragraph."),
            [],
            static fn(string $url): array => [$url, $url],
        );
        $this->assertSame('First paragraph.', $title);
        $this->assertSame(
            "<!-- wp:paragraph -->\n<p>First paragraph.</p>\n<!-- /wp:paragraph -->\n\n"
            . "<!-- wp:paragraph -->\n<p>Second paragraph.</p>\n<!-- /wp:paragraph -->\n\n"
            . "<!-- wp:paragraph -->\n<p><em><a href=\"https://www.linkedin.com/feed/update/urn:li:share:1001/\">Originally posted on LinkedIn</a></em></p>\n<!-- /wp:paragraph -->",
            $content,
        );
        $this->assertNull($featured);
    }

    public function testRenderPostUsesAStubResolverForLinks(): void
    {
        $resolver = static function (string $url): array {
            if ($url === 'https://lnkd.in/demo') {
                return ['https://example.org/article?item=2', 'Games & Innovation'];
            }
            return [$url, $url];
        };
        [$title, $content] = self::render(self::post('Read https://lnkd.in/demo.'), [], $resolver);
        $this->assertSame('Read https://lnkd.in/demo.', $title);
        $this->assertStringContainsString(
            '<p>Read <a href="https://example.org/article?item=2">Games &amp; Innovation</a>.</p>',
            $content,
        );
    }

    public function testRenderPostUsesTheDefaultResolverWhenNoneIsGiven(): void
    {
        [$title, $content] = \pmir_render_post(self::post('See https://example.org/a?utm_source=li&b=1'), []);
        $this->assertSame('See https://example.org/a?utm_source=li&b=1', $title);
        $this->assertStringContainsString('<a href="https://example.org/a?b=1">https://example.org/a?utm_source=li&amp;b=1</a>', $content);
    }

    public function testRenderPostAddsImagesAndUsesTheFirstAsFeatured(): void
    {
        $images = [
            ['urn' => 'urn:li:image:A', 'alt' => 'First [photo] & caption'],
            ['urn' => 'urn:li:image:B', 'alt' => 'Second'],
        ];
        $attachments = [
            ['urn' => 'urn:li:image:A', 'id' => 42, 'url' => 'https://example.org/a[1].jpg?x=1&y=2'],
            ['urn' => 'urn:li:image:B', 'id' => 43, 'url' => 'https://example.org/b.png'],
        ];
        [$title, $content, $featured] = self::render(
            self::post('Two images.', $images),
            $attachments,
            static fn(string $url): array => [$url, $url],
        );
        $this->assertSame('Two images.', $title);
        $this->assertSame(42, $featured);
        $this->assertStringContainsString('<img src="https://example.org/a%5B1%5D.jpg?x=1&amp;y=2" alt="First &#91;photo&#93; &amp; caption" class="wp-image-42"/>', $content);
        $this->assertStringContainsString('<img src="https://example.org/b.png" alt="Second" class="wp-image-43"/>', $content);
    }

    #[DataProvider('mismatchedAttachmentsProvider')]
    public function testRenderPostRejectsIncompleteOrOutOfOrderImages(array $images, array $attachments): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Imported images are incomplete or out of order');
        self::render(self::post('Post.', $images), $attachments, static fn(string $url): array => [$url, $url]);
    }

    public static function mismatchedAttachmentsProvider(): array
    {
        $first = ['urn' => 'urn:li:image:A', 'alt' => ''];
        $second = ['urn' => 'urn:li:image:B', 'alt' => ''];
        return [
            'missing attachment' => [[$first], []],
            'extra attachment' => [[], [['urn' => 'urn:li:image:A', 'id' => 1, 'url' => 'https://example.org/a.jpg']]],
            'wrong order' => [
                [$first, $second],
                [
                    ['urn' => 'urn:li:image:B', 'id' => 2, 'url' => 'https://example.org/b.jpg'],
                    ['urn' => 'urn:li:image:A', 'id' => 1, 'url' => 'https://example.org/a.jpg'],
                ],
            ],
        ];
    }

    public function testRenderPostMarksAReshareInTheNoteAndTitle(): void
    {
        [$title, $content] = self::render(
            self::post('A shared post with enough words in its own commentary.', [], true),
            [],
            static fn(string $url): array => [$url, $url],
        );
        $this->assertSame('Reshare: A shared post with enough words in its own commentary.', $title);
        $this->assertStringStartsWith(
            "<!-- wp:paragraph -->\n<p>Reshare: see <a href=\"https://www.linkedin.com/feed/update/urn:li:share:1001/\">the shared post on LinkedIn</a>.",
            $content,
        );
    }

    public function testRenderPostCanKeepTrailingPersonTags(): void
    {
        $commentary = "Hello\n\n@[Alice](urn:li:person:1) @[Bob](urn:li:person:2)";
        [, $omitted] = self::render(self::post($commentary), [], static fn(string $url): array => [$url, $url], true);
        [, $kept] = self::render(self::post($commentary), [], static fn(string $url): array => [$url, $url], false);
        $this->assertStringNotContainsString('Alice Bob', $omitted);
        $this->assertStringContainsString('Alice Bob', $kept);
    }

    public function testRenderPostLiftsLineEndYouTubeLinksIntoEmbedBlocks(): void
    {
        $commentary = "Watch this:\nhttps://youtu.be/Example0123?t=42\n\nMore text.";
        [, $content] = self::render(self::post($commentary), [], static fn(string $url): array => [$url, $url]);
        $blocks = array_values(array_filter(parse_blocks($content), static fn(array $block): bool => $block['blockName'] !== null));
        $this->assertSame('core/paragraph', $blocks[0]['blockName']);
        $this->assertSame('core/embed', $blocks[1]['blockName']);
        $this->assertSame('https://www.youtube.com/watch?v=Example0123&t=42', $blocks[1]['attrs']['url'] ?? null);
        $this->assertSame('core/paragraph', $blocks[2]['blockName']);
        $this->assertSame('core/paragraph', $blocks[3]['blockName']);
    }

    public function testRenderPostAppendsInlineYouTubeLinksAsEmbedsAtMostOnce(): void
    {
        $commentary = 'See https://youtu.be/Example0123 and https://youtu.be/Example0123 inline.';
        [, $content] = self::render(self::post($commentary), [], static fn(string $url): array => [$url, $url]);
        $blocks = array_values(array_filter(parse_blocks($content), static fn(array $block): bool => $block['blockName'] !== null));
        $names = array_column($blocks, 'blockName');
        $this->assertSame(['core/paragraph', 'core/embed', 'core/paragraph'], $names);
        $this->assertSame('https://www.youtube.com/watch?v=Example0123', $blocks[1]['attrs']['url'] ?? null);
    }

    public function testRenderPostKeepsEscapingBracketsAndHtmlInText(): void
    {
        $commentary = 'Try [gallery] with A & B <tag> @[Acme](urn:li:organization:99) and {hashtag|\\#|GameDev}.';
        [$title, $content] = self::render(self::post($commentary), [], static fn(string $url): array => [$url, $url]);
        $this->assertSame('Try [gallery] with A & B <tag> Acme and #GameDev.', $title);
        $this->assertStringContainsString('Try &#91;gallery&#93; with A &amp; B &lt;tag&gt;', $content);
        $this->assertStringContainsString('<a href="https://www.linkedin.com/company/99/">Acme</a>', $content);
    }
}
