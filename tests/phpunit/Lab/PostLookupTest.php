<?php

namespace PostMirror\Tests\Lab;

use InvalidArgumentException;
use PmirPermanentImportException;
use RuntimeException;

final class PostLookupTest extends LabTestCase
{
    private const URL = 'https://www.linkedin.com/feed/update/';
    private const ORGANIZATION = 'urn:li:organization:123456';

    public function testFindPostReturnsEmptyWhenNoPostMatches(): void
    {
        $urn = 'urn:li:share:990001';
        $this->assertSame(
            ['id' => null, 'complete' => false],
            \pmir_find_post($urn, \pmir_post_slug($urn)),
        );
    }

    public function testFindPostFindsAPostBySourceMetadataOrSlug(): void
    {
        $urn = 'urn:li:share:990002';
        $byMeta = $this->createPost(['post_name' => 'unrelated-meta-post'], ['_linkedin_mirror_source' => $urn]);
        $this->assertSame(['id' => $byMeta, 'complete' => true], \pmir_find_post($urn, \pmir_post_slug($urn)));

        $urn = 'urn:li:share:990003';
        $slug = \pmir_post_slug($urn);
        $bySlug = $this->createPost(['post_name' => $slug]);
        $this->assertSame(['id' => $bySlug, 'complete' => true], \pmir_find_post($urn, $slug));
    }

    public function testFindPostFindsAnOlderImportByItsAttributionParagraph(): void
    {
        $urn = 'urn:li:share:990004';
        $content = \pmir_paragraph_block(
            '<em><a href="' . self::URL . $urn . '/">Originally posted on LinkedIn</a></em>',
        );
        $id = $this->createPost(['post_name' => 'older-import-without-meta', 'post_content' => $content]);
        $this->assertSame(['id' => $id, 'complete' => true], \pmir_find_post($urn, \pmir_post_slug($urn)));
    }

    public function testFindPostFindsAnOlderImportWithAnEncodedAttributionAddress(): void
    {
        $urn = 'urn:li:share:990005';
        $content = \pmir_paragraph_block(
            '<em><a href="' . self::URL . rawurlencode($urn) . '/">Originally posted on LinkedIn</a></em>',
        );
        $id = $this->createPost(['post_name' => 'older-import-encoded-address', 'post_content' => $content]);
        $this->assertSame(['id' => $id, 'complete' => true], \pmir_find_post($urn, \pmir_post_slug($urn)));
    }

    public function testFindPostIgnoresTrashedAndAutoDraftPosts(): void
    {
        $urn = 'urn:li:share:990006';
        $trashed = $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        wp_trash_post($trashed);
        $this->createPost(['post_status' => 'auto-draft'], ['_linkedin_mirror_source' => $urn]);
        $this->assertSame(['id' => null, 'complete' => false], \pmir_find_post($urn, \pmir_post_slug($urn)));
    }

    public function testFindPostRejectsAmbiguousMatches(): void
    {
        $urn = 'urn:li:share:990007';
        $slug = \pmir_post_slug($urn);
        $this->createPost(['post_name' => $slug]);
        $this->createPost(['post_name' => 'second-matching-post'], ['_linkedin_mirror_source' => $urn]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple WordPress posts match this LinkedIn source');
        \pmir_find_post($urn, $slug);
    }

    public function testFindPostRejectsAnInvalidUrn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid LinkedIn post URN');
        \pmir_find_post('not-a-urn', 'slug');
    }

    public function testFindPostCandidatesLimitsMetaOrSlugMatchesToTwo(): void
    {
        $urn = 'urn:li:share:990008';
        $first = $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        $second = $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        $candidates = \pmir_find_post_candidates($urn, 'no-such-slug', self::URL);
        $this->assertSame([$first, $second], array_map('intval', $candidates));
    }

    public function testFindPostCandidatesFallsBackToLinksInPostContent(): void
    {
        $urn = 'urn:li:share:990009';
        $content = \pmir_paragraph_block(
            '<em><a href="' . self::URL . $urn . '/">Originally posted on LinkedIn</a></em>',
        );
        $id = $this->createPost(['post_name' => 'content-only-candidate', 'post_content' => $content]);
        $candidates = \pmir_find_post_candidates($urn, 'another-slug', self::URL);
        $this->assertSame([$id], array_map('intval', $candidates));
    }

