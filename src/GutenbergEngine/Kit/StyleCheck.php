<?php
/**
 * Style warnings, never refusals (02 §6.7): gb_raw_value, gb_preset_unknown, gb_support_missing and
 * gb_custom_css, for the style attributes of one block.
 *
 * - gb_preset_unknown: a dedicated preset attribute (backgroundColor, textColor, borderColor, gradient,
 *   fontSize, fontFamily) or a `var:preset|<type>|<slug>` / `var(--wp--preset--<type>--<slug>)` value in
 *   `style` names a slug the merged kit does not define (the merged layer, WP_Theme_JSON_Resolver::
 *   get_merged_data( 'custom' ), class-wp-theme-json-resolver.php:644, 7.1.5; presets of every origin).
 * - gb_raw_value: a raw colour, gradient, font size, font family, spacing or shadow value in `style` equals a
 *   preset's value of that type (colours compared case-insensitively with #abc expanded to #aabbcc).
 * - gb_support_missing: the block's supports do not allow an attribute or style written (the supported set is
 *   Catalog\BlockRegistry::styleSchema(), block_has_support() semantics, wp-includes/blocks.php); also a
 *   pseudo state (`:hover`, ...) on a block outside WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS
 *   (class-wp-theme-json.php, 7.1.5: core/button, core/navigation-link), 02 §6.4.
 * - gb_custom_css: `style.css` written (02 §6.5).
 *
 * Responsive states (`style['@tablet']`, `style['@mobile']`) are checked like the base style. An unregistered
 * block has no supports to check against: only preset and raw-value checks run.
 *
 * Owner: GB-STYLECHECK. Spec: 02 §6.7, 03 §4.3.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BlockRegistry;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Result;

final class StyleCheck
{
    /** Dedicated preset attributes (03 §2.3) => [preset type, support style path they stand for]. */
    public const PRESET_ATTRIBUTES = [
        'backgroundColor' => ['color', 'style.color.background'],
        'textColor' => ['color', 'style.color.text'],
        'borderColor' => ['color', 'style.border.color'],
        'gradient' => ['gradient', 'style.color.gradient'],
        'fontSize' => ['font-size', 'style.typography.fontSize'],
        'fontFamily' => ['font-family', 'style.typography.fontFamily'],
    ];

    /** GlobalStyles::tokensOf() keys => preset type of var:preset|<type>|<slug>. */
    public const TOKEN_TYPES = [
        'palette' => 'color',
        'gradients' => 'gradient',
        'duotone' => 'duotone',
        'font_families' => 'font-family',
        'font_sizes' => 'font-size',
        'spacing_sizes' => 'spacing',
        'shadows' => 'shadow',
    ];

    /** Responsive state keys of `style` (block-supports/states.php, 7.1). */
    public const RESPONSIVE = ['@tablet', '@mobile'];

    /**
     * Style paths (below `style`) the supports table knows, longest first, for the support of a leaf
     * (Catalog\BlockRegistry STYLE_ROWS, wp-includes/block-supports/*.php 7.1.5).
     */
    private const KNOWN_STYLE = [
        'elements.link.color', 'elements.heading.color', 'elements.button.color',
        'color.text', 'color.background', 'color.gradient', 'color.duotone',
        'background.backgroundImage', 'background.backgroundSize', 'background.gradient',
        'typography.fontSize', 'typography.fontFamily', 'typography.fontStyle', 'typography.fontWeight',
        'typography.letterSpacing', 'typography.lineHeight', 'typography.textAlign', 'typography.textColumns',
        'typography.textDecoration', 'typography.textTransform', 'typography.textIndent', 'typography.writingMode',
        'spacing.padding', 'spacing.margin', 'spacing.blockGap',
        'border.color', 'border.radius', 'border.style', 'border.width',
        'border.top', 'border.right', 'border.bottom', 'border.left',
        'shadow',
        'dimensions.minHeight', 'dimensions.minWidth', 'dimensions.height', 'dimensions.width', 'dimensions.aspectRatio',
        'position',
    ];

    /** Attributes whose support is the attribute itself (align.php:18, anchor.php:18). */
    private const SUPPORT_ATTRIBUTES = ['align', 'anchor'];

    /** @var array<string,mixed>|null tokens per request (GlobalStyles::tokensOf of the merged layer) */
    private ?array $tokensCache = null;

    /** @var array<string,array<string,mixed>|false> styleSchema per block name, false when unregistered */
    private array $schemas = [];

    /**
     * @param \Closure|null $tokens fn(): array — GlobalStyles::tokensOf() of the merged layer (tests)
     * @param \Closure|null $supports fn(string $block): ?array — the block type's supports, null when unregistered (tests)
     * @param array<string,mixed>|null $stateContext BlockRegistry::stateContext() (tests)
     */
    public function __construct(
        private readonly ?\Closure $tokens = null,
        private readonly ?\Closure $supports = null,
        private readonly ?array $stateContext = null,
    ) {
    }

    /**
     * Warnings (Result::blockWarning rows) for the style attributes of $block at $path.
     *
     * @param array<string,mixed> $attrs the block's attributes after the write
     * @return list<array<string,mixed>>
     */
    public function check(string $block, array $attrs, string $path): array
    {
        $tokens = $this->tokens();
        $schema = $this->schema($block);
        $out = [];

        foreach (self::PRESET_ATTRIBUTES as $attr => [$type, $stylePath]) {
            if (!isset($attrs[$attr]) || !is_string($attrs[$attr]) || $attrs[$attr] === '') {
                continue;
            }
            if ($tokens !== null && !self::hasPreset($tokens, $type, $attrs[$attr])) {
                $out[] = Result::blockWarning(ErrorCodes::GB_PRESET_UNKNOWN, ['preset' => $attrs[$attr], 'type' => $type], null, $path, $attr);
            }
            if ($schema !== null && !self::supportsStyle($schema, $stylePath, $attr)) {
                $out[] = self::supportMissing($block, self::supportName($stylePath), $path, $attr);
            }
        }
        foreach (self::SUPPORT_ATTRIBUTES as $attr) {
            if ($schema !== null && isset($attrs[$attr]) && $attrs[$attr] !== '' && !self::supportsAttribute($schema, $attr, $attrs[$attr])) {
                $out[] = self::supportMissing($block, $attr, $path, $attr);
            }
        }

        $style = $attrs['style'] ?? null;
        if (is_array($style)) {
            $this->walk($block, $style, 'style', $path, $tokens, $schema, $out);
        }

        return Result::dedupe($out);
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /**
     * The preset type a style leaf takes ("color", "spacing", ...), or null. $keys are the path below `style`
     * without responsive or pseudo state keys.
     *
     * @param list<string> $keys
     */
    public static function presetTypeOf(array $keys): ?string
    {
        $p = implode('.', $keys);
        if (preg_match('~^(elements\.[a-z0-9]+\.)?color\.(text|background)$~', $p) === 1) {
            return 'color';
        }
        if (preg_match('~^(elements\.[a-z0-9]+\.)?color\.gradient$~', $p) === 1 || $p === 'background.gradient') {
            return 'gradient';
        }
        if (preg_match('~^border\.((top|right|bottom|left)\.)?color$~', $p) === 1) {
            return 'color';
        }
        if (preg_match('~^(elements\.[a-z0-9]+\.)?typography\.fontSize$~', $p) === 1) {
            return 'font-size';
        }
        if (preg_match('~^(elements\.[a-z0-9]+\.)?typography\.fontFamily$~', $p) === 1) {
            return 'font-family';
        }
        if (preg_match('~^(elements\.[a-z0-9]+\.)?spacing\.(padding|margin|blockGap)(\.(top|right|bottom|left|horizontal|vertical))?$~', $p) === 1) {
            return 'spacing';
        }
        if (preg_match('~^(elements\.[a-z0-9]+\.)?shadow$~', $p) === 1) {
            return 'shadow';
        }
        return null;
    }

    /**
     * A preset reference in a style value: [type, slug] for `var:preset|<type>|<slug>` (the stored form) or
     * `var(--wp--preset--<type>--<slug>)`, else null.
     *
     * @return array{0:string,1:string}|null
     */
    public static function presetRef(string $value): ?array
    {
        if (preg_match('~^var:preset\|([a-z0-9-]+)\|([A-Za-z0-9_-]+)$~', trim($value), $m) === 1) {
            return [$m[1], $m[2]];
        }
        if (preg_match('~^var\(--wp--preset--([a-z0-9]+(?:-[a-z]+)?)--([A-Za-z0-9_-]+)\)$~', trim($value), $m) === 1) {
            // --wp--preset--font-size--large, --wp--preset--spacing--50: the type has at most one dash.
            return [$m[1], $m[2]];
        }
        return null;
    }

    /** True when the kit defines $slug for preset $type. */
    public static function hasPreset(array $tokens, string $type, string $slug): bool
    {
        foreach (self::TOKEN_TYPES as $key => $t) {
            if ($t !== $type) {
                continue;
            }
            foreach ((array) ($tokens[$key] ?? []) as $row) {
                if (is_array($row) && (string) ($row['slug'] ?? '') === $slug) {
                    return true;
                }
            }
            return false;
        }
        // A type the kit has no presets table for (custom types): nothing to say.
        return true;
    }

    /** The slug of the first preset of $type whose value equals $value, or null. */
    public static function matchingPreset(array $tokens, string $type, string $value): ?string
    {
        $want = self::normalize($type, $value);
        if ($want === '') {
            return null;
        }
        foreach (self::TOKEN_TYPES as $key => $t) {
            if ($t !== $type) {
                continue;
            }
            foreach ((array) ($tokens[$key] ?? []) as $row) {
                if (!is_array($row) || !isset($row['slug']) || !is_string($row['value'] ?? null)) {
                    continue;
                }
                if (self::normalize($type, $row['value']) === $want) {
                    return (string) $row['slug'];
                }
            }
        }
        return null;
    }

    /** Comparable form of a style value: lowercase, no spaces; colours as #rrggbb[aa]. */
    public static function normalize(string $type, string $value): string
    {
        $v = strtolower(preg_replace('~\s+~', '', $value) ?? '');
        if ($type === 'color' && preg_match('~^#([0-9a-f])([0-9a-f])([0-9a-f])([0-9a-f])?$~', $v, $m) === 1) {
            $v = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3] . (isset($m[4]) ? $m[4] . $m[4] : '');
        }
        if ($type === 'font-family') {
            $v = str_replace(['"', "'"], '', $v);
        }
        return $v;
    }

    // -----------------------------------------------------------------

    /**
     * @param array<string,mixed> $node
     * @param list<array<string,mixed>> $out
     */
    private function walk(string $block, array $node, string $at, string $path, ?array $tokens, ?array $schema, array &$out, array $keys = []): void
    {
        foreach ($node as $k => $v) {
            $k = (string) $k;
            if ($keys === [] && in_array($k, self::RESPONSIVE, true)) {
                if (is_array($v)) {
                    $this->walk($block, $v, $at . '.' . $k, $path, $tokens, $schema, $out);
                }
                continue;
            }
            if ($keys === [] && str_starts_with($k, ':')) {
                if ($schema !== null && !in_array($k, (array) ($schema['states']['pseudo'] ?? []), true)) {
                    $out[] = self::supportMissing($block, $k, $path, $at . '.' . $k);
                    continue;
                }
                if (is_array($v)) {
                    $this->walk($block, $v, $at . '.' . $k, $path, $tokens, $schema, $out);
                }
                continue;
            }
            if ($keys === [] && $k === 'css') {
                if (is_string($v) && trim($v) !== '') {
                    $out[] = Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS, ['where' => 'block ' . $path], null, $path, $at . '.css');
                    if ($schema !== null && empty($schema['custom_css']['supported'])) {
                        $out[] = self::supportMissing($block, 'customCSS', $path, $at . '.css');
                    }
                }
                continue;
            }

            $sub = array_merge($keys, [$k]);
            $key = $at . '.' . $k;
            // Support: report once, at the shallowest known style path.
            $known = self::knownStyle($sub);
            if ($schema !== null && $known !== null && $known === implode('.', $sub) && $v !== null && $v !== []
                && !self::supportsStyle($schema, 'style.' . $known, null)) {
                // Reported once here; the values below are still checked against the kit.
                $out[] = self::supportMissing($block, self::supportName('style.' . $known), $path, $key);
            }
            if (is_array($v)) {
                $this->walk($block, $v, $key, $path, $tokens, $schema, $out, $sub);
                continue;
            }
            if (!is_string($v) || $v === '' || $tokens === null) {
                continue;
            }
            $type = self::presetTypeOf($sub);
            $ref = self::presetRef($v);
            if ($ref !== null) {
                if (!self::hasPreset($tokens, $ref[0], $ref[1])) {
                    $out[] = Result::blockWarning(ErrorCodes::GB_PRESET_UNKNOWN, ['preset' => $ref[1], 'type' => $ref[0]], null, $path, $key);
                }
                continue;
            }
            if ($type !== null && ($slug = self::matchingPreset($tokens, $type, $v)) !== null) {
                $out[] = Result::blockWarning(ErrorCodes::GB_RAW_VALUE, ['value' => $v, 'preset' => $slug, 'type' => $type], null, $path, $key);
            }
        }
    }

    /** The KNOWN_STYLE entry that $keys equal or lie under, or null. @param list<string> $keys */
    private static function knownStyle(array $keys): ?string
    {
        $p = implode('.', $keys);
        foreach (self::KNOWN_STYLE as $known) {
            if ($p === $known || str_starts_with($p, $known . '.')) {
                return $known;
            }
        }
        return null;
    }

    /** Is the style path (or the dedicated attribute) in the block's style schema? */
    private static function supportsStyle(array $schema, string $stylePath, ?string $attr): bool
    {
        // The border sides (style.border.top.*) are under the width/style/colour supports (border.php:25).
        if (preg_match('~^style\.border\.(top|right|bottom|left)$~', $stylePath) === 1) {
            foreach (['color', 'style', 'width'] as $f) {
                if (self::supportsStyle($schema, 'style.border.' . $f, null)) {
                    return true;
                }
            }
            return false;
        }
        foreach ((array) ($schema['properties'] ?? []) as $row) {
            if ($attr !== null && ($row['attribute'] ?? null) === $attr) {
                return true;
            }
            $s = $row['style'] ?? null;
            if (is_string($s) && ($s === $stylePath || str_starts_with($stylePath, $s . '.') || str_starts_with($s, $stylePath . '.'))) {
                return true;
            }
        }
        return false;
    }

    /** align / anchor: supported, and align's value among the allowed ones. */
    private static function supportsAttribute(array $schema, string $attr, mixed $value): bool
    {
        foreach ((array) ($schema['properties'] ?? []) as $row) {
            if (($row['attribute'] ?? null) !== $attr) {
                continue;
            }
            if ($attr === 'align' && is_array($row['values'] ?? null) && is_string($value)) {
                return in_array($value, $row['values'], true);
            }
            return true;
        }
        return false;
    }

    /** "style.color.background" => "color.background" (the support name gb_schema shows). */
    private static function supportName(string $stylePath): string
    {
        $p = preg_replace('~^style\.~', '', $stylePath) ?? $stylePath;
        return match (true) {
            $p === 'color.gradient' => 'color.gradients',
            str_starts_with($p, 'elements.link.') => 'color.link',
            str_starts_with($p, 'elements.heading.') => 'color.heading',
            str_starts_with($p, 'elements.button.') => 'color.button',
            str_starts_with($p, 'border.') => 'border.' . explode('.', $p)[1],
            str_starts_with($p, 'color.duotone') => 'filter.duotone',
            default => $p,
        };
    }

    private static function supportMissing(string $block, string $support, string $path, string $key): array
    {
        return Result::blockWarning(ErrorCodes::GB_SUPPORT_MISSING, ['name' => $block, 'support' => $support], null, $path, $key);
    }

    /** @return array<string,mixed>|null */
    private function tokens(): ?array
    {
        if ($this->tokensCache !== null) {
            return $this->tokensCache;
        }
        if ($this->tokens !== null) {
            return $this->tokensCache = ($this->tokens)();
        }
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            return null;
        }
        // class-wp-theme-json-resolver.php:644 (7.1.5): defaults, blocks, theme and the live user layer.
        $data = \WP_Theme_JSON_Resolver::get_merged_data('custom')->get_raw_data();
        return $this->tokensCache = GlobalStyles::tokensOf(is_array($data) ? $data : []);
    }

    /** BlockRegistry::styleSchema() of $block, or null when it is not registered. */
    private function schema(string $block): ?array
    {
        if (array_key_exists($block, $this->schemas)) {
            return $this->schemas[$block] === false ? null : $this->schemas[$block];
        }
        $supports = null;
        if ($this->supports !== null) {
            $supports = ($this->supports)($block);
        } elseif (class_exists('\WP_Block_Type_Registry')) {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($block);
            $supports = $type instanceof \WP_Block_Type ? (is_array($type->supports) ? $type->supports : []) : null;
        }
        if (!is_array($supports)) {
            $this->schemas[$block] = false;
            return null;
        }
        $ctx = $this->stateContext ?? BlockRegistry::stateContext();
        return $this->schemas[$block] = BlockRegistry::styleSchema($block, $supports, $ctx);
    }
}
