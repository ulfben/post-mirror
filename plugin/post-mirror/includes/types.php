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