    public function testPostIsCompleteOnlyForFinishedOrUnownedDrafts(): void
    {
        $urn = 'urn:li:share:990010';
        $published = $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        $this->assertTrue(\pmir_post_is_complete($published, $urn));

        $plainDraft = $this->createPost(['post_status' => 'draft', 'post_name' => 'plain-draft']);
        $this->assertTrue(\pmir_post_is_complete($plainDraft, $urn));

        $pending = $this->createPost(['post_status' => 'draft', 'post_name' => \pmir_pending_slug($urn)]);
        $this->assertFalse(\pmir_post_is_complete($pending, $urn));
        $this->assertTrue(\pmir_post_is_complete($pending, 'urn:li:share:999999'));

        $sourceDraft = $this->createPost(['post_status' => 'draft', 'post_name' => 'source-draft'], ['_linkedin_mirror_source' => $urn]);
        $this->assertFalse(\pmir_post_is_complete($sourceDraft, $urn));
        update_post_meta($sourceDraft, '_linkedin_mirror_complete', '1');
        $this->assertTrue(\pmir_post_is_complete($sourceDraft, $urn));

        $otherSourceDraft = $this->createPost(
            ['post_status' => 'draft', 'post_name' => 'other-source-draft'],
            ['_linkedin_mirror_source' => 'urn:li:share:999998'],
        );
        $this->assertTrue(\pmir_post_is_complete($otherSourceDraft, $urn));

        $trashed = $this->createPost([], ['_linkedin_mirror_source' => $urn]);
        wp_trash_post($trashed);
        $this->assertTrue(\pmir_post_is_complete($trashed, $urn));
    }

    public function testParseJobPostUsesTheConfiguredOrganization(): void
    {
        $previous = get_option('pmir_organization', false);
        update_option('pmir_organization', self::ORGANIZATION, false);
        try {
            $raw = [
                'id' => 'urn:li:share:990011',
                'author' => self::ORGANIZATION,
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'publishedAt' => 1669550430000,
                'commentary' => 'Synthetic post',
                'content' => [],
            ];
            $this->assertEquals(new \PmirParsedPost(
                'urn:li:share:990011',
                'Synthetic post',
                1669550430000,
                false,
                [],
            ), \pmir_parse_job_post($raw));

            $other = $raw;
            $other['author'] = 'urn:li:organization:999';
            try {
                \pmir_parse_job_post($other);
                $this->fail('Other-author post should be rejected');
            } catch (PmirPermanentImportException $exception) {
                $this->assertSame('post author is no longer the configured organization', $exception->getMessage());
            }

            try {
                \pmir_parse_job_post('not an array');
                $this->fail('Non-array payload should be rejected');
            } catch (PmirPermanentImportException $exception) {
                $this->assertSame('LinkedIn post must be an object', $exception->getMessage());
            }
        } finally {
            if ($previous === false) {
                delete_option('pmir_organization');
            } else {
                update_option('pmir_organization', $previous, false);
            }
        }
    }

