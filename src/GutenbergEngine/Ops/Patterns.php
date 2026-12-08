<?php
/**
 * insert_pattern (copy, or a synced core/block reference), synced pattern overrides and the checks of a
 * core/block instance (03 §2.11, 03 §7).
 *
 * expand($op) gives the parse_blocks()-shaped blocks one insert_pattern op inserts; ApplyExecutor places
 * them, checks the container's lock and the copy's nesting, and reports the op row.
 *
 * - `pattern` is a registered pattern (WP_Block_Patterns_Registry::get_registered(),
 *   wp-includes/class-wp-block-patterns-registry.php) or `wp_block:<id>`, a `wp_block` post the acting user
 *   can read (not trashed). Neither: gb_not_found `{what: "pattern", id}`.
 * - `mode: "synced"` (only for a synced `wp_block`, gb_invalid_input otherwise) is one new `core/block`
 *   `{ref}`; `overrides` go to its `content` attribute as `{<metadata.name>: {<attr>: value}}`
 *   (wp-includes/blocks/block.php, 6.6+), each name an overridable block of the pattern and each attribute
 *   one of its overridable attributes (Catalog\Patterns::overrides), else gb_binding_unsupported. A synced
 *   pattern cannot include itself (gb_bad_nesting).
 * - `mode: "copy"` keeps the pattern's bytes (decision P5-T, WORKPLAN gaps): the blocks are not re-made or
 *   re-checked as caller markup, because the pattern's markup is the site's (the theme's, a plugin's or a
 *   user's), and the editor's own inserter keeps it too. What is checked is what the caller's authority
 *   covers: every type registered (gb_unknown_type), `core/html` / `core/freeform` only with `allow_html`
 *   (gb_html_not_allowed, safety floor 7), and (in ApplyExecutor) the placement's nesting. Whitespace gaps
 *   and top-level classic content are left out.
 * - A copy is marked as the 7.1.5 editor marks an inserted pattern (wp-includes/js/dist/block-editor.js
 *   parsePattern(), verified in the 7.1.5 build): only when the pattern has exactly one top-level block,
 *   that block's `metadata` gains `patternName` (the registered name, or `core/block/<id>` for a user
 *   pattern, mapUserPattern()), `name` (its own, else the pattern title) and `categories` (the pattern's).
 *   `metadata.patternName` is what 7.0+'s contentOnly editing of unsynced patterns keys on
 *   (isSectionBlockCandidate(), unless the `disableContentOnlyForUnsyncedPatterns` editor setting); inside
 *   it only attributes with `role: "content"` (block.json) stay editable, so nothing is written for `role`.
 * - Copied into a `pattern` document, the copy's pattern-overrides bindings are dropped (03 §2.6: the
 *   override names would repeat); dropped() lists their paths relative to the inserted blocks.
 *
 * Owner: GB-PATTERNS-WRITE. Spec: 03 §2.11, 03 §7.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BindingSources;
use WPOS\GutenbergEngine\Catalog\Patterns as PatternCatalog;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\Addressing;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Writer;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Patterns
{
    /** Blocks a copy writes only with allow_html (Validate\Structural::HTML_BLOCKS, 03 §5.4 rule 7). */
    public const HTML_BLOCKS = ['core/html', 'core/freeform'];

    /** @var list<string> paths (relative to the inserted blocks) whose pattern-overrides binding the last copy dropped */
    private array $dropped = [];

    /**
     * @param \Closure|null $lookup fn(string $pattern): ?array{content:string,id:?int,synced:bool,title:string,categories?:list<string>}
     * @param \Closure|null $registered fn(string $block): bool, is the type registered
     * @param DocumentRef|null $doc the document inserted into
     * @param int|null $opIndex the op's index (Writer::newBlock)
     */
    public function __construct(
        private readonly ?\Closure $lookup = null,
        private readonly ?\Closure $registered = null,
        private readonly ?DocumentRef $doc = null,
        private readonly bool $allowHtml = false,
        private readonly ?int $opIndex = null,
        private readonly BindingSources $bindings = new BindingSources(),
    ) {
    }

    /**
     * The parse_blocks()-shaped blocks an insert_pattern op inserts.
     */
    public function expand(array $op): array
    {
        $this->dropped = [];
        $name = (string) ($op['pattern'] ?? '');
        $mode = (string) ($op['mode'] ?? 'copy');
        $ref = is_string($op['ref'] ?? null) && $op['ref'] !== '' ? $op['ref'] : null;
        $pattern = $this->lookup($name);
        if ($pattern === null) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'pattern', 'id' => $name]);
        }

        if ($mode === 'synced') {
            if (!$pattern['synced'] || $pattern['id'] === null) {
                throw EngineError::invalidInput("pattern {$name} is not synced; insert it with mode copy", ['pattern' => $name]);
            }
            if ($this->doc !== null && $this->doc->kind === DocumentRef::KIND_PATTERN && $this->doc->postId === $pattern['id']) {
                throw new EngineError(ErrorCodes::GB_BAD_NESTING, ['child' => 'core/block', 'parent' => $this->doc->doc, 'reason' => 'a synced pattern cannot include itself']);
            }
            $attrs = ['ref' => $pattern['id']];
            if (!empty($op['overrides'])) {
                // The core/block `content` attribute holds the overrides (wp-includes/blocks/block.php, 6.6+).
                $attrs['content'] = $this->overrides($name, (string) $pattern['content'], (array) $op['overrides']);
            }
            return [Writer::newBlock('core/block', $attrs, [], null, $this->opIndex, $ref)];
        }

        $blocks = $this->copyBlocks($pattern, $name);
        if ($blocks === []) {
            throw EngineError::invalidInput("pattern {$name} has no blocks", ['pattern' => $name]);
        }
        if ($ref !== null) {
            $blocks[0][Tree::KEY_REF] = $ref;
        }
        return $blocks;
    }

    /** @return list<string> */
    public function dropped(): array
    {
        return $this->dropped;
    }

    /**
     * A registered pattern or a readable `wp_block` post.
     *
     * @return array{content:string,id:?int,synced:bool,title:string,categories:list<string>}|null
     */
    public function lookup(string $pattern): ?array
    {
        if ($this->lookup !== null) {
            $p = ($this->lookup)($pattern);
            return $p === null ? null : $p + ['categories' => []];
        }
        if (preg_match('~^wp_block:([1-9][0-9]*)$~', $pattern, $m) === 1) {
            $post = function_exists('get_post') ? get_post((int) $m[1]) : null;
            if (!$post instanceof \WP_Post || $post->post_type !== 'wp_block' || $post->post_status === 'trash') {
                return null;
            }
            if (function_exists('current_user_can') && !current_user_can('read_post', $post->ID)) {
                return null;
            }
            // Empty or missing meta is a synced pattern (wp-includes/post.php register_post_meta for wp_block).
            $synced = get_post_meta($post->ID, 'wp_pattern_sync_status', true) !== 'unsynced';
            // wp_pattern_category terms (wp-includes/taxonomy.php, 6.3); the editor maps them to slugs (mapUserPattern).
            $terms = get_the_terms($post, 'wp_pattern_category');
            $categories = is_array($terms) ? array_values(array_map(static fn ($t): string => (string) $t->slug, $terms)) : [];
            return ['content' => (string) $post->post_content, 'id' => (int) $post->ID, 'synced' => $synced, 'title' => (string) $post->post_title, 'categories' => $categories];
        }
        if (!class_exists('\WP_Block_Patterns_Registry')) {
            return null;
        }
        // WP_Block_Patterns_Registry::get_registered() (wp-includes/class-wp-block-patterns-registry.php).
        $p = \WP_Block_Patterns_Registry::get_instance()->get_registered($pattern);
        if (!is_array($p) || !isset($p['content'])) {
            return null;
        }
        $categories = isset($p['categories']) && is_array($p['categories']) ? array_values(array_map('strval', $p['categories'])) : [];
        return ['content' => (string) $p['content'], 'id' => null, 'synced' => false, 'title' => (string) ($p['title'] ?? $pattern), 'categories' => $categories];
    }

    /**
     * The overrides of a synced pattern (03 §2.11): each name an overridable block of the pattern and each
     * attribute one of its overridable attributes, else gb_binding_unsupported. Used for insert_pattern and
     * for a `content` attribute set on a `core/block` (Document\Kinds\References).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,array<string,mixed>>
     */
    public function overrides(string $pattern, string $content, array $overrides): array
    {
        return self::checkOverrides($pattern, (new PatternCatalog($this->bindings))->overrides($content), $overrides);
    }

    /**
     * gb_create kind pattern `from` (the editor's "Create pattern" from selected blocks): the node_input
     * content of a new pattern copied from blocks of a document. The source resolves as a read (source auto:
     * the acting user's live draft when there is one), so its capability rules apply; `base_hash`, when
     * given, must be the source's (gb_conflict); each target is an address (path, bid, selector) of that
     * read, none inside another. The blocks travel as nodes with their html, so the new pattern's content is
     * checked like caller markup (L0, the markup check) — unlike an insert_pattern copy, the result is a new
     * document the caller authored. The source document is not changed: replacing the blocks with the new
     * synced pattern is a gb_apply on it (remove, then insert_pattern `mode: synced`).
     *
     * @param array{doc:string,targets:list<string|array<string,mixed>>,base_hash?:string} $from
     * @return list<array<string,mixed>> node_input
     */
    public static function fromDocument(array $from, DocumentResolver $resolver, ?Sources $sources = null): array
    {
        $sources ??= new Sources();
        $doc = $resolver->resolve((string) $from['doc'], DocumentResolver::INTENT_READ);
        $hash = $sources->baseHash($doc);
        if (isset($from['base_hash']) && is_string($from['base_hash']) && !hash_equals($hash, $from['base_hash'])) {
            throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => $doc->doc, 'base_hash' => $from['base_hash'], 'current_base_hash' => $hash]);
        }
        $tree = Tree::parse($sources->content($doc));
        $addressing = new Addressing($doc->doc);
        $paths = [];
        foreach ((array) $from['targets'] as $k => $target) {
            $paths[$k] = $addressing->resolve($tree, $target, $hash);
        }
        $problem = self::targetsProblem(array_values($paths));
        if ($problem !== null) {
            throw EngineError::invalidInput($problem, ['doc' => $doc->doc, 'field' => 'from.targets']);
        }
        $blocks = [];
        foreach ($paths as $path) {
            $blocks[] = (array) Tree::blockAt($tree->blocks(), $path);
        }
        return ApplyExecutor::nodesOfBlocks($blocks);
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Why a list of target paths cannot be copied together (a repeat, or one inside another), or null.
     *
     * @param list<string> $paths
     */
    public static function targetsProblem(array $paths): ?string
    {
        foreach ($paths as $a => $p) {
            foreach ($paths as $b => $q) {
                if ($a === $b) {
                    continue;
                }
                if ($p === $q) {
                    return "block {$p} is named twice";
                }
                if (str_starts_with($q, $p . '.')) {
                    return "block {$q} is inside block {$p}, which is copied with its inner blocks";
                }
            }
        }
        return null;
    }

    /**
     * $overrides checked against the pattern's override slots (Catalog\Patterns::overrides()).
     *
     * @param list<array{name:string,block:string,path:string,attributes:list<string>}> $slotList
     * @param array<string,mixed> $overrides
     * @return array<string,array<string,mixed>>
     */
    public static function checkOverrides(string $pattern, array $slotList, array $overrides): array
    {
        $slots = [];
        foreach ($slotList as $slot) {
            $slots[$slot['name']] = $slot;
        }
        $out = [];
        foreach ($overrides as $name => $values) {
            $name = (string) $name;
            if (!isset($slots[$name])) {
                throw new EngineError(ErrorCodes::GB_BINDING_UNSUPPORTED, ['attr' => '(any)', 'name' => $name, 'source' => BindingSources::PATTERN_OVERRIDES, 'pattern' => $pattern, 'overridable' => array_keys($slots)]);
            }
            if (!is_array($values) || ($values !== [] && array_is_list($values))) {
                throw EngineError::invalidInput("overrides.{$name} is an object of attribute values", ['name' => $name]);
            }
            foreach (array_keys($values) as $attr) {
                if (!in_array((string) $attr, $slots[$name]['attributes'], true)) {
                    throw new EngineError(ErrorCodes::GB_BINDING_UNSUPPORTED, ['attr' => (string) $attr, 'name' => $slots[$name]['block'], 'source' => BindingSources::PATTERN_OVERRIDES, 'pattern' => $pattern, 'overridable' => $slots[$name]['attributes']]);
                }
            }
            $out[$name] = $values;
        }
        return $out;
    }

    /**
     * The editor's mark on the single top-level block of an inserted pattern (block-editor.js parsePattern,
     * 7.1.5): metadata `patternName`, `name` (kept when set, else the title) and `categories`.
     *
     * @param list<string> $categories
     */
    public static function marked(array $block, string $patternName, string $title, array $categories): array
    {
        $attrs = Tree::attrsOf($block);
        $meta = is_array($attrs['metadata'] ?? null) ? $attrs['metadata'] : [];
        if ($categories !== []) {
            $meta['categories'] = array_values($categories);
        }
        $meta['patternName'] = $patternName;
        $meta['name'] = is_string($meta['name'] ?? null) && $meta['name'] !== '' ? $meta['name'] : $title;
        $attrs['metadata'] = $meta;
        $block['attrs'] = $attrs;
        return $block;
    }

    /** The name the editor gives a user pattern (block-editor.js mapUserPattern, 7.1.5). */
    public static function userPatternName(int $id): string
    {
        return 'core/block/' . $id;
    }

    /**
     * $block without its pattern-overrides bindings, at every depth (03 §2.6).
     *
     * @param list<string> $dropped paths whose binding was dropped
     */
    public static function dropOverrides(array $block, string $path, array &$dropped): array
    {
        $attrs = Tree::attrsOf($block);
        $meta = $attrs['metadata'] ?? null;
        if (is_array($meta) && is_array($meta['bindings'] ?? null)) {
            $bindings = array_filter($meta['bindings'], static fn ($b): bool => !(is_array($b) && ($b['source'] ?? null) === BindingSources::PATTERN_OVERRIDES));
            if (count($bindings) !== count($meta['bindings'])) {
                $dropped[] = $path;
                if ($bindings === []) {
                    unset($meta['bindings']);
                } else {
                    $meta['bindings'] = $bindings;
                }
                if ($meta === []) {
                    unset($attrs['metadata']);
                } else {
                    $attrs['metadata'] = $meta;
                }
                $block['attrs'] = $attrs;
            }
        }
        $inner = Tree::innerOf($block);
        foreach ($inner as $k => $child) {
            $inner[$k] = self::dropOverrides($child, $path . '.' . $k, $dropped);
        }
        $block['innerBlocks'] = $inner;
        return $block;
    }

    // ------------------------------------------------------------------

    /**
     * The kept-bytes blocks of a copy.
     *
     * @param array{content:string,id:?int,synced:bool,title:string,categories:list<string>} $pattern
     * @return list<array<string,mixed>>
     */
    private function copyBlocks(array $pattern, string $name): array
    {
        $out = [];
        foreach (Tree::nodesOf(Tree::parse((string) $pattern['content'])->blocks()) as $block) {
            if (($block['blockName'] ?? null) === null) {
                continue;
            }
            foreach (Tree::preorder([$block]) as $entry) {
                $type = Tree::nameOf($entry['block']);
                if (!$this->isRegistered($type)) {
                    throw new EngineError(ErrorCodes::GB_UNKNOWN_TYPE, ['name' => $type, 'pattern' => $name]);
                }
                if (!$this->allowHtml && in_array($type, self::HTML_BLOCKS, true)) {
                    throw new EngineError(ErrorCodes::GB_HTML_NOT_ALLOWED, ['name' => $type, 'pattern' => $name]);
                }
            }
            $out[] = $block;
        }
        if ($this->doc !== null && $this->doc->kind === DocumentRef::KIND_PATTERN) {
            foreach ($out as $k => $block) {
                $out[$k] = self::dropOverrides($block, (string) $k, $this->dropped);
            }
        }
        if (count($out) === 1) {
            $patternName = $pattern['id'] !== null ? self::userPatternName((int) $pattern['id']) : $name;
            $out[0] = self::marked($out[0], $patternName, (string) $pattern['title'], (array) ($pattern['categories'] ?? []));
        }
        return $out;
    }

    private function isRegistered(string $name): bool
    {
        if ($this->registered !== null) {
            return (bool) ($this->registered)($name);
        }
        // WP_Block_Type_Registry::is_registered() (wp-includes/class-wp-block-type-registry.php).
        return class_exists('\WP_Block_Type_Registry') && \WP_Block_Type_Registry::get_instance()->is_registered($name);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
