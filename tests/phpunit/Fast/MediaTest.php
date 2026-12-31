<?php

namespace PostMirror\Tests\Fast;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WP_Error;

final class MediaTest extends TestCase
{
    #[DataProvider('downloadUrlProvider')]
    public function testAcceptsOnlyHttpsLinkedInCdnDownloadAddresses(mixed $url, bool $expected): void
    {
        $this->assertSame($expected, \pmir_valid_download_url($url));
    }

    public static function downloadUrlProvider(): array
    {
        return [
            'licdn' => ['https://media.licdn.com/a.jpg', true],
            'licdn ei' => ['https://media.licdn-ei.com/a.jpg', true],
            'uppercase host' => ['https://MEDIA.LICDN.COM/a.jpg', true],
            'explicit 443' => ['https://media.licdn.com:443/a.jpg', true],
            'query' => ['https://media.licdn.com/a.jpg?x=1', true],
            'subdomain' => ['https://x.licdn.com/a.jpg', true],
            'apex refused' => ['https://licdn.com/a.jpg', false],
            'lookalike domain refused' => ['https://evil.licdn.com.evil/a.jpg', false],
            'suffix lookalike refused' => ['https://foo.notlicdn.com/a.jpg', false],
            'trailing dot refused' => ['https://media.licdn.com./a.jpg', false],
            'http refused' => ['http://media.licdn.com/a.jpg', false],
            'other port refused' => ['https://media.licdn.com:8443/a.jpg', false],
            'credentials refused' => ['https://u:p@media.licdn.com/a.jpg', false],
            'user refused' => ['https://u@media.licdn.com/a.jpg', false],
            'null' => [null, false],
            'integer' => [123, false],
            'array' => [['https://media.licdn.com/a.jpg'], false],
        ];
    }

    #[DataProvider('imageStatusTextProvider')]
    public function testPrintsTheImageStatus(mixed $status, string $expected): void
    {
        $this->assertSame($expected, \pmir_image_status_text($status));
    }

    public static function imageStatusTextProvider(): array
    {
        return [
            'null' => [null, 'UNKNOWN'],
            'false' => [false, 'UNKNOWN'],
            'empty string' => ['', 'UNKNOWN'],
            'zero' => [0, 'UNKNOWN'],
            'zero float' => [0.0, 'UNKNOWN'],
            'empty array' => [[], 'UNKNOWN'],
            'empty object' => [new stdClass(), 'UNKNOWN'],
            'true' => [true, '1'],
            'integer' => [429, '429'],
            'float' => [503.5, '503.5'],
            'string' => ['AVAILABLE', 'AVAILABLE'],
            'list' => [[1, 2], '[1,2]'],
            'map' => [['a' => 1], '{"a":1}'],
        ];
    }

    #[DataProvider('expiryProvider')]
    public function testConvertsImageExpiryToSeconds(mixed $value, ?int $expected): void
    {
        $now = 1000000;
        $this->assertSame($expected, \pmir_image_expiry($value, $now));
    }

    public static function expiryProvider(): array
    {
        $now = 1000000;
        return [
            'null uses default' => [null, $now + 600],
            'valid' => [($now + 600) * 1000, $now + 600],
            'minimum boundary rejected' => [($now + 30) * 1000, null],
            'above minimum accepted' => [($now + 31) * 1000, $now + 31],
            'maximum boundary accepted' => [($now + 365 * 86400) * 1000, $now + 365 * 86400],
            'above maximum rejected' => [($now + 365 * 86400 + 1) * 1000, null],
            'past' => [($now - 1000) * 1000, null],
            'zero' => [0, null],
            'string' => [(string) (($now + 600) * 1000), null],
            'boolean' => [true, null],
            'array' => [[($now + 600) * 1000], null],
            'infinity' => [INF, null],
            'nan' => [NAN, null],
            'float at integer limit' => [(float) PHP_INT_MAX, null],
            'valid float' => [(float) (($now + 600) * 1000), $now + 600],
        ];
    }

    #[DataProvider('transientStatusProvider')]
    public function testRecognisesTransientImageStatuses(mixed $status, bool $expected): void
    {
        $this->assertSame($expected, \pmir_transient_image_status($status));
    }

    public static function transientStatusProvider(): array
    {
        return [
            'null' => [null, true],
            '429' => [429, true],
            '500' => [500, true],
            '503' => [503, true],
            '599' => [599, true],
            '499' => [499, false],
            '600' => [600, false],
            '404' => [404, false],
            'zero' => [0, false],
            'numeric string' => ['503', true],
            'numeric float string' => ['503.0', true],
            'float' => [503.9, true],
            'non-numeric string' => ['temporarily unavailable', false],
            'boolean' => [true, false],
            'false' => [false, false],
            'array' => [[503], false],
            'infinity' => [INF, false],
            'nan' => [NAN, false],
        ];
    }

