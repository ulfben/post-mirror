<?php

namespace PostMirror\Tests\Fast;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase
{
    private const ORGANIZATION = 'urn:li:organization:123456';

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function raw(array $extra = []): array
    {
        return array_merge([
            'id' => 'urn:li:share:1001',
            'author' => self::ORGANIZATION,
            'visibility' => 'PUBLIC',
            'lifecycleState' => 'PUBLISHED',
            'publishedAt' => 1669550430000,
            'commentary' => 'Synthetic post',
        ], $extra);
    }

    public function testParsesAPublicPublishedOrganizationPost(): void
    {
        $raw = self::raw(['content' => ['media' => ['id' => 'urn:li:image:Photo_1', 'altText' => 'A photo']]]);
        $this->assertSame([
            'urn' => 'urn:li:share:1001',
            'commentary' => 'Synthetic post',
            'published_ms' => 1669550430000,
            'is_reshare' => false,
            'images' => [['urn' => 'urn:li:image:Photo_1', 'alt' => 'A photo']],
        ], \pmir_parse_post($raw, self::ORGANIZATION));
    }

    public function testAcceptsUgcPostUrns(): void
    {
        $parsed = \pmir_parse_post(self::raw(['id' => 'urn:li:ugcPost:99']), self::ORGANIZATION);
        $this->assertSame('urn:li:ugcPost:99', $parsed['urn'] ?? null);
    }

    public function testAcceptsAFloatPublicationDate(): void
    {
        $parsed = \pmir_parse_post(self::raw(['publishedAt' => 1669550430000.5]), self::ORGANIZATION);
        $this->assertSame(1669550430000.5, $parsed['published_ms'] ?? null);
    }

    #[DataProvider('publishedBoundaryProvider')]
    public function testAcceptsPublicationDatesAtTheSupportedBoundaries(int|float $published, bool $accepted): void
    {
        try {
            $parsed = \pmir_parse_post(self::raw(['publishedAt' => $published]), self::ORGANIZATION);
            $this->assertTrue($accepted, 'Publication date was accepted unexpectedly');
            $this->assertSame($published, $parsed['published_ms'] ?? null);
        } catch (InvalidArgumentException $exception) {
            $this->assertFalse($accepted, $exception->getMessage());
            $this->assertSame('Invalid LinkedIn publication date', $exception->getMessage());
        }
    }

    public static function publishedBoundaryProvider(): array
    {
        return [
            'zero' => [0, true],
            'earliest accepted' => [-62135596800000, true],
            'one millisecond before earliest' => [-62135596800001, false],
            'latest accepted' => [253402300799000, true],
            'one millisecond after latest' => [253402300800000, false],
            'float earliest accepted' => [-62135596800000.0, true],
            'float after latest' => [253402300800000.0, false],
        ];
    }

    #[DataProvider('invalidPublishedProvider')]
    public function testRejectsMissingOrInvalidPublicationDates(mixed $published, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        \pmir_parse_post(self::raw(['publishedAt' => $published]), self::ORGANIZATION);
    }

    public static function invalidPublishedProvider(): array
    {
        $missing = 'LinkedIn post is missing its publication date';
        $invalid = 'Invalid LinkedIn publication date';
        return [
            'missing' => [null, $missing],
            'missing key' => [false, $missing],
            'string' => ['1669550430000', $missing],
            'array' => [[1000], $missing],
            'nan' => [NAN, $missing],
            'infinity' => [INF, $missing],
            'negative infinity' => [-INF, $missing],
        ];
    }

