<?php
/**
 * CSS declarations → block supports attributes, snapping to kit presets (03 §9, README § Styling model:
 * tokens first, raw values last).
 *
 * Input: computed longhand declarations of one element (Convert\CssCascade). Output (`mapWith`):
 * `attrs` (preset attributes and `style`), `warnings`, `leftover` (declarations no support expresses).
 *
 * | CSS | Attribute | Snapped to |
 * |---|---|---|
 * | color | textColor / style.color.text | palette (CIE76 ΔE ≤ COLOR_TOLERANCE, opaque colours only) |
 * | background-color | backgroundColor / style.color.background | palette |
 * | background-image: gradient | gradient / style.color.gradient | gradients (same text) |
 * | background-image: url(), -size, -position, -repeat | style.background.{backgroundImage {url}, backgroundSize, backgroundPosition, backgroundRepeat} | – |
 * | font-size | fontSize / style.typography.fontSize | font sizes (inside a fluid preset's min..max range, else ± SIZE_TOLERANCE of its nearest end) |
 * | font-family | fontFamily / style.typography.fontFamily | font families (first family name or slug) |
 * | font-weight, font-style, line-height, letter-spacing, text-transform, text-decoration | style.typography.* | – |
 * | padding-*, margin-* | style.spacing.padding / margin {top,right,bottom,left} | spacing sizes (± SPACING_TOLERANCE) as var:preset\|spacing\|slug |
 * | row-gap / column-gap | style.spacing.blockGap (string, or {top, left} when they differ) | spacing sizes |
 * | border-<side>-{width,style,color} | style.border.{width,style,color} (equal sides; borderColor preset) or style.border.{top,…} | palette |
 * | border-*-radius | style.border.radius (string, or {topLeft,…}) | – |
 * | box-shadow | style.shadow | shadows (same text) as var:preset\|shadow\|slug |
 * | min-height | style.dimensions.minHeight | – |
 * | aspect-ratio | style.dimensions.aspectRatio | – |
 *
 * Layout properties (display, flex and grid, width, max-width, height, position, …) are the converter's
 * (HtmlToBlocks reads them for layouts); `IGNORED` ones mean nothing for blocks; everything else is
 * `leftover`, which the converter writes as per-block custom CSS (`style.css`, 7.0+) or reports.
 *
 * gb_raw_value: a raw value is kept although a preset is near (within 2× the tolerance, or within the
 * tolerance when `snapTokens` is false); `{key, path, value, preset, type}`.
 *
 * Tokens are GlobalStyles::tokensOf() rows of the merged kit (palette, gradients, font_families,
 * font_sizes, spacing_sizes, shadows); without WordPress (or with `snapTokens` false) nothing snaps.
 *
 * Owner: GB-HTML. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Result;

final class CssMapper
{
    /** CIE76 ΔE under which a colour snaps to a palette preset (≈ "just noticeable" is 2.3). */
    public const COLOR_TOLERANCE = 6.0;

    /** Relative difference under which a font size snaps. */
    public const SIZE_TOLERANCE = 0.08;

    /** Relative difference under which a spacing value snaps. */
    public const SPACING_TOLERANCE = 0.12;

    /** Properties the converter reads for layouts and block choice (not mapped, not leftover). */
    public const LAYOUT = [
        'display', 'flex-direction', 'flex-wrap', 'flex-grow', 'flex-shrink', 'flex-basis', 'order',
        'justify-content', 'justify-items', 'justify-self', 'align-items', 'align-content', 'align-self',
        'grid-template-columns', 'grid-template-rows', 'grid-template-areas', 'grid-auto-flow', 'grid-auto-rows',
        'grid-auto-columns', 'grid-column', 'grid-row', 'grid-area', 'grid-column-start', 'grid-column-end',
        'width', 'max-width', 'min-width', 'height', 'max-height', 'text-align', 'object-fit', 'object-position',
        'position', 'top', 'right', 'bottom', 'left', 'inset', 'z-index', 'float', 'clear', 'margin-left', 'margin-right',
    ];

    /** Properties that mean nothing for blocks (dropped silently). */
    public const IGNORED = [
        'box-sizing', 'cursor', 'list-style', 'list-style-type', 'list-style-position', 'list-style-image', 'outline',
        'outline-offset', 'outline-color', 'outline-style', 'outline-width', '-webkit-font-smoothing', '-moz-osx-font-smoothing',
        'will-change', 'pointer-events', 'user-select', '-webkit-user-select', 'content', 'vertical-align', 'white-space',
        'word-break', 'overflow-wrap', 'word-wrap', 'text-rendering', 'font-feature-settings', 'font-variant',
        'font-variant-numeric', 'appearance', '-webkit-appearance', 'text-decoration-thickness', 'text-underline-offset',
        'text-decoration-color', 'text-decoration-style', 'flex-shrink', 'hyphens', 'tab-size', 'quotes', 'resize',
        'background-attachment', 'background-origin', 'background-clip', 'font-display', 'speak', 'scroll-behavior',
        'transition-property', 'transition-duration', 'transition-timing-function', 'border-collapse', 'border-spacing',
        'table-layout', 'caption-side', 'empty-cells', 'text-size-adjust', '-webkit-text-size-adjust', 'isolation',
        'contain', 'accent-color', 'caret-color', 'scroll-margin-top', 'scroll-padding-top', 'text-wrap', 'text-wrap-style',
    ];

    /** CSS named colours (the common subset). */
    private const NAMED = [
        'black' => '000000', 'white' => 'ffffff', 'red' => 'ff0000', 'green' => '008000', 'blue' => '0000ff',
        'yellow' => 'ffff00', 'orange' => 'ffa500', 'purple' => '800080', 'gray' => '808080', 'grey' => '808080',
        'silver' => 'c0c0c0', 'navy' => '000080', 'teal' => '008080', 'maroon' => '800000', 'olive' => '808000',
        'lime' => '00ff00', 'aqua' => '00ffff', 'cyan' => '00ffff', 'fuchsia' => 'ff00ff', 'magenta' => 'ff00ff',
        'pink' => 'ffc0cb', 'gold' => 'ffd700', 'indigo' => '4b0082', 'violet' => 'ee82ee', 'brown' => 'a52a2a',
        'coral' => 'ff7f50', 'tomato' => 'ff6347', 'salmon' => 'fa8072', 'crimson' => 'dc143c', 'khaki' => 'f0e68c',
        'beige' => 'f5f5dc', 'ivory' => 'fffff0', 'lavender' => 'e6e6fa', 'tan' => 'd2b48c', 'whitesmoke' => 'f5f5f5',
        'gainsboro' => 'dcdcdc', 'lightgray' => 'd3d3d3', 'lightgrey' => 'd3d3d3', 'darkgray' => 'a9a9a9',
        'darkgrey' => 'a9a9a9', 'dimgray' => '696969', 'slategray' => '708090', 'darkslategray' => '2f4f4f',
        'midnightblue' => '191970', 'royalblue' => '4169e1', 'steelblue' => '4682b4', 'skyblue' => '87ceeb',
        'dodgerblue' => '1e90ff', 'seagreen' => '2e8b57', 'forestgreen' => '228b22', 'darkgreen' => '006400',
        'firebrick' => 'b22222', 'darkred' => '8b0000', 'chocolate' => 'd2691e', 'goldenrod' => 'daa520',
        'aliceblue' => 'f0f8ff', 'ghostwhite' => 'f8f8ff', 'snow' => 'fffafa', 'linen' => 'faf0e6', 'mintcream' => 'f5fffa',
    ];

    private const SIDES = ['top', 'right', 'bottom', 'left'];

    /** @var array<string,mixed>|null */
    private ?array $tokens;

    /**
     * @param array<string,mixed>|null $tokens GlobalStyles::tokensOf() of the merged kit; null reads it from WordPress
     */
    public function __construct(?array $tokens = null)
    {
        $this->tokens = $tokens;
    }

    /**
     * Block attributes (style, presets) for computed $declarations of one element.
     */
    public function map(array $declarations, bool $snapTokens = true): array
    {
        return self::mapWith($declarations, $this->tokens(), $snapTokens)['attrs'];
    }

    /**
     * The merged kit's tokens, or [] without WordPress (WP_Theme_JSON_Resolver::get_merged_data,
     * wp-includes/class-wp-theme-json-resolver.php).
     *
     * @return array<string,mixed>
     */
    public function tokens(): array
    {
        if ($this->tokens === null) {
            $this->tokens = self::siteTokens();
        }
        return $this->tokens;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function siteTokens(): array
    {
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            return [];
        }
        try {
            $data = \WP_Theme_JSON_Resolver::get_merged_data('custom')->get_raw_data();
            return GlobalStyles::tokensOf(is_array($data) ? $data : []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param array<string,string> $d longhand declarations
     * @param array<string,mixed> $tokens GlobalStyles::tokensOf() rows
     * @param string $where the element, for warnings (a selector-like label)
     * @return array{attrs:array<string,mixed>,warnings:list<array<string,mixed>>,leftover:array<string,string>}
     */
    public static function mapWith(array $d, array $tokens, bool $snap = true, string $where = 'the converted block'): array
    {
        $attrs = [];
        $style = [];
        $warnings = [];
        $leftover = [];
        $used = [];
        $seen = [];
        $raw = static function (string $key, string $value, ?array $near, string $type) use (&$warnings, &$seen, $where): void {
            // One warning per element and value (four equal padding sides are one finding).
            if ($near !== null && !isset($seen[$type . '|' . $value])) {
                $seen[$type . '|' . $value] = true;
                $warnings[] = Result::blockWarning(ErrorCodes::GB_RAW_VALUE, ['key' => $key, 'path' => $where, 'value' => $value, 'preset' => $near['slug'], 'type' => $type]);
            }
        };

        // Colours.
        foreach (['color' => ['textColor', 'text'], 'background-color' => ['backgroundColor', 'background']] as $prop => [$presetAttr, $styleKey]) {
            if (!isset($d[$prop])) {
                continue;
            }
            $used[$prop] = true;
            $v = trim($d[$prop]);
            if (self::isNone($v)) {
                continue;
            }
            [$slug, $near, $value] = self::snapColor($v, $tokens, $snap);
            if ($value === null) {
                $leftover[$prop] = $v;
                continue;
            }
            if ($slug !== null) {
                $attrs[$presetAttr] = $slug;
            } else {
                $style['color'][$styleKey] = $value;
                $raw("style.color.{$styleKey}", $value, $near, 'color');
            }
        }

        // Background image: gradient or url().
        if (isset($d['background-image'])) {
            $used['background-image'] = true;
            $v = trim($d['background-image']);
            if (!self::isNone($v)) {
                $layers = CssCascade::splitTop($v, ',');
                $gradients = array_values(array_filter($layers, static fn (string $l): bool => stripos($l, 'gradient(') !== false));
                $urls = array_values(array_filter(array_map([self::class, 'url'], $layers)));
                if ($urls !== []) {
                    $style['background']['backgroundImage'] = ['url' => $urls[0]];
                    foreach (['background-size' => 'backgroundSize', 'background-position' => 'backgroundPosition', 'background-repeat' => 'backgroundRepeat'] as $p => $k) {
                        if (isset($d[$p]) && !self::isNone($d[$p])) {
                            $style['background'][$k] = $p === 'background-repeat' ? $d[$p] : trim($d[$p]);
                            $used[$p] = true;
                        }
                    }
                    if ($gradients !== []) {
                        $leftover['background-image'] = $v;
                    }
                } elseif (count($gradients) === 1) {
                    $slug = $snap ? self::presetByText($gradients[0], (array) ($tokens['gradients'] ?? [])) : null;
                    if ($slug !== null) {
                        $attrs['gradient'] = $slug;
                    } else {
                        $style['color']['gradient'] = $gradients[0];
                    }
                } else {
                    $leftover['background-image'] = $v;
                }
            }
        }
        foreach (['background-size', 'background-position', 'background-repeat'] as $p) {
            if (isset($d[$p]) && !isset($used[$p])) {
                $used[$p] = true; // meaningless without an image
            }
        }

        // Typography.
        if (isset($d['font-size'])) {
            $used['font-size'] = true;
            $v = trim($d['font-size']);
            [$slug, $near] = self::snapSize($v, (array) ($tokens['font_sizes'] ?? []), $snap, self::SIZE_TOLERANCE);
            if ($slug !== null) {
                $attrs['fontSize'] = $slug;
            } elseif (!self::isNone($v)) {
                $style['typography']['fontSize'] = $v;
                $raw('style.typography.fontSize', $v, $near, 'font-size');
            }
        }
        if (isset($d['font-family'])) {
            $used['font-family'] = true;
            $v = trim($d['font-family']);
            $slug = $snap ? self::snapFamily($v, (array) ($tokens['font_families'] ?? [])) : null;
            if ($slug !== null) {
                $attrs['fontFamily'] = $slug;
            } elseif (!self::isNone($v)) {
                $style['typography']['fontFamily'] = $v;
                $near = !$snap ? self::snapFamily($v, (array) ($tokens['font_families'] ?? [])) : null;
                $raw('style.typography.fontFamily', $v, $near !== null ? ['slug' => $near] : null, 'font-family');
            }
        }
        $typo = ['font-weight' => 'fontWeight', 'font-style' => 'fontStyle', 'line-height' => 'lineHeight', 'letter-spacing' => 'letterSpacing', 'text-transform' => 'textTransform', 'text-decoration' => 'textDecoration', 'text-decoration-line' => 'textDecoration'];
        foreach ($typo as $p => $k) {
            if (!isset($d[$p])) {
                continue;
            }
            $used[$p] = true;
            $v = trim($d[$p]);
            if (in_array(strtolower($v), ['inherit', 'initial', 'unset', 'normal'], true) && $p !== 'font-style') {
                continue;
            }
            if ($p === 'font-weight') {
                $v = ['bold' => '700', 'bolder' => '800', 'lighter' => '300'][strtolower($v)] ?? $v;
            }
            if (in_array($p, ['text-decoration', 'text-decoration-line'], true)) {
                $v = strtolower(explode(' ', $v)[0]);
                if (!in_array($v, ['underline', 'line-through', 'none', 'overline'], true) || $v === 'none') {
                    continue;
                }
            }
            if ($p === 'font-style' && strtolower($v) === 'normal') {
                continue;
            }
            if ($p === 'text-transform' && strtolower($v) === 'none') {
                continue;
            }
            $style['typography'][$k] = $v;
        }

        // Spacing.
        foreach (['padding', 'margin'] as $box) {
            $sides = [];
            foreach (self::SIDES as $s) {
                $p = "{$box}-{$s}";
                if (!isset($d[$p])) {
                    continue;
                }
                $used[$p] = true;
                $v = trim($d[$p]);
                if ($box === 'margin' && in_array($s, ['left', 'right'], true)) {
                    continue; // layout (auto centring) is the converter's
                }
                if (self::isZero($v) || strtolower($v) === 'auto' || self::isNone($v)) {
                    continue;
                }
                [$slug, $near] = self::snapSize($v, (array) ($tokens['spacing_sizes'] ?? []), $snap, self::SPACING_TOLERANCE);
                $sides[$s] = $slug !== null ? "var:preset|spacing|{$slug}" : $v;
                if ($slug === null) {
                    $raw("style.spacing.{$box}.{$s}", $v, $near, 'spacing');
                }
            }
            if ($sides !== []) {
                $style['spacing'][$box] = $sides;
            }
        }
        $gaps = [];
        foreach (['row-gap' => 'top', 'column-gap' => 'left'] as $p => $k) {
            if (!isset($d[$p])) {
                continue;
            }
            $used[$p] = true;
            $v = trim($d[$p]);
            if (strtolower($v) === 'normal') {
                continue;
            }
            [$slug] = self::snapSize($v, (array) ($tokens['spacing_sizes'] ?? []), $snap, self::SPACING_TOLERANCE);
            $gaps[$k] = $slug !== null ? "var:preset|spacing|{$slug}" : $v;
        }
        if ($gaps !== []) {
            $style['spacing']['blockGap'] = count($gaps) === 2 && $gaps['top'] !== $gaps['left'] ? $gaps : (string) reset($gaps);
        }

        // Border.
        $border = [];
        foreach (self::SIDES as $s) {
            $side = [];
            foreach (['width', 'style', 'color'] as $k) {
                $p = "border-{$s}-{$k}";
                if (isset($d[$p])) {
                    $used[$p] = true;
                    $side[$k] = trim($d[$p]);
                }
            }
            if ($side === [] || strtolower($side['style'] ?? 'solid') === 'none' || self::isZero($side['width'] ?? '1px')) {
                continue;
            }
            $border[$s] = $side;
        }
        if ($border !== []) {
            $all = count($border) === 4 && count(array_unique(array_map('json_encode', $border))) === 1;
            if ($all) {
                $b = $border['top'];
                if (isset($b['color'])) {
                    [$slug, $near, $value] = self::snapColor($b['color'], $tokens, $snap);
                    if ($slug !== null) {
                        $attrs['borderColor'] = $slug;
                    } elseif ($value !== null) {
                        $style['border']['color'] = $value;
                        $raw('style.border.color', $value, $near, 'color');
                    }
                }
                foreach (['width', 'style'] as $k) {
                    if (isset($b[$k])) {
                        $style['border'][$k] = $b[$k];
                    }
                }
            } else {
                foreach ($border as $s => $b) {
                    if (isset($b['color'])) {
                        [$slug, , $value] = self::snapColor($b['color'], $tokens, $snap);
                        $b['color'] = $slug !== null ? "var:preset|color|{$slug}" : ($value ?? $b['color']);
                    }
                    $style['border'][$s] = $b;
                }
            }
        }
        $corners = ['border-top-left-radius' => 'topLeft', 'border-top-right-radius' => 'topRight', 'border-bottom-left-radius' => 'bottomLeft', 'border-bottom-right-radius' => 'bottomRight'];
        $radius = [];
        foreach ($corners as $p => $k) {
            if (isset($d[$p])) {
                $used[$p] = true;
                $radius[$k] = trim($d[$p]);
            }
        }
        if ($radius !== [] && array_filter($radius, static fn (string $r): bool => !self::isZero($r)) !== []) {
            $style['border']['radius'] = count($radius) === 4 && count(array_unique($radius)) === 1 ? reset($radius) : $radius;
        }

        // Shadow.
        if (isset($d['box-shadow'])) {
            $used['box-shadow'] = true;
            $v = trim($d['box-shadow']);
            if (!self::isNone($v)) {
                $slug = $snap ? self::presetByText($v, (array) ($tokens['shadows'] ?? [])) : null;
                $style['shadow'] = $slug !== null ? "var:preset|shadow|{$slug}" : $v;
            }
        }

        // Dimensions.
        if (isset($d['min-height']) && !self::isZero($d['min-height']) && !self::isNone($d['min-height'])) {
            $style['dimensions']['minHeight'] = trim($d['min-height']);
        }
        $used['min-height'] = true;
        if (isset($d['aspect-ratio']) && !self::isNone($d['aspect-ratio'])) {
            $style['dimensions']['aspectRatio'] = str_replace(' ', '', trim($d['aspect-ratio']));
        }
        $used['aspect-ratio'] = true;

        foreach ($d as $p => $v) {
            if (isset($used[$p]) || in_array($p, self::LAYOUT, true) || in_array($p, self::IGNORED, true) || str_starts_with($p, '-webkit-') || str_starts_with($p, '-moz-') || str_starts_with($p, '-ms-')) {
                continue;
            }
            $leftover[$p] = $v;
        }

        if ($style !== []) {
            $attrs['style'] = $style;
        }
        return ['attrs' => $attrs, 'warnings' => $warnings, 'leftover' => $leftover];
    }

    /** `url(...)` of one background layer, else null. */
    public static function url(string $layer): ?string
    {
        if (preg_match('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', $layer, $m) !== 1) {
            return null;
        }
        $u = trim($m[2]);
        return $u === '' || str_starts_with(strtolower($u), 'data:') && strlen($u) > 2048 ? null : $u;
    }

    public static function isNone(string $v): bool
    {
        return in_array(strtolower(trim($v)), ['none', 'transparent', 'inherit', 'initial', 'unset', 'currentcolor', 'revert', 'auto'], true);
    }

    public static function isZero(string $v): bool
    {
        return preg_match('/^-?0*\.?0+(px|rem|em|%|vh|vw)?$/i', trim($v)) === 1;
    }

    /**
     * RGBA of a CSS colour (hex, rgb[a](), hsl[a](), named), else null.
     *
     * @return array{0:float,1:float,2:float,3:float}|null
     */
    public static function rgba(string $v): ?array
    {
        $v = strtolower(trim($v));
        if (isset(self::NAMED[$v])) {
            $v = '#' . self::NAMED[$v];
        }
        if (preg_match('/^#([0-9a-f]{3,8})$/', $v, $m) === 1) {
            $h = $m[1];
            if (strlen($h) === 3 || strlen($h) === 4) {
                $h = implode('', array_map(static fn (string $c): string => $c . $c, str_split($h)));
            }
            if (strlen($h) !== 6 && strlen($h) !== 8) {
                return null;
            }
            return [(float) hexdec(substr($h, 0, 2)), (float) hexdec(substr($h, 2, 2)), (float) hexdec(substr($h, 4, 2)), strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0];
        }
        if (preg_match('/^(rgba?|hsla?)\(\s*([^)]*)\)$/', $v, $m) === 1) {
            $parts = preg_split('/[\s,\/]+/', trim($m[2])) ?: [];
            if (count($parts) < 3) {
                return null;
            }
            $alpha = isset($parts[3]) ? (str_ends_with($parts[3], '%') ? (float) $parts[3] / 100 : (float) $parts[3]) : 1.0;
            if ($m[1][0] === 'r') {
                $c = array_map(static fn (string $p): float => str_ends_with($p, '%') ? (float) $p * 2.55 : (float) $p, array_slice($parts, 0, 3));
                return [$c[0], $c[1], $c[2], $alpha];
            }
            [$r, $g, $b] = self::hslToRgb((float) $parts[0], (float) $parts[1] / 100, (float) $parts[2] / 100);
            return [$r, $g, $b, $alpha];
        }
        return null;
    }

    /** @return array{0:float,1:float,2:float} */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        $h = fmod(fmod($h, 360) + 360, 360) / 360;
        if ($s == 0.0) {
            return [$l * 255, $l * 255, $l * 255];
        }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): float {
            $t = $t < 0 ? $t + 1 : ($t > 1 ? $t - 1 : $t);
            if ($t < 1 / 6) {
                return $p + ($q - $p) * 6 * $t;
            }
            if ($t < 1 / 2) {
                return $q;
            }
            if ($t < 2 / 3) {
                return $p + ($q - $p) * (2 / 3 - $t) * 6;
            }
            return $p;
        };
        return [$f($h + 1 / 3) * 255, $f($h) * 255, $f($h - 1 / 3) * 255];
    }

    /** Lower-case #rrggbb of an opaque colour. */
    public static function hex(array $rgba): string
    {
        return sprintf('#%02x%02x%02x', (int) round($rgba[0]), (int) round($rgba[1]), (int) round($rgba[2]));
    }

    /** CIE76 ΔE between two sRGB colours. */
    public static function deltaE(array $a, array $b): float
    {
        [$l1, $a1, $b1] = self::lab($a);
        [$l2, $a2, $b2] = self::lab($b);
        return sqrt(($l1 - $l2) ** 2 + ($a1 - $a2) ** 2 + ($b1 - $b2) ** 2);
    }

    /** @return array{0:float,1:float,2:float} */
    private static function lab(array $rgb): array
    {
        $lin = array_map(static function (float $c): float {
            $c /= 255;
            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, [$rgb[0], $rgb[1], $rgb[2]]);
        $x = ($lin[0] * 0.4124 + $lin[1] * 0.3576 + $lin[2] * 0.1805) / 0.95047;
        $y = $lin[0] * 0.2126 + $lin[1] * 0.7152 + $lin[2] * 0.0722;
        $z = ($lin[0] * 0.0193 + $lin[1] * 0.1192 + $lin[2] * 0.9505) / 1.08883;
        $f = static fn (float $t): float => $t > 0.008856 ? $t ** (1 / 3) : 7.787 * $t + 16 / 116;
        return [116 * $f($y) - 16, 500 * ($f($x) - $f($y)), 200 * ($f($y) - $f($z))];
    }

    /**
     * [slug when snapped, nearest preset row within 2× tolerance (for gb_raw_value), the raw value to keep].
     * The raw value is #rrggbb for opaque colours, the source text otherwise; null when not a colour.
     *
     * @param array<string,mixed> $tokens
     * @return array{0:?string,1:?array,2:?string}
     */
    public static function snapColor(string $v, array $tokens, bool $snap): array
    {
        $rgba = self::rgba($v);
        if ($rgba === null) {
            return [null, null, null];
        }
        $value = $rgba[3] >= 1.0 ? self::hex($rgba) : trim($v);
        if ($rgba[3] < 1.0) {
            return [null, null, $value];
        }
        $best = null;
        $bestD = INF;
        foreach ((array) ($tokens['palette'] ?? []) as $row) {
            $c = is_string($row['value'] ?? null) ? self::rgba($row['value']) : null;
            if ($c === null || $c[3] < 1.0) {
                continue;
            }
            $dE = self::deltaE($rgba, $c);
            if ($dE < $bestD) {
                $bestD = $dE;
                $best = $row;
            }
        }
        if ($best !== null && $snap && $bestD <= self::COLOR_TOLERANCE) {
            return [(string) $best['slug'], null, $value];
        }
        $near = $best !== null && $bestD <= ($snap ? 2 * self::COLOR_TOLERANCE : self::COLOR_TOLERANCE) ? $best : null;
        return [null, $near, $value];
    }

    /**
     * Size of a CSS length in px for comparisons: px, rem/em (16px), pt; clamp()/min()/max() take their
     * largest length (the desktop value). Null otherwise.
     */
    public static function sizePx(string $v): ?float
    {
        $v = strtolower(trim($v));
        if (preg_match('/^(clamp|max|min)\((.*)\)$/', $v, $m) === 1) {
            $vals = [];
            foreach (CssCascade::splitTop($m[2], ',') as $p) {
                $px = self::sizePx($p);
                if ($px !== null) {
                    $vals[] = $px;
                }
            }
            return $vals === [] ? null : ($m[1] === 'min' ? min($vals) : max($vals));
        }
        if (preg_match('/^(-?[0-9]*\.?[0-9]+)(px|rem|em|pt)$/', $v, $m) !== 1) {
            return null;
        }
        return match ($m[2]) {
            'rem', 'em' => (float) $m[1] * 16,
            'pt' => (float) $m[1] * 4 / 3,
            default => (float) $m[1],
        };
    }

    /**
     * [slug when snapped, nearest row for gb_raw_value] for a font size or spacing value.
     *
     * @param list<array<string,mixed>> $presets
     * @return array{0:?string,1:?array}
     */
    public static function snapSize(string $v, array $presets, bool $snap, float $tolerance): array
    {
        $px = self::sizePx($v);
        if ($px === null || $px <= 0) {
            return [null, null];
        }
        $best = null;
        $bestD = INF;
        foreach ($presets as $row) {
            $pv = $row['value'] ?? null;
            if (is_array($row['fluid'] ?? null) && is_string($row['fluid']['max'] ?? null)) {
                $pv = $row['fluid']['max'];
            }
            $ppx = is_string($pv) ? self::sizePx($pv) : null;
            if ($ppx === null || $ppx <= 0) {
                continue;
            }
            // A fluid preset spans min..max (the size it takes between the narrowest and widest viewport): a
            // value inside that range is that preset (TT25 large is 18-22px, so 1.25rem is large).
            $min = self::fluidMinPx($row);
            if ($min !== null && $min > 0 && $min < $ppx && $px >= $min && $px <= $ppx) {
                $d = 0.0;
            } elseif ($min !== null && $min > 0 && $min < $ppx && $px < $min) {
                $d = ($min - $px) / $min;
            } else {
                $d = abs($px - $ppx) / $ppx;
            }
            if ($d < $bestD) {
                $bestD = $d;
                $best = $row;
            }
        }
        if ($best !== null && $snap && $bestD <= $tolerance) {
            return [(string) $best['slug'], null];
        }
        $near = $best !== null && $bestD <= ($snap ? 2 * $tolerance : $tolerance) ? $best : null;
        return [null, $near];
    }

    /**
     * The smallest size of a fluid preset in px: `fluid.min` (theme.json), or the first argument of a clamp()
     * value (a resolved fluid size); null when the preset is not fluid.
     *
     * @param array<string,mixed> $row
     */
    public static function fluidMinPx(array $row): ?float
    {
        if (is_array($row['fluid'] ?? null) && is_string($row['fluid']['min'] ?? null)) {
            return self::sizePx($row['fluid']['min']);
        }
        $v = is_string($row['value'] ?? null) ? strtolower(trim($row['value'])) : '';
        if (preg_match('/^clamp\((.*)\)$/', $v, $m) === 1) {
            $parts = CssCascade::splitTop($m[1], ',');
            return count($parts) === 3 ? self::sizePx(trim($parts[0])) : null;
        }
        return null;
    }

    /**
     * The font-family preset whose first family (or slug) is the value's first family.
     *
     * @param list<array<string,mixed>> $presets
     */
    public static function snapFamily(string $v, array $presets): ?string
    {
        $first = self::firstFamily($v);
        if ($first === '') {
            return null;
        }
        foreach ($presets as $row) {
            $pf = is_string($row['value'] ?? null) ? self::firstFamily($row['value']) : '';
            if ($pf === $first || strtolower((string) ($row['slug'] ?? '')) === str_replace(' ', '-', $first) || strtolower((string) ($row['name'] ?? '')) === $first) {
                return (string) $row['slug'];
            }
        }
        // System stacks: -apple-system / BlinkMacSystemFont / system-ui match a preset that contains one.
        if (in_array($first, ['-apple-system', 'blinkmacsystemfont', 'system-ui'], true)) {
            foreach ($presets as $row) {
                if (is_string($row['value'] ?? null) && preg_match('/-apple-system|system-ui/i', $row['value']) === 1) {
                    return (string) $row['slug'];
                }
            }
        }
        return null;
    }

    public static function firstFamily(string $v): string
    {
        $parts = CssCascade::splitTop($v, ',');
        return strtolower(trim((string) ($parts[0] ?? ''), " \t\n\"'"));
    }

    /**
     * The preset whose value is the same text (whitespace and case normalised).
     *
     * @param list<array<string,mixed>> $presets
     */
    public static function presetByText(string $v, array $presets): ?string
    {
        $norm = static fn (string $s): string => strtolower((string) preg_replace(['/\s+/', '/\s*([(),])\s*/'], [' ', '$1'], trim($s)));
        foreach ($presets as $row) {
            if (is_string($row['value'] ?? null) && $norm($row['value']) === $norm($v)) {
                return (string) $row['slug'];
            }
        }
        return null;
    }
}
