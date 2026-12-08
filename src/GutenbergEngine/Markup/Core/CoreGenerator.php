<?php
/**
 * Shared machinery of the core generators (Text, Layout, Media): block.json defaults applied the way
 * createBlock() applies them, the wrapper props through Markup\Supports, rich-text values through
 * Markup\RichText, inner-block slots, and the claim check.
 *
 * `covers()` is the generator's own claim (02 §3): true when save() of these attributes is byte-equal to the
 * editor's as far as the oracle fixtures prove (tests/fixtures/gutenberg-engine/generators/<wp>/). It is false
 * for attribute values the port does not vouch for (a rich-text value RichText::normalize() refuses) and for
 * combinations a block lists as unclaimed; the writer then takes the materializer path (02 §1 path 4/5) for
 * that block. Whether the generator may be used on a site at all is still Markup\Fingerprint's decision.
 *
 * Owner: GB-GEN-TEXT / GB-GEN-LAYOUT / GB-GEN-MEDIA (P3-M). Pure.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Markup\Element;
use WPOS\GutenbergEngine\Markup\RichText;
use WPOS\GutenbergEngine\Markup\Supports;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

abstract class CoreGenerator implements Generator
{
    /** Why the last save() is not claimed, or null. */
    private ?string $unclaimed = null;

    /** @return array<string, array> block => block.json supports (WordPress 7.1.5) */
    abstract protected static function supportsTable(): array;

    /** @return array<string, array> block => block.json attribute defaults (WordPress 7.1.5) */
    abstract protected static function defaultsTable(): array;

    /** The markup of one block with defaults applied. */
    abstract protected function render(string $name, array $attrs, int $innerSlots): string;

    public function blocks(): array
    {
        return static::BLOCKS;
    }

    public function save(string $name, array $attrs, int $innerSlots): string
    {
        if (!in_array($name, static::BLOCKS, true)) {
            throw EngineError::make('gb_unknown_type', ['name' => $name], 'No core generator for ' . $name . '.');
        }
        $this->unclaimed = null;
        return $this->render($name, self::withDefaults(static::defaultsTable()[$name] ?? [], $attrs), max(0, $innerSlots));
    }

    /**
     * Whether save() of these attributes is claimed byte-exact (see the class comment). Callers that get
     * false use the materializer for the block.
     */
    public function covers(string $name, array $attrs, int $innerSlots): bool
    {
        if (!in_array($name, static::BLOCKS, true)) {
            return false;
        }
        $this->save($name, $attrs, $innerSlots);
        return $this->unclaimed === null;
    }

    /** The reason the last save() is not claimed (for results and tests), or null. */
    public function unclaimedReason(): ?string
    {
        return $this->unclaimed;
    }

    /** block.json supports of a covered block. */
    public static function supportsOf(string $name): array
    {
        return static::supportsTable()[$name] ?? [];
    }

    /** Marks the current save() as not claimed. */
    protected function unclaim(string $reason): void
    {
        $this->unclaimed = $this->unclaimed ?? $reason;
    }

    /** A rich-text attribute as save() writes it; refused values are written as given and unclaimed. */
    protected function rich(string $attr, $value, bool $preserveWhiteSpace = false): string
    {
        if ($value === null || $value === []) {
            // An empty array is the legacy children shape of an empty value (blocks api/children).
            return '';
        }
        if (!is_string($value)) {
            if (is_int($value) || is_float($value)) {
                $value = Element::number($value);
            } else {
                $this->unclaim($attr . ' is not a string');
                return '';
            }
        }
        $n = RichText::normalize($value, $preserveWhiteSpace);
        if ($n === null) {
            $this->unclaim($attr . ' is rich text this port does not normalize');
            return $value;
        }
        return $n;
    }

    /** The wrapper props of the block after the support filters. */
    protected function wrapper(string $name, array $attrs, array $props = []): array
    {
        return Supports::saveProps($name, $attrs, static::supportsTable()[$name] ?? [], $props);
    }

    /** `n` inner-block slots, serialized as InnerBlocks.Content joins blocks (`\n\n`, blocks serializer). */
    protected static function slots(int $n): string
    {
        return $n > 0 ? implode("\n\n", array_fill(0, $n, self::INNER)) : '';
    }

    protected static function truthy($v): bool
    {
        return Supports::truthy($v);
    }

    /**
     * createBlock() defaults: an attribute that is undefined takes its block.json default
     * (packages/blocks/src/api/factory.ts, __experimentalSanitizeBlockAttributes). A null value is kept.
     */
    private static function withDefaults(array $defaults, array $attrs): array
    {
        foreach ($defaults as $k => $v) {
            if (!array_key_exists($k, $attrs)) {
                $attrs[$k] = $v;
            }
        }
        return $attrs;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
