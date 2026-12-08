<?php
/**
 * Block supports serialized into stored markup exactly as the editor's save() does (02 §6.2), ported from
 * the `blocks.getSaveContent.extraProps` filters of `@wordpress/block-editor` and the style engine of
 * `@wordpress/style-engine` (WordPress 7.1.5: wp-includes/js/dist/block-editor.js, style-engine.js; sources
 * packages/block-editor/src/hooks/{index,utils,align,text-align,anchor,aria-label,custom-class-name,border,
 * custom-css,fit-text,color,style,font-family,font-size,generated-class-name}.js and
 * packages/style-engine/src/styles/*, Gutenberg 89408c2b on wp/7.1).
 *
 * The filter order is that of createBlockSaveFilter() (hooks/index.js): align, textAlign, anchor, ariaLabel,
 * customClassName, border, customCSS, fitText, color, style, fontFamily, fontSize; each runs only when one
 * of its attribute keys is truthy (hooks/utils.js extraPropsFromHooks). Then `wp-block-<name>` is put first
 * (generated-class-name.js) and an empty className is dropped (both priority 10, in that order).
 *
 * Saved: colour / gradient / border-colour / font-size / font-family classes, has-text-color,
 * has-background, has-link-color, has-border-color, has-text-align-*, align*, has-custom-css, has-fit-text,
 * custom classes, id (anchor), aria-label, and inline border, colour, dimensions (not aspectRatio), outline,
 * spacing, typography and shadow. Never saved (render time, 02 §6.2): layout and blockGap, element colours
 * other than the has-link-color class, background support, aspect ratio, custom CSS itself, `@tablet` /
 * `@mobile`, pseudo states, position, duotone; none of them is in the style engine's definitions or they are
 * skipped on save (hooks/style.js skipSerializationPathsSave).
 *
 * Owner: GB-SUPPORTS. Spec: 02 §6.2. Pure: no WordPress functions, no site state.
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

final class Supports
{
    /** hooks/align.js ALL_ALIGNMENTS / WIDE_ALIGNMENTS. */
    private const ALL_ALIGNMENTS = ['left', 'center', 'right', 'wide', 'full'];
    private const WIDE_ALIGNMENTS = ['wide', 'full'];

    /** hooks/style.js styleSupportKeys (TYPOGRAPHY_SUPPORT_KEYS, border, color, dimensions, background, spacing, shadow). */
    private const STYLE_SUPPORT_KEYS = [
        'typography.lineHeight', 'typography.fontSize', 'typography.__experimentalFontStyle',
        'typography.__experimentalFontWeight', 'typography.__experimentalFontFamily', 'typography.textAlign',
        'typography.textColumns', 'typography.__experimentalTextDecoration', 'typography.textIndent',
        'typography.__experimentalWritingMode', 'typography.__experimentalTextTransform',
        'typography.__experimentalLetterSpacing', 'typography.fitText',
        '__experimentalBorder', 'color', 'dimensions', 'background', 'spacing', 'shadow',
    ];

    /** hooks/style.js skipSerializationPathsSave (indicator => style path), in order. */
    private const SKIP_PATHS_SAVE = [
        '__experimentalBorder.__experimentalSkipSerialization' => ['border'],
        'color.__experimentalSkipSerialization' => ['color'],
        'typography.__experimentalSkipSerialization' => ['typography'],
        'dimensions.__experimentalSkipSerialization' => ['dimensions'],
        'spacing.__experimentalSkipSerialization' => ['spacing'],
        'shadow.__experimentalSkipSerialization' => ['shadow'],
        'dimensions.aspectRatio' => ['dimensions', 'aspectRatio'],
        'background' => ['background'],
    ];

    /** Indicators skipped on save whatever the block says (skipSerializationPathsSaveChecks). */
    private const SKIP_ALWAYS = ['dimensions.aspectRatio', 'background'];

    /**
     * {class: list<string>, style: string, attributes: array<string,string>} for the wrapper of $block
     * given $attrs and the type's $supports: what the support filters add to a save() that passes no props of
     * its own (`useBlockProps.save()`), `wp-block-<name>` included when the type keeps the className support.
     */
    public function serialize(string $block, array $attrs, array $supports): array
    {
        $props = self::saveProps($block, $attrs, $supports, []);
        $class = isset($props['className']) && is_string($props['className']) && $props['className'] !== ''
            ? explode(' ', $props['className']) : [];
        $style = isset($props['style']) && is_array($props['style']) ? (string) Element::style($props['style']) : '';
        $attributes = [];
        foreach ($props as $k => $v) {
            if ($k === 'className' || $k === 'style' || $v === null) {
                continue;
            }
            $attributes[(string) $k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        return ['class' => $class, 'style' => $style, 'attributes' => $attributes];
    }

    /**
     * The wrapper props after the save filters: blocks.getSaveContent.extraProps over the props a save()
     * passes to useBlockProps.save() (packages/blocks/src/api/serializer.tsx getBlockProps). $props is an
     * ordered map in React spelling; `style` is a camelCase map. Pure static helper for the generators.
     *
     * @param array<string,mixed> $props
     * @return array<string,mixed>
     */
    public static function saveProps(string $block, array $attrs, array $supports, array $props): array
    {
        $needed = static function (array $keys) use ($attrs): array {
            $out = [];
            foreach ($keys as $k) {
                if (self::truthy($attrs[$k] ?? null)) {
                    $out[$k] = $attrs[$k];
                }
            }
            return $out;
        };
        $has = static fn (string $f, $default = null): bool => self::truthy(self::support($supports, $f, $default));

        // align (hooks/align.js addAssignedAlign).
        $a = $needed(['align']);
        if ($a && $has('align', false)) {
            $valid = self::validAlignments(self::support($supports, 'align'), $has('alignWide', true));
            if (in_array($a['align'], $valid, true)) {
                $props['className'] = self::clsx('align' . $a['align'], $props['className'] ?? null);
            }
        }
        // textAlign (hooks/text-align.js addAssignedTextAlign).
        $a = $needed(['style']);
        if ($a && $has('typography.textAlign', false)) {
            $textAlign = $a['style']['typography']['textAlign'] ?? null;
            if (self::truthy($textAlign)) {
                $valid = self::validTextAlignments(self::support($supports, 'typography.textAlign'));
                if (in_array($textAlign, $valid, true) && !self::skips($supports, 'typography', 'textAlign')) {
                    $props['className'] = self::clsx('has-text-align-' . $textAlign, $props['className'] ?? null);
                }
            }
        }
        // anchor (hooks/anchor.js).
        $a = $needed(['anchor']);
        if ($a && $has('anchor')) {
            $props['id'] = $a['anchor'] === '' ? null : $a['anchor'];
        }
        // ariaLabel (hooks/aria-label.js).
        $a = $needed(['ariaLabel']);
        if ($a && $has('ariaLabel') && !self::truthy(self::skips($supports, 'ariaLabel', 'ariaLabel'))) {
            $props['aria-label'] = $a['ariaLabel'] === '' ? null : $a['ariaLabel'];
        }
        // customClassName (hooks/custom-class-name.js).
        $a = $needed(['className']);
        if ($a && $has('customClassName', true)) {
            $props['className'] = self::clsx($props['className'] ?? null, $a['className']);
        }
        // border colour classes (hooks/border.js addSaveProps).
        $a = $needed(['borderColor', 'style']);
        if ($a && self::hasBorderSupport($supports, 'color') && !self::truthy(self::skips($supports, '__experimentalBorder', 'color'))) {
            $new = self::clsx($props['className'] ?? null, self::borderClasses($a));
            $props['className'] = $new !== '' ? $new : null;
        }
        // has-custom-css marker (hooks/custom-css.js; the CSS itself is render time, custom-css.php).
        $a = $needed(['style']);
        if ($a && $has('customCSS', true)) {
            $css = $a['style']['css'] ?? null;
            if (is_string($css) && trim($css) !== '') {
                $cur = $props['className'] ?? null;
                $props['className'] = self::truthy($cur) ? $cur . ' has-custom-css' : 'has-custom-css';
            }
        }
        // has-fit-text (hooks/fit-text.js).
        $a = $needed(['fitText', 'fontSize', 'style']);
        if ($a && $has('typography.fitText') && self::truthy($a['fitText'] ?? null)) {
            $cur = $props['className'] ?? null;
            $props['className'] = self::truthy($cur) ? $cur . ' has-fit-text' : 'has-fit-text';
        }
        // colour classes (hooks/color.js addSaveProps).
        $a = $needed(['backgroundColor', 'textColor', 'gradient', 'style']);
        if ($a && self::hasColorSupport($supports) && !self::truthy(self::skips($supports, 'color', null))) {
            $props = self::colorSaveProps($props, $supports, $a);
        }
        // inline styles (hooks/style.js addSaveProps).
        $a = $needed(['style']);
        if ($a && self::hasStyleSupport($supports)) {
            $style = $a['style'];
            foreach (self::SKIP_PATHS_SAVE as $indicator => $path) {
                $skip = in_array($indicator, self::SKIP_ALWAYS, true) ? true : self::support($supports, $indicator);
                if ($skip === true) {
                    $style = self::omit($style, $path);
                }
                if (is_array($skip)) {
                    foreach ($skip as $feature) {
                        $feature = $feature === 'gradients' ? 'gradient' : $feature;
                        $style = self::omit($style, array_merge($path, [(string) $feature]));
                    }
                }
            }
            $own = isset($props['style']) && is_array($props['style']) ? $props['style'] : [];
            $props['style'] = array_merge(self::inlineStyles(is_array($style) ? $style : []), $own);
        }
        // font family class (hooks/font-family.js).
        $a = $needed(['fontFamily']);
        if ($a && $has('typography.__experimentalFontFamily') && !self::truthy(self::skips($supports, 'typography', 'fontFamily'))) {
            $props['className'] = self::tokenList($props['className'] ?? null, 'has-' . self::kebabCase((string) $a['fontFamily']) . '-font-family');
        }
        // font size class (hooks/font-size.js); TokenList also dedupes and trims the whole className.
        $a = $needed(['fontSize', 'style']);
        if ($a && $has('typography.fontSize') && !self::truthy(self::skips($supports, 'typography', 'fontSize'))) {
            $props['className'] = self::tokenList($props['className'] ?? null, self::fontSizeClass($a['fontSize'] ?? null));
        }
        // The generated class (generated-class-name.js), then an emptied className is dropped (hooks/utils.js):
        // both at priority 10, the generated class registered first (block-editor.js 7.1.5), so a className key
        // a hook created early keeps its place.
        if (self::truthy(self::support($supports, 'className', true))) {
            $default = self::defaultClassName($block);
            if (isset($props['className']) && is_string($props['className'])) {
                $tokens = array_merge([$default], explode(' ', $props['className']));
                $props['className'] = trim(implode(' ', array_values(array_unique($tokens))));
            } else {
                $props['className'] = $default;
            }
        }
        if (array_key_exists('className', $props) && !self::truthy($props['className'])) {
            unset($props['className']);
        }
        return $props;
    }

    /** getBlockDefaultClassName(): `wp-block-<name>` with the `core/` namespace dropped (blocks/src/api/serializer.tsx). */
    public static function defaultClassName(string $block): string
    {
        $c = preg_replace('/\//', '-', $block, 1);
        return 'wp-block-' . preg_replace('/^core-/', '', (string) $c);
    }

    /** __experimentalGetElementClassName(): `wp-element-<element>` (blocks/src/api/utils.ts). */
    public static function elementClass(string $element): string
    {
        return 'wp-element-' . $element;
    }

    /**
     * getInlineStyles(): the style engine's rules for a style object, as a camelCase map in definition order
     * (style-engine/src/styles/index.ts: border, color, dimensions, outline, spacing, typography, shadow,
     * background). Values reference presets as var(--wp--preset--…) (getCSSValueFromRawStyle).
     *
     * @return array<string,mixed>
     */
    public static function inlineStyles(array $style): array
    {
        $out = [];
        $rule = static function (array $path, string $key) use ($style, &$out): void {
            $v = self::path($style, $path);
            if (self::truthy($v)) {
                $out[$key] = self::cssValue($v);
            }
        };
        $box = static function (array $path, string $default, string $individual, array $sides) use ($style, &$out): void {
            $v = self::path($style, $path);
            if (!self::truthy($v)) {
                return;
            }
            if (is_string($v)) {
                $out[$default] = self::cssValue($v);
                return;
            }
            if (!is_array($v)) {
                return;
            }
            foreach ($sides as $side) {
                $sv = self::cssValue($v[$side] ?? null);
                if (self::truthy($sv)) {
                    $out[str_replace('%s', ucfirst($side), $individual)] = $sv;
                }
            }
        };
        // border/index.ts
        $rule(['border', 'color'], 'borderColor');
        $rule(['border', 'style'], 'borderStyle');
        $rule(['border', 'width'], 'borderWidth');
        $box(['border', 'radius'], 'borderRadius', 'border%sRadius', ['topLeft', 'topRight', 'bottomLeft', 'bottomRight']);
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            foreach (['color', 'style', 'width'] as $k) {
                $rule(['border', $edge, $k], 'border' . ucfirst($edge) . ucfirst($k));
            }
        }
        // color/index.ts
        $rule(['color', 'text'], 'color');
        $rule(['color', 'gradient'], 'background');
        $rule(['color', 'background'], 'backgroundColor');
        // dimensions/index.ts
        foreach (['height', 'minHeight', 'minWidth', 'aspectRatio', 'width', 'objectFit'] as $k) {
            $rule(['dimensions', $k], $k);
        }
        // outline/index.ts
        $rule(['outline', 'color'], 'outlineColor');
        $rule(['outline', 'style'], 'outlineStyle');
        $rule(['outline', 'offset'], 'outlineOffset');
        $rule(['outline', 'width'], 'outlineWidth');
        // spacing/index.ts
        $box(['spacing', 'margin'], 'margin', 'margin%s', ['top', 'right', 'bottom', 'left']);
        $box(['spacing', 'padding'], 'padding', 'padding%s', ['top', 'right', 'bottom', 'left']);
        // typography/index.ts
        foreach (['fontFamily', 'fontSize', 'fontStyle', 'fontWeight', 'letterSpacing', 'lineHeight'] as $k) {
            $rule(['typography', $k], $k);
        }
        $rule(['typography', 'textColumns'], 'columnCount');
        foreach (['textDecoration', 'textIndent', 'textShadow', 'textTransform', 'writingMode'] as $k) {
            $rule(['typography', $k], $k);
        }
        // shadow/index.ts
        $rule(['shadow'], 'boxShadow');
        // background/index.ts
        $bgImage = self::path($style, ['background', 'backgroundImage']);
        $gradient = self::cssValue(self::path($style, ['background', 'gradient']));
        $gradient = self::truthy($gradient) ? $gradient : '';
        if (self::truthy($bgImage) || $gradient !== '') {
            $img = is_array($bgImage) && self::truthy($bgImage['url'] ?? null)
                ? "url( '" . self::encodeUri(rawurldecode((string) $bgImage['url'])) . "' )"
                : self::cssValue($bgImage);
            $value = implode(', ', array_filter([$gradient, $img], [self::class, 'truthy']));
            if ($value !== '') {
                $out['backgroundImage'] = $value;
            }
        }
        foreach (['backgroundPosition', 'backgroundRepeat', 'backgroundSize', 'backgroundAttachment'] as $k) {
            $rule(['background', $k], $k);
        }
        return $out;
    }

    /** getCSSValueFromRawStyle(): `var:preset|color|primary` → `var(--wp--preset--color--primary)`. */
    public static function cssValue($value)
    {
        if (is_string($value) && strpos($value, 'var:') === 0) {
            $parts = explode('|', substr($value, 4));
            $parts = array_map(static fn ($p) => self::styleEngineKebab($p), $parts);
            return 'var(--wp--' . implode('--', $parts) . ')';
        }
        return $value;
    }

    /**
     * getColorClassesAndStyles() (hooks/use-color-props.js), for blocks that serialize colour on an inner
     * element.
     *
     * @return array{className: ?string, style: array<string,mixed>}
     */
    public static function colorClassesAndStyles(array $attrs): array
    {
        $style = is_array($attrs['style'] ?? null) ? $attrs['style'] : [];
        $bgClass = self::colorClass('background-color', $attrs['backgroundColor'] ?? null);
        $textClass = self::colorClass('color', $attrs['textColor'] ?? null);
        $gradientClass = self::gradientClass($attrs['gradient'] ?? null);
        $hasGradient = self::truthy($gradientClass) || self::truthy($style['color']['gradient'] ?? null);
        $class = self::clsx($textClass, $gradientClass, [
            [(string) $bgClass, !$hasGradient && self::truthy($bgClass)],
            ['has-text-color', self::truthy($attrs['textColor'] ?? null) || self::truthy($style['color']['text'] ?? null)],
            ['has-background', self::truthy($attrs['backgroundColor'] ?? null) || self::truthy($style['color']['background'] ?? null)
                || self::truthy($attrs['gradient'] ?? null) || self::truthy($style['color']['gradient'] ?? null)],
            ['has-link-color', self::truthy($style['elements']['link']['color'] ?? null)],
        ]);
        $color = is_array($style['color'] ?? null) ? $style['color'] : [];
        return ['className' => $class !== '' ? $class : null, 'style' => self::inlineStyles(['color' => $color])];
    }

    /**
     * getBorderClassesAndStyles() (hooks/use-border-props.js).
     *
     * @return array{className: ?string, style: array<string,mixed>}
     */
    public static function borderClassesAndStyles(array $attrs): array
    {
        $border = $attrs['style']['border'] ?? [];
        $class = self::borderClasses($attrs);
        return ['className' => $class !== '' ? $class : null, 'style' => self::inlineStyles(['border' => $border ?: []])];
    }

    /** getSpacingClassesAndStyles() (hooks/use-spacing-props.js): inline spacing only. */
    public static function spacingStyles(array $attrs): array
    {
        $spacing = $attrs['style']['spacing'] ?? [];
        return self::inlineStyles(['spacing' => $spacing ?: []]);
    }

    /** getShadowClassesAndStyles() (hooks/use-shadow-props.js): inline box-shadow only. */
    public static function shadowStyles(array $attrs): array
    {
        $shadow = $attrs['style']['shadow'] ?? '';
        return self::inlineStyles(['shadow' => $shadow ?: '']);
    }

    /**
     * getTypographyClassesAndStyles() without editor settings (hooks/use-typography-props.js), so a preset or
     * raw font size is used as given (fluid typography needs settings, getTypographyFontSizeValue).
     *
     * @return array{className: string, style: array<string,mixed>}
     */
    public static function typographyClassesAndStyles(array $attrs): array
    {
        $typo = is_array($attrs['style']['typography'] ?? null) ? $attrs['style']['typography'] : [];
        $size = $attrs['style']['typography']['fontSize'] ?? null;
        $typo['fontSize'] = $size;
        $family = self::truthy($attrs['fontFamily'] ?? null) ? 'has-' . self::kebabCase((string) $attrs['fontFamily']) . '-font-family' : '';
        $align = self::truthy($attrs['style']['typography']['textAlign'] ?? null) ? 'has-text-align-' . $attrs['style']['typography']['textAlign'] : '';
        return [
            'className' => self::clsx($family, $align, self::fontSizeClass($attrs['fontSize'] ?? null)),
            'style' => self::inlineStyles(['typography' => $typo]),
        ];
    }

    /** getColorClassName(): `has-<kebab slug>-<context>` (components/colors/utils.js). */
    public static function colorClass(string $context, $slug): ?string
    {
        if (!self::truthy($slug)) {
            return null;
        }
        return 'has-' . self::kebabCase((string) $slug) . '-' . $context;
    }

    /** __experimentalGetGradientClass(): the slug is not kebab-cased (components/gradients/use-gradient.js). */
    public static function gradientClass($slug): ?string
    {
        return self::truthy($slug) ? 'has-' . $slug . '-gradient-background' : null;
    }

    /** getFontSizeClass() (components/font-sizes/utils.js). */
    public static function fontSizeClass($slug): ?string
    {
        return self::truthy($slug) ? 'has-' . self::kebabCase((string) $slug) . '-font-size' : null;
    }

    /**
     * clsx(): truthy strings joined by a space; a list of [class, condition] pairs stands for an object
     * argument (in key order).
     */
    public static function clsx(...$args): string
    {
        $out = [];
        foreach ($args as $a) {
            if (is_array($a)) {
                foreach ($a as $pair) {
                    if (is_array($pair) && self::truthy($pair[1] ?? null) && (string) $pair[0] !== '') {
                        $out[] = (string) $pair[0];
                    }
                }
            } elseif (self::truthy($a)) {
                $out[] = is_bool($a) ? '' : (string) $a;
            }
        }
        return implode(' ', $out);
    }

    /** JS truthiness of a decoded JSON value. */
    public static function truthy($v): bool
    {
        if ($v === null || $v === false || $v === '' || $v === 0 || $v === 0.0) {
            return false;
        }
        if (is_float($v) && is_nan($v)) {
            return false;
        }
        return true;
    }

    /**
     * The kebabCase of `@wordpress/components` (utils/strings.js), used for colour, font-size and
     * font-family slugs: the first apostrophe removed, then change-case paramCase with ordinal-aware splits.
     */
    public static function kebabCase(string $str): string
    {
        $input = (string) preg_replace("/['\x{2019}]/u", '', $str, 1);
        return self::noCase($input, [
            '/(?!(?:1ST|2ND|3RD|[4-9]TH)(?![a-z]))([a-z0-9])([A-Z])/',
            '/(?!(?:1st|2nd|3rd|[4-9]th)(?![a-z]))([0-9])([a-z])/',
            '/([A-Za-z])([0-9])/',
            '/([A-Z])([A-Z][a-z])/',
        ]);
    }

    /** The style engine's kebabCase of a preset path segment (style-engine/src/styles/utils.ts). */
    public static function styleEngineKebab(string $str): string
    {
        return self::noCase($str, [
            '/([a-z0-9])([A-Z])/',
            '/([0-9])([a-z])/',
            '/([A-Za-z])([0-9])/',
            '/([A-Z])([A-Z][a-z])/',
        ]);
    }

    /** no-case with delimiter `-`, lower case, strip `[^A-Z0-9]+` (ASCII, case-insensitive). */
    private static function noCase(string $input, array $split): string
    {
        $r = (string) preg_replace($split, "$1\0$2", $input);
        $r = (string) preg_replace('/[^A-Z0-9]+/i', "\0", $r);
        $r = trim($r, "\0");
        return strtolower(implode('-', explode("\0", $r)));
    }

    /** getValueFromObjectPath over the supports (blocks store getBlockSupport). */
    public static function support(array $supports, string $feature, $default = null)
    {
        $v = $supports;
        foreach (explode('.', $feature) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return $default;
            }
            $v = $v[$k];
        }
        return $v ?? $default;
    }

    /** shouldSkipSerialization() (hooks/utils.js); with $feature null, the raw flag. */
    public static function skips(array $supports, string $featureSet, ?string $feature)
    {
        $support = self::support($supports, $featureSet);
        $skip = is_array($support) ? ($support['__experimentalSkipSerialization'] ?? null) : null;
        if (is_array($skip)) {
            return $feature !== null && in_array($feature, $skip, true);
        }
        return $skip;
    }

    private static function colorSaveProps(array $props, array $supports, array $a): array
    {
        $color = self::support($supports, 'color');
        $hasGradient = is_array($color) && self::truthy($color['gradients'] ?? null);
        $serialize = static fn (string $f): bool => !self::truthy(self::skips($supports, 'color', $f));
        $style = is_array($a['style'] ?? null) ? $a['style'] : [];
        $textClass = $serialize('text') ? self::colorClass('color', $a['textColor'] ?? null) : null;
        $gradientClass = $serialize('gradients') ? self::gradientClass($a['gradient'] ?? null) : null;
        $bgClass = $serialize('background') ? self::colorClass('background-color', $a['backgroundColor'] ?? null) : null;
        $serializeHasBackground = $serialize('background') || $serialize('gradients');
        $hasBackground = self::truthy($a['backgroundColor'] ?? null) || self::truthy($style['color']['background'] ?? null)
            || ($hasGradient && (self::truthy($a['gradient'] ?? null) || self::truthy($style['color']['gradient'] ?? null)));
        $new = self::clsx($props['className'] ?? null, $textClass, $gradientClass, [
            [(string) $bgClass, (!$hasGradient || !self::truthy($style['color']['gradient'] ?? null)) && self::truthy($bgClass)],
            ['has-text-color', $serialize('text') && (self::truthy($a['textColor'] ?? null) || self::truthy($style['color']['text'] ?? null))],
            ['has-background', $serializeHasBackground && $hasBackground],
            ['has-link-color', $serialize('link') && self::truthy($style['elements']['link']['color'] ?? null)],
        ]);
        $props['className'] = $new !== '' ? $new : null;
        return $props;
    }

    /** getBorderClasses() (hooks/border.js). */
    private static function borderClasses(array $attrs): string
    {
        $borderColorClass = self::colorClass('border-color', $attrs['borderColor'] ?? null);
        return self::clsx([
            ['has-border-color', self::truthy($attrs['borderColor'] ?? null) || self::truthy($attrs['style']['border']['color'] ?? null)],
            [(string) $borderColorClass, self::truthy($borderColorClass)],
        ]);
    }

    /** hasColorSupport() (hooks/color.js). */
    private static function hasColorSupport(array $supports): bool
    {
        $c = self::support($supports, 'color');
        if (!self::truthy($c)) {
            return false;
        }
        if (!is_array($c)) {
            return true;
        }
        return ($c['link'] ?? null) === true || ($c['gradient'] ?? null) === true
            || ($c['background'] ?? null) !== false || ($c['text'] ?? null) !== false;
    }

    /** hasBorderSupport( name, feature ) (hooks/border.js). */
    private static function hasBorderSupport(array $supports, string $feature): bool
    {
        $b = self::support($supports, '__experimentalBorder');
        if ($b === true) {
            return true;
        }
        return is_array($b) && self::truthy($b[$feature] ?? null);
    }

    private static function hasStyleSupport(array $supports): bool
    {
        foreach (self::STYLE_SUPPORT_KEYS as $k) {
            if (self::truthy(self::support($supports, $k))) {
                return true;
            }
        }
        return false;
    }

    private static function validAlignments($blockAlign, bool $hasWide): array
    {
        if (is_array($blockAlign)) {
            $valid = array_values(array_filter(self::ALL_ALIGNMENTS, static fn ($v) => in_array($v, $blockAlign, true)));
        } elseif ($blockAlign === true) {
            $valid = self::ALL_ALIGNMENTS;
        } else {
            $valid = [];
        }
        if ($blockAlign === true && !$hasWide) {
            return array_values(array_filter($valid, static fn ($v) => !in_array($v, self::WIDE_ALIGNMENTS, true)));
        }
        return $valid;
    }

    private static function validTextAlignments($support): array
    {
        $all = ['left', 'center', 'right'];
        if (is_array($support)) {
            return array_values(array_filter($all, static fn ($v) => in_array($v, $support, true)));
        }
        return $support === true ? $all : [];
    }

    /** `@wordpress/token-list` add(): whitespace-split, deduped, empty tokens dropped; undefined when empty. */
    private static function tokenList($className, ?string $add): ?string
    {
        $value = trim((is_string($className) ? $className : '') . ' ' . (string) $add);
        $tokens = array_values(array_unique(array_filter(preg_split('/\s+/', $value) ?: [], static fn ($t) => $t !== '')));
        $v = implode(' ', $tokens);
        return $v !== '' ? $v : null;
    }

    private static function path($value, array $path)
    {
        foreach ($path as $k) {
            if (!is_array($value) || !array_key_exists($k, $value)) {
                return null;
            }
            $value = $value[$k];
        }
        return $value;
    }

    /** omitStyle() for one path. */
    private static function omit($style, array $path)
    {
        if (!is_array($style) || $path === []) {
            return $style;
        }
        $k = array_shift($path);
        if (!array_key_exists($k, $style)) {
            return $style;
        }
        if ($path === []) {
            unset($style[$k]);
        } elseif (is_array($style[$k])) {
            $style[$k] = self::omit($style[$k], $path);
        }
        return $style;
    }

    /** encodeURI(). */
    private static function encodeUri(string $uri): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9;,\/?:@&=+$\-_.!~*\'()#]/', static fn ($m) => rawurlencode($m[0]), $uri);
    }
}
