<?php
/**
 * Sourced attributes (html, rich-text, text, attribute, query, raw, tag) read from a block's markup
 * with WP_HTML_Processor and the 01 §2.2 selector subset.
 *
 * WordPress has no PHP API that sources attributes: parse_blocks() returns only the delimiter JSON
 * (wp-includes/blocks.php). The editor sources them with hpq over the block's innerHTML
 * (@wordpress/blocks getBlockAttribute; **unverified** against the JS here, proven by the oracle, 08 §3):
 *
 * | source | value |
 * |---|---|
 * | `attribute` | the `attribute` of the first element matching `selector` (the fragment's first element when no selector); a `boolean` attribute is its presence |
 * | `text` | the textContent of the match |
 * | `html`, `rich-text` | the innerHTML of the match |
 * | `raw` | the whole innerHTML of the block, trimmed |
 * | `tag` | the lower-case tag name of the match |
 * | `query` | one object per element matching `selector`, each sub-attribute sourced relative to that element |
 *
 * A value that does not fit the attribute's `type` or `enum` is dropped (the editor then uses the default).
 *
 * The markup is read with WP_HTML_Processor::create_fragment() (wp-includes/html-api/class-wp-html-processor.php,
 * 6.4+; next_token(), get_current_depth(), expects_closer() and serialize_token() 6.7+), so implied tags are
 * closed the way a browser closes them, and innerHTML is the processor's normalized serialization. Markup the
 * processor cannot parse leaves every sourced attribute unsourced. Selectors: type, `*`, `.class`, `[attr]`,
 * `[attr="v"]`, `:not([attr])`, descendant, child and comma lists (every selector of the core block.json files
 * of WordPress 7.1.5); anything else leaves that attribute out of `attrs` and lists it in `unsourced`.
 *
 * Owner: GB-CATALOG. Spec: 01 §2.2.
 *
 * @package WPOS\GutenbergEngine\Catalog
 */

namespace WPOS\GutenbergEngine\Catalog;

defined('ABSPATH') || exit;

final class Sourcing
{
    /** The attribute sources the editor reads from markup (01 §2.2). */
    public const SOURCES = ['attribute', 'text', 'html', 'rich-text', 'raw', 'tag', 'query'];

    /** @var \Closure(string): ?array */
    private \Closure $attributesOf;

    private static ?object $unsupported = null;

    /**
     * @param \Closure|null $attributesOf fn(string $block): ?array the registered attribute schemas (tests); default WP_Block_Type_Registry
     */
    public function __construct(?\Closure $attributesOf = null)
    {
        $this->attributesOf = $attributesOf ?? static function (string $block): ?array {
            if (!class_exists('\WP_Block_Type_Registry')) {
                return null;
            }
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($block);
            return $type instanceof \WP_Block_Type ? (array) ($type->attributes ?? []) : null;
        };
    }

    /**
     * {attrs, unsourced}: the attributes of $block sourced from its $innerHtml.
     *
     * @return array{attrs:array<string,mixed>,unsourced:list<string>}
     */
    public function sourced(string $block, string $innerHtml): array
    {
        $schemas = ($this->attributesOf)($block);
        $sourced = [];
        foreach ((array) $schemas as $name => $schema) {
            if (is_array($schema) && in_array($schema['source'] ?? null, self::SOURCES, true)) {
                $sourced[(string) $name] = $schema;
            }
        }
        if ($sourced === []) {
            return ['attrs' => [], 'unsourced' => []];
        }

        $root = self::tree($innerHtml);
        $attrs = [];
        $unsourced = [];
        foreach ($sourced as $name => $schema) {
            if ($root === null) {
                $unsourced[] = $name;
                continue;
            }
            $value = self::evaluate($schema, $root, $innerHtml, true);
            if ($value === self::unsupported()) {
                $unsourced[] = $name;
                continue;
            }
            if ($value !== null && self::fits($value, $schema)) {
                $attrs[$name] = $value;
            }
        }
        return ['attrs' => $attrs, 'unsourced' => $unsourced];
    }

