<?php

namespace PostMirror\Tests\Lab;

use InvalidArgumentException;

final class MediaLookupTest extends LabTestCase
{
    private const POST_URN = 'urn:li:share:990101';
    private const IMAGE_URN = 'urn:li:image:Photo_990101';

    public function testFindMediaReturnsAnAttachmentFoundByItsSourceMetadata(): void
    {
        $attachment = $this->createAttachment('Unrelated title', [
            '_linkedin_mirror_image_source' => self::IMAGE_URN,
            '_linkedin_mirror_post_source' => self::POST_URN,
        ]);
        $found = \pmir_find_media(self::POST_URN, self::IMAGE_URN, 1, 'Alternative text');
        $this->assertSame($attachment, $found['id']);
        $this->assertSame((string) wp_get_attachment_url($attachment), $found['url'] ?? null);
        $this->assertSame('Alternative text', get_post_meta($attachment, '_wp_attachment_image_alt', true));
        $this->assertSame($attachment, \pmir_find_media(self::POST_URN, self::IMAGE_URN)['id']);
    }

    public function testFindMediaByTitleRepairsMissingSourceMetadata(): void
    {
        $title = \pmir_media_title(self::POST_URN, self::IMAGE_URN, 2);
        $attachment = $this->createAttachment($title);
        $found = \pmir_find_media(self::POST_URN, self::IMAGE_URN, 2, 'Stored description');
        $this->assertSame($attachment, $found['id']);
        $this->assertSame(self::IMAGE_URN, get_post_meta($attachment, '_linkedin_mirror_image_source', true));
        $this->assertSame(self::POST_URN, get_post_meta($attachment, '_linkedin_mirror_post_source', true));
        $this->assertSame('Stored description', get_post_meta($attachment, '_wp_attachment_image_alt', true));
        $this->assertSame($attachment, \pmir_find_media(self::POST_URN, self::IMAGE_URN)['id']);
    }

    public function testFindMediaByTitleWithoutAPositionMatchesTheUniquePattern(): void
    {
        $title = \pmir_media_title(self::POST_URN, self::IMAGE_URN, 3);
        $attachment = $this->createAttachment($title);
        $this->assertSame($attachment, \pmir_find_media(self::POST_URN, self::IMAGE_URN)['id']);
    }

    public function testFindMediaRepairsAMissingAttachedFilePathFromTheGuid(): void
    {
        $attachment = $this->createAttachment('Broken metadata', [
            '_linkedin_mirror_image_source' => self::IMAGE_URN,
            '_linkedin_mirror_post_source' => self::POST_URN,
        ]);
        delete_post_meta($attachment, '_wp_attached_file');
        $found = \pmir_find_media(self::POST_URN, self::IMAGE_URN);
        $this->assertSame($attachment, $found['id']);
        $this->assertStringContainsString('pmir-phpunit/', (string) get_post_meta($attachment, '_wp_attached_file', true));
        $this->assertTrue(is_readable((string) get_attached_file($attachment)));
    }

    public function testFindMediaKeepsAnExistingAlternativeText(): void
    {
        $attachment = $this->createAttachment('Existing description', [
            '_linkedin_mirror_image_source' => self::IMAGE_URN,
            '_linkedin_mirror_post_source' => self::POST_URN,
            '_wp_attachment_image_alt' => 'Original description',
        ]);
        \pmir_find_media(self::POST_URN, self::IMAGE_URN, null, 'New description');
        $this->assertSame('Original description', get_post_meta($attachment, '_wp_attachment_image_alt', true));
    }

    public function testFindMediaReturnsEmptyWhenNoAttachmentMatches(): void
    {
        $this->assertSame(
            ['id' => null],
            \pmir_find_media('urn:li:share:990102', 'urn:li:image:Photo_990102'),
        );
    }

    public function testFindMediaRejectsDuplicates(): void
    {
        $meta = [
            '_linkedin_mirror_image_source' => self::IMAGE_URN,
            '_linkedin_mirror_post_source' => self::POST_URN,
        ];
        $this->createAttachment('First match', $meta);
        $this->createAttachment('Second match', $meta);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple WordPress attachments match this LinkedIn image');
        \pmir_find_media(self::POST_URN, self::IMAGE_URN);
    }

    public function testFindMediaRejectsAnAttachmentWhoseFileIsMissing(): void
    {
        $attachment = $this->createAttachment('Missing file', [
            '_linkedin_mirror_image_source' => self::IMAGE_URN,
            '_linkedin_mirror_post_source' => self::POST_URN,
        ]);
        $file = (string) get_attached_file($attachment);
        unlink($file);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Existing LinkedIn attachment does not have a readable local image');
        \pmir_find_media(self::POST_URN, self::IMAGE_URN);
    }

    public function testFindMediaRejectsInvalidUrns(): void
    {
        try {
            \pmir_find_media('not-a-urn', self::IMAGE_URN);
            $this->fail('Invalid post URN should be refused');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Invalid LinkedIn post URN', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid LinkedIn image identity');
        \pmir_find_media(self::POST_URN, 'not-an-image-urn');
    }
}
