<?php

namespace PostMirror\Tests\Fast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class TextTest extends TestCase
{
    #[DataProvider('falsyProvider')]
    public function testRecognisesPhpFalsyValues(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, \pmir_is_falsy($value));
    }

    public static function falsyProvider(): array
    {
        return [
            'null' => [null, true],
            'false' => [false, true],
            'zero' => [0, true],
            'zero float' => [0.0, true],
            'empty string' => ['', true],
            'zero string' => ['0', true],
            'empty array' => [[], true],
            'true' => [true, false],
            'one' => [1, false],
            'one float' => [1.0, false],
            'one string' => ['1', false],
            'zero padded string' => ['00', false],
            'space string' => [' ', false],
            'false string' => ['false', false],
            'non-empty array' => [[0], false],
            'object' => [new stdClass(), false],
        ];
    }

    #[DataProvider('htmlTextProvider')]
    public function testEscapesTextForHtml(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_html_text($value));
    }

    public static function htmlTextProvider(): array
    {
        return [
            'plain' => ['Games and more', 'Games and more'],
            'ampersand' => ['A & B', 'A &amp; B'],
            'already escaped' => ['A &amp; B', 'A &amp;amp; B'],
            'angle brackets' => ['<b>bold</b>', '&lt;b&gt;bold&lt;/b&gt;'],
            'double quote' => ['say "hi"', 'say &quot;hi&quot;'],
            'single quote' => ["Tom's talk", 'Tom&#39;s talk'],
            'apostrophe entity' => ['Tom&#039;s talk', 'Tom&amp;#039;s talk'],
            'unicode' => ['Nästa åäö 🎮', 'Nästa åäö 🎮'],
            'invalid utf8' => ["bad\xffbyte", 'bad' . "\u{FFFD}" . 'byte'],
            'integer' => [42, '42'],
            'float' => [1.5, '1.5'],
            'null' => [null, ''],
            'boolean' => [true, '1'],
        ];
    }

    #[DataProvider('inlineProvider')]
    public function testEscapesTextInsideHtmlAndProtectsShortcodes(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_html_inline($value));
    }

    public static function inlineProvider(): array
    {
        return [
            'no brackets' => ['Games & more', 'Games &amp; more'],
            'gallery shortcode' => ['[gallery ids="1,2"]', '&#91;gallery ids=&quot;1,2&quot;&#93;'],
            'closing shortcode' => ['[/gallery]', '&#91;/gallery&#93;'],
            'nested brackets' => ['a [b [c]] d', 'a &#91;b &#91;c&#93;&#93; d'],
            'quote and bracket' => ["[it's]", '&#91;it&#39;s&#93;'],
            'unicode brackets' => ['「a」', '「a」'],
        ];
    }

    #[DataProvider('urlProvider')]
    public function testEscapesUrlsForAttributesAndPercentEncodesBrackets(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_html_url($value));
    }

    public static function urlProvider(): array
    {
        return [
            'plain' => ['https://example.org/a.jpg', 'https://example.org/a.jpg'],
            'query' => ['https://example.org/a.jpg?x=1&y=2', 'https://example.org/a.jpg?x=1&amp;y=2'],
            'brackets' => ['https://example.org/a[1].jpg', 'https://example.org/a%5B1%5D.jpg'],
            'brackets and query' => ['https://example.org/a[gallery].jpg?x=1&y=2', 'https://example.org/a%5Bgallery%5D.jpg?x=1&amp;y=2'],
            'quote' => ['https://example.org/a"b', 'https://example.org/a&quot;b'],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('trimProvider')]
    public function testTrimsLeadingAndTrailingUnicodeWhitespace(mixed $value, string $trimmed, string $right_trimmed): void
    {
        $this->assertSame($trimmed, \pmir_trim($value));
        $this->assertSame($right_trimmed, \pmir_rtrim($value));
    }

    public static function trimProvider(): array
    {
        return [
            'plain' => ['  hello  ', 'hello', '  hello'],
            'tabs and newlines' => ["\t\r\nhello\r\n\t", 'hello', "\t\r\nhello"],
            'non-breaking spaces' => ["\u{00A0}hello\u{00A0}", 'hello', "\u{00A0}hello"],
            'em spaces' => ["\u{2003}hello\u{2003}", 'hello', "\u{2003}hello"],
            'only whitespace' => [" \t\u{00A0}\n ", '', ''],
            'empty' => ['', '', ''],
            'inner whitespace kept' => ['  hello world  ', 'hello world', '  hello world'],
            'unicode text' => [' åäö 🎮 ', 'åäö 🎮', ' åäö 🎮'],
            'zero string' => [' 0 ', '0', ' 0'],
            'null' => [null, '', ''],
        ];
    }

    #[DataProvider('unescapeLittleProvider')]
    public function testUnescapesLinkedInLittleMarkup(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_unescape_little($value));
    }

    public static function unescapeLittleProvider(): array
    {
        return [
            'plain' => ['hello', 'hello'],
            'pipe' => ['a\\|b', 'a|b'],
            'braces' => ['\\{a\\}', '{a}'],
            'at and brackets' => ['\\@\\[a\\]', '@[a]'],
            'parentheses' => ['\\(a\\)', '(a)'],
            'angle brackets' => ['\\<a\\>', '<a>'],
            'hash and underscore' => ['\\#tag\\_name', '#tag_name'],
            'backslash' => ['a\\\\b', 'a\\b'],
            'asterisk and tilde' => ['\\*a\\~', '*a~'],
            'other escape kept' => ['a\\nb', 'a\\nb'],
            'unicode' => ["å\\[ä\\]", 'å[ä]'],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('littleTokensProvider')]
    public function testSplitsLinkedInLittleMarkupIntoTokens(mixed $value, array $expected): void
    {
        $this->assertSame($expected, \pmir_little_tokens($value));
    }

    public static function littleTokensProvider(): array
    {
        return [
            'plain' => ['Hello world', ['Hello world']],
            'empty' => ['', []],
            'escaped character' => ['a \\| b \\[c\\]', ['a | b [c]']],
            'person mention' => [
                'Hi @[Alice Example](urn:li:person:abc) there',
                ['Hi ', ['text' => 'Alice Example', 'urn' => 'urn:li:person:abc'], ' there'],
            ],
            'organization mention' => [
                '@[Acme & Co](urn:li:organization:123)',
                [['text' => 'Acme & Co', 'urn' => 'urn:li:organization:123']],
            ],
            'mention without label stays text' => [
                'Hi @(urn:li:person:abc)',
                ['Hi @(urn:li:person:abc)'],
            ],
            'escaped mention characters' => [
                '@[A \\[B\\] \\_C](urn:li:person:a\\_b)',
                [['text' => 'A [B] _C', 'urn' => 'urn:li:person:a_b']],
            ],
            'hashtag' => [
                'Try {hashtag|\\#|GameDev} now',
                ['Try #GameDev now'],
            ],
            'hashtag with fullwidth hash' => [
                '{hashtag|＃|Games}',
                ['＃Games'],
            ],
            'hashtag with escaped body' => [
                '{hashtag|\\#|Game\\{Dev\\}}',
                ['#Game{Dev}'],
            ],
            'two mentions' => [
                '@[One](urn:li:person:1) and @[Two](urn:li:person:2)',
                [['text' => 'One', 'urn' => 'urn:li:person:1'], ' and ', ['text' => 'Two', 'urn' => 'urn:li:person:2']],
            ],
            'mention without urn stays text' => ['@[Name]', ['@[Name]']],
            'escaped braces stay text' => ['\\{hashtag|#|x\\}', ['{hashtag|#|x}']],
            'unicode text' => ['Svenska åäö 🎮', ['Svenska åäö 🎮']],
            'null' => [null, []],
            'integer' => [123, ['123']],
        ];
    }

    #[DataProvider('parseLittleProvider')]
    public function testTurnsLinkedInLittleMarkupIntoPlainText(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_parse_little($value));
    }

    public static function parseLittleProvider(): array
    {
        return [
            'plain' => ['Hello', 'Hello'],
            'mention label' => ['Hi @[Alice](urn:li:person:1)!', 'Hi Alice!'],
            'mention without label stays text' => ['Hi @(urn:li:person:1)!', 'Hi @(urn:li:person:1)!'],
            'hashtag' => ['{hashtag|\\#|GameDev}', '#GameDev'],
            'escaped' => ['a \\[b\\] \\#c', 'a [b] #c'],
            'mix' => [
                '@[Acme](urn:li:organization:1) posted about {hashtag|\\#|Games} & more',
                'Acme posted about #Games & more',
            ],
            'empty' => ['', ''],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('personTagListProvider')]
    public function testRecognisesAStandalonePersonTagParagraph(array $tokens, bool $expected): void
    {
        $this->assertSame($expected, \pmir_person_tag_list($tokens));
    }

    public static function personTagListProvider(): array
    {
        return [
            'one person' => [[['text' => 'Alice', 'urn' => 'urn:li:person:abc_123-X']], true],
            'two people with whitespace' => [
                [' ', ['text' => 'Alice', 'urn' => 'urn:li:person:one'], "\n", ['text' => 'Bob', 'urn' => 'urn:li:person:two'], ' '],
                true,
            ],
            'no mentions' => [['just text'], false],
            'empty' => [[], false],
            'whitespace only' => [['  ', "\n"], false],
            'text with mention' => [['Hi ', ['text' => 'Alice', 'urn' => 'urn:li:person:abc']], false],
            'organization urn' => [[['text' => 'Acme', 'urn' => 'urn:li:organization:123']], false],
            'invalid person urn' => [[['text' => 'Alice', 'urn' => 'urn:li:person:has space']], false],
            'empty person urn' => [[['text' => 'Alice', 'urn' => 'urn:li:person:']], false],
            'uppercase prefix' => [[['text' => 'Alice', 'urn' => 'URN:LI:PERSON:abc']], false],
        ];
    }

    #[DataProvider('splitCommentaryProvider')]
    public function testSplitsCommentaryIntoParagraphsAndTokens(string $commentary, bool $omitPeople, array $paragraphs, array $tokens): void
    {
        $this->assertSame([$paragraphs, $tokens], \pmir_split_commentary($commentary, $omitPeople));
    }

    public static function splitCommentaryProvider(): array
    {
        $people = '@[One](urn:li:person:one) @[Two](urn:li:person:two)';
        return [
            'single paragraph' => ['Hello', true, ['Hello'], [['Hello']]],
            'two paragraphs' => ["First\n\nSecond", true, ['First', 'Second'], [['First'], ['Second']]],
            'crlf and cr' => ["First\r\n\r\nSecond\r\rThird", true, ['First', 'Second', 'Third'], [['First'], ['Second'], ['Third']]],
            'blank lines with whitespace' => ["First\n  \n\t\nSecond", true, ['First', 'Second'], [['First'], ['Second']]],
            'empty commentary' => ['', true, [], []],
            'whitespace only' => [" \n\n\t ", true, [], []],
            'leading blank lines' => ["\n\nFirst\n\n", true, ['First'], [['First']]],
            'trailing people omitted' => ["Hello\n\n$people", true, ['Hello'], [['Hello']]],
            'two trailing people paragraphs omitted' => [
                "Hello\n\n@[One](urn:li:person:one)\n\n@[Two](urn:li:person:two)",
                true,
                ['Hello'],
                [['Hello']],
            ],
            'trailing people kept' => ["Hello\n\n$people", false, ['Hello', $people], [['Hello'], [['text' => 'One', 'urn' => 'urn:li:person:one'], ' ', ['text' => 'Two', 'urn' => 'urn:li:person:two']]]],
            'person paragraph before text kept' => ["$people\n\nHello", true, [$people, 'Hello'], [[['text' => 'One', 'urn' => 'urn:li:person:one'], ' ', ['text' => 'Two', 'urn' => 'urn:li:person:two']], ['Hello']]],
            'organization paragraph not omitted' => [
                "Hello\n\n@[Acme](urn:li:organization:1)",
                true,
                ['Hello', '@[Acme](urn:li:organization:1)'],
                [['Hello'], [['text' => 'Acme', 'urn' => 'urn:li:organization:1']]],
            ],
            'mention with other text not omitted' => [
                "Hello\n\nThanks @[One](urn:li:person:one)",
                true,
                ['Hello', 'Thanks @[One](urn:li:person:one)'],
                [['Hello'], ['Thanks ', ['text' => 'One', 'urn' => 'urn:li:person:one']]],
            ],
        ];
    }

    #[DataProvider('visibleTextProvider')]
    public function testReturnsTheTextAReaderSees(mixed $commentary, string $expected): void
    {
        $this->assertSame($expected, \pmir_visible_text($commentary));
    }

    public static function visibleTextProvider(): array
    {
        return [
            'plain' => ['Hello world', 'Hello world'],
            'trims paragraphs' => ["  First  \n\n  Second  ", "First\n\nSecond"],
            'little markup' => ['Hi @[Alice](urn:li:person:1) {hashtag|\\#|Games}', 'Hi Alice #Games'],
            'trailing people removed' => ["Hello\n\n@[Alice](urn:li:person:1)", 'Hello'],
            'inline person kept' => ['Hello @[Alice](urn:li:person:1)', 'Hello Alice'],
            'empty' => ['', ''],
            'whitespace' => [" \n\n ", ''],
            'crlf' => ["One\r\n\r\nTwo", "One\n\nTwo"],
            'unicode' => ["Åäö 🎮\n\nNästa", "Åäö 🎮\n\nNästa"],
            'null' => [null, ''],
        ];
    }

    public function testUrlPatternFindsBareAndFullAddresses(): void
    {
        $pattern = \pmir_url_pattern();
        preg_match_all($pattern, 'See https://example.org/a_b?x=1&y=2. and www.example.org/Path, plus https://åäö.example/🎮', $matches);
        $this->assertSame(
            ['https://example.org/a_b?x=1&y=2.', 'www.example.org/Path,', 'https://åäö.example/🎮'],
            $matches[0],
        );
    }

    public function testUrlPatternStopsAtQuotesAndAngleBrackets(): void
    {
        $pattern = \pmir_url_pattern();
        preg_match_all($pattern, '<a href="https://example.org/x">https://example.org/y</a>', $matches);
        $this->assertSame(['https://example.org/x', 'https://example.org/y'], $matches[0]);
    }
}
