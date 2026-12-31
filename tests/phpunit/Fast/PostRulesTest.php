<?php

namespace PostMirror\Tests\Fast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PmirPermanentImportException;

final class PostRulesTest extends TestCase
{
    private const URN = 'urn:li:share:1001';
    private const ORGANIZATION = 'urn:li:organization:123456';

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