    public function testPostOptionsAndSaveValidateRequireExistingAuthorCategoryAndTag(): void
    {
        $previous = [
            'pmir_author' => get_option('pmir_author', false),
            'pmir_category' => get_option('pmir_category', false),
            'pmir_tag' => get_option('pmir_tag', false),
        ];
        $terms = [];
        try {
            update_option('pmir_author', 0, false);
            update_option('pmir_category', 0, false);
            update_option('pmir_tag', 0, false);
            $this->assertSame([0, 0, 0], \pmir_post_options());
            try {
                \pmir_save_validate(0, 0, 0, 0);
                $this->fail('Missing author should be refused');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Post Mirror is not set up', $exception->getMessage());
            }

            update_option('pmir_author', 1, false);
            update_option('pmir_category', 0, false);
            update_option('pmir_tag', 0, false);
            $this->assertSame([1, 0, 0], \pmir_post_options());
            \pmir_save_validate(1, 0, 0, 0);

            update_option('pmir_category', 999999, false);
            $this->assertSame([1, 999999, 0], \pmir_post_options());
            try {
                \pmir_save_validate(1, 999999, 0, 0);
                $this->fail('Missing category should be refused');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('category no longer exists (term 999999)', $exception->getMessage());
            }

            update_option('pmir_category', 0, false);
            update_option('pmir_tag', 999999, false);
            try {
                \pmir_save_validate(1, 0, 999999, 0);
                $this->fail('Missing tag should be refused');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('tag no longer exists (term 999999)', $exception->getMessage());
            }

            $category = wp_insert_term('PMIR PHPUnit Category', 'category');
            $this->assertIsArray($category);
            $terms[] = ['term_id' => (int) $category['term_id'], 'taxonomy' => 'category'];
            $tag = wp_insert_term('PMIR PHPUnit Tag', 'post_tag');
            $this->assertIsArray($tag);
            $terms[] = ['term_id' => (int) $tag['term_id'], 'taxonomy' => 'post_tag'];
            update_option('pmir_author', 1, false);
            update_option('pmir_category', (int) $category['term_id'], false);
            update_option('pmir_tag', (int) $tag['term_id'], false);
            $this->assertSame([1, (int) $category['term_id'], (int) $tag['term_id']], \pmir_post_options());
            \pmir_save_validate(1, (int) $category['term_id'], (int) $tag['term_id'], 0);
        } finally {
            foreach ($terms as $term) {
                wp_delete_term($term['term_id'], $term['taxonomy']);
            }
            foreach ($previous as $name => $value) {
                if ($value === false) {
                    delete_option($name);
                } else {
                    update_option($name, $value, false);
                }
            }
        }
    }

    public function testJobLinkMapReadsStoredLinksInPositionOrder(): void
    {
        global $wpdb;
        $urn = 'urn:li:share:990012';
        $table = $wpdb->prefix . 'pmir_links';
        $wpdb->delete($table, ['post_urn' => $urn]);
        try {
            $wpdb->insert($table, [
                'post_urn' => $urn,
                'position' => 2,
                'url' => 'https://lnkd.in/second',
                'destination' => 'https://example.org/second',
                'label' => 'Second',
                'resolved' => 1,
            ]);
            $wpdb->insert($table, [
                'post_urn' => $urn,
                'position' => 1,
                'url' => 'https://lnkd.in/first',
                'destination' => 'https://example.org/first',
                'label' => 'First',
                'resolved' => 1,
            ]);
            $this->assertSame([
                'https://lnkd.in/first' => ['https://example.org/first', 'First'],
                'https://lnkd.in/second' => ['https://example.org/second', 'Second'],
            ], \pmir_job_link_map($urn));
        } finally {
            $wpdb->delete($table, ['post_urn' => $urn]);
        }
    }

    public function testJobImagesReadsStoredAttachmentsAndUsesTheirAlternativeText(): void
    {
        global $wpdb;
        $urn = 'urn:li:share:990013';
        $postUrn = 'urn:li:share:990014';
        $imageUrn = 'urn:li:image:Photo_990014';
        $table = $wpdb->prefix . 'pmir_images';
        $attachment = $this->createAttachment('Stored image');
        $wpdb->delete($table, ['post_urn' => $postUrn]);
        try {
            $post = new \PmirParsedPost($postUrn, 'Post', 1669550430000, false, [['urn' => $imageUrn, 'alt' => '']]);
            try {
                \pmir_job_images($postUrn, $post);
                $this->fail('Missing image row should be refused');
            } catch (RuntimeException $exception) {
                $this->assertSame('Imported images are incomplete or out of order', $exception->getMessage());
            }

            $wpdb->insert($table, [
                'post_urn' => $postUrn,
                'position' => 1,
                'urn' => $imageUrn,
                'alt' => 'Stored alt',
                'attachment_id' => $attachment,
            ]);
            [$images, $attachments] = \pmir_job_images($postUrn, $post);
            $this->assertSame([['urn' => $imageUrn, 'alt' => 'Stored alt']], $images->images);
            $this->assertSame(
                [['urn' => $imageUrn, 'id' => $attachment, 'url' => (string) wp_get_attachment_url($attachment)]],
                $attachments,
            );

            $wrong = new \PmirParsedPost($postUrn, 'Post', 1669550430000, false, [['urn' => 'urn:li:image:Other', 'alt' => '']]);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Imported images are incomplete or out of order');
            \pmir_job_images($postUrn, $wrong);
        } finally {
            $wpdb->delete($table, ['post_urn' => $postUrn]);
        }
    }
}