    /**
     * The sourced value of one attribute schema within $scope (null when nothing matched).
     *
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $scope a tree node: the fragment root, or an element of a query
     * @return mixed the value, or self::unsupported()
     */
    private static function evaluate(array $schema, array $scope, string $innerHtml, bool $isRoot)
    {
        $source = (string) $schema['source'];
        if ($source === 'raw') {
            return trim($innerHtml);
        }
        $selector = isset($schema['selector']) && is_string($schema['selector']) && trim($schema['selector']) !== ''
            ? $schema['selector'] : null;

        if ($source === 'query') {
            if ($selector === null) {
                return self::unsupported();
            }
            $matches = self::select($scope, $selector, false);
            if ($matches === self::unsupported()) {
                return $matches;
            }
            $sub = is_array($schema['query'] ?? null) ? $schema['query'] : [];
            $rows = [];
            foreach ($matches as $element) {
                $row = [];
                foreach ($sub as $key => $subSchema) {
                    if (!is_array($subSchema) || !in_array($subSchema['source'] ?? null, self::SOURCES, true)) {
                        continue;
                    }
                    $v = self::evaluate($subSchema, $element, '', false);
                    if ($v === self::unsupported()) {
                        return $v;
                    }
                    if ($v !== null && self::fits($v, $subSchema)) {
                        $row[(string) $key] = $v;
                    }
                }
                $rows[] = $row;
            }
            return $rows;
        }

        if ($selector === null) {
            // hpq applies a matcher without a selector to the node it is given: the query element, or for
            // a top-level attribute the fragment, whose attribute/tag matchers read its first element.
            $node = $isRoot ? self::firstElement($scope) : $scope;
        } else {
            $found = self::select($scope, $selector, true);
            if ($found === self::unsupported()) {
                return $found;
            }
            $node = $found[0] ?? null;
        }

        $boolean = ($schema['type'] ?? null) === 'boolean';
        if ($node === null) {
            return $source === 'attribute' && $boolean ? false : null;
        }
        switch ($source) {
            case 'attribute':
                $attr = strtolower((string) ($schema['attribute'] ?? ''));
                if ($attr === '') {
                    return self::unsupported();
                }
                $has = array_key_exists($attr, $node['attrs'] ?? []);
                if ($boolean) {
                    return $has;
                }
                return $has ? (string) $node['attrs'][$attr] : null;
            case 'text':
                return self::text($node);
            case 'html':
            case 'rich-text':
                return self::inner($node);
            case 'tag':
                return isset($node['tag']) ? strtolower((string) $node['tag']) : null;
        }
        return self::unsupported();
    }

    /** The marker of a selector or source outside the supported subset (the attribute stays unsourced). */
    private static function unsupported(): object
    {
        return self::$unsupported ??= new \stdClass();
    }

