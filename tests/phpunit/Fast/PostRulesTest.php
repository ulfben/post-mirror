<?php

namespace PostMirror\Tests\Fast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PmirPermanentImportException;

final class PostRulesTest extends TestCase
{
    private const URL = 'https://www.linkedin.com/feed/update/';
    private const URN = 'urn:li:share:1001';
    private const ORGANIZATION = 'urn:li:organization:123456';

    private static function attribution(string $href, string $text = 'Originally posted on LinkedIn'): string
    {
        return \pmir_paragraph_block('<em><a href="' . $href . '">' . $text . '</a></em>');
    }

    #[DataProvider('attributionProvider')]
    public function testFindsTheOlderAttributionParagraph(string $content, bool $expected): void
    {
        $this->assertSame($expected, \pmir_content_has_attribution($content, self::URL, self::URN));
    }

    public static function attributionProvider(): array
    {
        $url = self::URL . self::URN . '/';
        $attribution = self::attribution($url);
        $image = \pmir_image_block(['id' => 1, 'url' => 'https://example.org/a.jpg'], 'Photo');
        $gallery = \pmir_serialize_block('gallery', [], '<figure class="wp-block-gallery"></figure>');
        $paragraph = \pmir_paragraph_block('Later reference <a href="' . $url . '">here</a>.');
        $heading = \pmir_serialize_block('heading', ['level' => 2], '<h2>Heading</h2>');
        return [
            'attribution only' => [$attribution, true],
            'attribution with trailing whitespace' => [$attribution . "\n\n  \n", true],
            'attribution before image' => [$attribution . "\n\n" . $image, true],
            'attribution before gallery' => [$attribution . "\n\n" . $gallery, true],
            'attribution before image and gallery' => [$attribution . "\n\n" . $image . "\n\n" . $gallery . "\n\n", true],
            'reference before attribution' => [$paragraph . "\n\n" . $attribution, true],
            'reference after attribution' => [$attribution . "\n\n" . $paragraph, false],
            'heading after attribution' => [$attribution . "\n\n" . $heading, false],
            'freeform text after attribution' => [$attribution . "\n\nFreeform text", false],
            'reference only' => [$paragraph, false],
            'heading only' => [$heading, false],
            'empty' => ['', false],
            'whitespace only' => ["\n\n  \n", false],
            'encoded urn' => [self::attribution(self::URL . rawurlencode(self::URN) . '/'), true],
            'single-quoted href' => [
                '<!-- wp:paragraph --><p><a href=\'' . $url . '\'>Originally posted on LinkedIn</a></p><!-- /wp:paragraph -->',
                true,
            ],
            'missing href' => [
                \pmir_paragraph_block('<em>Originally posted on LinkedIn</em>'),
                false,
            ],
            'different href' => [self::attribution(self::URL . 'urn:li:share:9999/'), false],
            'different text' => [self::attribution($url, 'Source'), false],
            'extra text around link' => [self::attribution($url, 'See Originally posted on LinkedIn'), false],
            'non-paragraph attribution' => [
                \pmir_serialize_block('heading', [], '<h2><a href="' . $url . '">Originally posted on LinkedIn</a></h2>'),
                false,
            ],
        ];
    }

    public function testContentWithoutAttributionDoesNotMatchAnotherUrn(): void
    {
        $content = self::attribution(self::URL . 'urn:li:share:9999/');
        $this->assertFalse(\pmir_content_has_attribution($content, self::URL, self::URN));
    }

    public function testJobResolverUsesStoredLinksAndCleansTheRest(): void
    {
        $resolver = \pmir_job_resolver([
            'https://lnkd.in/hit' => ['https://example.org/hit', 'Hit label'],
        ]);
        $this->assertSame(['https://example.org/hit', 'Hit label'], $resolver('https://lnkd.in/hit'));
        $this->assertSame(
            ['https://example.org/miss?a=1', 'https://example.org/miss?utm_source=li&a=1'],
            $resolver('https://example.org/miss?utm_source=li&a=1'),
        );
        $this->assertSame(
            ['https://www.example.org/path', 'www.example.org/path'],
            $resolver('www.example.org/path'),
        );
        $empty = \pmir_job_resolver([]);
        $this->assertSame(['https://example.org/x', 'https://example.org/x'], $empty('https://example.org/x'));
    }

    public function testDecodesAStoredJobPayload(): void
    {
        $payload = json_encode([
            'id' => self::URN,
            'author' => self::ORGANIZATION,
            'visibility' => 'PUBLIC',
            'lifecycleState' => 'PUBLISHED',
            'publishedAt' => 1669550430000,
            'commentary' => 'Synthetic post',
        ]);
        $this->assertIsString($payload);
        $this->assertSame(json_decode($payload, true), \pmir_decode_job_payload($payload));
        $this->assertSame(['a' => 1], \pmir_decode_job_payload('{"a":1}'));
    }

    #[DataProvider('invalidJobPayloadProvider')]
    public function testRejectsInvalidStoredJobPayloads(mixed $payload, string $message): void
    {
        $this->expectException(PmirPermanentImportException::class);
        $this->expectExceptionMessage($message);
        \pmir_decode_job_payload($payload);
    }

    public static function invalidJobPayloadProvider(): array
    {
        return [
            'broken json' => ['{', 'stored payload is not valid JSON: Syntax error'],
            'empty string' => ['', 'stored payload is not valid JSON: Syntax error'],
            'null' => [null, 'stored payload is not valid JSON: Syntax error'],
            'json null' => ['null', 'stored LinkedIn post payload is empty'],
        ];
    }
}
