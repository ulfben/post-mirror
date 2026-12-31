<?php

namespace PostMirror\Tests\Lab;

use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class LabTestCase extends TestCase
{
    /** @var list<int> */
    protected array $createdPosts = [];

    /** @var list<int> */
    protected array $createdAttachments = [];

    /** @var list<string> */
    protected array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdAttachments as $attachment) {
            wp_delete_attachment($attachment, true);
        }
        foreach ($this->createdFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach ($this->createdPosts as $post) {
            wp_delete_post($post, true);
        }
        $this->createdAttachments = [];
        $this->createdFiles = [];
        $this->createdPosts = [];
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $meta
     */
    protected function createPost(array $args = [], array $meta = []): int
    {
        $id = wp_insert_post(array_merge([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Synthetic post',
            'post_content' => 'Synthetic content',
            'post_author' => 1,
        ], $args), true);
        if (is_wp_error($id) || !is_int($id)) {
            throw new RuntimeException('Could not create test post: ' . (is_wp_error($id) ? $id->get_error_message() : 'unknown error'));
        }
        $this->createdPosts[] = $id;
        foreach ($meta as $key => $value) {
            update_post_meta($id, $key, wp_slash($value));
        }
        return $id;
    }

    /** @param array<string, mixed> $meta */
    protected function createAttachment(string $title, array $meta = []): int
    {
        $uploads = wp_upload_dir();
        $directory = trailingslashit($uploads['basedir']) . 'pmir-phpunit';
        wp_mkdir_p($directory);
        $relative = 'pmir-phpunit/' . wp_unique_filename($directory, 'image-' . uniqid('', true) . '.jpg');
        $file = trailingslashit($uploads['basedir']) . $relative;
        $fixture = trailingslashit($uploads['basedir']) . 'fixtures/photo.jpg';
        if (is_readable($fixture)) {
            copy($fixture, $file);
        } elseif (function_exists('imagecreatetruecolor')) {
            $image = imagecreatetruecolor(40, 30);
            if ($image !== false) {
                $color = imagecolorallocate($image, 32, 96, 160);
                if (is_int($color)) {
                    imagefilledrectangle($image, 0, 0, 39, 29, $color);
                }
                imagejpeg($image, $file, 85);
                imagedestroy($image);
            }
        } else {
            file_put_contents($file, "\xFF\xD8\xFF\xD9");
        }
        $url = trailingslashit($uploads['baseurl']) . $relative;
        $id = wp_insert_attachment([
            'post_title' => $title,
            'post_mime_type' => 'image/jpeg',
            'post_status' => 'inherit',
            'guid' => $url,
        ], $file);
        if (is_wp_error($id) || !is_int($id)) {
            throw new RuntimeException('Could not create test attachment: ' . (is_wp_error($id) ? $id->get_error_message() : 'unknown error'));
        }
        $this->createdAttachments[] = $id;
        $this->createdFiles[] = $file;
        update_post_meta($id, '_wp_attached_file', wp_slash($relative));
        foreach ($meta as $key => $value) {
            update_post_meta($id, $key, wp_slash($value));
        }
        return $id;
    }
}