    /** @param array<string,mixed> $schema */
    private static function fits($value, array $schema): bool
    {
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return false;
        }
        $types = isset($schema['type']) ? (array) $schema['type'] : [];
        if ($types === []) {
            return true;
        }
        foreach ($types as $type) {
            $ok = match ($type) {
                'string', 'rich-text' => is_string($value),
                'boolean' => is_bool($value),
                'number' => is_int($value) || is_float($value),
                'integer' => is_int($value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    // -----------------------------------------------------------------
    // The tree
    // -----------------------------------------------------------------

    /**
     * A small element tree of $html built from the HTML API token stream, or null when the processor
     * gives up. Elements: {tag, attrs, open, close, children}; text: {text, html}; other tokens: {html}.
     *
     * @return array<string,mixed>|null
     */
    public static function tree(string $html): ?array
    {
        if (!class_exists('\WP_HTML_Processor') || !method_exists('\WP_HTML_Processor', 'serialize_token')) {
            return null;
        }
        // wp-includes/html-api/class-wp-html-processor.php: create_fragment() parses in a BODY context;
        // opener depth is the element's own depth (HTML > BODY > x = 3), a closer's the parent's.
        $p = \WP_HTML_Processor::create_fragment($html);
        if ($p === null) {
            return null;
        }
        $root = ['tag' => null, 'attrs' => [], 'children' => [], 'depth' => 2];
        $stack = [&$root];
        while ($p->next_token()) {
            $type = $p->get_token_type();
            $depth = (int) $p->get_current_depth();
            if ($type === '#tag' && $p->is_tag_closer()) {
                while (count($stack) > 1 && $stack[count($stack) - 1]['depth'] > $depth) {
                    array_pop($stack);
                }
                continue;
            }
            while (count($stack) > 1 && $stack[count($stack) - 1]['depth'] >= $depth) {
                array_pop($stack);
            }
            $parent = &$stack[count($stack) - 1];
            if ($type === '#tag') {
                $attrs = [];
                foreach ((array) $p->get_attribute_names_with_prefix('') as $name) {
                    $v = $p->get_attribute($name);
                    $attrs[strtolower((string) $name)] = $v === true ? '' : (string) $v;
                }
                $tag = strtolower((string) $p->get_tag());
                $node = [
                    'tag' => $tag,
                    'attrs' => $attrs,
                    'open' => (string) $p->serialize_token(),
                    'close' => $p->expects_closer() ? '</' . $tag . '>' : '',
                    'children' => [],
                    'depth' => $depth,
                ];
                $parent['children'][] = $node;
                if ($p->expects_closer()) {
                    $stack[] = &$parent['children'][count($parent['children']) - 1];
                }
            } elseif ($type === '#text') {
                $parent['children'][] = ['text' => (string) $p->get_modifiable_text(), 'html' => (string) $p->serialize_token()];
            } else {
                $parent['children'][] = ['html' => (string) $p->serialize_token()];
            }
            unset($parent);
        }
        if ($p->get_last_error() !== null) {
            return null;
        }
        return $root;
    }

    /** @param array<string,mixed> $node */
    private static function inner(array $node): string
    {
        $out = '';
        foreach ($node['children'] ?? [] as $child) {
            $out .= isset($child['tag']) ? $child['open'] . self::inner($child) . $child['close'] : (string) ($child['html'] ?? '');
        }
        return $out;
    }

    /** @param array<string,mixed> $node */
    private static function text(array $node): string
    {
        $out = '';
        foreach ($node['children'] ?? [] as $child) {
            if (isset($child['tag'])) {
                $out .= self::text($child);
            } elseif (array_key_exists('text', $child)) {
                $out .= $child['text'];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $node */
    private static function firstElement(array $node): ?array
    {
        foreach ($node['children'] ?? [] as $child) {
            if (isset($child['tag'])) {
                return $child;
            }
        }
        return null;
    }

    // -----------------------------------------------------------------
    // Selectors (01 §2.2 subset)
    // -----------------------------------------------------------------

    /**
     * Elements below $scope matching $selector, in document order (querySelector[All] semantics: the scope
     * itself never matches, its descendants do, and ancestors above it do not take part).
     *
     * @param array<string,mixed> $scope
     * @return list<array<string,mixed>>|object a list, or self::unsupported()
     */
    private static function select(array $scope, string $selector, bool $first)
    {
        $complex = self::parseSelector($selector);
        if ($complex === null) {
            return self::unsupported();
        }
        $out = [];
        $walk = static function (array $node, array $ancestors) use (&$walk, &$out, $complex, $first): bool {
            foreach ($node['children'] ?? [] as $child) {
                if (!isset($child['tag'])) {
                    continue;
                }
                foreach ($complex as $chain) {
                    if (self::matchesChain($chain, $child, $ancestors)) {
                        $out[] = $child;
                        if ($first) {
                            return true;
                        }
                        break;
                    }
                }
                if ($walk($child, array_merge([$child], $ancestors))) {
                    return true;
                }
            }
            return false;
        };
        $walk($scope, []);
        return $out;
    }

    /**
     * @param list<array{combinator:?string,compound:array<string,mixed>}> $chain rightmost last
     * @param list<array<string,mixed>> $ancestors nearest first, within the scope
     */
    private static function matchesChain(array $chain, array $element, array $ancestors): bool
    {
        $i = count($chain) - 1;
        if (!self::matchesCompound($chain[$i]['compound'], $element)) {
            return false;
        }
        return self::matchAncestors($chain, $i, $ancestors);
    }

    /** @param list<array<string,mixed>> $ancestors */
    private static function matchAncestors(array $chain, int $i, array $ancestors): bool
    {
        if ($i === 0) {
            return true;
        }
        $combinator = $chain[$i]['combinator'];
        $compound = $chain[$i - 1]['compound'];
        if ($combinator === '>') {
            return $ancestors !== [] && self::matchesCompound($compound, $ancestors[0])
                && self::matchAncestors($chain, $i - 1, array_slice($ancestors, 1));
        }
        foreach ($ancestors as $k => $ancestor) {
            if (self::matchesCompound($compound, $ancestor) && self::matchAncestors($chain, $i - 1, array_slice($ancestors, $k + 1))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $c */
    private static function matchesCompound(array $c, array $element): bool
    {
        if ($c['tag'] !== null && $c['tag'] !== $element['tag']) {
            return false;
        }
        $classes = preg_split('/\s+/', trim((string) ($element['attrs']['class'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($c['classes'] as $class) {
            if (!in_array($class, $classes, true)) {
                return false;
            }
        }
        foreach ($c['attrs'] as [$name, $value, $negated]) {
            $has = array_key_exists($name, $element['attrs']) && ($value === null || $element['attrs'][$name] === $value);
            if ($has === $negated) {
                return false;
            }
        }
        return true;
    }

    /**
     * A comma list of chains, or null when the selector is outside the subset.
     *
     * @return list<list<array{combinator:?string,compound:array<string,mixed>}>>|null
     */
    public static function parseSelector(string $selector): ?array
    {
        $out = [];
        foreach (explode(',', $selector) as $part) {
            $part = trim($part);
            if ($part === '') {
                return null;
            }
            $part = (string) preg_replace('/\s*>\s*/', '>', $part);
            $tokens = preg_split('/(>|\s+)/', $part, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $chain = [];
            $combinator = null;
            foreach ((array) $tokens as $token) {
                if ($token === '>' || trim($token) === '') {
                    $combinator = $token === '>' ? '>' : ' ';
                    continue;
                }
                $compound = self::parseCompound($token);
                if ($compound === null) {
                    return null;
                }
                $chain[] = ['combinator' => $chain === [] ? null : ($combinator ?? ' '), 'compound' => $compound];
                $combinator = null;
            }
            if ($chain === [] || $combinator !== null) {
                return null;
            }
            $out[] = $chain;
        }
        return $out;
    }

    /** @return array{tag:?string,classes:list<string>,attrs:list<array{0:string,1:?string,2:bool}>}|null */
    private static function parseCompound(string $s): ?array
    {
        $ident = '[A-Za-z_][A-Za-z0-9_-]*';
        $attr = '\[\s*(' . $ident . ')\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|(' . $ident . ')))?\s*\]';
        if (!preg_match('/^(\*|[A-Za-z][A-Za-z0-9-]*)?/', $s, $m)) {
            return null;
        }
        $tag = ($m[1] ?? '') === '' || $m[1] === '*' ? null : strtolower($m[1]);
        $rest = substr($s, strlen($m[0]));
        $classes = [];
        $attrs = [];
        while ($rest !== '') {
            if (preg_match('/^\.(' . $ident . ')/', $rest, $mm)) {
                $classes[] = $mm[1];
            } elseif (preg_match('/^' . $attr . '/', $rest, $mm)) {
                $attrs[] = [strtolower($mm[1]), self::attrValue($mm), false];
            } elseif (preg_match('/^:not\(\s*' . $attr . '\s*\)/', $rest, $mm)) {
                $attrs[] = [strtolower($mm[1]), self::attrValue($mm), true];
            } else {
                return null;
            }
            $rest = substr($rest, strlen($mm[0]));
        }
        if ($tag === null && $classes === [] && $attrs === [] && $m[0] !== '*') {
            return null;
        }
        return ['tag' => $tag, 'classes' => $classes, 'attrs' => $attrs];
    }

    /** @param array<int,string> $m */
    private static function attrValue(array $m): ?string
    {
        foreach ([2, 3, 4] as $i) {
            if (isset($m[$i]) && $m[$i] !== '') {
                return $m[$i];
            }
        }
        return isset($m[2]) || isset($m[3]) ? '' : null;
    }
}

