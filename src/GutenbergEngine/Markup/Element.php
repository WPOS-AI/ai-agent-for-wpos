<?php
/**
 * The element serializer save() markup goes through, ported to PHP: `renderToString` of
 * `@wordpress/element` (packages/element/src/serialize.ts, wp-includes/js/dist/element.js in 7.1.5) and the
 * escapes of `@wordpress/escape-html` (wp-includes/js/dist/escape-html.js). Generators build their markup
 * with it so attribute order, attribute names, boolean attributes, style strings and escaping are those of
 * the editor (02 §3).
 *
 * Props are an ordered map in React spelling (`className`, `autoPlay`, `colSpan`, `aria-hidden`, …); the
 * order of the map is the order of the attributes, as in the JS object the save() builds. A null value is a
 * missing prop (JS `undefined`/`null`). Children are html strings, already escaped; `text()` escapes a
 * plain-text child the way a JS string child is.
 *
 * Owner: GB-SUPPORTS (P3-M). Pure: no WordPress functions.
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

final class Element
{
    /** serialize.ts SELF_CLOSING_TAGS. */
    private const SELF_CLOSING = ['area', 'base', 'br', 'col', 'command', 'embed', 'hr', 'img', 'input', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /** serialize.ts BOOLEAN_ATTRIBUTES. */
    private const BOOLEAN = ['allowfullscreen', 'allowpaymentrequest', 'allowusermedia', 'async', 'autofocus', 'autoplay', 'checked', 'controls', 'default', 'defer', 'disabled', 'download', 'formnovalidate', 'hidden', 'ismap', 'itemscope', 'loop', 'multiple', 'muted', 'nomodule', 'novalidate', 'open', 'playsinline', 'readonly', 'required', 'reversed', 'selected', 'typemustmatch'];

    /** serialize.ts ENUMERATED_ATTRIBUTES. */
    private const ENUMERATED = ['autocapitalize', 'autocomplete', 'charset', 'contenteditable', 'crossorigin', 'decoding', 'dir', 'draggable', 'enctype', 'formenctype', 'formmethod', 'http-equiv', 'inputmode', 'kind', 'method', 'preload', 'scope', 'shape', 'spellcheck', 'translate', 'type', 'wrap'];

    /** serialize.ts CSS_PROPERTIES_SUPPORTS_UNITLESS. */
    private const UNITLESS = ['animation', 'animationIterationCount', 'baselineShift', 'borderImageOutset', 'borderImageSlice', 'borderImageWidth', 'columnCount', 'cx', 'cy', 'fillOpacity', 'flexGrow', 'flexShrink', 'floodOpacity', 'fontWeight', 'gridColumnEnd', 'gridColumnStart', 'gridRowEnd', 'gridRowStart', 'lineHeight', 'opacity', 'order', 'orphans', 'r', 'rx', 'ry', 'shapeImageThreshold', 'stopOpacity', 'strokeDasharray', 'strokeDashoffset', 'strokeMiterlimit', 'strokeOpacity', 'strokeWidth', 'tabSize', 'widows', 'x', 'y', 'zIndex', 'zoom'];

    /**
     * One element: `<tag attrs>children</tag>`, or `<tag attrs/>` for a self-closing tag (renderNativeComponent).
     *
     * @param array<string,mixed> $props
     * @param string|list<string> $children html
     */
    public static function el(string $tag, array $props = [], $children = ''): string
    {
        $content = is_array($children) ? implode('', $children) : $children;
        $attributes = self::attributes($props);
        if (in_array($tag, self::SELF_CLOSING, true)) {
            return '<' . $tag . $attributes . '/>';
        }
        return '<' . $tag . $attributes . '>' . $content . '</' . $tag . '>';
    }

    /** A plain-text child (renderElement of a string: escapeHTML). */
    public static function text(string $text): string
    {
        return self::escapeHtml($text);
    }

    /**
     * renderAttributes(): ` name="value"` per serializable prop, in prop order.
     *
     * @param array<string,mixed> $props
     */
    public static function attributes(array $props): string
    {
        $out = '';
        foreach ($props as $key => $value) {
            $key = (string) $key;
            if ($key === 'children' || $key === 'key') {
                continue;
            }
            $attribute = self::attributeName($key);
            if (preg_match('/[\x{007F}-\x{009F} "\'>\/="\x{FDD0}-\x{FDEF}]/u', $attribute)) {
                continue;
            }
            if ($key === 'style') {
                $value = is_array($value) ? self::style($value) : $value;
            }
            if (!is_string($value) && !is_bool($value) && !is_int($value) && !is_float($value)) {
                continue;
            }
            $boolean = in_array($attribute, self::BOOLEAN, true);
            if ($boolean && $value === false) {
                continue;
            }
            $meaningful = $boolean || strpos($key, 'data-') === 0 || strpos($key, 'aria-') === 0
                || in_array($attribute, self::ENUMERATED, true);
            if (is_bool($value) && !$meaningful) {
                continue;
            }
            $out .= ' ' . $attribute;
            if ($boolean) {
                continue;
            }
            if (is_string($value)) {
                $value = self::escapeAttribute($value);
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } else {
                $value = self::number($value);
            }
            $out .= '="' . $value . '"';
        }
        return $out;
    }

    /**
     * renderStyle(): `prop:value;prop:value` from a camelCase style map; null values are skipped; null when
     * nothing is left (the attribute is then not written).
     *
     * @param array<string,mixed> $style
     */
    public static function style(array $style): ?string
    {
        $result = null;
        foreach ($style as $property => $value) {
            if ($value === null) {
                continue;
            }
            $property = (string) $property;
            $result = $result === null ? '' : $result . ';';
            if (strpos($property, '--') === 0) {
                $name = $property;
            } elseif (preg_match('/^(ms|O|Moz|Webkit)/', $property)) {
                $name = '-' . self::paramCase($property);
            } else {
                $name = self::paramCase($property);
            }
            if ((is_int($value) || is_float($value)) && $value != 0 && strpos($property, '--') !== 0 && !in_array($property, self::UNITLESS, true)) {
                $value = self::number($value) . 'px';
            } elseif (is_int($value) || is_float($value)) {
                $value = self::number($value);
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $result .= $name . ':' . $value;
        }
        return $result;
    }

    /** escape-html escapeAmpersand: `&` not starting a character reference. */
    public static function escapeAmpersand(string $value): string
    {
        return (string) preg_replace('/&(?!([a-z0-9]+|#[0-9]+|#x[a-f0-9]+);)/i', '&amp;', $value);
    }

    /** escape-html escapeAttribute. */
    public static function escapeAttribute(string $value): string
    {
        return str_replace(['"', '<', '>'], ['&quot;', '&lt;', '&gt;'], self::escapeAmpersand($value));
    }

    /** escape-html escapeHTML (text children). */
    public static function escapeHtml(string $value): string
    {
        return str_replace('<', '&lt;', self::escapeAmpersand($value));
    }

    /** A JS number as `String(n)` writes it (integers without a decimal point, shortest round trip). */
    public static function number($n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        $f = (float) $n;
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        if ($f == floor($f) && abs($f) < 1e21) {
            return sprintf('%.0f', $f) === '-0' ? '0' : sprintf('%.0f', $f);
        }
        $s = (string) json_encode($f);
        return $s;
    }

    /** getNormalAttributeName() for the HTML attributes save() functions use. */
    private static function attributeName(string $key): string
    {
        if ($key === 'htmlFor') {
            return 'for';
        }
        if ($key === 'className') {
            return 'class';
        }
        return strtolower($key);
    }

    /**
     * change-case paramCase with its default split (no-case: `([a-z0-9])([A-Z])`, `([A-Z])([A-Z][a-z])`,
     * strip `[^A-Z0-9]+`), as element's serializer uses for style property names.
     */
    public static function paramCase(string $input): string
    {
        $r = (string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z])([A-Z][a-z])/'], "$1\0$2", $input);
        $r = (string) preg_replace('/[^A-Z0-9]+/i', "\0", $r);
        $r = trim($r, "\0");
        return strtolower(str_replace("\0", '-', $r));
    }
}
