<?php
/**
 * Where an add / move / copy / el_build puts nodes (03 §2, §3): a parent
 * (null = document root) and one of position (index, "first", "last"),
 * before or after (sibling id).
 *
 * `parentGiven` tells "parent: null" (the root) apart from no parent at all
 * (move/copy: keep the current parent; add/el_build: the root).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

final class Placement
{
    /**
     * @param int|string|null $position index >= 0, "first" or "last"
     */
    public function __construct(
        public readonly bool $parentGiven = false,
        public readonly ?string $parent = null,
        public readonly int|string|null $position = null,
        public readonly ?string $before = null,
        public readonly ?string $after = null,
    ) {
    }

    /** @param array<string,mixed> $op a validated op (or el_build input) */
    public static function fromInput(array $op): self
    {
        return new self(
            array_key_exists('parent', $op),
            isset($op['parent']) ? (string) $op['parent'] : null,
            $op['position'] ?? null,
            isset($op['before']) ? (string) $op['before'] : null,
            isset($op['after']) ? (string) $op['after'] : null,
        );
    }

    /** True when the caller named a sibling instead of a parent + index. */
    public function bySibling(): bool
    {
        return $this->before !== null || $this->after !== null;
    }
}
