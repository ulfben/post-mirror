<?php

namespace PostMirror\Tests\Lab;

use PHPUnit\Framework\Attributes\DataProvider;

final class UploadsDirectoryTest extends LabTestCase
{
    /** @param array<string, mixed> $changes */
    #[DataProvider('uploadsProvider')]
    public function testReadsWhatOtherPluginsMakeOfTheUploadsDirectory(array $changes, ?string $expected): void
    {
        $filter = static fn(array $uploads): array => array_merge($uploads, ['basedir' => '/srv/uploads'], $changes);
        add_filter('upload_dir', $filter);
        try {
            $this->assertSame($expected, \pmir_uploads_directory());
        } finally {
            remove_filter('upload_dir', $filter);
        }
    }

    public static function uploadsProvider(): array
    {
        return [
            'no error' => [['error' => false], '/srv/uploads'],
            'empty error' => [['error' => ''], '/srv/uploads'],
            'an error' => [['error' => 'Unable to create directory'], null],
            'empty directory' => [['error' => false, 'basedir' => ''], null],
        ];
    }
}