    #[DataProvider('postSlugProvider')]
    public function testBuildsTheDeterministicPostSlug(mixed $urn, string $expected): void
    {
        $this->assertSame($expected, \pmir_post_slug($urn));
    }

    public static function postSlugProvider(): array
    {
        return [
            'share' => ['urn:li:share:123', 'linkedin-share-123'],
            'ugc post' => ['urn:li:ugcPost:123', 'linkedin-ugcpost-123'],
            'uppercase' => ['urn:li:share:ABC_123', 'linkedin-share-abc_123'],
            'activity' => ['urn:li:activity:456', 'linkedin-activity-456'],
            'extra colon' => ['urn:li:share:1:2', 'linkedin-share-1-2'],
            'no prefix' => ['Other:Thing', 'other-thing'],
            'null' => [null, ''],
            'integer' => [123, '123'],
        ];
    }

    #[DataProvider('pendingSlugProvider')]
    public function testBuildsThePlaceholderSlugForUnfinishedDrafts(mixed $urn, string $expected): void
    {
        $this->assertSame($expected, \pmir_pending_slug($urn));
    }

    public static function pendingSlugProvider(): array
    {
        return [
            'share' => ['urn:li:share:1001', 'linkedin-mirror-pending-5b7ca0679f7c329bf47b'],
            'uppercase' => ['urn:li:share:ABC_123', 'linkedin-mirror-pending-6429208083f8b6e1d6f1'],
            'empty' => ['', 'linkedin-mirror-pending-e3b0c44298fc1c149afb'],
            'null' => [null, 'linkedin-mirror-pending-e3b0c44298fc1c149afb'],
        ];
    }

    public function testBuildsTheMediaLibraryTitle(): void
    {
        $this->assertSame(
            'linkedin-urn-li-share-1001-2-1855782efe6b',
            \pmir_media_title('urn:li:share:1001', 'urn:li:image:Photo_1', 2),
        );
        $this->assertSame(
            'linkedin-urn-li-share-1001-1-1855782efe6b',
            \pmir_media_title('urn:li:share:1001', 'urn:li:image:Photo_1', '1'),
        );
    }

    #[DataProvider('invalidMediaTitleProvider')]
    public function testRejectsInvalidMediaTitles(mixed $postUrn, mixed $imageUrn, mixed $position, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        \pmir_media_title($postUrn, $imageUrn, $position);
    }

    public static function invalidMediaTitleProvider(): array
    {
        return [
            'invalid post urn' => ['urn:li:organization:1', 'urn:li:image:Photo_1', 1, 'Invalid LinkedIn post URN'],
            'null post urn' => [null, 'urn:li:image:Photo_1', 1, 'Invalid LinkedIn post URN'],
            'invalid image urn' => ['urn:li:share:1001', 'urn:li:share:1', 1, 'Invalid LinkedIn image identity'],
            'null image urn' => ['urn:li:share:1001', null, 1, 'Invalid LinkedIn image identity'],
            'zero position' => ['urn:li:share:1001', 'urn:li:image:Photo_1', 0, 'Invalid LinkedIn image identity'],
            'negative position' => ['urn:li:share:1001', 'urn:li:image:Photo_1', -1, 'Invalid LinkedIn image identity'],
            'text position' => ['urn:li:share:1001', 'urn:li:image:Photo_1', 'first', 'Invalid LinkedIn image identity'],
            'null position' => ['urn:li:share:1001', 'urn:li:image:Photo_1', null, 'Invalid LinkedIn image identity'],
        ];
    }

    #[DataProvider('timeoutErrorProvider')]
    public function testRecognisesTimeoutErrors(string $message, bool $expected): void
    {
        $this->assertSame($expected, \pmir_is_timeout_error(new WP_Error('http_request_failed', $message)));
    }

    public static function timeoutErrorProvider(): array
    {
        return [
            'timed out' => ['cURL error 28: Operation timed out after 20000 milliseconds', true],
            'timeout word' => ['Request timeout while reading', true],
            'case insensitive' => ['CURL ERROR 28: TIMEOUT', true],
            'refused' => ['cURL error 7: Failed to connect', false],
            'dns' => ['Could not resolve host', false],
            'empty' => ['', false],
        ];
    }
}
