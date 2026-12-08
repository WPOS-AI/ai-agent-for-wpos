<?php
/**
 * GBX, the compact XML authoring format for gb_build (03 §3.3, the normative grammar).
 *
 * One element is one block; parse() returns `node_input` nodes (common.json: name, attrs, inner, html, ref,
 * sideload), so `format: "gbx"` is exactly `format: "tree"` after this step and every later rule (L0, the
 * writer, StyleCheck) is the tree's.
 *
 * - Own small XML reader (no libxml): it reports every error as gb_invalid_input with `line` and `col`
 *   (1-based) of the offending token, which libxml's DOM does not give for our own grammar errors.
 *   Supported XML: elements, attributes in single or double quotes, text, CDATA, comments, the five
 *   predefined entities and numeric character references. No DOCTYPE, no processing instructions
 *   other than a leading `<?xml …?>` declaration.
 * - Element names: `group` → core/group; `ns.block` → ns/block. Unregistered → gb_unknown_type (checked when
 *   the block registry is loaded, WP_Block_Type_Registry, wp-includes/class-wp-block-type-registry.php;
 *   otherwise the writer refuses it the same way).
 * - Attribute values: JSON object / array / number / true / false / null are decoded, anything else is a
 *   string; a block attribute whose block.json `type` is "string" always stays a string.
 * - Shorthands (03 §3.3 table) expand before validation; a block that declares an attribute of the
 *   shorthand's name keeps its own attribute (core/social-links `size`).
 * - Escape hatches: `attrs='{json}'` (always block attributes, `ref` included; merged first) and dotted names
 *   (`style.spacing.padding.top="2rem"`) that set one nested key. Precedence: `attrs` JSON, then shorthands, then
 *   plain attributes (an object value such as `style='{…}'` is deep-merged, its keys win), then dotted names.
 * - Node keys: `as="…"` is the node's caller `ref`; `ref="…"` is the block's own `ref` attribute when the block
 *   declares one (core/block, core/navigation: `<block ref="{pattern}"/>`), else the caller ref (backward
 *   compatible); `sideload="true"`.
 * - Text content → the block's primary rich-text attribute (the first `rich-text`/`html` sourced attribute
 *   in block.json order; a fixed table of core blocks when no registry is loaded). Inline formatting only;
 *   other child elements after the text are inner blocks (list-item nesting). CDATA in text content is literal
 *   text. core/code, core/preformatted and core/verse keep their white space (newlines included).
 * - `<raw><![CDATA[…]]></raw>` is the node's caller `html` (with `<!--wpos:inner-->` slots).
 *
 * Owner: GB-GBX. Spec: 03 §3.3.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Tree\Rules;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Gbx
{
    /** Inline formatting allowed in text content (03 §3.3), with the attributes each keeps. */
    public const INLINE = [
        'strong' => [], 'em' => [], 'a' => ['href', 'target', 'rel', 'title'], 'code' => [], 'br' => [],
        'mark' => ['class', 'style'], 's' => [], 'sub' => [], 'sup' => [], 'kbd' => [],
    ];

    /** Shorthands that expand into the attribute of their own name. */
    private const SELF_SHORTHANDS = ['layout', 'gradient'];

    /** Node keys taken from XML attributes (not block attributes); `as` is always the caller ref. */
    private const NODE_KEYS = ['ref', 'sideload'];

    /** Blocks whose text keeps its white space (block.json __unstablePreserveWhiteSpace / pre rendering). */
    public const PRESERVE_WHITESPACE = ['core/code', 'core/preformatted', 'core/verse'];

    /** Block alignments (supports.align) of text blocks in 7.1.5, for a parse without the registry. */
    private const TEXT_ALIGN_VALUES = ['left', 'center', 'right', 'justify'];

    /**
     * Primary rich-text attribute of core blocks, for a parse without the block registry (unit tests, the
     * CLI). Read from block.json of WordPress 6.9–7.1 (first rich-text/html sourced attribute).
     */
    public const PRIMARY = [
        'core/paragraph' => 'content', 'core/heading' => 'content', 'core/list-item' => 'content',
        'core/button' => 'text', 'core/code' => 'content', 'core/preformatted' => 'content',
        'core/verse' => 'content', 'core/pullquote' => 'value', 'core/quote' => 'value',
        'core/details' => 'summary', 'core/image' => 'caption', 'core/audio' => 'caption',
        'core/video' => 'caption', 'core/embed' => 'caption', 'core/table' => 'caption',
        'core/gallery' => 'caption', 'core/file' => 'fileName', 'core/html' => 'content',
        'core/shortcode' => 'text',
    ];

    /** Attributes of core blocks that collide with a shorthand, for a parse without the registry. */
    private const OWN_ATTRS = [
        'core/social-links' => ['size'],
        // The synced pattern and the navigation menu a block points at (block.json `ref`, 6.9–7.2).
        'core/block' => ['ref'],
        'core/navigation' => ['ref'],
    ];

    /** @var \Closure(string):(?array) block name → registered attribute schemas, null when unregistered */
    private \Closure $types;

    private bool $registry;

    private string $src = '';
    private int $pos = 0;
    private int $len = 0;

    /**
     * @param \Closure|null $types fn(string $block): ?array the registered attribute schemas (null =
     *                             unregistered); default the block registry when loaded
     * @param bool|null $registry whether $types answers for every block (unknown → gb_unknown_type)
     */
    public function __construct(?\Closure $types = null, ?bool $registry = null)
    {
        if ($types !== null) {
            $this->types = $types;
            $this->registry = $registry ?? true;
            return;
        }
        $this->registry = $registry ?? class_exists('\WP_Block_Type_Registry');
        $this->types = static function (string $name): ?array {
            $t = Rules::registeredType($name);
            return $t === null ? null : (array) $t['attributes'];
        };
    }

    /**
     * node_input nodes for a GBX document (gb_invalid_input with the position of a grammar error).
     *
     * @return list<array<string,mixed>>
     */
    public function parse(string $gbx): array
    {
        $this->src = $gbx;
        $this->pos = 0;
        $this->len = strlen($gbx);

        if (str_starts_with($this->src, "\xEF\xBB\xBF")) {
            $this->pos = 3;
        }
        $this->skipMisc(true);
        if ($this->pos >= $this->len || $this->src[$this->pos] !== '<') {
            $this->fail('expected the root element <gbx version="1">');
        }
        $root = $this->element();
        $this->skipMisc(false);
        if ($this->pos < $this->len) {
            $this->fail('only one root element is allowed; anything after </gbx> is not GBX');
        }
        if ($root['tag'] !== 'gbx') {
            $this->fail('the root element must be <gbx version="1">, not <' . $root['tag'] . '>', $root['at']);
        }
        if (($root['attrs']['version'][0] ?? null) !== '1') {
            $this->fail('<gbx> needs version="1"', $root['at']);
        }
        foreach ($root['attrs'] as $k => [, $at]) {
            if ($k !== 'version') {
                $this->fail("<gbx> takes only version, not \"{$k}\"", $at);
            }
        }

        $nodes = [];
        foreach ($root['children'] as $child) {
            if ($child['type'] === 'text') {
                if (trim($child['text']) !== '') {
                    $this->fail('text directly inside <gbx>; put it in a block such as <paragraph>', $child['at']);
                }
                continue;
            }
            if ($child['type'] === 'cdata') {
                $this->fail('CDATA directly inside <gbx>; use <raw> inside a block', $child['at']);
            }
            $nodes[] = self::flushSection($this->node($child));
        }
        if ($nodes === []) {
            $this->fail('<gbx> holds no blocks', $root['at']);
        }
        return $nodes;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * A top-level full-width section (core/group or core/cover with `align: full`) stacks flush against its
     * neighbours: `style.spacing.margin` top and bottom 0 unless the GBX sets a margin. Without it the root
     * layout's blockGap (`margin-block-start`) leaves a white band between coloured sections (03 §3.3).
     * Left/right margins are not touched (alignfull's negative margins in a padded root).
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    public static function flushSection(array $node): array
    {
        $attrs = (array) ($node['attrs'] ?? []);
        if (!in_array($node['name'] ?? '', ['core/group', 'core/cover'], true) || ($attrs['align'] ?? null) !== 'full'
            || isset($attrs['style']['spacing']['margin'])) {
            return $node;
        }
        $node['attrs']['style']['spacing']['margin'] = ['top' => '0', 'bottom' => '0'];
        return $node;
    }

    /** Block name of a GBX element name: `group` → core/group, `ns.block` → ns/block; null when malformed. */
    public static function blockName(string $tag): ?string
    {
        if (preg_match('~^[a-z][a-z0-9-]*$~', $tag) === 1) {
            return 'core/' . $tag;
        }
        if (preg_match('~^([a-z][a-z0-9-]*)\.([a-z][a-z0-9-]*)$~', $tag, $m) === 1) {
            return $m[1] . '/' . $m[2];
        }
        return null;
    }

    /** GBX element name of a block name (the reverse of blockName()). */
    public static function tagOf(string $block): string
    {
        return str_starts_with($block, 'core/') ? substr($block, 5) : str_replace('/', '.', $block);
    }

    /**
     * An XML attribute value as a block attribute value (03 §3.3): JSON object, array, number, true, false
     * or null decoded, else the string. $schemaType "string" keeps the string.
     */
    public static function value(string $raw, ?string $schemaType = null): mixed
    {
        if ($schemaType === 'string') {
            return $raw;
        }
        $t = trim($raw);
        if ($t === 'true') {
            return true;
        }
        if ($t === 'false') {
            return false;
        }
        if ($t === 'null') {
            return null;
        }
        if ($t !== '' && preg_match('~^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?$~', $t) === 1) {
            return json_decode($t);
        }
        if ($t !== '' && ($t[0] === '{' || $t[0] === '[')) {
            $d = json_decode($t, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $d;
            }
        }
        return $raw;
    }

    /** True when a colour/size value is a preset slug rather than a raw CSS value. */
    public static function isSlug(string $value): bool
    {
        return preg_match('~^[a-z][a-z0-9-]*$~', $value) === 1
            && !in_array($value, ['transparent', 'inherit', 'initial', 'unset', 'currentcolor', 'auto'], true);
    }

    /** A spacing value: a preset reference for a slug ("50", "x-large"), the raw value otherwise ("2rem", "0"). */
    public static function spacing(string $value): string
    {
        $v = trim($value);
        if (preg_match('~^[0-9]{2,3}$~', $v) === 1 || self::isSlug($v)) {
            return 'var:preset|spacing|' . $v;
        }
        return $v;
    }

    /**
     * A padding/margin shorthand as `style.spacing.*`: one value is all sides; two/three/four values follow
     * CSS shorthand order (top right bottom left).
     *
     * @return array<string,string>
     */
    public static function sides(string $value): array
    {
        $parts = preg_split('~\s+~', trim($value)) ?: [];
        $parts = array_map([self::class, 'spacing'], array_values(array_filter($parts, static fn ($p) => $p !== '')));
        [$t, $r, $b, $l] = match (count($parts)) {
            1 => [$parts[0], $parts[0], $parts[0], $parts[0]],
            2 => [$parts[0], $parts[1], $parts[0], $parts[1]],
            3 => [$parts[0], $parts[1], $parts[2], $parts[1]],
            default => [$parts[0] ?? '0', $parts[1] ?? '0', $parts[2] ?? '0', $parts[3] ?? '0'],
        };
        return ['top' => $t, 'right' => $r, 'bottom' => $b, 'left' => $l];
    }

    /**
     * Set $value at a dotted $path in $attrs.
     *
     * @param array<string,mixed> $attrs
     * @param list<string> $path
     */
    public static function setPath(array &$attrs, array $path, mixed $value): void
    {
        $ref = &$attrs;
        foreach ($path as $i => $key) {
            if ($i === count($path) - 1) {
                $ref[$key] = $value;
                return;
            }
            if (!isset($ref[$key]) || !is_array($ref[$key])) {
                $ref[$key] = [];
            }
            $ref = &$ref[$key];
        }
    }

    // ------------------------------------------------------------------
    // Element → node
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $el
     * @return array<string,mixed>
     */
    private function node(array $el): array
    {
        $tag = (string) $el['tag'];
        if ($tag === 'raw') {
            $this->fail('<raw> belongs inside a block element', $el['at']);
        }
        // <code> in a block position is core/code (a core block of the same name as the inline tag).
        if (isset(self::INLINE[$tag]) && self::blockName($tag) !== null && !$this->isBlock(self::blockName($tag)) && !isset(self::PRIMARY[self::blockName($tag)])) {
            $this->fail("<{$tag}> is inline formatting; put it inside a block such as <paragraph>", $el['at']);
        }
        $name = self::blockName($tag);
        if ($name === null) {
            $this->fail("<{$tag}> is not a block name (use <group> for core/group, <ns.block> for ns/block)", $el['at']);
        }
        $schemas = ($this->types)($name);
        if ($schemas === null && $this->registry) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_TYPE, ['block' => $name, 'line' => $el['at'][0], 'col' => $el['at'][1]]);
        }
        $schemas ??= [];

        $node = ['name' => $name];
        $keys = [];
        $attrs = $this->attributes($name, $schemas, $el, $keys);
        foreach ($keys as $k => [$v]) {
            $node[$k] = $v;
        }
        if (isset($node['ref'])) {
            $node['ref'] = (string) $node['ref'];
            if ($node['ref'] === '' || strlen($node['ref']) > 64) {
                $this->fail(($keys['ref'][2] ?? 'ref') . ' must be 1-64 characters', $keys['ref'][1] ?? $el['at']);
            }
        }
        if (isset($node['sideload'])) {
            if (!is_bool($node['sideload'])) {
                $this->fail('sideload must be true or false', $keys['sideload'][1] ?? $el['at']);
            }
        }
        $preserve = in_array($name, self::PRESERVE_WHITESPACE, true);
        $hasCdata = false;

        // Children: text (with inline formatting), <raw>, inner blocks.
        $hasText = false;
        foreach ($el['children'] as $c) {
            if (($c['type'] === 'text' && trim($c['text']) !== '') || $c['type'] === 'cdata') {
                $hasText = true;
                $hasCdata = $hasCdata || $c['type'] === 'cdata';
            }
        }
        $primary = $this->primary($name, $schemas);
        $inlineOnly = $el['children'] !== [] && array_reduce(
            $el['children'],
            fn (bool $carry, array $c): bool => $carry && ($c['type'] === 'text' || $c['type'] === 'cdata' || ($c['type'] === 'element' && $this->isInline($c['tag'], $primary))),
            true
        );

        $rich = '';
        $inner = [];
        $raw = null;
        $textDone = false;
        $useRich = $primary !== null && ($hasText || $inlineOnly);
        foreach ($el['children'] as $c) {
            if ($c['type'] === 'cdata') {
                // CDATA in text content is literal text (03 §3.3).
                if ($primary === null) {
                    $this->fail("<{$tag}> has no text attribute; CDATA text is not allowed here (raw HTML goes in <raw><![CDATA[…]]></raw>)", $c['at']);
                }
                if ($textDone) {
                    $this->fail("text after the inner blocks of <{$tag}>; text comes first", $c['at']);
                }
                $rich .= self::escapeText($c['text']);
                continue;
            }
            if ($c['type'] === 'element' && $c['tag'] === 'raw') {
                if ($raw !== null) {
                    $this->fail('one <raw> per block', $c['at']);
                }
                $raw = $this->rawHtml($c);
                $textDone = true;
                continue;
            }
            if ($useRich && !$textDone && ($c['type'] === 'text' || $this->isInline($c['tag'], $primary))) {
                if ($c['type'] === 'text') {
                    // Around a CDATA section, white space of the pretty-printed source is not content.
                    $rich .= $hasCdata && trim($c['text']) === '' ? '' : self::escapeText($c['text']);
                } else {
                    $rich .= $this->inline($c);
                }
                continue;
            }
            if ($c['type'] === 'text') {
                if (trim($c['text']) === '') {
                    continue;
                }
                if ($primary === null) {
                    $this->fail("<{$tag}> has no text attribute; text content is not allowed here", $c['at']);
                }
                $this->fail("text after the inner blocks of <{$tag}>; text comes first", $c['at']);
            }
            // An inner block. Text before it is done (list-item: text, then a nested <list>).
            $textDone = true;
            $inner[] = $this->node($c);
        }
        if ($useRich) {
            $rich = $preserve ? self::preserveRich($name, $rich, $hasCdata) : self::trimRich($rich);
            if ($rich !== '') {
                if (array_key_exists($primary, $attrs)) {
                    $this->fail("<{$tag}> has both text content and a {$primary} attribute", $el['at']);
                }
                $attrs[$primary] = $rich;
            }
        }

        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        if ($inner !== []) {
            $node['inner'] = $inner;
        }
        if ($raw !== null) {
            $node['html'] = $raw;
        }
        // node_input key order: name, attrs, inner, html, ref, sideload.
        return array_merge(array_intersect_key(['name' => 1, 'attrs' => 1, 'inner' => 1, 'html' => 1, 'ref' => 1, 'sideload' => 1], $node), $node);
    }

    /**
     * Block attributes of $el: the `attrs` JSON first (always block attributes), then shorthands, plain attributes
     * (object values deep-merged, their keys win) and dotted names. Node keys (`as`, a caller `ref`, `sideload`)
     * go to $keys as [value, position, XML name].
     *
     * @param array<string,mixed> $schemas
     * @param array<string,mixed> $el
     * @param array<string,array{0:mixed,1:array{0:int,1:int},2:string}> $keys
     * @return array<string,mixed>
     */
    private function attributes(string $name, array $schemas, array $el, array &$keys): array
    {
        $out = [];
        if (isset($el['attrs']['attrs'])) {
            [$json, $at] = $el['attrs']['attrs'];
            $d = json_decode($json, true);
            if (!is_array($d) || ($d !== [] && array_is_list($d))) {
                $this->fail('attrs must be a JSON object', $at);
            }
            $out = $d;
        }
        $own = array_merge(array_keys($schemas), self::OWN_ATTRS[$name] ?? []);
        $layoutExtras = [];
        $plain = [];
        $dotted = [];
        foreach ($el['attrs'] as $key => [$raw, $at]) {
            if ($key === 'attrs') {
                continue;
            }
            if ($key === 'as') {
                // The caller ref, whatever the block declares (03 §3.3).
                if (isset($keys['ref'])) {
                    $this->fail('as and ref both name the caller ref; use as="…" (ref="…" is the block\'s own attribute where it has one)', $at);
                }
                $keys['ref'] = [$raw, $at, 'as'];
                continue;
            }
            if (in_array($key, self::NODE_KEYS, true) && !in_array($key, $own, true)) {
                if ($key === 'ref' && isset($keys['ref'])) {
                    $this->fail('as and ref both name the caller ref; use as="…"', $at);
                }
                $keys[$key] = [$key === 'ref' ? $raw : self::value($raw), $at, $key];
                continue;
            }
            if (in_array($key, ['orientation', 'justify', 'wrap'], true) && !in_array($key, $own, true)) {
                $layoutExtras[$key] = [$raw, $at];
                continue;
            }
            // Text alignment written as the block alignment a text block does not have (`<paragraph align="center">`
            // on 7.x, where paragraph `align` is wide/full): the text alignment it means.
            if ($key === 'align' && in_array(strtolower(trim($raw)), self::TEXT_ALIGN_VALUES, true)
                && TextAlign::target($name) === TextAlign::STYLE && !in_array(strtolower(trim($raw)), $this->blockAligns($name), true)) {
                $this->textAlign($name, $raw, $out, $at);
                continue;
            }
            // A block's own attribute of a shorthand's name wins (core/social-links `size`); `layout` and `gradient`
            // are shorthands for the attribute of their own name, so they always expand.
            if ((!in_array($key, $own, true) || in_array($key, self::SELF_SHORTHANDS, true)) && $this->shorthand($name, $key, $raw, $out, $at)) {
                continue;
            }
            if (str_contains($key, '.')) {
                $path = explode('.', $key);
                if (in_array('', $path, true)) {
                    $this->fail("attribute path \"{$key}\" has an empty segment", $at);
                }
                self::setPath($out, $path, self::value($raw));
                $dotted[] = [$path, $raw];
                continue;
            }
            $type = $schemas[$key]['type'] ?? null;
            $value = self::value($raw, is_string($type) ? $type : null);
            $out[$key] = is_array($value) && is_array($out[$key] ?? null) ? self::merge($out[$key], $value) : $value;
            if (is_array($value)) {
                $plain[$key] = $value;
            }
        }
        if ($layoutExtras !== []) {
            if (!isset($out['layout']) || !is_array($out['layout'])) {
                [, $at] = reset($layoutExtras);
                $this->fail('orientation, justify and wrap go with layout="flex"', $at);
            }
            foreach ($layoutExtras as $k => [$raw]) {
                match ($k) {
                    'orientation' => $out['layout']['orientation'] = $raw,
                    'justify' => $out['layout']['justifyContent'] = $raw,
                    'wrap' => $out['layout']['flexWrap'] = in_array(trim($raw), ['false', 'nowrap', 'no'], true) ? 'nowrap' : 'wrap',
                };
            }
        }
        // Object values merge over the shorthands whatever the order: `style='{…}'` next to `pad="50"` keeps both
        // (its keys win); then dotted names win (document order is kept for the keys).
        foreach ($plain as $key => $value) {
            $out[$key] = is_array($out[$key] ?? null) ? self::merge($out[$key], $value) : $value;
        }
        foreach ($dotted as [$path, $raw]) {
            self::setPath($out, $path, self::value($raw));
        }
        return $out;
    }

    /**
     * $over deep-merged into $base: objects merge key by key ($over wins), lists and scalars replace.
     *
     * @param array<mixed> $base
     * @param array<mixed> $over
     * @return array<mixed>
     */
    public static function merge(array $base, array $over): array
    {
        if (array_is_list($over) || array_is_list($base)) {
            return $over;
        }
        foreach ($over as $k => $v) {
            $base[$k] = is_array($v) && is_array($base[$k] ?? null) && $v !== [] ? self::merge($base[$k], $v) : $v;
        }
        return $base;
    }

    /**
     * The block alignments (supports.align) $block has: the registry's, else the 7.1.5 tables'.
     *
     * @return list<string>
     */
    private function blockAligns(string $block): array
    {
        $type = $this->registry ? Rules::registeredType($block) : null;
        $align = $type !== null
            ? ($type['supports']['align'] ?? null)
            : (\WPOS\GutenbergEngine\Markup\Core\TextTables::SUPPORTS[$block]['align'] ?? null);
        if ($align === true) {
            return ['left', 'center', 'right', 'wide', 'full'];
        }
        return is_array($align) ? array_values(array_map('strval', $align)) : [];
    }

    /**
     * The `text-align` shorthand: where $block keeps text alignment on this site (Convert\TextAlign).
     *
     * @param array<string,mixed> $out
     * @param array{0:int,1:int} $at
     */
    private function textAlign(string $block, string $raw, array &$out, array $at): void
    {
        $v = strtolower(trim($raw));
        if (!in_array($v, self::TEXT_ALIGN_VALUES, true)) {
            $this->fail("text-align must be left, center, right or justify, not \"{$raw}\"", $at);
        }
        if (TextAlign::target($block) === null) {
            $this->fail("<" . self::tagOf($block) . "> has no text alignment", $at);
        }
        $out = TextAlign::apply($block, $out, $v);
    }

    /**
     * Expand a shorthand (03 §3.3) into $out; false when $key is not one.
     *
     * @param array<string,mixed> $out
     * @param array{0:int,1:int} $at
     */
    private function shorthand(string $block, string $key, string $raw, array &$out, array $at): bool
    {
        $v = trim($raw);
        switch ($key) {
            case 'text-align':
                $this->textAlign($block, $raw, $out, $at);
                return true;
            case 'textAlign':
                // 7.x heading/paragraph have no textAlign attribute: the text alignment it means (a block that
                // declares one, core/quote or a 6.9 heading, keeps its own attribute before this).
                if (TextAlign::target($block) === null) {
                    return false;
                }
                $this->textAlign($block, $raw, $out, $at);
                return true;
            case 'bg':
                self::isSlug($v) ? $out['backgroundColor'] = $v : self::setPath($out, ['style', 'color', 'background'], $v);
                return true;
            case 'color':
                self::isSlug($v) ? $out['textColor'] = $v : self::setPath($out, ['style', 'color', 'text'], $v);
                return true;
            case 'gradient':
                self::isSlug($v) ? $out['gradient'] = $v : self::setPath($out, ['style', 'color', 'gradient'], $v);
                return true;
            case 'size':
            case 'font-size':
                self::isSlug($v) ? $out['fontSize'] = $v : self::setPath($out, ['style', 'typography', 'fontSize'], $v);
                return true;
            case 'font':
                self::isSlug($v) ? $out['fontFamily'] = $v : self::setPath($out, ['style', 'typography', 'fontFamily'], $v);
                return true;
            case 'pad':
            case 'margin':
                if ($v === '') {
                    $this->fail("{$key} needs a value", $at);
                }
                self::setPath($out, ['style', 'spacing', $key === 'pad' ? 'padding' : 'margin'], self::sides($v));
                return true;
            case 'gap':
                if ($v === '') {
                    $this->fail('gap needs a value', $at);
                }
                self::setPath($out, ['style', 'spacing', 'blockGap'], self::spacing($v));
                return true;
            case 'radius':
                self::setPath($out, ['style', 'border', 'radius'], $v);
                return true;
            case 'layout':
                if ($v !== '' && $v[0] === '{') {
                    $d = json_decode($v, true);
                    if (!is_array($d)) {
                        $this->fail('layout is not valid JSON', $at);
                    }
                    $out['layout'] = $d;
                    return true;
                }
                if (!in_array($v, ['constrained', 'flex', 'grid', 'default', 'row', 'stack'], true)) {
                    $this->fail("layout must be constrained, flex, grid, default, row or stack, not \"{$v}\"", $at);
                }
                $out['layout'] = match ($v) {
                    // Flex wraps by default (block-supports/layout.php); core's Row variation is nowrap, which
                    // overflows narrow screens: `wrap="nowrap"` asks for it.
                    'row' => ['type' => 'flex'],
                    'stack' => ['type' => 'flex', 'orientation' => 'vertical'],
                    default => ['type' => $v],
                };
                return true;
            case 'variation':
                $class = 'is-style-' . $v;
                $out['className'] = isset($out['className']) && is_string($out['className']) && $out['className'] !== ''
                    ? $out['className'] . ' ' . $class
                    : $class;
                return true;
            case 'name':
                self::setPath($out, ['metadata', 'name'], $raw);
                return true;
        }
        return false;
    }

    /** @param array<string,mixed> $schemas */
    private function primary(string $name, array $schemas): ?string
    {
        if ($schemas !== []) {
            foreach ($schemas as $key => $schema) {
                if (is_array($schema) && in_array($schema['source'] ?? null, ['rich-text', 'html'], true)) {
                    return (string) $key;
                }
            }
            return null;
        }
        return self::PRIMARY[$name] ?? null;
    }

    private function isInline(string $tag, ?string $primary): bool
    {
        return $primary !== null && isset(self::INLINE[$tag]);
    }

    private function isBlock(string $name): bool
    {
        return $this->registry && ($this->types)($name) !== null;
    }

    /** @param array<string,mixed> $el */
    private function inline(array $el): string
    {
        $tag = (string) $el['tag'];
        $html = '<' . $tag;
        foreach ($el['attrs'] as $k => [$v, $at]) {
            if (!in_array($k, self::INLINE[$tag], true)) {
                $this->fail("<{$tag}> does not take \"{$k}\"", $at);
            }
            $html .= ' ' . $k . '="' . str_replace(['&', '"', '<', '>'], ['&amp;', '&quot;', '&lt;', '&gt;'], $v) . '"';
        }
        if ($tag === 'a' && !isset($el['attrs']['href'])) {
            $this->fail('<a> needs href', $el['at']);
        }
        if ($tag === 'br') {
            if ($el['children'] !== []) {
                $this->fail('<br> is empty', $el['at']);
            }
            return '<br>';
        }
        $html .= '>';
        foreach ($el['children'] as $c) {
            if ($c['type'] === 'text') {
                $html .= self::escapeText($c['text']);
            } elseif ($c['type'] === 'element' && isset(self::INLINE[$c['tag']])) {
                $html .= $this->inline($c);
            } else {
                $this->fail('only inline formatting (' . implode(', ', array_keys(self::INLINE)) . ') inside <' . $tag . '>', $c['at']);
            }
        }
        return $html . '</' . $tag . '>';
    }

    /** @param array<string,mixed> $el */
    private function rawHtml(array $el): string
    {
        if ($el['attrs'] !== []) {
            $this->fail('<raw> takes no attributes', $el['at']);
        }
        $html = '';
        foreach ($el['children'] as $c) {
            if ($c['type'] === 'cdata') {
                $html .= $c['text'];
            } elseif ($c['type'] === 'text' && trim($c['text']) === '') {
                continue;
            } else {
                $this->fail('<raw> holds one CDATA section: <raw><![CDATA[…]]></raw>', $c['at']);
            }
        }
        return $html;
    }

    /** Text as rich-text HTML: & < > escaped, quotes kept (the editor's normal form). */
    private static function escapeText(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * The text of a block that keeps white space (code, preformatted, verse): CDATA exactly as written; plain text
     * without the blank first and last lines and the common indentation of pretty-printed GBX. Newlines stay
     * newlines in core/code and become <br> in preformatted and verse (their rich text, Markup\RichText).
     */
    private static function preserveRich(string $block, string $rich, bool $cdata): string
    {
        if (!$cdata) {
            $rich = (string) preg_replace('~^[ \t]*\r?\n~', '', $rich);
            $rich = (string) preg_replace('~\r?\n[ \t]*$~', '', $rich);
            $lines = explode("\n", str_replace("\r\n", "\n", $rich));
            $indent = null;
            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                preg_match('~^[ \t]*~', $line, $m);
                $indent = $indent === null ? $m[0] : self::commonPrefix($indent, $m[0]);
            }
            if ($indent !== null && $indent !== '' && count($lines) > 1) {
                $rich = implode("\n", array_map(static fn (string $l): string => str_starts_with($l, $indent) ? substr($l, strlen($indent)) : ltrim($l, " \t"), $lines));
            }
        }
        return $block === 'core/code' ? str_replace("\r\n", "\n", $rich) : HtmlToBlocks::rich(str_replace("\r\n", "\n", $rich));
    }

    private static function commonPrefix(string $a, string $b): string
    {
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        return substr($a, 0, $i);
    }

    /** Collapse the indentation white space of pretty-printed GBX at the ends of a text value. */
    private static function trimRich(string $rich): string
    {
        $rich = preg_replace('~^\s+|\s+$~u', '', $rich) ?? $rich;
        // Newlines with indentation inside text read as one space (XML authoring, not <br>).
        return preg_replace('~\s*\n\s*~u', ' ', $rich) ?? $rich;
    }

    // ------------------------------------------------------------------
    // XML reader
    // ------------------------------------------------------------------

    /**
     * One element at $this->pos (which is at "<").
     *
     * @return array{type:string,tag:string,attrs:array<string,array{0:string,1:array{0:int,1:int}}>,children:list<array<string,mixed>>,at:array{0:int,1:int}}
     */
    private function element(int $depth = 0): array
    {
        if ($depth > 64) {
            $this->fail('nesting deeper than 64 levels');
        }
        $at = $this->position($this->pos);
        $this->pos++; // <
        $tag = $this->name('element name');
        $attrs = [];
        while (true) {
            $ws = $this->skipWs();
            if ($this->pos >= $this->len) {
                $this->fail("<{$tag}> is not closed", $at);
            }
            $c = $this->src[$this->pos];
            if ($c === '/') {
                if (($this->src[$this->pos + 1] ?? '') !== '>') {
                    $this->fail('expected "/>"');
                }
                $this->pos += 2;
                return ['type' => 'element', 'tag' => $tag, 'attrs' => $attrs, 'children' => [], 'at' => $at];
            }
            if ($c === '>') {
                $this->pos++;
                break;
            }
            if (!$ws) {
                $this->fail('expected white space before an attribute');
            }
            $aAt = $this->position($this->pos);
            $aName = $this->name('attribute name');
            if (isset($attrs[$aName])) {
                $this->fail("attribute \"{$aName}\" is repeated", $aAt);
            }
            $this->skipWs();
            if (($this->src[$this->pos] ?? '') !== '=') {
                $this->fail("attribute \"{$aName}\" needs =\"value\"");
            }
            $this->pos++;
            $this->skipWs();
            $q = $this->src[$this->pos] ?? '';
            if ($q !== '"' && $q !== "'") {
                $this->fail("the value of \"{$aName}\" must be quoted");
            }
            $end = strpos($this->src, $q, $this->pos + 1);
            if ($end === false) {
                $this->fail("the value of \"{$aName}\" is not closed");
            }
            $rawValue = substr($this->src, $this->pos + 1, $end - $this->pos - 1);
            if (str_contains($rawValue, '<')) {
                $this->fail("\"<\" in the value of \"{$aName}\"; write &lt;", $this->position($this->pos + 1 + (int) strpos($rawValue, '<')));
            }
            $attrs[$aName] = [$this->decode($rawValue, $this->pos + 1), $aAt];
            $this->pos = $end + 1;
        }

        $children = [];
        while (true) {
            if ($this->pos >= $this->len) {
                $this->fail("<{$tag}> is not closed", $at);
            }
            if (str_starts_with(substr($this->src, $this->pos, 2), '</')) {
                $cAt = $this->position($this->pos);
                $this->pos += 2;
                $close = $this->name('closing tag name');
                $this->skipWs();
                if (($this->src[$this->pos] ?? '') !== '>') {
                    $this->fail('expected ">"');
                }
                $this->pos++;
                if ($close !== $tag) {
                    $this->fail("</{$close}> closes <{$tag}> (opened at line {$at[0]}, column {$at[1]})", $cAt);
                }
                return ['type' => 'element', 'tag' => $tag, 'attrs' => $attrs, 'children' => $children, 'at' => $at];
            }
            if (str_starts_with(substr($this->src, $this->pos, 4), '<!--')) {
                $this->comment();
                continue;
            }
            if (str_starts_with(substr($this->src, $this->pos, 9), '<![CDATA[')) {
                $cAt = $this->position($this->pos);
                $end = strpos($this->src, ']]>', $this->pos + 9);
                if ($end === false) {
                    $this->fail('CDATA section is not closed', $cAt);
                }
                $children[] = ['type' => 'cdata', 'text' => substr($this->src, $this->pos + 9, $end - $this->pos - 9), 'at' => $cAt];
                $this->pos = $end + 3;
                continue;
            }
            if ($this->src[$this->pos] === '<') {
                $next = $this->src[$this->pos + 1] ?? '';
                if ($next === '!' || $next === '?') {
                    $this->fail('DOCTYPE and processing instructions are not GBX');
                }
                $children[] = $this->element($depth + 1);
                continue;
            }
            $tAt = $this->position($this->pos);
            $end = strpos($this->src, '<', $this->pos);
            $end = $end === false ? $this->len : $end;
            $raw = substr($this->src, $this->pos, $end - $this->pos);
            $children[] = ['type' => 'text', 'text' => $this->decode($raw, $this->pos), 'at' => $tAt];
            $this->pos = $end;
        }
    }

    private function name(string $what): string
    {
        if (preg_match('~[A-Za-z_][A-Za-z0-9_.:-]*~A', $this->src, $m, 0, $this->pos) !== 1) {
            $this->fail("expected an {$what}");
        }
        $this->pos += strlen($m[0]);
        return $m[0];
    }

    private function skipWs(): bool
    {
        $start = $this->pos;
        while ($this->pos < $this->len && strpos(" \t\r\n", $this->src[$this->pos]) !== false) {
            $this->pos++;
        }
        return $this->pos > $start;
    }

    /** White space, comments and (at the start) one XML declaration. */
    private function skipMisc(bool $start): void
    {
        while (true) {
            $this->skipWs();
            if ($start && str_starts_with(substr($this->src, $this->pos, 5), '<?xml')) {
                $end = strpos($this->src, '?>', $this->pos);
                if ($end === false) {
                    $this->fail('the XML declaration is not closed');
                }
                $this->pos = $end + 2;
                $start = false;
                continue;
            }
            if (str_starts_with(substr($this->src, $this->pos, 4), '<!--')) {
                $this->comment();
                continue;
            }
            return;
        }
    }

    private function comment(): void
    {
        $at = $this->position($this->pos);
        $end = strpos($this->src, '-->', $this->pos + 4);
        if ($end === false) {
            $this->fail('comment is not closed', $at);
        }
        $this->pos = $end + 3;
    }

    /** Entities and character references in text or an attribute value starting at byte $offset. */
    private function decode(string $raw, int $offset): string
    {
        if (!str_contains($raw, '&')) {
            return $raw;
        }
        return (string) preg_replace_callback('~&([^;\s<&]{0,32});?~', function (array $m) use ($raw, $offset): string {
            $ent = $m[1];
            $named = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'", 'nbsp' => "\u{00A0}"];
            if (str_ends_with($m[0], ';')) {
                if (isset($named[$ent])) {
                    return $named[$ent];
                }
                if (preg_match('~^#x([0-9a-fA-F]{1,6})$~', $ent, $h) === 1) {
                    return \WPOS\Support\Utf8::chr((int) hexdec($h[1])) ?: '';
                }
                if (preg_match('~^#([0-9]{1,7})$~', $ent, $d) === 1) {
                    return \WPOS\Support\Utf8::chr((int) $d[1]) ?: '';
                }
            }
            $this->fail('"&' . $ent . (str_ends_with($m[0], ';') ? ';' : '') . '" is not an XML entity; write &amp; for "&"', $this->position($offset + (int) strpos($raw, $m[0])));
        }, $raw);
    }

    /** @return array{0:int,1:int} 1-based line and column (in characters) of byte $offset */
    private function position(int $offset): array
    {
        $before = substr($this->src, 0, max(0, $offset));
        $line = substr_count($before, "\n") + 1;
        $nl = strrpos($before, "\n");
        $lineText = $nl === false ? $before : substr($before, $nl + 1);
        return [$line, mb_strlen($lineText, 'UTF-8') + 1];
    }

    /**
     * @param array{0:int,1:int}|null $at
     * @return never
     */
    private function fail(string $reason, ?array $at = null): never
    {
        [$line, $col] = $at ?? $this->position($this->pos);
        throw EngineError::invalidInput("GBX line {$line}, column {$col}: {$reason}", ['format' => 'gbx', 'line' => $line, 'col' => $col]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
