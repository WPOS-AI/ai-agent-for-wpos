<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * What an adapter can/cannot do (CONTRACT §7). Drives tool gating and lossy
 * down-encode warnings.
 *
 * `lossyFields` is the set of canonical fields the incumbent cannot represent
 * losslessly (e.g. Yoast/AIOSEO have no per-post twitter_card_type; AIOSEO has
 * no breadcrumb_title column). `canInvalidate` is false for Rank Math at the
 * persistence layer (no SEO cache table). `rendersHead` reflects whether the
 * incumbent currently owns the <head> output.
 */
final class AdapterCaps
{
    /**
     * @param bool          $canRead
     * @param bool          $canWrite
     * @param bool          $canSchema
     * @param bool          $canInvalidate
     * @param bool          $rendersHead
     * @param list<FieldId> $lossyFields  fields lost/approximated on down-encode
     */
    public function __construct(
        public readonly bool $canRead,
        public readonly bool $canWrite,
        public readonly bool $canSchema = false,
        public readonly bool $canInvalidate = true,
        public readonly bool $rendersHead = true,
        public readonly array $lossyFields = [],
    ) {
    }

    public function isLossy(FieldId $field): bool
    {
        return in_array($field, $this->lossyFields, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'can_read' => $this->canRead,
            'can_write' => $this->canWrite,
            'can_schema' => $this->canSchema,
            'can_invalidate' => $this->canInvalidate,
            'renders_head' => $this->rendersHead,
            'lossy_fields' => array_map(static fn (FieldId $f): string => $f->value, $this->lossyFields),
        ];
    }
}
