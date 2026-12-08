<?php
/**
 * The innerContent-preserving block tree: the parse_blocks() shape kept internally, freeform and
 * unknown blocks kept byte for byte, serialized only through core serialize_blocks() (01 §2, §4).
 *
 * - parse() is core parse_blocks() (wp-includes/blocks.php, WP_Block_Parser in
 *   wp-includes/class-wp-block-parser.php); serialize() is core serialize_blocks(), which writes
 *   each block from its innerContent (strings and inner-block slots) with
 *   get_comment_delimited_block_content(). Nothing here concatenates block markup, so a
 *   container's children always stay inside its wrapper (the bug of
 *   src/Gutenberg/BlockSerializer.php mergeInnerContent, 09 §1).
 * - For markup the editor saved (attribute JSON in serialize_block_attributes() form, `wp:x`
 *   names) parse → serialize is byte-identical. Other spellings of the same blocks (`wp:core/x`,
 *   `<!-- wp:x --><!-- /wp:x -->`, attribute JSON with spaces or \u escapes) come back
 *   parse-identical, in the editor's canonical spelling.
 * - Top level (01 §3.1, §4): parse_blocks() returns the text between top-level blocks as blocks
 *   with a null name. Whitespace-only ones are *gaps*: kept byte for byte, not nodes, not counted
 *   in paths. The others are `core/freeform` nodes (classic content), kept byte for byte.
 * - Unknown blocks (decision C): a name the block registry does not know. They are kept byte for
 *   byte like any other block; node() marks them `unknown: true`. TreeOps refuses changes to them.
 *
 * Internal keys (KEY_INDEX, KEY_REF) may ride on blocks during a gb_apply batch for bid tracking
 * and refs (01 §3.2, §3.4); serialize_block() reads only blockName, attrs, innerBlocks and
 * innerContent, so they never reach stored content (D5).
 *
 * Owner: GB-TREE. Spec: 01 §2, §4.
 *
 * @package WPOS\GutenbergEngine\Tree
 */

namespace WPOS\GutenbergEngine\Tree;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Tree
{
    /** The node name of top-level classic content (01 §2.1, §4). */
    public const FREEFORM = 'core/freeform';

    /** The inner-block slot marker of `html` (02 §2.1). Never stored. */
    public const INNER_MARKER = '<!--wpos:inner-->';

    /** Separator of new top-level blocks and of the children of a new container (01 §4). */
    public const SEPARATOR = "\n\n";

    /** Block key: the node's pre-order index in the batch's start state (bid tracking, 01 §3.2). */
    public const KEY_INDEX = 'wpos:index';

    /** Block key: the `ref` of an inserted node (01 §3.4). Never stored. */
    public const KEY_REF = 'wpos:ref';

    /** The core path syntax (common.json path). */
    public const PATH_PATTERN = '/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*$/';

    /** @var (\Closure(string): bool)|null */
    private readonly ?\Closure $registered;

    /**
     * @param list<array<string,mixed>> $blocks parse_blocks() output, untouched
     * @param (callable(string): bool)|null $isRegistered whether a block name is registered; null =
     *        WP_Block_Type_Registry when WordPress is loaded, else every name counts as registered
     */
    public function __construct(private readonly array $blocks = [], ?callable $isRegistered = null)
    {
        $this->registered = $isRegistered === null ? null : \Closure::fromCallable($isRegistered);
    }

