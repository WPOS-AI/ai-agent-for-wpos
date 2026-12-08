<?php
/**
 * Rich-text attribute values the way save() writes them (02 §3). In the editor a `rich-text` attribute is a
 * RichTextData (packages/rich-text, wp-includes/js/dist/rich-text.js 7.1.5): createBlock() parses the html
 * string into the rich-text model (create.mjs) and RichText.Content writes it back with toHTMLString()
 * (to-html-string.mjs), so stored markup is a normal form of the value:
 *
 * - entities are decoded and text re-escaped with escapeEditableHTML (`&` → `&amp;`, `<` → `&lt;`; `>`,
 *   quotes and U+00A0 stay raw); `\r\n` becomes `\n`, which is written as `<br>` (unless white space is
 *   preserved, core/code);
 * - tag and attribute names are lower-cased, attribute values re-quoted with escapeAttribute;
 * - an element of a registered format writes its unregistered attributes first (in source order), then the
 *   registered ones in the format's order (fromFormat, toFormat; format types of wp-format-library);
 *   a format's className is put first in `class`;
 * - void objects are written without a slash (`<br>`, `<img …>`); elements with no content are dropped.
 *
 * `normalize()` returns null for values it cannot prove it writes like the editor (block-level or unknown
 * tags, comments, malformed nesting, legacy entities without `;`, control characters, `<script>`/`<style>`):
 * generators then do not claim the block (Generator::covers), and it goes to the materializer.
 *
 * Owner: GB-SUPPORTS (P3-M). Pure.
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

final class RichText
{
    /**
     * Registered format types of wp-format-library 7.1.5 (format-library/src/*): tag => [className, attribute
     * map key => html name] for formats matched by bare tag; FORMAT_CLASSES lists those matched by class.
     */
    private const FORMAT_TAGS = [
        'strong' => [],
        'code' => [],
        'img' => ['className' => 'class', 'style' => 'style', 'url' => 'src', 'alt' => 'alt'],
        'em' => [],
        'a' => ['url' => 'href', 'type' => 'data-type', 'id' => 'data-id', '_id' => 'id', 'target' => 'target', 'rel' => 'rel', 'class' => 'class'],
        's' => [],
        'span' => ['style' => 'style'],
        'sub' => [],
        'sup' => [],
        'kbd' => [],
        'bdo' => ['lang' => 'lang', 'dir' => 'dir'],
    ];

    /** Formats matched by a class (getFormatTypeForClassName), in registration order: class => [tag, attribute map]. */
    private const FORMAT_CLASSES = [
        'has-inline-color' => ['mark', ['style' => 'style', 'class' => 'class']],
        'fn' => ['sup', ['data-fn' => 'data-fn']],
    ];

    /** Inline tags without a format that the editor keeps as they are (core/unknown), accepted here. */
    private const PLAIN_TAGS = ['b', 'i', 'u', 'mark', 'small', 'abbr', 'cite', 'q', 'time', 'span', 'del', 'ins', 'dfn', 'var', 'samp'];

    private const VOID = ['br', 'img'];

    /**
     * The value as the editor saves it, or null when this port cannot vouch for it.
     *
     * @param bool $preserveWhiteSpace toHTMLString({preserveWhiteSpace}) (core/code)
     */
    public static function normalize(?string $html, bool $preserveWhiteSpace = false): ?string
    {
        if ($html === null || $html === '') {
            return '';
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\x{FEFF}|\x{FFFC}|\x{200B}/u', $html) || !mb_check_encoding($html, 'UTF-8')) {
            return null;
        }
        if (strpos(str_replace("\r\n", '', $html), "\r") !== false) {
            return null;
        }
        $html = str_replace("\r\n", "\n", $html);
        $tree = self::parse($html);
        if ($tree === null || self::dropsAttributes($tree)) {
            return null;
        }
        return self::write($tree, $preserveWhiteSpace);
    }

    /**
     * RichText.isEmpty() of a normalized value: `value.length === 0`, the length of the rich-text value's text,
     * where a line break and an object (img) count one character and empty format elements none.
     */
    public static function isEmpty(?string $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        $objects = preg_match_all('/<(?:br|img)\b[^>]*>/i', $value);
        $text = html_entity_decode((string) preg_replace('/<[^>]*>/', '', $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $objects === 0 && $text === '';
    }

    /**
     * @return list<array>|null nodes: ['t', text] | ['e', tag, attrs(list of [name, value]), children]
     */
    private static function parse(string $html): ?array
    {
        $root = ['e', '#root', [], []];
        $stack = [&$root];
        $len = strlen($html);
        $i = 0;
        $text = '';
        $flush = static function () use (&$text, &$stack): bool {
            if ($text === '') {
                return true;
            }
            $decoded = self::decode($text);
            if ($decoded === null) {
                return false;
            }
            $top = &$stack[count($stack) - 1];
            $top[3][] = ['t', $decoded];
            $text = '';
            return true;
        };
        while ($i < $len) {
            $c = $html[$i];
            if ($c !== '<' || ($i + 1 < $len && !preg_match('/[a-zA-Z\/!?]/', $html[$i + 1])) || $i + 1 === $len) {
                if ($c === '<') {
                    $text .= '<';
                    $i++;
                    continue;
                }
                $next = strpos($html, '<', $i);
                $next = $next === false ? $len : $next;
                $text .= substr($html, $i, $next - $i);
                $i = $next;
                continue;
            }
            if (preg_match('/\G<\/([a-zA-Z][a-zA-Z0-9]*)\s*>/A', $html, $m, 0, $i)) {
                if (!$flush()) {
                    return null;
                }
                $tag = strtolower($m[1]);
                if (count($stack) < 2 || $stack[count($stack) - 1][1] !== $tag) {
                    return null;
                }
                array_pop($stack);
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/\G<([a-zA-Z][a-zA-Z0-9]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/A', $html, $m, 0, $i)) {
                if (!$flush()) {
                    return null;
                }
                $tag = strtolower($m[1]);
                if (!isset(self::FORMAT_TAGS[$tag]) && !in_array($tag, self::PLAIN_TAGS, true) && !in_array($tag, self::VOID, true)) {
                    return null;
                }
                $attrs = self::attributes($m[2]);
                if ($attrs === null) {
                    return null;
                }
                $node = ['e', $tag, $attrs, []];
                $top = &$stack[count($stack) - 1];
                if (in_array($tag, self::VOID, true)) {
                    $top[3][] = $node;
                } else {
                    if ($m[3] === '/') {
                        return null;
                    }
                    $top[3][] = $node;
                    $stack[] = &$top[3][count($top[3]) - 1];
                }
                unset($top);
                $i += strlen($m[0]);
                continue;
            }
            // A comment, doctype or a stray `<`: not vouched for.
            return null;
        }
        if (!$flush() || count($stack) !== 1) {
            return null;
        }
        return $root[3];
    }

    /** @return list<array{0:string,1:string}>|null */
    private static function attributes(string $s): ?array
    {
        $out = [];
        $seen = [];
        if (!preg_match_all('/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $s, $mm, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($mm as $m) {
            $name = strtolower($m[1]);
            if (isset($seen[$name]) || strpos($name, 'on') === 0) {
                return null;
            }
            $seen[$name] = true;
            $raw = $m[2] ?? '';
            if (($m[3] ?? '') !== '') {
                $raw = $m[3];
            } elseif (($m[4] ?? '') !== '') {
                $raw = $m[4];
            }
            $value = self::decode($raw);
            if ($value === null) {
                return null;
            }
            $out[] = [$name, $value];
        }
        return $out;
    }

    /** Entity decoding as the HTML parser does, refusing legacy references without `;`. */
    private static function decode(string $s): ?string
    {
        if (preg_match('/&#[0-9]+(?![0-9;])|&#[xX][0-9a-fA-F]+(?![0-9a-fA-F;])/', $s)) {
            return null;
        }
        if (preg_match_all('/&([a-zA-Z][a-zA-Z0-9]*)(;?)/', $s, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                if ($m[2] === ';' && html_entity_decode('&' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8') !== '&' . $m[1] . ';') {
                    continue;
                }
                // A legacy reference without `;` (or a known prefix of an unknown name) is decoded by the
                // browser's tokenizer in ways not reproduced here.
                for ($k = 1, $n = strlen($m[1]); $k <= $n; $k++) {
                    $p = '&' . substr($m[1], 0, $k) . ';';
                    if (html_entity_decode($p, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $p) {
                        return null;
                    }
                }
            }
        }
        $d = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // An unknown named reference stays as written, as in the browser.
        return $d;
    }

    private static function write(array $nodes, bool $preserve): string
    {
        $out = '';
        foreach ($nodes as $n) {
            if ($n[0] === 't') {
                $t = str_replace(['&', '<'], ['&amp;', '&lt;'], $n[1]);
                $out .= $preserve ? $t : str_replace("\n", '<br>', $t);
                continue;
            }
            [, $tag, $attrs, $children] = $n;
            if ($tag === 'br' && $preserve) {
                $out .= "\n";
                continue;
            }
            if (!in_array($tag, self::VOID, true) && !self::hasContent($children) && !self::hasRegisteredAttributes($tag, $attrs)) {
                continue;
            }
            $attrString = '';
            foreach (self::order($tag, $attrs) as [$k, $v]) {
                $attrString .= ' ' . $k . '="' . Element::escapeAttribute($v) . '"';
            }
            if (in_array($tag, self::VOID, true)) {
                $out .= '<' . $tag . $attrString . '>';
                continue;
            }
            $out .= '<' . $tag . $attrString . '>' . self::write($children, $preserve) . '</' . $tag . '>';
        }
        return $out;
    }

    /**
     * Whether an element without content would be dropped while it carries (unregistered) attributes. The
     * editors disagree on it: 7.1.5 drops it, 7.0.9 keeps it (`<em class="c"></em>`, generator fixtures
     * 7.0 "rich text 57/59/62/64"), so such a value is not claimed.
     */
    private static function dropsAttributes(array $nodes): bool
    {
        foreach ($nodes as $n) {
            if ($n[0] === 't') {
                continue;
            }
            [, $tag, $attrs, $children] = $n;
            if ($attrs !== [] && !in_array($tag, self::VOID, true) && !self::hasContent($children) && !self::hasRegisteredAttributes($tag, $attrs)) {
                return true;
            }
            if (self::dropsAttributes($children)) {
                return true;
            }
        }
        return false;
    }

    /** An empty format element is kept when it carries registered attributes (rich-text create.mjs). */
    private static function hasRegisteredAttributes(string $tag, array $attrs): bool
    {
        $assoc = [];
        foreach ($attrs as [$k, $v]) {
            $assoc[$k] = $v;
        }
        $map = self::FORMAT_TAGS[$tag] ?? null;
        if (isset($assoc['class'])) {
            foreach (self::FORMAT_CLASSES as $cls => [, $m]) {
                if (strpos(' ' . $assoc['class'] . ' ', ' ' . $cls . ' ') !== false) {
                    $map = $m;
                    $rest = trim(str_replace(' ' . $cls . ' ', ' ', ' ' . $assoc['class'] . ' '));
                    if ($rest === '') {
                        unset($assoc['class']);
                    } else {
                        $assoc['class'] = $rest;
                    }
                    break;
                }
            }
        }
        foreach ((array) $map as $name) {
            if (array_key_exists($name, $assoc)) {
                return true;
            }
        }
        return false;
    }

    private static function hasContent(array $children): bool
    {
        foreach ($children as $c) {
            if ($c[0] === 't' ? $c[1] !== '' : (in_array($c[1], self::VOID, true) || self::hasContent($c[3]))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Attribute order of fromFormat(): unregistered (source order), then registered in the format's order;
     * the format className first in `class`.
     *
     * @param list<array{0:string,1:string}> $attrs
     * @return list<array{0:string,1:string}>
     */
    private static function order(string $tag, array $attrs): array
    {
        $map = null;
        $formatClass = null;
        $assoc = [];
        foreach ($attrs as [$k, $v]) {
            $assoc[$k] = $v;
        }
        if (isset($assoc['class'])) {
            foreach (self::FORMAT_CLASSES as $cls => [, $m]) {
                if (strpos(' ' . $assoc['class'] . ' ', ' ' . $cls . ' ') !== false) {
                    $formatClass = $cls;
                    $map = $m;
                    $rest = trim(str_replace(' ' . $cls . ' ', ' ', ' ' . $assoc['class'] . ' '));
                    if ($rest === '') {
                        unset($assoc['class']);
                    } else {
                        $assoc['class'] = $rest;
                    }
                    break;
                }
            }
        }
        if ($map === null) {
            if (!isset(self::FORMAT_TAGS[$tag])) {
                return $attrs;
            }
            $map = self::FORMAT_TAGS[$tag];
        }
        $registered = [];
        foreach ($map as $name) {
            if (array_key_exists($name, $assoc)) {
                $registered[$name] = $assoc[$name];
                unset($assoc[$name]);
            }
        }
        $out = [];
        foreach ($assoc as $k => $v) {
            $out[$k] = $v;
        }
        foreach ($registered as $k => $v) {
            $out[$k] = $v;
        }
        if ($formatClass !== null) {
            $out['class'] = isset($out['class']) && $out['class'] !== '' ? $formatClass . ' ' . $out['class'] : $formatClass;
        }
        $list = [];
        foreach ($out as $k => $v) {
            $list[] = [(string) $k, (string) $v];
        }
        return $list;
    }
}
