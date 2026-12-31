<?php

/**
 * Small typed records passed between the plugin's functions.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** A LinkedIn post that passed the model rules. */
final class PmirParsedPost
{
    /** @param list<array{urn: string, alt: string}> $images */
    public function __construct(
        public readonly string $urn,
        public readonly string $commentary,
        public readonly int|float $published_ms,
        public readonly bool $is_reshare,
        public readonly array $images,
    ) {}
}

/** A post or image that was skipped or rejected, with its reason. */
final class PmirPostRecord
{
    public function __construct(
        public readonly string $id,
        public readonly string $reason,
    ) {}
}

/** One classified post URN: a post to save, a skipped post, or a rejected lookup. */
final class PmirPostResult
{
    public function __construct(
        public readonly string $urn,
        public readonly string $kind,
        public readonly string $reason = '',
        public readonly mixed $status = null,
        public readonly mixed $raw = null,
        public readonly ?PmirParsedPost $parsed = null,
    ) {}

    public function status_code(): string
    {
        return pmir_status_code_text($this->status);
    }

    /** @return array{urn: string, raw: mixed, parsed: PmirParsedPost} */
    public function post_entry(): array
    {
        if ($this->parsed === null) {
            throw new LogicException('A post result must have a parsed post');
        }
        return ['urn' => $this->urn, 'raw' => $this->raw, 'parsed' => $this->parsed];
    }

    /** Whether LinkedIn reported the post as missing. */
    public function is_not_found(): bool
    {
        return $this->kind === 'rejected' && $this->status_code() === '404';
    }

    /** Whether the lookup failed in a way worth retrying. */
    public function is_transient(): bool
    {
        return $this->kind === 'rejected'
            && preg_match(PMIR_POST_URN, $this->urn) === 1
            && pmir_transient_post_status($this->status);
    }
}

/** One classified image answer: an update, an invalid result, or an unavailable image. */
final class PmirImageAnswer
{
    public function __construct(
        public readonly string $kind,
        public readonly mixed $status = null,
        public readonly string $reason = '',
        public readonly string $url = '',
        public readonly int $expires = 0,
        public readonly ?string $alt = null,
    ) {}
}
