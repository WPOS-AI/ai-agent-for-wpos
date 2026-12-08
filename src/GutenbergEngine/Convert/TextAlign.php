<?php
/**
 * Where a block keeps its text alignment on this site, for the converters and GBX (03 §3.3, §9.1).
 *
 * WordPress moved text alignment of the text blocks to the `typography.textAlign` support
 * (`style.typography.textAlign`, rendered as `has-text-align-*` by wp-includes/block-supports/typography.php):
 * in 7.0 core/heading lost its `textAlign` attribute and core/paragraph its own `align` attribute (the `align`
 * it has from 7.0 on is the block alignment support, `wide`/`full`). 6.9 still has both legacy attributes
 * (reference/wp-6.9.12-core-attributes.json against wp-7.0.9 / wp-7.1.5). A converter that writes the legacy
 * attribute on 7.x gets gb_attr_unknown (heading) or a block alignment (paragraph) and left-aligned text.
 *
 * Feature-detected per site from the registered block type (Tree\Rules::registeredType): the support when the
 * block declares it, else a `textAlign` attribute (core/quote, 6.9 core/heading), else core/paragraph's legacy
 * `align` attribute (an `align` attribute without the `align` support, 6.9). Without the block registry (unit
 * tests, the CLI) the generator tables of WordPress 7.1.5 answer.
 *
 * Owner: GB-HTML. Spec: 03 §9.1.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Tree\Rules;

final class TextAlign
{
    public const STYLE = 'style';
    public const ATTR = 'textAlign';
    public const LEGACY_ALIGN = 'align';

    /** Core blocks of 7.1.5 with a `textAlign` attribute (reference/wp-7.1.5-core-attributes.json). */
    private const ATTR_BLOCKS_71 = ['core/quote', 'core/post-author'];

    /** @var array<string,?string> per-request cache of target() */
    private static array $cache = [];

    /**
     * Where $block keeps text alignment: STYLE (`style.typography.textAlign`), ATTR (`textAlign`),
     * LEGACY_ALIGN (6.9 core/paragraph `align`), or null when it has none.
     *
     * @param array{supports?:array<string,mixed>,attributes?:array<string,mixed>}|null $type the registered type
     *        (default: Rules::registeredType($block), the 7.1.5 tables when the registry is not loaded)
     */
    public static function target(string $block, ?array $type = null): ?string
    {
        if ($type === null) {
            if (array_key_exists($block, self::$cache)) {
                return self::$cache[$block];
            }
            $type = Rules::registeredType($block);
            if ($type === null) {
                // No registry, or a block it does not know: the 7.1.5 tables.
                return self::$cache[$block] = HtmlToBlocks::supports($block, 'typography.textAlign')
                    ? self::STYLE
                    : (in_array($block, self::ATTR_BLOCKS_71, true) ? self::ATTR : null);
            }
            return self::$cache[$block] = self::target($block, $type);
        }
        $supports = (array) ($type['supports'] ?? []);
        $attributes = (array) ($type['attributes'] ?? []);
        $typo = is_array($supports['typography'] ?? null) ? $supports['typography'] : [];
        if (!empty($typo['textAlign'])) {
            return self::STYLE;
        }
        if (isset($attributes['textAlign'])) {
            return self::ATTR;
        }
        if ($block === 'core/paragraph' && isset($attributes['align']) && empty($supports['align'])) {
            return self::LEGACY_ALIGN;
        }
        return null;
    }

    /**
     * $attrs with text alignment $align (left, center, right; justify where the legacy attribute takes it)
     * where $block keeps it on this site; unchanged when it has none.
     *
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    public static function apply(string $block, array $attrs, string $align, ?array $type = null): array
    {
        $align = strtolower(trim($align));
        $target = self::target($block, $type);
        if ($target === null || !in_array($align, ['left', 'center', 'right', 'justify'], true)) {
            return $attrs;
        }
        if ($target === self::STYLE) {
            // The support takes left, center and right (block-supports/typography.php; Markup\Supports).
            if ($align === 'justify') {
                return $attrs;
            }
            $attrs['style'] = is_array($attrs['style'] ?? null) ? $attrs['style'] : [];
            $attrs['style']['typography'] = is_array($attrs['style']['typography'] ?? null) ? $attrs['style']['typography'] : [];
            $attrs['style']['typography']['textAlign'] = $align;
            return $attrs;
        }
        $attrs[$target] = $align;
        return $attrs;
    }

    /** @internal tests */
    public static function reset(): void
    {
        self::$cache = [];
    }
}
