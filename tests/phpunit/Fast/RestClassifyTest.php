<?php

namespace PostMirror\Tests\Fast;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class RestClassifyTest extends TestCase
{
    private const ORGANIZATION = 'urn:li:organization:123456';

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private static function raw(array $extra = []): array
    {
        return array_merge([
            'id' => 'urn:li:share:1001',
            'author' => self::ORGANIZATION,
            'visibility' => 'PUBLIC',
            'lifecycleState' => 'PUBLISHED',
            'publishedAt' => 1669550430000,
            'commentary' => 'Synthetic post',
            'content' => [],
        ], $extra);
    }

    private static function jsonRequest(string $body): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
        $request->set_header('content-type', 'application/json');
        $request->set_body($body);
        return $request;
    }

    #[DataProvider('statusTextProvider')]
    public function testPrintsAStatusValue(mixed $value, string $expected): void
    {
        $this->assertSame($expected, \pmir_status_text($value));
    }

    public static function statusTextProvider(): array
    {
        return [
            'string' => ['AVAILABLE', 'AVAILABLE'],
            'integer' => [429, '429'],
            'float' => [503.5, '503.5'],
            'null' => [null, 'null'],
            'true' => [true, 'true'],
            'false' => [false, 'false'],
            'list' => [[1, 2], '[1,2]'],
            'map' => [['a' => 1], '{"a":1}'],
            'object' => [(object) ['a' => 1], '{"a":1}'],
        ];
    }

    #[DataProvider('errorStatusProvider')]
    public function testReadsTheStatusFromAnErrorEntry(mixed $error, mixed $expected): void
    {
        $this->assertSame($expected, \pmir_error_status($error));
    }

    public static function errorStatusProvider(): array
    {
        return [
            'array status' => [['status' => 404], 404],
            'array string status' => [['status' => '503'], '503'],
            'array missing status' => [['message' => 'gone'], null],
            'array null status' => [['status' => null], null],
            'object' => [(object) ['status' => 404], null],
            'string' => ['404', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('statusCodeTextProvider')]
    public function testPrintsOnlyScalarStatusCodes(mixed $status, string $expected): void
    {
        $this->assertSame($expected, \pmir_status_code_text($status));
    }

    public static function statusCodeTextProvider(): array
    {
        return [
            'string' => ['404', '404'],
            'integer' => [500, '500'],
            'float' => [500.5, '500.5'],
            'null' => [null, ''],
            'true' => [true, ''],
            'array' => [['404'], ''],
            'object' => [(object) ['status' => 404], ''],
        ];
    }

    #[DataProvider('statusReasonProvider')]
    public function testBuildsTheRejectionReason(mixed $status, string $fallback, string $expected): void
    {
        $this->assertSame($expected, \pmir_status_reason($status, $fallback));
    }

    public static function statusReasonProvider(): array
    {
        return [
            'null uses fallback' => [null, 'Nothing came back', 'Nothing came back'],
            'integer' => [404, 'Nothing came back', 'LinkedIn reported status 404'],
            'string' => ['Page removed', 'Nothing came back', 'LinkedIn reported status Page removed'],
            'array' => [['status' => 404], 'Nothing came back', 'LinkedIn reported status {"status":404}'],
        ];
    }

    #[DataProvider('postResultMatchesProvider')]
    public function testRecognisesAResultForTheRequestedPost(string $urn, mixed $raw, bool $expected): void
    {
        $this->assertSame($expected, \pmir_post_result_matches($urn, $raw));
    }

    public static function postResultMatchesProvider(): array
    {
        $urn = 'urn:li:share:1001';
        return [
            'matching id' => [$urn, ['id' => $urn], true],
            'matching id with extra keys' => [$urn, ['id' => $urn, 'author' => 'x'], true],
            'empty array' => [$urn, [], false],
            'different id' => [$urn, ['id' => 'urn:li:share:2'], false],
            'missing id' => [$urn, ['author' => 'x'], false],
            'list' => [$urn, [$urn], false],
            'integer id' => [$urn, ['id' => 1001], false],
            'string raw' => [$urn, 'not an array', false],
            'null raw' => [$urn, null, false],
        ];
    }

    public function testFindsTheStatusAndErrorForOnePost(): void
    {
        $this->assertSame(
            [null, null],
            \pmir_rest_statuses_for_urn('urn:li:share:1', [], []),
        );
        $this->assertSame(
            [['status' => 404], 404],
            \pmir_rest_statuses_for_urn('urn:li:share:1', [], ['urn:li:share:1' => ['status' => 404]]),
        );
        $this->assertSame(
            [['status' => 404], 200],
            \pmir_rest_statuses_for_urn('urn:li:share:1', ['urn:li:share:1' => 200], ['urn:li:share:1' => ['status' => 404]]),
        );
        $this->assertSame(
            [null, '200'],
            \pmir_rest_statuses_for_urn('urn:li:share:1', ['urn:li:share:1' => '200'], []),
        );
        $this->assertSame(
            [null, null],
            \pmir_rest_statuses_for_urn('urn:li:share:1', ['urn:li:share:2' => 200], []),
        );
    }

    /**
     * @param list<\PmirPostRecord> $records
     * @return list<array{id: string, reason: string}>
     */
    private static function records(array $records): array
    {
        return array_map(static fn(\PmirPostRecord $record): array => ['id' => $record->id, 'reason' => $record->reason], $records);
    }

    public function testClassifiesOneReturnedPost(): void
    {
        $result = \pmir_classify_post_result('urn:li:share:1001', self::raw(), [], [], self::ORGANIZATION);
        $this->assertSame('urn:li:share:1001', $result->urn);
        $this->assertSame('post', $result->kind);
        $this->assertSame(self::raw(), $result->raw);
        $this->assertEquals(
            new \PmirParsedPost('urn:li:share:1001', 'Synthetic post', 1669550430000, false, []),
            $result->parsed,
        );
        $this->assertSame(
            'post',
            \pmir_classify_post_result('urn:li:share:1001', self::raw(), ['urn:li:share:1001' => '200'], [], self::ORGANIZATION)->kind,
        );
    }

    #[DataProvider('rejectedClassificationProvider')]
    public function testClassifiesRejectedPostResults(
        string $urn,
        mixed $raw,
        array $statuses,
        array $errors,
        string $reason,
        string $statusCode,
    ): void {
        $result = \pmir_classify_post_result($urn, $raw, $statuses, $errors, self::ORGANIZATION);
        $this->assertSame('rejected', $result->kind);
        $this->assertSame($reason, $result->reason);
        $this->assertSame($statusCode, $result->status_code());
    }

    public static function rejectedClassificationProvider(): array
    {
        $urn = 'urn:li:share:1001';
        return [
            '404 status' => [$urn, self::raw(), [$urn => 404], [], 'LinkedIn reported status 404', '404'],
            '500 error entry' => [$urn, self::raw(), [], [$urn => ['status' => 500]], 'LinkedIn reported status 500', '500'],
            'error with 200 status is still rejected' => [$urn, self::raw(), [$urn => 200], [$urn => ['status' => 404]], 'LinkedIn reported status 200', '200'],
            'error without status' => [$urn, self::raw(), [], [$urn => []], 'LinkedIn lookup failed', ''],
            'non-200 scalar status' => [$urn, self::raw(), [$urn => '429'], [], 'LinkedIn reported status 429', '429'],
            'key mismatch' => [$urn, self::raw(['id' => 'urn:li:share:2']), [], [], 'LinkedIn result key does not match post ID', ''],
            'non-array raw' => [$urn, 'not an array', [], [], 'LinkedIn result key does not match post ID', ''],
            'invalid urn' => ['not-a-urn', self::raw(['id' => 'not-a-urn']), [], [], 'Invalid LinkedIn post URN', ''],
            'missing date' => [$urn, self::raw(['publishedAt' => null]), [], [], 'LinkedIn post is missing its publication date', ''],
            'invalid date' => [$urn, self::raw(['publishedAt' => 253402300800000]), [], [], 'Invalid LinkedIn publication date', ''],
            'non-text commentary' => [$urn, self::raw(['commentary' => 42]), [], [], 'LinkedIn commentary must be text', ''],
            'invalid content' => [$urn, self::raw(['content' => ['a', 'b']]), [], [], 'Invalid LinkedIn content metadata', ''],
            'invalid media item' => [$urn, self::raw(['content' => ['media' => 'bad']]), [], [], 'Invalid LinkedIn media item', ''],
            'invalid alt text' => [
                $urn,
                self::raw(['content' => ['media' => ['id' => 'urn:li:image:Photo_1', 'altText' => ['bad']]]]),
                [],
                [],
                'Image alternative text must be text',
                '',
            ],
        ];
    }

    #[DataProvider('skippedClassificationProvider')]
    public function testClassifiesIneligiblePostsAsSkipped(array $raw, string $reason): void
    {
        $result = \pmir_classify_post_result('urn:li:share:1001', $raw, [], [], self::ORGANIZATION);
        $this->assertSame('skipped', $result->kind);
        $this->assertSame($reason, $result->reason);
    }

    public static function skippedClassificationProvider(): array
    {
        return [
            'other author' => [self::raw(['author' => 'urn:li:organization:9']), 'post author is no longer the configured organization'],
            'private' => [self::raw(['visibility' => 'PRIVATE']), 'post is no longer public and published'],
            'draft lifecycle' => [self::raw(['lifecycleState' => 'DRAFT']), 'post is no longer public and published'],
        ];
    }

    public function testAnswersQuestionsAboutAClassifiedResult(): void
    {
        $missing = new \PmirPostResult('urn:li:share:1', 'rejected', 'LinkedIn reported status 404', 404);
        $this->assertTrue($missing->is_not_found());
        $this->assertFalse($missing->is_transient());

        $temporary = new \PmirPostResult('urn:li:share:2', 'rejected', 'LinkedIn reported status 503', 503);
        $this->assertFalse($temporary->is_not_found());
        $this->assertTrue($temporary->is_transient());

        $malformed = new \PmirPostResult('not-a-post', 'rejected', 'LinkedIn reported status 503', 503);
        $this->assertFalse($malformed->is_transient());

        $image = new \PmirPostResult('urn:li:image:1', 'rejected', 'LinkedIn reported status 503', 503);
        $this->assertFalse($image->is_transient());

        $post = new \PmirPostResult('urn:li:share:3', 'post', '', 200, self::raw());
        $this->assertFalse($post->is_not_found());
        $this->assertFalse($post->is_transient());
    }

    public function testClassifiesReturnedResultsIntoPostsSkippedAndRejected(): void
    {
        $results = [
            'urn:li:share:1001' => self::raw(),
            'urn:li:share:1002' => self::raw(['id' => 'urn:li:share:1002', 'visibility' => 'PRIVATE']),
            'urn:li:share:1003' => self::raw(['id' => 'urn:li:share:1003', 'author' => 'urn:li:organization:9']),
            'urn:li:share:1004' => self::raw(['id' => 'urn:li:share:1005']),
            'urn:li:share:1006' => self::raw(['id' => 'urn:li:share:1006']),
        ];
        $classified = \pmir_classify_results(
            $results,
            ['urn:li:share:1006' => 404],
            [],
            null,
            self::ORGANIZATION,
        );
        $this->assertCount(1, $classified['posts']);
        $this->assertSame('urn:li:share:1001', $classified['posts'][0]['urn']);
        $this->assertSame([
            ['id' => 'urn:li:share:1002', 'reason' => 'post is no longer public and published'],
            ['id' => 'urn:li:share:1003', 'reason' => 'post author is no longer the configured organization'],
        ], self::records($classified['skipped']));
        $this->assertSame([
            ['id' => 'urn:li:share:1004', 'reason' => 'LinkedIn result key does not match post ID'],
            ['id' => 'urn:li:share:1006', 'reason' => 'LinkedIn reported status 404'],
        ], self::records($classified['rejected']));
        $this->assertSame(['urn:li:share:1006'], $classified['not_found']);
    }

    public function testRejectsReturnedPostsThatWereNotRequested(): void
    {
        $returned = \pmir_classify_results(
            [
                'urn:li:share:1001' => self::raw(),
                'urn:li:share:1002' => self::raw(['id' => 'urn:li:share:1002']),
            ],
            ['urn:li:share:1002' => 404],
            [],
            ['urn:li:share:1001'],
            self::ORGANIZATION,
        );
        $this->assertCount(1, $returned['posts']);
        $this->assertSame([
            ['id' => 'urn:li:share:1002', 'reason' => 'LinkedIn returned an unrequested post'],
        ], self::records($returned['rejected']));
        $this->assertSame([], $returned['not_found']);
        $this->assertSame([], $returned['transient']);
    }

    public function testKeepsARequestedPostThatComesAfterAnUnrequestedOne(): void
    {
        $raw = self::raw();
        $returned = \pmir_classify_results(
            ['urn:li:share:1002' => self::raw(['id' => 'urn:li:share:1002']), 'urn:li:share:1001' => $raw],
            [],
            [],
            ['urn:li:share:1001'],
            self::ORGANIZATION,
        );
        $this->assertSame(['urn:li:share:1001'], array_column($returned['posts'], 'urn'));
        $this->assertSame($raw, $returned['posts'][0]['raw']);
        $this->assertSame('Synthetic post', $returned['posts'][0]['parsed']->commentary);
    }

    public function testAsksForAtMostTwentyImagesAtATime(): void
    {
        $urns = array_map(static fn(int $number): string => 'urn:li:image:Photo_' . $number, range(1, 21));
        $batches = \pmir_image_batches($urns);
        $this->assertCount(2, $batches);
        $this->assertSame(20, substr_count($batches[0]['ids_query'], 'Photo_'));
        $this->assertSame('List(urn%3Ali%3Aimage%3APhoto_21)', $batches[1]['ids_query']);
    }

    public function testRejectsMissingRequestedPostsAndUsesTheirStatuses(): void
    {
        $result = \pmir_classify_results(
            [
                'urn:li:share:1' => self::raw(['id' => 'urn:li:share:1']),
                'urn:li:share:2' => self::raw(['id' => 'urn:li:share:2']),
            ],
            ['urn:li:share:2' => 500, 'urn:li:share:3' => 404, 'urn:li:share:5' => '429'],
            ['urn:li:share:4' => []],
            ['urn:li:share:1', 'urn:li:share:2', 'urn:li:share:3', 'urn:li:share:4', 'urn:li:share:5', 6],
            self::ORGANIZATION,
        );
        $this->assertSame([
            ['id' => 'urn:li:share:2', 'reason' => 'LinkedIn reported status 500'],
            ['id' => 'urn:li:share:3', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:share:4', 'reason' => 'LinkedIn did not return this post'],
            ['id' => 'urn:li:share:5', 'reason' => 'LinkedIn reported status 429'],
            ['id' => '6', 'reason' => 'LinkedIn did not return this post'],
        ], self::records($result['rejected']));
        $this->assertSame(['urn:li:share:3'], $result['not_found']);
        $this->assertSame(['urn:li:share:2', 'urn:li:share:5'], $result['transient']);
    }

    #[DataProvider('invalidRequestedIdsProvider')]
    public function testRejectsInvalidRequestedIds(mixed $requested): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing requested LinkedIn post IDs');
        \pmir_classify_results([], [], [], [$requested], self::ORGANIZATION);
    }

    public static function invalidRequestedIdsProvider(): array
    {
        return [
            'null' => [null],
            'float' => [1.5],
            'boolean' => [true],
            'array' => [['urn:li:share:1']],
        ];
    }

    public function testRejectsErrorsForPostsThatWereNotSeen(): void
    {
        $result = \pmir_classify_results(
            ['urn:li:share:1' => self::raw(['id' => 'urn:li:share:1'])],
            [],
            [
                'urn:li:share:2' => ['status' => 404],
                'urn:li:share:3' => ['status' => 404],
                'urn:li:share:4' => [],
            ],
            null,
            self::ORGANIZATION,
        );
        $this->assertSame([
            ['id' => 'urn:li:share:2', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:share:3', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:share:4', 'reason' => 'LinkedIn lookup failed'],
        ], self::records($result['rejected']));
        $this->assertSame(['urn:li:share:2', 'urn:li:share:3'], $result['not_found']);
    }

    public function testCombinesReturnedMissingAndUnseenErrors(): void
    {
        $result = \pmir_classify_results(
            [
                'urn:li:share:1' => self::raw(['id' => 'urn:li:share:1']),
                'urn:li:share:2' => self::raw(['id' => 'urn:li:share:2']),
            ],
            ['urn:li:share:2' => 404, 'urn:li:share:3' => 500],
            ['urn:li:share:2' => ['status' => 404], 'urn:li:share:5' => ['status' => 500], 'urn:li:share:6' => ['status' => 404]],
            ['urn:li:share:1', 'urn:li:share:2', 'urn:li:share:3', 'urn:li:share:4'],
            self::ORGANIZATION,
        );
        $this->assertSame(['urn:li:share:1'], array_column($result['posts'], 'urn'));
        $this->assertSame([
            ['id' => 'urn:li:share:2', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:share:3', 'reason' => 'LinkedIn reported status 500'],
            ['id' => 'urn:li:share:4', 'reason' => 'LinkedIn did not return this post'],
            ['id' => 'urn:li:share:5', 'reason' => 'LinkedIn reported status 500'],
            ['id' => 'urn:li:share:6', 'reason' => 'LinkedIn reported status 404'],
        ], self::records($result['rejected']));
        $this->assertSame(['urn:li:share:2', 'urn:li:share:6'], $result['not_found']);
        $without_requested = \pmir_classify_results(
            ['urn:li:share:1' => self::raw(['id' => 'urn:li:share:1'])],
            [],
            [],
            null,
            self::ORGANIZATION,
        );
        $this->assertCount(1, $without_requested['posts']);
    }

    #[DataProvider('imageResultProvider')]
    public function testClassifiesOneImageResult(string $urn, mixed $image, \PmirImageAnswer $expected): void
    {
        $this->assertEquals($expected, \pmir_classify_image_result($urn, $image, 1000000));
    }

    public static function imageResultProvider(): array
    {
        $urn = 'urn:li:image:Photo_1';
        $url = 'https://media.licdn.com/a.jpg';
        $expires = (1000000 + 600) * 1000;
        return [
            'valid update' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => $expires, 'altText' => 'A photo'],
                new \PmirImageAnswer('update', url: $url, expires: 1000600, alt: 'A photo'),
            ],
            'missing alt' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => $expires],
                new \PmirImageAnswer('update', url: $url, expires: 1000600),
            ],
            'non-string alt' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => $expires, 'altText' => ['bad']],
                new \PmirImageAnswer('update', url: $url, expires: 1000600),
            ],
            'null expiry uses default' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => null],
                new \PmirImageAnswer('update', url: $url, expires: 1000600),
            ],
            'invalid urn' => ['urn:li:share:1', ['id' => $urn], new \PmirImageAnswer('invalid')],
            'non-array image' => [$urn, 'bad', new \PmirImageAnswer('invalid')],
            'empty image' => [$urn, [], new \PmirImageAnswer('invalid')],
            'list image' => [$urn, ['x'], new \PmirImageAnswer('invalid')],
            'id mismatch' => [$urn, ['id' => 'urn:li:image:Other'], new \PmirImageAnswer('invalid')],
            'missing status' => [
                $urn,
                ['id' => $urn],
                new \PmirImageAnswer('unavailable_status', reason: 'LinkedIn reported status UNKNOWN'),
            ],
            '503 status' => [
                $urn,
                ['id' => $urn, 'status' => 503],
                new \PmirImageAnswer('unavailable_status', status: 503, reason: 'LinkedIn reported status 503'),
            ],
            'string status' => [
                $urn,
                ['id' => $urn, 'status' => 'PENDING'],
                new \PmirImageAnswer('unavailable_status', status: 'PENDING', reason: 'LinkedIn reported status PENDING'),
            ],
            'http url' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => 'http://media.licdn.com/a.jpg', 'downloadUrlExpiresAt' => $expires],
                new \PmirImageAnswer('invalid_url'),
            ],
            'non-cdn url' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => 'https://example.org/a.jpg', 'downloadUrlExpiresAt' => $expires],
                new \PmirImageAnswer('invalid_url'),
            ],
            'missing url' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrlExpiresAt' => $expires],
                new \PmirImageAnswer('invalid_url'),
            ],
            'expired url' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => 1000000000],
                new \PmirImageAnswer('invalid_url'),
            ],
            'string expiry' => [
                $urn,
                ['id' => $urn, 'status' => 'AVAILABLE', 'downloadUrl' => $url, 'downloadUrlExpiresAt' => (string) $expires],
                new \PmirImageAnswer('invalid_url'),
            ],
        ];
    }

    public function testCollectsImageResultsIntoUpdatesUnavailableTransientAndRejected(): void
    {
        $expires = (1000000 + 600) * 1000;
        $result = \pmir_collect_image_results([
            'urn:li:image:A' => [
                'id' => 'urn:li:image:A',
                'status' => 'AVAILABLE',
                'downloadUrl' => 'https://media.licdn.com/a.jpg',
                'downloadUrlExpiresAt' => $expires,
                'altText' => 'Alt',
            ],
            'urn:li:image:B' => ['id' => 'urn:li:image:B', 'status' => 503],
            'urn:li:image:C' => ['id' => 'urn:li:image:C', 'status' => 429],
            'urn:li:image:D' => ['id' => 'urn:li:image:D'],
            'urn:li:image:E' => ['id' => 'urn:li:image:E', 'status' => 404],
            'urn:li:image:F' => [
                'id' => 'urn:li:image:F',
                'status' => 'AVAILABLE',
                'downloadUrl' => 'https://example.org/f.jpg',
                'downloadUrlExpiresAt' => $expires,
            ],
            'urn:li:image:G' => ['id' => 'urn:li:image:Other'],
            'urn:li:share:1' => ['id' => 'urn:li:share:1'],
        ], 1000000);
        $this->assertSame([
            ['urn' => 'urn:li:image:A', 'url' => 'https://media.licdn.com/a.jpg', 'expires' => 1000600, 'alt' => 'Alt'],
        ], $result['updates']);
        $this->assertSame([
            ['urn:li:image:E', 404],
            ['urn:li:image:F', null],
        ], $result['unavailable']);
        $this->assertSame([
            ['urn:li:image:B', 503],
            ['urn:li:image:C', 429],
            ['urn:li:image:D', null],
        ], $result['transient']);
        $this->assertSame([
            ['id' => 'urn:li:image:B', 'reason' => 'LinkedIn reported status 503'],
            ['id' => 'urn:li:image:C', 'reason' => 'LinkedIn reported status 429'],
            ['id' => 'urn:li:image:D', 'reason' => 'LinkedIn reported status UNKNOWN'],
            ['id' => 'urn:li:image:E', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:image:F', 'reason' => 'Image download URL is invalid or expired'],
            ['id' => 'urn:li:image:G', 'reason' => 'Image result is invalid'],
            ['id' => 'urn:li:share:1', 'reason' => 'Image result is invalid'],
        ], self::records($result['rejected']));
        $this->assertSame(5, $result['unavailable_count']);
        $this->assertSame(
            [
                'urn:li:image:A' => true,
                'urn:li:image:B' => true,
                'urn:li:image:C' => true,
                'urn:li:image:D' => true,
                'urn:li:image:E' => true,
                'urn:li:image:F' => true,
                'urn:li:image:G' => true,
                'urn:li:share:1' => true,
            ],
            $result['answered'],
        );
    }

    public function testCollectsImageErrorsForUnansweredImages(): void
    {
        $result = \pmir_collect_image_errors([
            'urn:li:image:A' => ['status' => 500],
            'urn:li:image:B' => ['status' => 500],
            'urn:li:image:C' => ['status' => 404],
            'urn:li:image:D' => [],
            'urn:li:image:E' => ['status' => 503],
            'urn:li:image:F' => null,
            'urn:li:share:1' => ['status' => 500],
            'urn:li:share:2' => [],
        ], ['urn:li:image:A' => true]);
        $this->assertSame([
            ['urn:li:image:C', 404],
        ], $result['unavailable']);
        $this->assertSame([
            ['urn:li:image:B', 500],
            ['urn:li:image:D', null],
            ['urn:li:image:E', 503],
            ['urn:li:image:F', null],
        ], $result['transient']);
        $this->assertSame([
            ['id' => 'urn:li:image:B', 'reason' => 'LinkedIn reported status 500'],
            ['id' => 'urn:li:image:C', 'reason' => 'LinkedIn reported status 404'],
            ['id' => 'urn:li:image:D', 'reason' => 'LinkedIn image lookup failed'],
            ['id' => 'urn:li:image:E', 'reason' => 'LinkedIn reported status 503'],
            ['id' => 'urn:li:image:F', 'reason' => 'LinkedIn image lookup failed'],
            ['id' => 'urn:li:share:1', 'reason' => 'LinkedIn reported status 500'],
            ['id' => 'urn:li:share:2', 'reason' => 'LinkedIn image lookup failed'],
        ], self::records($result['rejected']));
    }

    public function testReadsImageBatchInput(): void
    {
        $this->assertSame(
            ['errors' => [], 'results' => ['urn:li:image:A' => ['id' => 'urn:li:image:A']]],
            \pmir_images_input(self::jsonRequest('{"results":{"urn:li:image:A":{"id":"urn:li:image:A"}}}')),
        );
        $this->assertSame(
            ['errors' => ['urn:li:image:A' => ['status' => 500]], 'results' => []],
            \pmir_images_input(self::jsonRequest('{"results":{},"errors":{"urn:li:image:A":{"status":500}}}')),
        );
        $bad = \pmir_images_input(self::jsonRequest('{"results":{},"errors":"bad"}'));
        $this->assertTrue($bad instanceof WP_Error);
        $this->assertSame('Expected a LinkedIn image error map', $bad->get_error_message());
    }

    #[DataProvider('invalidImagesInputProvider')]
    public function testRejectsInvalidImageBatchInput(mixed $params): void
    {
        $result = \pmir_images_input(self::jsonRequest($params));
        $this->assertTrue($result instanceof WP_Error);
        $this->assertSame('Expected a LinkedIn batch images response with results', $result->get_error_message());
    }

    public static function invalidImagesInputProvider(): array
    {
        return [
            'null' => ['null'],
            'string' => ['"bad"'],
            'missing results' => ['{}'],
            'null results' => ['{"results":null}'],
            'string results' => ['{"results":"bad"}'],
            'list results' => ['{"results":[]}'],
        ];
    }

    public function testReadsPrepareBatchInput(): void
    {
        $this->assertSame(
            ['requested' => null, 'statuses' => [], 'errors' => [], 'results' => ['a' => []]],
            \pmir_prepare_input(self::jsonRequest('{"results":{"a":[]}}')),
        );
        $this->assertSame(
            [
                'requested' => ['urn:li:share:1'],
                'statuses' => ['urn:li:share:1' => 200],
                'errors' => ['urn:li:share:2' => ['status' => 404]],
                'results' => ['urn:li:share:1' => []],
            ],
            \pmir_prepare_input(self::jsonRequest('{"requested_ids":["urn:li:share:1"],"response":{"results":{"urn:li:share:1":[]},"statuses":{"urn:li:share:1":200},"errors":{"urn:li:share:2":{"status":404}}}}')),
        );
        $this->assertSame(
            ['requested' => ['urn:li:share:1'], 'statuses' => [], 'errors' => [], 'results' => []],
            \pmir_prepare_input(self::jsonRequest('{"requested_ids":["urn:li:share:1"],"response":{"results":{}}}')),
        );
    }

    #[DataProvider('invalidPrepareInputProvider')]
    public function testRejectsInvalidPrepareBatchInput(mixed $params, string $message): void
    {
        $result = \pmir_prepare_input(self::jsonRequest($params));
        $this->assertTrue($result instanceof WP_Error);
        $this->assertSame($message, $result->get_error_message());
    }

    public static function invalidPrepareInputProvider(): array
    {
        $expected = 'Expected a LinkedIn batch posts response with results';
        return [
            'null' => ['null', $expected],
            'string' => ['"bad"', $expected],
            'missing results' => ['{}', $expected],
            'non-object results' => ['{"results":"bad"}', $expected],
            'list results' => ['{"results":[]}', $expected],
            'response not object' => ['{"response":"bad","requested_ids":[]}', $expected],
            'missing requested ids' => ['{"response":{"results":{}}}', 'Missing requested LinkedIn post IDs'],
            'non-array requested ids' => ['{"response":{"results":{}},"requested_ids":"bad"}', 'Missing requested LinkedIn post IDs'],
        ];
    }

    #[DataProvider('optionalJsonMapObjectProvider')]
    public function testValidatesOptionalJsonMapsAsObjects(stdClass $object, string $name, bool $expected): void
    {
        $this->assertSame($expected, \pmir_valid_optional_json_map($object, $name));
    }

    public static function optionalJsonMapObjectProvider(): array
    {
        return [
            'missing' => [(object) ['results' => (object) []], 'errors', true],
            'null' => [(object) ['errors' => null], 'errors', true],
            'false' => [(object) ['errors' => false], 'errors', true],
            'zero' => [(object) ['errors' => 0], 'errors', true],
            'zero float' => [(object) ['errors' => 0.0], 'errors', true],
            'empty string' => [(object) ['errors' => ''], 'errors', true],
            'empty array' => [(object) ['errors' => []], 'errors', true],
            'object' => [(object) ['errors' => (object) ['a' => 1]], 'errors', true],
            'non-empty array' => [(object) ['errors' => [1]], 'errors', false],
            'string' => [(object) ['errors' => 'bad'], 'errors', false],
            'true' => [(object) ['errors' => true], 'errors', false],
            'integer' => [(object) ['errors' => 1], 'errors', false],
        ];
    }

    #[DataProvider('requestedIdsValidProvider')]
    public function testValidatesRequestedPostIds(mixed $requested, bool $expected): void
    {
        $this->assertSame($expected, \pmir_requested_ids_valid($requested));
    }

    public static function requestedIdsValidProvider(): array
    {
        return [
            'list of strings' => [['urn:li:share:1', 'urn:li:share:2'], true],
            'empty list' => [[], true],
            'non-list' => [['a' => 'urn:li:share:1'], false],
            'integer item' => [[1], false],
            'null item' => [[null], false],
            'array item' => [[[]], false],
            'string' => ['urn:li:share:1', false],
            'null' => [null, false],
        ];
    }

    public function testBatchesRequestIdsInGroupsOfTwenty(): void
    {
        $this->assertSame([], \pmir_request_batches([]));
        $one = \pmir_request_batches(['urn:li:share:1']);
        $this->assertSame([[
            'ids_query' => 'List(urn%3Ali%3Ashare%3A1)',
            'ids' => ['urn:li:share:1'],
        ]], $one);
        $twenty = range(1, 20);
        $this->assertCount(1, \pmir_request_batches($twenty));
        $twenty_one = \pmir_request_batches(range(1, 21));
        $this->assertCount(2, $twenty_one);
        $this->assertCount(20, $twenty_one[0]['ids']);
        $this->assertSame(['21'], $twenty_one[1]['ids']);
        $this->assertSame('List(1,2,3)', \pmir_request_batches([1, 2, 3])[0]['ids_query']);
        $this->assertSame([], array_keys(\pmir_image_batches([])));
        $image = \pmir_image_batches(['urn:li:image:A', 'urn:li:image:B']);
        $this->assertSame([['ids_query' => 'List(urn%3Ali%3Aimage%3AA,urn%3Ali%3Aimage%3AB)']], $image);
    }

    public function testSortsTemporaryFailuresFromMissingPosts(): void
    {
        $urn = static fn(int $number): string => 'urn:li:share:' . $number;
        $classified = \pmir_classify_results(
            [$urn(1) => null, $urn(2) => null],
            [$urn(1) => 503, $urn(2) => 404, $urn(3) => 429, $urn(4) => 404],
            [$urn(5) => ['status' => 500], $urn(6) => ['status' => 404]],
            [$urn(1), $urn(2), $urn(3), $urn(4)],
            self::ORGANIZATION,
        );
        $this->assertSame([$urn(1), $urn(3), $urn(5)], $classified['transient']);
        $this->assertSame([$urn(2), $urn(4), $urn(6)], $classified['not_found']);
        $this->assertCount(6, $classified['rejected']);
    }

    #[DataProvider('validationResponseProvider')]
    public function testAnswersOnlyMalformedJsonOnMakesRoutes(mixed $response, string $route, bool $answered): void
    {
        $result = \pmir_rest_validation_response($response, [], new WP_REST_Request('POST', $route));
        if (!$answered) {
            $this->assertSame($response, $result);
            return;
        }
        $this->assertInstanceOf(WP_REST_Response::class, $result);
        $this->assertSame(400, $result->get_status());
        $this->assertSame(['error' => 'Invalid JSON payload'], $result->get_data());
    }

    public static function validationResponseProvider(): array
    {
        $malformed = new WP_Error('rest_invalid_json', 'Invalid JSON', ['status' => 400]);
        return [
            'prepare' => [$malformed, '/post-mirror/v1/prepare', true],
            'images' => [$malformed, '/post-mirror/v1/images', true],
            'uppercase prepare' => [$malformed, '/post-mirror/v1/PREPARE', true],
            'uppercase images' => [$malformed, '/post-mirror/v1/IMAGES', true],
            'another route' => [$malformed, '/wp/v2/posts', false],
            'another error' => [new WP_Error('other', 'Other'), '/post-mirror/v1/prepare', false],
            'not an error' => [['accepted' => 1], '/post-mirror/v1/prepare', false],
        ];
    }
}