    /**
     * Parse stored content (parse_blocks, wp-includes/blocks.php).
     */
    public static function parse(string $content): self
    {
        if (!function_exists('parse_blocks')) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'parse_blocks() is not loaded']);
        }

        // parse_blocks() runs the block_parser_class filter and WP_Block_Parser::parse() (wp-includes/blocks.php).
        return new self(array_values(parse_blocks($content)));
    }

    /**
     * Serialize with serialize_blocks() (never concatenation).
     */
    public function serialize(): string
    {
        if (!function_exists('serialize_blocks')) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'serialize_blocks() is not loaded']);
        }

        // serialize_blocks() → serialize_block() over innerContent (wp-includes/blocks.php, 5.3.1+).
        return serialize_blocks($this->blocks);
    }

    /**
     * The parse_blocks() shape (internal; innerContent included).
     */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * The node at $path in the engine shape (01 §2.1), or null.
     *
     * Shape: `{path, name, attrs, inner, html}` plus `unknown: true` for an unregistered type. `attrs`
     * are the delimiter attributes only (sourced attributes are Catalog\Sourcing's); `html` is the
     * block's own markup with each inner block replaced by INNER_MARKER (for `core/freeform`, the
     * classic content). `bid` is not set: it needs the read's base_hash (Document\Addressing).
     */
    public function node(string $path): ?array
    {
        $block = self::blockAt($this->blocks, $path);

        return $block === null ? null : $this->shape($block, $path);
    }

    /**
     * common.json counts: blocks, html_blocks, freeform, unknown, unmaterialized.
     *
     * `blocks` counts every node (freeform and unknown included); `html_blocks` the `core/html`
     * and `core/freeform` nodes. `unmaterialized` lives in the draft's `_wpos_gb_draft` meta
     * (02 §5.5), not in the markup, so the tree reports 0 and the reader overrides it.
     */
    public function counts(): array
    {
        $counts = ['blocks' => 0, 'html_blocks' => 0, 'freeform' => 0, 'unknown' => 0, 'unmaterialized' => 0];
        foreach (self::preorder($this->blocks) as $entry) {
            $name = self::nameOf($entry['block']);
            $counts['blocks']++;
            if ($name === self::FREEFORM) {
                $counts['freeform']++;
            }
            if ($name === self::FREEFORM || $name === 'core/html') {
                $counts['html_blocks']++;
            }
            if ($this->unknown($entry['block'])) {
                $counts['unknown']++;
            }
        }

        return $counts;
    }

    // ------------------------------------------------------------------
    // Pure static helpers (shared by TreeOps, Addressing, BlockDiff, readers)
    // ------------------------------------------------------------------

    /** True for a top-level parsed block with a null name and only whitespace (01 §4). */
    public static function isGap(array $block): bool
    {
        return ($block['blockName'] ?? null) === null && trim(self::ownHtml($block)) === '';
    }

    /** The node name of a block: its blockName, or core/freeform for top-level classic content. */
    public static function nameOf(array $block): string
    {
        $name = $block['blockName'] ?? null;

        return is_string($name) && $name !== '' ? $name : self::FREEFORM;
    }

    /** The block's delimiter attributes (parse_blocks() gives [] for none). */
    public static function attrsOf(array $block): array
    {
        return is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
    }

    /** The block's own markup with INNER_MARKER for each inner-block slot (02 §2.1). */
    public static function html(array $block): string
    {
        $out = '';
        foreach (self::contentOf($block) as $chunk) {
            $out .= is_string($chunk) ? $chunk : self::INNER_MARKER;
        }

        return $out;
    }

    /**
     * Every node in pre-order (the bid index order, 01 §3.2): top-level gaps skipped, freeform
     * and unknown blocks included.
     *
     * @param list<array<string,mixed>> $blocks parse_blocks() shape
     * @return list<array{path:string,index:int,depth:int,parent:?string,block:array<string,mixed>}>
     */
    public static function preorder(array $blocks): array
    {
        $out = [];
        $walk = static function (array $list, ?string $parent, int $depth) use (&$walk, &$out): void {
            $i = 0;
            foreach ($list as $block) {
                if (!is_array($block) || ($depth === 0 && self::isGap($block))) {
                    continue;
                }
                $path = $parent === null ? (string) $i : $parent . '.' . $i;
                $out[] = ['path' => $path, 'index' => count($out), 'depth' => $depth, 'parent' => $parent, 'block' => $block];
                $walk(self::innerOf($block), $path, $depth + 1);
                $i++;
            }
        };
        $walk(array_values($blocks), null, 0);

        return $out;
    }

    /**
     * The block at $path, or null (also for a malformed path).
     *
     * @param list<array<string,mixed>> $blocks parse_blocks() shape
     */
    public static function blockAt(array $blocks, string $path): ?array
    {
        $steps = self::steps($path);
        if ($steps === null) {
            return null;
        }
        $list = self::nodesOf($blocks);
        $block = null;
        foreach ($steps as $step) {
            if (!isset($list[$step])) {
                return null;
            }
            $block = $list[$step];
            $list = self::innerOf($block);
        }

        return $block;
    }

    /**
     * The indexes of a path, or null when it is not a path (common.json path).
     *
     * @return list<int>|null
     */
    public static function steps(string $path): ?array
    {
        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            return null;
        }

        return array_map('intval', explode('.', $path));
    }

    /**
     * The top-level nodes (gaps left out), in order.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function nodesOf(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn ($b): bool => is_array($b) && !self::isGap($b)));
    }

    /**
     * The top level as parse_blocks() would return it after a re-parse: adjacent null-name blocks
     * merged into one (WP_Block_Parser emits all text between two blocks as one freeform block),
     * empty ones dropped.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function normalizeTop(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? null) !== null) {
                $out[] = $block;
                continue;
            }
            $html = self::ownHtml($block);
            if ($html === '') {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && ($out[$last]['blockName'] ?? null) === null) {
                $html = self::ownHtml($out[$last]) . $html;
                $out[$last] = self::freeformBlock($html);
                continue;
            }
            $out[] = $block;
        }

        return $out;
    }

    /**
     * A top-level null-name block (a gap or freeform content) in parse_blocks() shape.
     *
     * @return array<string,mixed>
     */
    public static function freeformBlock(string $html): array
    {
        // WP_Block_Parser::freeform() (wp-includes/class-wp-block-parser.php).
        return ['blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => $html, 'innerContent' => [$html]];
    }

    /**
     * A parse_blocks()-shaped block from a name, delimiter attributes, its inner blocks and its own
     * markup with INNER_MARKER for each slot (02 §2.1). Without markers and with inner blocks, the
     * children follow the markup.
     *
     * @param list<array<string,mixed>> $innerBlocks
     * @return array<string,mixed>
     * @throws EngineError gb_invalid_input when the markers do not match the inner blocks
     */
    public static function make(string $name, array $attrs = [], array $innerBlocks = [], string $html = ''): array
    {
        $parts = explode(self::INNER_MARKER, $html);
        $slots = count($parts) - 1;
        if ($slots === 0 && $innerBlocks !== []) {
            $parts = array_merge([$html], array_fill(0, count($innerBlocks), ''));
            $slots = count($innerBlocks);
        }
        if ($slots !== count($innerBlocks)) {
            throw EngineError::invalidInput("html of {$name} has {$slots} inner-block markers for " . count($innerBlocks) . ' inner blocks', ['name' => $name]);
        }
        $content = [];
        foreach ($parts as $k => $part) {
            if ($k > 0) {
                $content[] = null;
            }
            $content[] = $part;
        }

        return self::withContent(['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => array_values($innerBlocks)], $content);
    }

    /**
     * $block with innerContent set to $content in parse_blocks() normal form (adjacent strings
     * merged, empty strings dropped, as WP_Block_Parser::add_inner_block() never emits them) and
     * innerHTML recomputed (the strings joined).
     *
     * @param list<string|null> $content
     * @return array<string,mixed>
     */
    public static function withContent(array $block, array $content): array
    {
        $normal = [];
        foreach ($content as $chunk) {
            if ($chunk === null) {
                $normal[] = null;
                continue;
            }
            $chunk = (string) $chunk;
            if ($chunk === '') {
                continue;
            }
            $last = count($normal) - 1;
            if ($last >= 0 && is_string($normal[$last])) {
                $normal[$last] .= $chunk;
            } else {
                $normal[] = $chunk;
            }
        }
        // Key order of WP_Block_Parser_Block (wp-includes/class-wp-block-parser-block.php), then any internal keys.
        return [
            'blockName' => $block['blockName'] ?? null,
            'attrs' => self::attrsOf($block),
            'innerBlocks' => self::innerOf($block),
            'innerHTML' => implode('', array_filter($normal, 'is_string')),
            'innerContent' => $normal,
        ] + $block;
    }

    /** @return list<array<string,mixed>> */
    public static function innerOf(array $block): array
    {
        return is_array($block['innerBlocks'] ?? null) ? array_values($block['innerBlocks']) : [];
    }

    /** @return list<string|null> */
    public static function contentOf(array $block): array
    {
        if (is_array($block['innerContent'] ?? null)) {
            return array_values($block['innerContent']);
        }

        return [(string) ($block['innerHTML'] ?? '')];
    }

    /**
     * A tree over $blocks that keeps $from's block registry (TreeOps results).
     *
     * @param list<array<string,mixed>> $blocks
     */
    public static function derive(self $from, array $blocks): self
    {
        return new self(array_values($blocks), $from->registered);
    }

    /**
     * $tree with every node tagged with its pre-order index (KEY_INDEX), so a bid read from it
     * keeps naming the same block while a batch moves blocks around (01 §3.2).
     */
    public static function tag(self $tree): self
    {
        $index = 0;
        $walk = static function (array $list, bool $top) use (&$walk, &$index): array {
            foreach ($list as $k => $block) {
                if (!is_array($block) || ($top && self::isGap($block))) {
                    continue;
                }
                $block[self::KEY_INDEX] = $index++;
                if (self::innerOf($block) !== []) {
                    $block['innerBlocks'] = $walk(self::innerOf($block), false);
                }
                $list[$k] = $block;
            }
            return $list;
        };

        return self::derive($tree, $walk(array_values($tree->blocks), true));
    }

    /** True when $block's type is not registered (decision C). Null-name blocks are never unknown. */
    public static function isUnknown(self $tree, array $block): bool
    {
        return $tree->unknown($block);
    }

    /**
     * The unregistered block names in $block's subtree ($block included), sorted, unique.
     *
     * @return list<string>
     */
    public static function unknownNames(self $tree, array $block): array
    {
        $names = [];
        $walk = static function (array $b) use (&$walk, &$names, $tree): void {
            if ($tree->unknown($b)) {
                $names[self::nameOf($b)] = true;
            }
            foreach (self::innerOf($b) as $child) {
                $walk($child);
            }
        };
        $walk($block);
        $names = array_keys($names);
        sort($names, SORT_STRING);

        return $names;
    }

    // ------------------------------------------------------------------
    // Private
    // ------------------------------------------------------------------

    private function unknown(array $block): bool
    {
        $name = $block['blockName'] ?? null;
        if (!is_string($name) || $name === '') {
            return false;
        }
        if ($this->registered !== null) {
            return !($this->registered)($name);
        }
        if (class_exists('WP_Block_Type_Registry')) {
            // WP_Block_Type_Registry::is_registered() (wp-includes/class-wp-block-type-registry.php).
            return !\WP_Block_Type_Registry::get_instance()->is_registered($name);
        }

        return false;
    }

    /** @return array<string,mixed> */
    private function shape(array $block, string $path): array
    {
        $inner = [];
        foreach (self::innerOf($block) as $i => $child) {
            $inner[] = $this->shape($child, $path . '.' . $i);
        }
        $node = [
            'path' => $path,
            'name' => self::nameOf($block),
            'attrs' => self::attrsOf($block),
            'inner' => $inner,
            'html' => self::html($block),
        ];
        if ($this->unknown($block)) {
            $node['unknown'] = true;
        }

        return $node;
    }

    private static function ownHtml(array $block): string
    {
        return implode('', array_filter(self::contentOf($block), 'is_string'));
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