    public function testMissingPublishedAtKeyIsRejected(): void
    {
        $raw = self::raw();
        unset($raw['publishedAt']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('LinkedIn post is missing its publication date');
        \pmir_parse_post($raw, self::ORGANIZATION);
    }

    #[DataProvider('ineligibleProvider')]
    public function testReturnsNullForOtherAuthorsVisibilityOrLifecycle(array $changes): void
    {
        $this->assertNull(\pmir_parse_post(self::raw($changes), self::ORGANIZATION));
    }

    public static function ineligibleProvider(): array
    {
        return [
            'other author' => [['author' => 'urn:li:organization:999']],
            'missing author' => [['author' => null]],
            'private visibility' => [['visibility' => 'PRIVATE']],
            'missing visibility' => [['visibility' => null]],
            'draft lifecycle' => [['lifecycleState' => 'DRAFT']],
            'missing lifecycle' => [['lifecycleState' => null]],
        ];
    }

    #[DataProvider('invalidPostProvider')]
    public function testRejectsPayloadsThatCannotBeParsed(mixed $raw, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        \pmir_parse_post($raw, self::ORGANIZATION);
    }

    public static function invalidPostProvider(): array
    {
        $urn = 'Invalid LinkedIn post URN';
        $date = 'LinkedIn post is missing its publication date';
        $commentary = 'LinkedIn commentary must be text';
        $content = 'Invalid LinkedIn content metadata';
        $multi = 'Invalid LinkedIn multi-image metadata';
        $list = 'LinkedIn image list must be an array';
        $item = 'Invalid LinkedIn media item';
        $alt = 'Image alternative text must be text';
        return [
            'null payload' => [null, 'LinkedIn post must be an object'],
            'string payload' => ['post', 'LinkedIn post must be an object'],
            'integer payload' => [42, 'LinkedIn post must be an object'],
            'empty payload' => [[], 'Invalid LinkedIn post URN'],
            'missing id' => [self::raw(['id' => null]), $urn],
            'id not a string' => [self::raw(['id' => 1001]), $urn],
            'wrong urn type' => [self::raw(['id' => 'urn:li:image:abc']), $urn],
            'urn with trailing text' => [self::raw(['id' => 'urn:li:share:1001x']), $urn],
            'urn with suffix' => [self::raw(['id' => 'urn:li:share:1001/']), $urn],
            'commentary null' => [self::raw(['commentary' => null]), $commentary],
            'commentary integer' => [self::raw(['commentary' => 5]), $commentary],
            'commentary list' => [self::raw(['commentary' => ['text']]), $commentary],
            'content true' => [self::raw(['content' => true]), $content],
            'content list' => [self::raw(['content' => ['media']]), $content],
            'multi-image string' => [self::raw(['content' => ['multiImage' => 'x']]), $multi],
            'multi-image list' => [self::raw(['content' => ['multiImage' => [1]]]), $multi],
            'images string' => [self::raw(['content' => ['multiImage' => ['images' => 'x']]]), $list],
            'images object map' => [self::raw(['content' => ['multiImage' => ['images' => ['a' => []]]]]), $list],
            'media item string' => [self::raw(['content' => ['media' => 'x']]), $item],
            'media item list' => [self::raw(['content' => ['media' => ['id']]]), $item],
            'multi image item list' => [self::raw(['content' => ['multiImage' => ['images' => [['id']]]]]), $item],
            'alt text integer' => [self::raw(['content' => ['media' => ['id' => 'urn:li:image:A', 'altText' => 5]]]), $alt],
            'alt text boolean' => [self::raw(['content' => ['media' => ['id' => 'urn:li:image:A', 'altText' => true]]]), $alt],
            'alt text list' => [self::raw(['content' => ['media' => ['id' => 'urn:li:image:A', 'altText' => ['x']]]]), $alt],
        ];
    }

    public function testMissingCommentaryMeansEmptyText(): void
    {
        $raw = self::raw();
        unset($raw['commentary']);
        $parsed = \pmir_parse_post($raw, self::ORGANIZATION);
        $this->assertSame('', $parsed['commentary'] ?? null);
    }

    #[DataProvider('contentProvider')]
    public function testExtractsImagesFromContent(mixed $content, array $expected): void
    {
        $parsed = \pmir_parse_post(self::raw(['content' => $content]), self::ORGANIZATION);
        $this->assertSame($expected, $parsed['images'] ?? null);
    }

    public static function contentProvider(): array
    {
        $image = ['id' => 'urn:li:image:A', 'altText' => 'Alt'];
        return [
            'missing content' => [null, []],
            'null content' => [null, []],
            'false content' => [false, []],
            'empty string content' => ['', []],
            'zero string content' => ['0', []],
            'zero content' => [0, []],
            'empty array content' => [[], []],
            'media null' => [['media' => null], []],
            'media image' => [['media' => $image], [['urn' => 'urn:li:image:A', 'alt' => 'Alt']]],
            'multiImage null' => [['multiImage' => null], []],
            'multiImage empty' => [['multiImage' => []], []],
            'multiImage images null' => [['multiImage' => ['images' => null]], []],
            'multiImage images empty' => [['multiImage' => ['images' => []], ['media' => $image]], []],
            'multiImage takes precedence' => [
                [
                    'media' => ['id' => 'urn:li:image:Single'],
                    'multiImage' => ['images' => [
                        ['id' => 'urn:li:image:A', 'altText' => 'First'],
                        ['id' => 'urn:li:image:B', 'altText' => 'Second'],
                    ]],
                ],
                [['urn' => 'urn:li:image:A', 'alt' => 'First'], ['urn' => 'urn:li:image:B', 'alt' => 'Second']],
            ],
            'null item skipped' => [['multiImage' => ['images' => [null, $image]]], [['urn' => 'urn:li:image:A', 'alt' => 'Alt']]],
            'invalid image id skipped' => [['multiImage' => ['images' => [['id' => 'urn:li:image:'], $image]]], [['urn' => 'urn:li:image:A', 'alt' => 'Alt']]],
            'non-string image id skipped' => [['multiImage' => ['images' => [['id' => 5]]]], []],
            'image without id skipped' => [['multiImage' => ['images' => [['altText' => 'No id']]]], []],
            'falsy alt texts become empty' => [
                ['multiImage' => ['images' => [
                    ['id' => 'urn:li:image:A', 'altText' => null],
                    ['id' => 'urn:li:image:B', 'altText' => false],
                    ['id' => 'urn:li:image:C', 'altText' => '0'],
                    ['id' => 'urn:li:image:D', 'altText' => 0],
                    ['id' => 'urn:li:image:E', 'altText' => []],
                ]]],
                [
                    ['urn' => 'urn:li:image:A', 'alt' => ''],
                    ['urn' => 'urn:li:image:B', 'alt' => ''],
                    ['urn' => 'urn:li:image:C', 'alt' => ''],
                    ['urn' => 'urn:li:image:D', 'alt' => ''],
                    ['urn' => 'urn:li:image:E', 'alt' => ''],
                ],
            ],
            'alt missing is empty' => [['media' => ['id' => 'urn:li:image:A']], [['urn' => 'urn:li:image:A', 'alt' => '']]],
            'alt kept as written' => [['media' => ['id' => 'urn:li:image:A', 'altText' => '  A [photo] & caption  ']], [['urn' => 'urn:li:image:A', 'alt' => '  A [photo] & caption  ']]],
        ];
    }

    #[DataProvider('reshareProvider')]
    public function testDetectsReshares(mixed $context, bool $expected): void
    {
        $raw = self::raw(['reshareContext' => $context]);
        $parsed = \pmir_parse_post($raw, self::ORGANIZATION);
        $this->assertSame($expected, $parsed['is_reshare'] ?? null);
    }

    public static function reshareProvider(): array
    {
        return [
            'missing' => [null, false],
            'array' => [['parent' => 'urn:li:share:1'], true],
            'empty array' => [[], true],
            'string' => ['parent', true],
            'false' => [false, true],
        ];
    }

    public function testMissingReshareContextIsNotAReshare(): void
    {
        $raw = self::raw();
        unset($raw['reshareContext']);
        $parsed = \pmir_parse_post($raw, self::ORGANIZATION);
        $this->assertFalse($parsed['is_reshare'] ?? null);
    }

    #[DataProvider('skipReasonProvider')]
    public function testExplainsWhyAStoredPostIsSkipped(mixed $raw, string $expected): void
    {
        $this->assertSame($expected, \pmir_skip_reason($raw, self::ORGANIZATION));
    }

    public static function skipReasonProvider(): array
    {
        return [
            'null' => [null, 'stored LinkedIn post payload is empty'],
            'string' => ['post', 'stored LinkedIn post payload is empty'],
            'integer' => [5, 'stored LinkedIn post payload is empty'],
            'empty array' => [[], 'post author is no longer the configured organization'],
            'other author' => [['author' => 'urn:li:organization:9', 'visibility' => 'PUBLIC'], 'post author is no longer the configured organization'],
            'same author private' => [['author' => self::ORGANIZATION, 'visibility' => 'PRIVATE'], 'post is no longer public and published'],
            'same author public' => [['author' => self::ORGANIZATION, 'visibility' => 'PUBLIC', 'lifecycleState' => 'PUBLISHED'], 'post is no longer public and published'],
        ];
    }
}
