<?php
/**
 * gb_apply: the 14 block ops in order on the in-memory tree, atomic per document, dry_run (03 §2).
 *
 * How a batch runs (03 §2.15, 01 §3):
 * - The whole batch is one Writer::write: the writer resolves the source under the mutex, checks locks
 *   and base_hash, calls the mutation below with the current tree, checks L0 over the blocks marked
 *   Writer::KEY_MAKE, makes their markup, saves once (or stops after the checks for dry_run) and returns
 *   the write_result. Any op failing refuses the call with nothing saved; the error data gains `i` (the
 *   op index) and `doc`, and `removed_by` for a bid whose block an earlier op removed (01 §3.2).
 * - The start state is tagged with Tree::tag(), so a bid names the block of the batch's start state
 *   wherever earlier ops moved it (decision B); paths and selectors resolve against the running state.
 *   Bids are checked against the base_hash of the source the caller read (Sources::baseHash of the
 *   document as Engine resolved it): another prefix is gb_conflict (gb_block_not_found with force).
 * - New and changed blocks are Writer::newBlock() / Writer::markChanged() (every attribute, sourced
 *   ones included, and the caller's html), so the writer's markup step makes their bytes (02 §1) and
 *   counts them per op (`markup`); `ref` rides as Tree::KEY_REF and the writer maps it to the saved path.
 *   Moved, copied, wrapped, unwrapped and pattern-copied blocks keep their bytes; their new placement is
 *   checked here with Rules::nestingProblem() (03 §5.1 rule 2), since L0 only sees the made blocks.
 * - Block locks (03 §2.15) are asked of Rules::checkLock() with the op's action (Rules::ACTIONS):
 *   `insert` on the receiving container ('' = the document), `remove` / `replace` / `move` / `wrap` /
 *   `unwrap` / `transform` on the block, `set` for attribute changes, `set_content` when only
 *   `role: content` attributes change (contentOnly allows those).
 * - Unknown blocks (decision C): set, set_style, transform, bind, lock and rename of an unregistered
 *   type are gb_unknown_block; TreeOps refuses the structural ones; the writer refuses a changed unknown
 *   block and reports dropped ones (gb_unknown_dropped).
 * - Op rows: `saved` (the writer turns them into `dry_run` or `noop` with the batch), `noop` when the
 *   op left the tree unchanged. gb_apply writes one document, so `partial` never arises here.
 *
 * Internal ops (not in the contract, so never from a caller; Build and Push use them):
 * - OP_CLEAR `{op, parent}` removes every child of `parent` (null = the document), locks and
 *   drop_unknown as `remove` (gb_build mode replace_children);
 * - OP_REPLACE_ALL `{op, nodes}` or `{op, parsed, match: "path"}` replaces the whole tree; a node whose
 *   name, attrs and html equal the current block at its bid (or, for parsed markup, at its path) keeps
 *   its bytes (gb_push, 03 §3.2); parsed markup keeps its own top-level whitespace.
 *
 * Owner: GB-APPLY. Spec: 03 §2.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BindingSources;
use WPOS\GutenbergEngine\Catalog\Sourcing;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Convert\TextAlign;
use WPOS\GutenbergEngine\Document\Addressing;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Status;
use WPOS\GutenbergEngine\Tree\Rules;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Tree\TreeOps;
use WPOS\GutenbergEngine\Writer;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class ApplyExecutor
{
    /** Internal op: remove every child of `parent` (gb_build replace_children). */
    public const OP_CLEAR = '#clear';

    /** Internal op: replace the whole tree with `nodes` (gb_push). */
    public const OP_REPLACE_ALL = '#replace_all';

    /** Dedicated preset attributes of the style keys (03 §2.3): [style path, attribute, preset type]. */
    public const PRESET_ATTRS = [
        ['color.background', 'backgroundColor', 'color'],
        ['color.text', 'textColor', 'color'],
        ['color.gradient', 'gradient', 'gradient'],
        ['typography.fontSize', 'fontSize', 'font-size'],
        ['typography.fontFamily', 'fontFamily', 'font-family'],
        ['border.color', 'borderColor', 'color'],
    ];

    /** The fixed server-side transform table (03 §2.10, decision D): from => list of to. */
    public const TRANSFORMS = [
        'core/paragraph' => ['core/heading', 'core/list', 'core/quote'],
        'core/heading' => ['core/paragraph', 'core/quote'],
        'core/list' => ['core/paragraph'],
        'core/quote' => ['core/pullquote'],
        'core/pullquote' => ['core/quote'],
        'core/code' => ['core/preformatted'],
        'core/preformatted' => ['core/code'],
        'core/image' => ['core/cover'],
        'core/cover' => ['core/image'],
    ];

    /** Attributes carried by paragraph ↔ heading (03 §2.10: content, colours, typography, anchor, className). */
    private const TEXT_CARRY = ['content', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'fontFamily', 'anchor', 'className'];

    private ?Rules $rules = null;

    /** The block a document's top level sits in: core/navigation for a wp_navigation post (gap P3-W 69). */
    private ?string $rootParent = null;

    /**
     * Test seams and collaborators (null = the real component):
     * @param \Closure|null $write fn(DocumentRef, callable $mutate, WriteOptions, array $ops): array, in place of Writer::write
     * @param \Closure|null $baseHash fn(DocumentRef): string, the base_hash the caller's bids were read with (Sources::baseHash)
     * @param \Closure|null $checkLock fn(Tree, string $path, string $action, bool $force): void (Rules::checkLock)
     * @param \Closure|null $nesting fn(string $child, ?string $parent, list<string> $ancestors): ?string (Rules::nestingProblem)
     * @param \Closure|null $pattern fn(string $pattern): ?array{content:string,id:?int,synced:bool,title:string,categories?:list<string>} (Ops\Patterns lookup)
     * @param \Closure|null $attributes fn(string $block): ?array, the registered attribute schemas (null = unregistered or unknown)
     * @param \Closure|null $features fn(): array<string,bool> (Status::features)
     * @param \Closure|null $styleCheck fn(string $block, array $attrs, string $path): list<array> warnings (Kit\StyleCheck::check)
     * @param \Closure|null $sideload fn(array $attrs, string $name): array the attrs with their media sideloaded (03 §8)
     * @param \Closure|null $materialize fn(DocumentRef, string $baseHash, string $job, string $path, string $html): array (Markup\Materializer::accept)
     */
    public function __construct(
        private readonly ?\Closure $write = null,
        private readonly ?\Closure $baseHash = null,
        private readonly ?\Closure $checkLock = null,
        private readonly ?\Closure $nesting = null,
        private readonly ?\Closure $pattern = null,
        private readonly ?\Closure $attributes = null,
        private readonly ?\Closure $features = null,
        private readonly ?\Closure $styleCheck = null,
        private readonly ?\Closure $sideload = null,
        private readonly ?\Closure $materialize = null,
        private readonly BindingSources $bindings = new BindingSources(),
    ) {
    }

    /**
     * The gb_apply result (write_result).
     *
     * @param list<array<string,mixed>> $ops validated ops (OpParser), or the internal ops of Build / Push
     * @param array<string,mixed> $settings document settings written with the ops (Writer SETTINGS; gb_convert's
     *        switch away from an Elementor page template): pending on a published document, else at once
     */
    public function apply(DocumentRef $doc, array $ops, WriteOptions $opts, array $settings = []): array
    {
        $ops = array_values($ops);
        if ($ops === []) {
            throw EngineError::invalidInput('ops is empty');
        }
        $hash = $this->baseHash !== null ? (string) ($this->baseHash)($doc) : (new Sources())->baseHash($doc);

        $mutate = function (Tree $current) use ($doc, $ops, $opts, $hash, $settings): array {
            $out = $this->run($doc, $current, $ops, $opts, $hash);
            $plan = ['tree' => $out['tree'], 'ops' => $out['rows'], 'warnings' => $out['warnings']];
            if ($settings !== []) {
                $plan['settings'] = $settings;
            }
            return $plan;
        };

        return $this->write !== null
            ? ($this->write)($doc, $mutate, $opts, [])
            : (new Writer())->write($doc, $mutate, $opts, []);
    }

    /**
     * Run the ops on $current (the writer's mutation). Rows are `saved` or `noop`.
     *
     * @param list<array<string,mixed>> $ops
     * @return array{tree:Tree,rows:list<array<string,mixed>>,warnings:list<array<string,mixed>>}
     */
    public function run(DocumentRef $doc, Tree $current, array $ops, WriteOptions $opts, string $baseHash): array
    {
        $ctx = new ApplyContext($doc, $opts, $baseHash, new TreeOps($opts->dropUnknown, $doc->doc));
        $ctx->registry = $current;
        $this->rootParent = $doc->kind === DocumentRef::KIND_NAVIGATION ? 'core/navigation' : null;
        $tree = Tree::tag($current);
        $rows = [];

        foreach (array_values($ops) as $i => $op) {
            $ctx->i = $i;
            $before = $tree;
            try {
                [$tree, $row] = $this->one($ctx, $tree, $op);
            } catch (EngineError $e) {
                throw self::withOp($e, $i, $doc->doc);
            }
            $name = (string) $op['op'];
            $rows[] = Result::blockOp(
                $i,
                str_starts_with($name, '#') ? substr($name, 1) : $name,
                self::changed($before, $tree) ? 'saved' : 'noop',
                $row['path'] ?? null,
                $row['paths'] ?? null,
                $row['ref'] ?? null,
                $row['markup'] ?? []
            ) + array_diff_key($row, array_flip(['path', 'paths', 'ref', 'markup']));
        }

        return ['tree' => $tree, 'rows' => $rows, 'warnings' => $ctx->warnings];
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Style patch (03 §2.3): `$patch` merged into `$style`, `null` deleting a key, empty objects pruned.
     *
     * @param array<string,mixed> $style
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function mergeStyle(array $style, array $patch): array
    {
        foreach ($patch as $k => $v) {
            if ($v === null) {
                unset($style[$k]);
            } elseif (is_array($v) && !array_is_list($v) && is_array($style[$k] ?? null) && !array_is_list($style[$k])) {
                $style[$k] = self::mergeStyle($style[$k], $v);
            } else {
                $style[$k] = is_array($v) && $v !== [] && !array_is_list($v) ? self::mergeStyle([], $v) : $v;
            }
            if (is_array($style[$k] ?? null) && $style[$k] === []) {
                unset($style[$k]);
            }
        }
        return $style;
    }

    /**
     * Block attributes after a set_style (03 §2.3): presets moved to their dedicated attributes,
     * `variation` as the `is-style-*` class, `css` as `style.css`; `replace` clears the presets.
     *
     * @param array<string,mixed> $attrs the block's attributes
     * @param array<string,mixed> $style the op's style (block style shape plus variation and css)
     * @return array<string,mixed>
     */
    public static function styleAttrs(array $attrs, array $style, string $mode): array
    {
        $hasVariation = array_key_exists('variation', $style);
        $variation = $style['variation'] ?? null;
        unset($style['variation']);

        if ($mode === 'replace') {
            foreach (self::PRESET_ATTRS as [, $attr]) {
                unset($attrs[$attr]);
            }
            $current = [];
        } else {
            $current = is_array($attrs['style'] ?? null) ? $attrs['style'] : [];
        }
        // Dedicated attributes as the editor keeps them: a preset reference moves out of style, a raw value clears the attribute.
        foreach (self::PRESET_ATTRS as [$key, $attr, $type]) {
            [$group, $leaf] = explode('.', $key);
            if (!is_array($style[$group] ?? null) || !array_key_exists($leaf, $style[$group])) {
                continue;
            }
            $value = $style[$group][$leaf];
            $slug = is_string($value) ? self::presetSlug($value, $type) : null;
            if ($slug !== null) {
                $attrs[$attr] = $slug;
                $style[$group][$leaf] = null;
            } else {
                unset($attrs[$attr]);
            }
        }
        $merged = self::mergeStyle($current, $style);
        if ($merged === []) {
            unset($attrs['style']);
        } else {
            $attrs['style'] = $merged;
        }

        if ($hasVariation) {
            $classes = array_values(array_filter(
                preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: [],
                static fn (string $c): bool => $c !== '' && !str_starts_with($c, 'is-style-')
            ));
            if (is_string($variation) && $variation !== '') {
                $classes[] = 'is-style-' . $variation;
            }
            if ($classes === []) {
                unset($attrs['className']);
            } else {
                $attrs['className'] = implode(' ', $classes);
            }
        }
        return $attrs;
    }

    /**
     * The slug of a preset reference `var:preset|<type>|<slug>` (WordPress's stored form), or null.
     * $type accepts the kebab and camelCase spellings (font-size / fontSize).
     */
    public static function presetSlug(string $value, string $type): ?string
    {
        if (preg_match('~^var:preset\|([a-zA-Z-]+)\|([a-z0-9-]+)$~', $value, $m) !== 1) {
            return null;
        }
        $norm = static fn (string $t): string => strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $t));
        return $norm($m[1]) === $norm($type) ? $m[2] : null;
    }

    /**
     * The keys of a style that need a detected feature (03 §2.3, 02 §6.4): `@tablet` / `@mobile`
     * (responsive styles) and pseudo states such as `:hover` (block states).
     *
     * @return array<string,string> key => feature
     */
    public static function featureKeys(array $style): array
    {
        $out = [];
        foreach (array_keys($style) as $k) {
            $k = (string) $k;
            if ($k === '@tablet' || $k === '@mobile') {
                $out[$k] = 'responsive_styles';
            } elseif (str_starts_with($k, ':')) {
                $out[$k] = 'block_states';
            }
        }
        return $out;
    }

    /**
     * The pseudo states a block type takes in its style (WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS,
     * wp-includes/class-wp-theme-json.php, 7.1+; [] where the constant is missing).
     *
     * @return list<string>
     */
    public static function pseudoSelectors(string $block): array
    {
        $const = 'WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS';
        if (!class_exists('WP_Theme_JSON') || !defined($const)) {
            return [];
        }
        $all = constant($const);
        return is_array($all[$block] ?? null) ? array_values(array_map('strval', $all[$block])) : [];
    }

    /**
     * The lines of a paragraph's content split at `<br>` (03 §2.10 paragraph → list).
     *
     * @return list<string>
     */
    public static function brLines(string $html): array
    {
        $parts = preg_split('~<br\s*/?>~i', $html) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $l): bool => $l !== ''));
    }

    /**
     * Parsed blocks (parse_blocks() shape) as node_input nodes that keep their markup: `attrs` the
     * delimiter attributes, `html` the block's own markup with INNER markers (gb_build format markup,
     * gb_create markup content). Whitespace gaps are left out; top-level classic content becomes a
     * `core/freeform` node.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function nodesOfBlocks(array $blocks, bool $top = true): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || ($top && Tree::isGap($block))) {
                continue;
            }
            if (($block['blockName'] ?? null) === null) {
                $out[] = ['name' => Tree::FREEFORM, 'html' => Tree::html($block)];
                continue;
            }
            $node = ['name' => (string) $block['blockName'], 'attrs' => Tree::attrsOf($block), 'html' => Tree::html($block)];
            $inner = self::nodesOfBlocks(Tree::innerOf($block), false);
            if ($inner !== []) {
                $node['inner'] = $inner;
            }
            $out[] = $node;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Ops
    // ------------------------------------------------------------------

    /** @return array{0:Tree,1:array<string,mixed>} the new tree, the op row's fields */
    private function one(ApplyContext $ctx, Tree $tree, array $op): array
    {
        return match ($op['op']) {
            'insert' => $this->insert($ctx, $tree, $op),
            'set' => $this->set($ctx, $tree, $op),
            'set_style' => $this->setStyle($ctx, $tree, $op),
            'replace' => $this->replace($ctx, $tree, $op),
            'move' => $this->move($ctx, $tree, $op),
            'copy' => $this->copy($ctx, $tree, $op),
            'remove' => $this->remove($ctx, $tree, $op),
            'wrap' => $this->wrap($ctx, $tree, $op),
            'unwrap' => $this->unwrap($ctx, $tree, $op),
            'transform' => $this->transform($ctx, $tree, $op),
            'insert_pattern' => $this->insertPattern($ctx, $tree, $op),
            'bind' => $this->bind($ctx, $tree, $op),
            'lock' => $this->lock($ctx, $tree, $op),
            'rename' => $this->rename($ctx, $tree, $op),
            self::OP_CLEAR => $this->clear($ctx, $tree, $op),
            self::OP_REPLACE_ALL => $this->replaceAll($ctx, $tree, $op),
            default => throw EngineError::invalidInput('unknown op "' . (string) $op['op'] . '"'),
        };
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function insert(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $nodes = array_key_exists('node', $op) ? [$op['node']] : array_values((array) $op['nodes']);
        [$parent, $position] = $this->placement($ctx, $tree, $op);
        $this->lockCheck($ctx, $tree, $parent ?? '', 'insert');
        $blocks = [];
        foreach ($nodes as $node) {
            $blocks[] = $this->blockOf($ctx, (array) $node, $parent === null);
        }
        $at = self::index($tree, $parent, $position);
        $tree = $ctx->ops->insert($tree, $parent, $at, $blocks);
        $this->warnNewCss($ctx, $tree, self::span($parent, $at, count($blocks)));
        return [$tree, self::placedRow(self::span($parent, $at, count($blocks)), $nodes)];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function set(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'set');
        $name = Tree::nameOf($block);
        $before = $this->attrsOf($block);
        $attrs = $before;
        if (array_key_exists('attrs', $op)) {
            $given = (array) $op['attrs'];
            if (($op['mode'] ?? 'patch') === 'replace') {
                $attrs = array_filter($given, static fn ($v): bool => $v !== null);
            } else {
                foreach ($given as $k => $v) {
                    if ($v === null) {
                        unset($attrs[$k]);
                    } else {
                        $attrs[$k] = $v;
                    }
                }
            }
        }
        $this->lockCheck($ctx, $tree, $path, $this->setAction($name, $before, $attrs, isset($op['html'])));
        if (!empty($op['sideload'])) {
            $attrs = $this->sideloaded($attrs, $name);
        }
        $html = isset($op['html']) ? (string) $op['html'] : null;
        if ($html !== null && isset($op['job'])) {
            // 02 §5.4: a materialize result for this block, verified against the job.
            $new = $this->materialized($ctx, $path, (string) $op['job'], $html);
            $tree = self::replaceAt($tree, $path, self::carry($block, $new));
            return [$tree, ['path' => $path, 'markup' => ['materialized' => 1]]];
        }
        if ($html === null && self::canonical($attrs) === self::canonical($before)) {
            return [$tree, ['path' => $path]];
        }
        $this->warnStyle($ctx, $name, $before, $attrs, $path);
        $tree = self::replaceAt($tree, $path, Writer::markChanged($block, $attrs, $html, $ctx->i));
        return [$tree, ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function setStyle(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'set_style');
        $this->lockCheck($ctx, $tree, $path, 'set');
        $style = (array) $op['style'];
        $features = $this->features();
        $name = Tree::nameOf($block);
        foreach (self::featureKeys($style) as $key => $feature) {
            if (empty($features[$feature])) {
                throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => "style key {$key} ({$feature})", 'key' => $key]);
            }
            if ($feature === 'block_states' && !in_array($key, self::pseudoSelectors($name), true)) {
                // WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS (class-wp-theme-json.php, 7.1): states per block type.
                throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => "style state {$key} on {$name}", 'key' => $key, 'name' => $name, 'states' => self::pseudoSelectors($name)]);
            }
        }
        $before = $this->attrsOf($block);
        $attrs = self::styleAttrs($before, $style, (string) ($op['mode'] ?? 'patch'));
        // StyleCheck's warnings for what this op wrote (gb_custom_css included, once), not for attributes it
        // left as they were (EVAL-F1: a legacy paragraph `align` is not this set_style's).
        $this->warnStyle($ctx, $name, $before, $attrs, $path);
        if (self::canonical($attrs) === self::canonical($before)) {
            return [$tree, ['path' => $path]];
        }
        $tree = self::replaceAt($tree, $path, Writer::markChanged($block, $attrs, null, $ctx->i));
        return [$tree, ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function replace(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        [$parent, $at] = self::split($path);
        $this->lockCheck($ctx, $tree, $path, 'replace');
        $nodes = array_key_exists('node', $op) ? [$op['node']] : array_values((array) $op['nodes']);
        $blocks = [];
        foreach ($nodes as $node) {
            $blocks[] = $this->blockOf($ctx, (array) $node, $parent === null);
        }
        // Insert after the target, then remove it: no top-level freeform merge can shift the new blocks.
        $ctx->removed(Tree::blockAt($tree->blocks(), $path));
        $tree = $ctx->ops->insert($tree, $parent, $at + 1, $blocks);
        $tree = $ctx->ops->remove($tree, $path);
        $this->warnNewCss($ctx, $tree, self::span($parent, $at, count($blocks)));
        return [$tree, self::placedRow(self::span($parent, $at, count($blocks)), $nodes)];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function move(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $this->lockCheck($ctx, $tree, $path, 'move');
        [$parent, $position, $sibling] = $this->placement($ctx, $tree, $op);
        if ($sibling !== null && $sibling === $path) {
            throw EngineError::invalidInput('a block cannot be placed before or after itself', ['path' => $path]);
        }
        if ($parent !== null && ($parent === $path || str_starts_with($parent, $path . '.'))) {
            throw EngineError::invalidInput('a block cannot be moved into itself or its own descendants', ['path' => $path, 'parent' => $parent]);
        }
        [$from, $fi] = self::split($path);
        if ($parent !== $from) {
            $this->lockCheck($ctx, $tree, $parent ?? '', 'insert');
        }
        if ($sibling !== null && is_int($position)) {
            // TreeOps counts the index after the block left: a sibling after it in the same parent moves up one.
            [$sp, $si] = self::split($sibling);
            if ($sp === $from && $fi < $si) {
                $position--;
            }
        }
        // The parent's path itself shifts when the moved block was an earlier sibling of one of its ancestors.
        $tree = self::replaceAt($tree, $path, static fn (array $b): array => [ApplyContext::KEY_MARK => true] + $b);
        $tree = $ctx->ops->move($tree, $path, $parent, $position);
        [$tree, $now] = self::unmark($tree);
        $this->checkNesting($tree, [$now]);
        return [$tree, ['path' => $now]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function copy(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        [$origParent, $at] = self::split($path);
        $explicit = array_key_exists('parent', $op) || array_key_exists('position', $op) || array_key_exists('before', $op) || array_key_exists('after', $op);
        [$parent, $position] = $explicit ? $this->placement($ctx, $tree, $op) : [$origParent, $at + 1];
        $this->lockCheck($ctx, $tree, $parent ?? '', 'insert');
        $index = self::index($tree, $parent, $position);
        $tree = $ctx->ops->copy($tree, $path, $parent, $index);
        $new = self::span($parent, $index, 1)[0];
        $this->checkNesting($tree, [$new]);
        $row = ['path' => $new];
        $ref = is_string($op['ref'] ?? null) && $op['ref'] !== '' ? $op['ref'] : null;
        if ($ref !== null) {
            // The copy is named like an inserted node (EVAL-F1): its ref rides as Tree::KEY_REF.
            $tree = self::replaceAt($tree, $new, static fn (array $b): array => [Tree::KEY_REF => $ref] + $b);
            $row['ref'] = $ref;
        }
        if ($ctx->doc->kind === DocumentRef::KIND_PATTERN) {
            // 03 §2.6: a copy inside a pattern would duplicate the override name; its bindings go.
            $dropped = [];
            $tree = self::replaceAt($tree, $new, static function (array $b) use ($new, &$dropped): array {
                return self::dropOverrides($b, $new, $dropped);
            });
            if ($dropped !== []) {
                $row['dropped_bindings'] = $dropped;
            }
        }
        return [$tree, $row];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function remove(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $this->lockCheck($ctx, $tree, $path, 'remove');
        $ctx->removed(Tree::blockAt($tree->blocks(), $path));
        return [$ctx->ops->remove($tree, $path), ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function wrap(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $paths = [];
        foreach ((array) $op['targets'] as $target) {
            $paths[] = $this->resolve($ctx, $tree, $target);
        }
        foreach ($paths as $p) {
            $this->lockCheck($ctx, $tree, $p, 'wrap');
        }
        $with = (array) $op['with'];
        unset($with['inner']);
        if (isset($with['html']) && is_string($with['html'])) {
            // The wrapper's html marks where the targets go (02 §2.1); without markers they go into its empty element.
            $with['html'] = self::withMarkers($with['html'], count($paths));
        }
        $wrapper = $this->blockOf($ctx, $with, false, true);
        $tree = $ctx->ops->wrap($tree, $paths, $wrapper);
        $inner = [];
        foreach (array_keys($paths) as $k) {
            $inner[] = $paths[0] . '.' . $k;
        }
        $this->checkNesting($tree, $inner);
        return [$tree, ['path' => $paths[0], 'paths' => $inner]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function unwrap(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        [$parent, $at] = self::split($path);
        $this->lockCheck($ctx, $tree, $path, 'unwrap');
        $block = (array) Tree::blockAt($tree->blocks(), $path);
        $count = count(Tree::innerOf($block));
        if (isset($block[Tree::KEY_INDEX])) {
            $ctx->removedIndex((int) $block[Tree::KEY_INDEX]);
        }
        $tree = $ctx->ops->unwrap($tree, $path);
        $paths = self::span($parent, $at, $count);
        $this->checkNesting($tree, $paths);
        return [$tree, ['path' => $paths[0] ?? $path, 'paths' => $paths]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function transform(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'transform');
        $from = Tree::nameOf($block);
        $to = (string) $op['to'];
        if (!in_array($to, self::TRANSFORMS[$from] ?? [], true) || !$this->isRegistered($ctx, $to)) {
            throw self::transformUnsupported($from, $to);
        }
        [$parent, $at] = self::split($path);
        $this->lockCheck($ctx, $tree, $path, 'transform');

        $blocks = $this->transformed($ctx, $block, $from, $to, (array) ($op['attrs'] ?? []));
        $ctx->removed($block);
        $tree = $ctx->ops->insert($tree, $parent, $at + 1, $blocks);
        $tree = $ctx->ops->remove($tree, $path);
        $paths = self::span($parent, $at, count($blocks));
        $row = ['path' => $paths[0]];
        if (count($paths) > 1) {
            $row['paths'] = $paths;
        }
        return [$tree, $row];
    }

    /**
     * insert_pattern: the blocks come from Ops\Patterns::expand() (GB-PATTERNS-WRITE); placed here, with the
     * container's lock and (for a copy, whose bytes are kept) the placement's nesting checked.
     *
     * @return array{0:Tree,1:array<string,mixed>}
     */
    private function insertPattern(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $mode = (string) ($op['mode'] ?? 'copy');
        $patterns = new Patterns($this->pattern, fn (string $name): bool => $this->isRegistered($ctx, $name), $ctx->doc, $ctx->opts->allowHtml, $ctx->i, $this->bindings);
        // The pattern is looked up before the placement, so an unknown pattern is gb_not_found first.
        $blocks = $patterns->expand($op);
        [$parent, $position] = $this->placement($ctx, $tree, $op);
        $this->lockCheck($ctx, $tree, $parent ?? '', 'insert');
        $ref = is_string($op['ref'] ?? null) && $op['ref'] !== '' ? $op['ref'] : null;
        $at = self::index($tree, $parent, $position);
        $tree = $ctx->ops->insert($tree, $parent, $at, $blocks);
        $paths = self::span($parent, $at, count($blocks));
        if ($mode !== 'synced') {
            $this->checkNesting($tree, $paths);
        }
        $row = ['path' => $paths[0]];
        if (count($paths) > 1) {
            $row['paths'] = $paths;
        }
        if ($ref !== null) {
            $row['ref'] = $ref;
        }
        if ($mode !== 'synced') {
            $row['markup'] = ['kept' => count(Tree::preorder($blocks))];
            $dropped = [];
            foreach ($patterns->dropped() as $rel) {
                $steps = explode('.', $rel);
                $steps[0] = $paths[(int) $steps[0]];
                $dropped[] = implode('.', $steps);
            }
            if ($dropped !== []) {
                $row['dropped_bindings'] = $dropped;
            }
        }
        return [$tree, $row];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function bind(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'bind');
        $this->lockCheck($ctx, $tree, $path, 'set');
        $name = Tree::nameOf($block);
        $attr = (string) $op['attr'];
        $source = $op['source'] ?? null;
        $attrs = $this->attrsOf($block);
        $meta = is_array($attrs['metadata'] ?? null) ? $attrs['metadata'] : [];
        $bindings = is_array($meta['bindings'] ?? null) ? $meta['bindings'] : [];

        if ($source === null) {
            unset($bindings[$attr]);
        } else {
            $source = (string) $source;
            $unsupported = static fn (): EngineError => new EngineError(ErrorCodes::GB_BINDING_UNSUPPORTED, ['attr' => $attr, 'name' => $name, 'source' => $source]);
            // get_all_registered_block_bindings_sources() (wp-includes/block-bindings.php).
            if (!$this->bindings->has($source)) {
                throw $unsupported();
            }
            // get_block_bindings_supported_attributes() (wp-includes/block-bindings.php, filterable since 6.9).
            $supported = $this->bindings->supportedAttributes($name);
            if ($source === BindingSources::PATTERN_OVERRIDES) {
                // Pattern overrides bind __default (wp-includes/block-bindings/pattern-overrides.php, 6.6+).
                if ($supported === [] || ($attr !== '__default' && !in_array($attr, $supported, true))) {
                    throw $unsupported();
                }
                if (!is_string($meta['name'] ?? null) || $meta['name'] === '') {
                    throw EngineError::invalidInput("pattern overrides need metadata.name on block {$path}; rename it first", ['path' => $path]);
                }
            } elseif (!in_array($attr, $supported, true)) {
                throw $unsupported();
            }
            $binding = ['source' => $source];
            if (!empty($op['args'])) {
                $binding['args'] = (array) $op['args'];
            }
            $bindings[$attr] = $binding;
        }
        if ($bindings === []) {
            unset($meta['bindings']);
        } else {
            $meta['bindings'] = $bindings;
        }
        return [self::replaceAt($tree, $path, static fn (array $b): array => self::withMeta($b, $meta)), ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function lock(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'lock');
        $this->lockCheck($ctx, $tree, $path, 'set');
        $name = Tree::nameOf($block);
        if (array_key_exists('template_lock', $op)) {
            $schemas = $this->attributeSchemas($name);
            if ($schemas !== null && !array_key_exists('templateLock', $schemas)) {
                throw EngineError::invalidInput("{$name} has no templateLock attribute", ['path' => $path, 'name' => $name]);
            }
        }
        $change = static function (array $attrs) use ($op): array {
            if (array_key_exists('lock', $op)) {
                $lock = $op['lock'];
                if ($lock === null || $lock === []) {
                    unset($attrs['lock']);
                } else {
                    $attrs['lock'] = array_intersect_key((array) $lock, ['move' => true, 'remove' => true]);
                }
            }
            if (array_key_exists('template_lock', $op)) {
                if ($op['template_lock'] === null) {
                    unset($attrs['templateLock']);
                } else {
                    $attrs['templateLock'] = $op['template_lock'];
                }
            }
            return $attrs;
        };
        // lock and templateLock are delimiter-only (no source): the block's bytes are kept.
        return [self::replaceAt($tree, $path, static fn (array $b): array => Writer::changeAttrs($b, $change)), ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function rename(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $path = $this->resolve($ctx, $tree, $op['target']);
        $block = $this->changeable($ctx, $tree, $path, 'rename');
        $this->lockCheck($ctx, $tree, $path, 'set');
        $meta = $this->attrsOf($block)['metadata'] ?? [];
        $meta = is_array($meta) ? $meta : [];
        $new = $op['name'];
        if ($new === null || $new === '') {
            unset($meta['name']);
        } else {
            $new = (string) $new;
            if ($ctx->doc->kind === DocumentRef::KIND_PATTERN) {
                foreach (Tree::preorder($tree->blocks()) as $entry) {
                    if ($entry['path'] !== $path && ($this->attrsOf($entry['block'])['metadata']['name'] ?? null) === $new) {
                        throw EngineError::invalidInput("block {$entry['path']} of this pattern is already named \"{$new}\"; pattern overrides key on the name", ['path' => $path, 'name' => $new, 'other' => $entry['path']]);
                    }
                }
            }
            $meta['name'] = $new;
        }
        return [self::replaceAt($tree, $path, static fn (array $b): array => self::withMeta($b, $meta)), ['path' => $path]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function clear(ApplyContext $ctx, Tree $tree, array $op): array
    {
        $parent = ($op['parent'] ?? null) !== null ? $this->resolve($ctx, $tree, $op['parent']) : null;
        $count = $parent === null ? count(Tree::nodesOf($tree->blocks())) : count(Tree::innerOf((array) Tree::blockAt($tree->blocks(), $parent)));
        for ($k = $count - 1; $k >= 0; $k--) {
            $child = $parent === null ? (string) $k : $parent . '.' . $k;
            $this->lockCheck($ctx, $tree, $child, 'remove');
            $ctx->removed(Tree::blockAt($tree->blocks(), $child));
            $tree = $ctx->ops->remove($tree, $child);
        }
        return [$tree, $parent === null ? [] : ['path' => $parent]];
    }

    /** @return array{0:Tree,1:array<string,mixed>} */
    private function replaceAll(ApplyContext $ctx, Tree $tree, array $op): array
    {
        // Start-state blocks by bid, and by path for nodes that carry none (gb_push markup, `match: path`).
        $current = [];
        foreach (Tree::preorder($tree->blocks()) as $entry) {
            if (isset($entry['block'][Tree::KEY_INDEX])) {
                $current[Addressing::bid($ctx->baseHash, (int) $entry['block'][Tree::KEY_INDEX])] = $entry['block'];
                if (($op['match'] ?? null) === 'path') {
                    $current['@' . $entry['path']] = $entry['block'];
                }
            }
        }
        $top = [];
        $kept = 0;
        if (is_array($op['parsed'] ?? null)) {
            // Parsed markup (gb_push markup): its own whitespace gaps between top-level blocks are kept.
            $k = 0;
            foreach ($op['parsed'] as $block) {
                if (Tree::isGap($block)) {
                    $top[] = $block;
                    continue;
                }
                $node = self::nodesOfBlocks([$block])[0];
                $top[] = $this->pushed($ctx, $node, $current, $kept, (string) $k++);
            }
        } else {
            foreach (array_values((array) $op['nodes']) as $k => $node) {
                if ($k > 0) {
                    $top[] = Tree::freeformBlock(Tree::SEPARATOR);
                }
                $top[] = $this->pushed($ctx, (array) $node, $current, $kept, (string) $k);
            }
        }
        $new = Tree::derive($tree, Tree::normalizeTop($top));
        $this->checkNesting($new, array_map(static fn (array $e): string => $e['path'], Tree::preorder($new->blocks())));
        $this->pushLocks($ctx, $tree, $new);
        $row = $kept > 0 ? ['markup' => ['kept' => $kept]] : [];
        return [$new, Tree::nodesOf($new->blocks()) === [] ? $row : ['path' => '0'] + $row];
    }

    /**
     * The lock pass of a whole-tree replace (WORKPLAN gap P3-W 65): L0 cannot see locks from a tree, so
     * every start-state block the new tree leaves out is a `remove`, one at another path a `move` (both
     * against the start state), one re-made a `set`, and every new block an `insert` into its container
     * (against the new tree).
     */
    private function pushLocks(ApplyContext $ctx, Tree $start, Tree $new): void
    {
        // Each start-state block's path and its parent's identity (the parent's start index, -1 = root).
        $parentOf = static function (Tree $t, string $path): int {
            [$parent] = self::split($path);
            return $parent === null ? -1 : (int) (Tree::blockAt($t->blocks(), $parent)[Tree::KEY_INDEX] ?? -2);
        };
        $before = [];
        foreach (Tree::preorder($start->blocks()) as $e) {
            if (isset($e['block'][Tree::KEY_INDEX])) {
                $before[(int) $e['block'][Tree::KEY_INDEX]] = [$e['path'], $parentOf($start, $e['path'])];
            }
        }
        $seen = [];
        foreach (Tree::preorder($new->blocks()) as $e) {
            $index = $e['block'][Tree::KEY_INDEX] ?? null;
            if (is_int($index) && isset($before[$index])) {
                $seen[$index] = true;
                [$was, $parent] = $before[$index];
                if (isset($e['block'][Writer::KEY_MAKE])) {
                    $this->lockCheck($ctx, $start, $was, 'set');
                } elseif ($parentOf($new, $e['path']) !== $parent) {
                    $this->lockCheck($ctx, $start, $was, 'move');
                }
                continue;
            }
            [$container] = self::split($e['path']);
            // Only the outermost new block: one inside a new container comes with it.
            if ($container === null || isset($before[(int) (Tree::blockAt($new->blocks(), $container)[Tree::KEY_INDEX] ?? -1)])) {
                $this->lockCheck($ctx, $new, $container ?? '', 'insert');
            }
        }
        foreach ($before as $index => [$path, $parent]) {
            // Only the outermost removed block: its descendants go with it.
            if (!isset($seen[$index]) && ($parent < 0 || isset($seen[$parent]))) {
                $this->lockCheck($ctx, $start, $path, 'remove');
            }
        }
    }

    // ------------------------------------------------------------------
    // Nodes
    // ------------------------------------------------------------------

    /**
     * A node_input as a new block for the writer's markup step (Writer::newBlock), its subtree included;
     * `ref` rides as Tree::KEY_REF. Top-level classic content (`core/freeform`) is kept as written, with
     * allow_html (03 §5.1 rule 7).
     */
    private function blockOf(ApplyContext $ctx, array $node, bool $top = false, bool $wrapper = false): array
    {
        $name = (string) ($node['name'] ?? '');
        $ref = is_string($node['ref'] ?? null) && $node['ref'] !== '' ? $node['ref'] : null;
        if ($name === Tree::FREEFORM && !$wrapper) {
            if (!$top) {
                throw new EngineError(ErrorCodes::GB_BAD_NESTING, ['child' => Tree::FREEFORM, 'parent' => '(block)', 'reason' => 'classic (freeform) content exists only at the top level']);
            }
            if (!$ctx->opts->allowHtml) {
                throw new EngineError(ErrorCodes::GB_HTML_NOT_ALLOWED, ['name' => Tree::FREEFORM]);
            }
            $block = Tree::freeformBlock((string) ($node['html'] ?? ($node['attrs']['content'] ?? '')));
            return $ref !== null ? $block + [Tree::KEY_REF => $ref] : $block;
        }
        if (!$this->isRegistered($ctx, $name)) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_TYPE, ['name' => $name]);
        }
        $inner = [];
        foreach ((array) ($node['inner'] ?? []) as $child) {
            $inner[] = $this->blockOf($ctx, (array) $child);
        }
        $attrs = (array) ($node['attrs'] ?? []);
        if (!empty($node['sideload'])) {
            $attrs = $this->sideloaded($attrs, $name);
        }
        return Writer::newBlock($name, $attrs, $inner, isset($node['html']) ? (string) $node['html'] : null, $ctx->i, $ref);
    }

    /**
     * A pushed node (03 §3.2): kept when name, attrs and html equal the current block at its bid (its
     * children pushed in turn), else a new block for the markup path.
     *
     * @param array<string,array> $current bid => block of the start state
     */
    private function pushed(ApplyContext $ctx, array $node, array $current, int &$kept, string $path): array
    {
        foreach (['inner_truncated', 'read_reduced'] as $flag) {
            if (array_key_exists($flag, $node)) {
                throw EngineError::invalidInput("the pushed tree carries {$flag}: it is a reduced read; push a whole view=full read", ['flag' => $flag, 'path' => $node['path'] ?? $path]);
            }
        }
        $top = !str_contains($path, '.');
        $name = (string) ($node['name'] ?? '');
        $bid = is_string($node['bid'] ?? null) ? $node['bid'] : null;
        $old = $bid !== null ? ($current[$bid] ?? null) : ($current['@' . $path] ?? null);
        $given = self::canonical((array) ($node['attrs'] ?? []));
        // Equal attrs: every attribute (a full read) or the delimiter ones (parsed markup); with equal html the bytes are equal.
        $same = $old !== null && Tree::nameOf($old) === $name && array_key_exists('html', $node)
            && (string) $node['html'] === Tree::html($old)
            && ($given === self::canonical($this->attrsOf($old)) || $given === self::canonical(Tree::attrsOf($old)));

        $inner = [];
        foreach (array_values((array) ($node['inner'] ?? [])) as $k => $child) {
            $inner[] = $this->pushed($ctx, (array) $child, $current, $kept, $path . '.' . $k);
        }
        if ($same) {
            $kept++;
            if (($old['blockName'] ?? null) === null) {
                return $old;
            }
            if (count($inner) === count(Tree::innerOf($old))) {
                // Same own markup and slots: the stored bytes around the (pushed) children.
                $old['innerBlocks'] = $inner;
                return $old;
            }
            return Tree::make($name, Tree::attrsOf($old), $inner, self::withMarkers(Tree::html($old), count($inner)))
                + array_diff_key($old, array_flip(['blockName', 'attrs', 'innerBlocks', 'innerHTML', 'innerContent']));
        }
        if ($old !== null && Tree::nameOf($old) === $name && Tree::isUnknown($ctx->registry ?? new Tree(), $old)) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_BLOCK, ['doc' => $ctx->doc->doc, 'names' => [$name], 'path' => $path, 'reason' => 'blocks of an unregistered type cannot be changed']);
        }
        $fresh = array_intersect_key($node, array_flip(['name', 'attrs', 'html', 'ref', 'sideload']));
        $block = $this->blockOf($ctx, $fresh, $top);
        if ($name === Tree::FREEFORM) {
            return $block;
        }
        $block['innerBlocks'] = $inner;
        return Tree::withContent($block, Writer::slotContent(count($inner)));
    }

    /**
     * The new blocks of a transform (03 §2.10).
     *
     * @param array<string,mixed> $patch the op's attrs
     * @return list<array<string,mixed>>
     */
    private function transformed(ApplyContext $ctx, array $block, string $from, string $to, array $patch): array
    {
        $attrs = $this->attrsOf($block);
        $inner = Tree::innerOf($block);
        $i = $ctx->i;
        $one = static fn (string $name, array $a, array $children = []): array => Writer::newBlock($name, array_filter($a, static fn ($v): bool => $v !== null), $children, null, $i);
        $carryText = static function (array $a, string $alignFrom) use ($to): array {
            $out = array_intersect_key($a, array_flip(self::TEXT_CARRY));
            $style = [];
            foreach (['color', 'typography', 'elements'] as $k) {
                if (isset($a['style'][$k])) {
                    $style[$k] = $a['style'][$k];
                }
            }
            // Text alignment where this site keeps it on the target (EVAL-F1): the one rule of Convert\TextAlign
            // (typography.textAlign support, else a textAlign attribute, else the 6.9 paragraph `align`). The
            // source's legacy attribute is read too.
            $legacy = $a[$alignFrom] ?? null;
            $value = $style['typography']['textAlign'] ?? (is_string($legacy) && !in_array($legacy, ['wide', 'full'], true) ? $legacy : null);
            unset($style['typography']['textAlign']);
            if (($style['typography'] ?? null) === []) {
                unset($style['typography']);
            }
            if ($style !== []) {
                $out['style'] = $style;
            }
            if (is_string($value) && $value !== '') {
                $out = TextAlign::apply($to, $out, $value);
            }
            return $out;
        };

        switch ("{$from}>{$to}") {
            case 'core/paragraph>core/heading':
                return [$one($to, array_merge(['level' => 2], $carryText($attrs, 'align'), $patch))];
            case 'core/heading>core/paragraph':
                return [$one($to, array_merge($carryText($attrs, 'textAlign'), $patch))];
            case 'core/paragraph>core/list':
                $items = [];
                foreach (self::brLines((string) ($attrs['content'] ?? '')) ?: [''] as $line) {
                    $items[] = $one('core/list-item', ['content' => $line]);
                }
                return [$one($to, $patch, $items)];
            case 'core/list>core/paragraph':
                $out = [];
                foreach ($inner as $item) {
                    if (Tree::innerOf($item) !== []) {
                        throw self::transformUnsupported($from, $to, 'nested lists');
                    }
                    $out[] = $one($to, array_merge(['content' => (string) ($this->attrsOf($item)['content'] ?? '')], $patch));
                }
                if ($out === []) {
                    throw self::transformUnsupported($from, $to, 'an empty list');
                }
                return $out;
            case 'core/paragraph>core/quote':
            case 'core/heading>core/quote':
                $kept = $block;
                unset($kept[Tree::KEY_INDEX], $kept[Tree::KEY_REF]);
                return [$one($to, $patch, [$kept])];
            case 'core/quote>core/pullquote':
                $texts = [];
                foreach ($inner as $child) {
                    $a = $this->attrsOf($child);
                    if (!isset($a['content']) || Tree::innerOf($child) !== []) {
                        throw self::transformUnsupported($from, $to, 'a quote holding blocks other than text');
                    }
                    $texts[] = (string) $a['content'];
                }
                return [$one($to, array_merge(['value' => implode('<br>', $texts), 'citation' => $attrs['citation'] ?? null], $patch))];
            case 'core/pullquote>core/quote':
                $p = $one('core/paragraph', ['content' => (string) ($attrs['value'] ?? '')]);
                return [$one($to, array_merge(['citation' => $attrs['citation'] ?? null], $patch), [$p])];
            case 'core/code>core/preformatted':
            case 'core/preformatted>core/code':
                return [$one($to, array_merge(['content' => $attrs['content'] ?? ''], $patch))];
            case 'core/image>core/cover':
                return [$one($to, array_merge(array_intersect_key($attrs, array_flip(['url', 'id', 'alt'])), ['dimRatio' => 50], $patch))];
            case 'core/cover>core/image':
                foreach (Tree::preorder($inner) as $entry) {
                    foreach ($this->attrsOf($entry['block']) as $v) {
                        if (is_string($v) && trim(strip_tags($v)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
                            throw self::transformUnsupported($from, $to, 'a cover whose inner blocks have content');
                        }
                    }
                }
                return [$one($to, array_merge(array_intersect_key($attrs, array_flip(['url', 'id', 'alt'])), $patch))];
        }
        throw self::transformUnsupported($from, $to);
    }

    // ------------------------------------------------------------------
    // Addressing, placement, locks, nesting
    // ------------------------------------------------------------------

    /** The path of an address in the running tree (01 §3), with `removed_by` for a removed bid. */
    private function resolve(ApplyContext $ctx, Tree $tree, string|array $address): string
    {
        try {
            return (new Addressing($ctx->doc->doc))->resolve($tree, $address, $ctx->baseHash, $ctx->opts->force);
        } catch (EngineError $e) {
            if ($e->errorCode() === ErrorCodes::GB_BLOCK_NOT_FOUND && is_string($address)
                && preg_match(Addressing::BID_PATTERN, $address, $m) === 1) {
                $by = $ctx->removedBy((int) base_convert($m[2], 36, 10));
                if ($by !== null) {
                    throw new EngineError($e->errorCode(), $e->data() + ['removed_by' => $by], null, $e);
                }
            }
            throw $e;
        }
    }

    /**
     * Placement (03 §2): parent + position, or before/after a sibling (which fixes the parent; a
     * `parent` that is not the sibling's parent is gb_invalid_input). Default: the document root, last.
     *
     * @return array{0:?string,1:int|string,2:?string} parent path or null, position, sibling path
     */
    private function placement(ApplyContext $ctx, Tree $tree, array $op): array
    {
        foreach (['before', 'after'] as $side) {
            if (!array_key_exists($side, $op)) {
                continue;
            }
            $sibling = $this->resolve($ctx, $tree, $op[$side]);
            [$parent, $at] = self::split($sibling);
            if (array_key_exists('parent', $op)) {
                $given = $op['parent'] === null ? null : $this->resolve($ctx, $tree, $op['parent']);
                if ($given !== $parent) {
                    throw EngineError::invalidInput("{$side} {$sibling} is not a child of the parent given", ['parent' => $given ?? '(root)', $side => $sibling]);
                }
            }
            return [$parent, $side === 'before' ? $at : $at + 1, $sibling];
        }
        $parent = ($op['parent'] ?? null) !== null ? $this->resolve($ctx, $tree, $op['parent']) : null;
        return [$parent, $op['position'] ?? 'last', null];
    }

    private function lockCheck(ApplyContext $ctx, Tree $tree, string $path, string $action): void
    {
        if ($this->checkLock !== null) {
            ($this->checkLock)($tree, $path, $action, $ctx->opts->force);
            return;
        }
        $this->rules()->checkLock($tree, $path, $action, $ctx->opts->force);
    }

    /**
     * `set_content` when only `role: content` attributes change and no html is given (a contentOnly
     * container allows those, 03 §2.15), else `set`.
     */
    private function setAction(string $name, array $before, array $after, bool $html): string
    {
        if ($html || $this->checkLock !== null) {
            return 'set';
        }
        $content = $this->rules()->contentAttributes($name);
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        foreach ($keys as $k) {
            if (self::canonical([$before[$k] ?? null]) !== self::canonical([$after[$k] ?? null]) && !in_array($k, $content, true)) {
                return 'set';
            }
        }
        return 'set_content';
    }

    /**
     * Nesting of blocks placed with their bytes kept (03 §5.1 rule 2): gb_bad_nesting with the first
     * problem. The writer's L0 checks the blocks it makes.
     *
     * @param list<string> $paths
     */
    private function checkNesting(Tree $tree, array $paths): void
    {
        $blocks = $tree->blocks();
        foreach ($paths as $path) {
            $block = Tree::blockAt($blocks, $path);
            if ($block === null || ($block['blockName'] ?? null) === null || Tree::isUnknown($tree, $block)) {
                continue;
            }
            $ancestors = $this->rootParent !== null ? [$this->rootParent] : [];
            $steps = (array) Tree::steps($path);
            for ($k = 1; $k < count($steps); $k++) {
                $a = Tree::blockAt($blocks, implode('.', array_slice($steps, 0, $k)));
                $ancestors[] = Tree::nameOf((array) $a);
            }
            $parent = $ancestors === [] ? null : $ancestors[count($ancestors) - 1];
            $name = Tree::nameOf($block);
            $problem = $this->nesting !== null
                ? ($this->nesting)($name, $parent, $ancestors)
                : $this->rules()->nestingProblem($name, $parent, $ancestors);
            if ($problem !== null) {
                throw new EngineError(ErrorCodes::GB_BAD_NESTING, ['child' => $name, 'parent' => $parent ?? '(root)', 'reason' => $problem, 'path' => $path]);
            }
        }
    }

    /** The block at $path for an attribute change: registered, not classic content (decision C). */
    private function changeable(ApplyContext $ctx, Tree $tree, string $path, string $op): array
    {
        $block = (array) Tree::blockAt($tree->blocks(), $path);
        if (($block['blockName'] ?? null) === null) {
            throw EngineError::invalidInput("block {$path} is classic (freeform) content; {$op} cannot change it, replace it instead", ['path' => $path]);
        }
        if (Tree::isUnknown($tree, $block)) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_BLOCK, ['doc' => $ctx->doc->doc, 'names' => [Tree::nameOf($block)], 'path' => $path, 'reason' => 'blocks of an unregistered type cannot be changed']);
        }
        return $block;
    }

    // ------------------------------------------------------------------
    // Collaborators
    // ------------------------------------------------------------------

    private function rules(): Rules
    {
        return $this->rules ??= new Rules();
    }

    /** Every attribute of a block: delimiter plus sourced (01 §2.2, Catalog\Sourcing). */
    private function attrsOf(array $block): array
    {
        // A block an earlier op of this batch changed or inserted: its pending attributes (every one, sourced
        // included), so op i sees the tree as ops < i left it (EVAL-F1).
        $pending = Writer::pendingAttrs($block);
        if ($pending !== null) {
            return $pending;
        }
        $attrs = Tree::attrsOf($block);
        $name = $block['blockName'] ?? null;
        if (!is_string($name) || $this->attributeSchemas($name) === null) {
            return $attrs;
        }
        $sourced = (new Sourcing($this->attributes))->sourced($name, (string) ($block['innerHTML'] ?? ''));
        return $attrs + $sourced['attrs'];
    }

    private function attributeSchemas(string $name): ?array
    {
        if ($this->attributes !== null) {
            return ($this->attributes)($name);
        }
        if (!class_exists('\WP_Block_Type_Registry')) {
            return null;
        }
        // WP_Block_Type_Registry::get_registered() (wp-includes/class-wp-block-type-registry.php).
        $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
        return $type instanceof \WP_Block_Type ? (array) ($type->attributes ?? []) : null;
    }

    private function isRegistered(ApplyContext $ctx, string $name): bool
    {
        return !Tree::isUnknown($ctx->registry ?? new Tree(), ['blockName' => $name]);
    }

    /** @return array<string,bool> */
    private function features(): array
    {
        return $this->features !== null ? ($this->features)() : (new Status())->features();
    }

    /**
     * The style warnings (Kit\StyleCheck) of the attributes an op changed on one block: a warning is kept when
     * its key is a changed attribute or style path, or lies above or below one; one without a key always.
     */
    private function warnStyle(ApplyContext $ctx, string $name, array $before, array $after, string $path): void
    {
        $changed = self::changedPaths($before, $after);
        if ($changed === []) {
            return;
        }
        foreach ($this->styleWarnings($name, $after, $path) as $w) {
            $key = isset($w['key']) ? (string) $w['key'] : null;
            if ($key !== null && !self::touches($key, $changed)) {
                continue;
            }
            $ctx->warn(['i' => $ctx->i] + $w);
        }
    }

    /**
     * gb_custom_css for every new block (subtrees included) at $paths whose `style.css` is set (02 §6.5): custom
     * CSS written through insert / replace, not only set_style (EVAL-F1).
     *
     * @param list<string> $paths
     */
    private function warnNewCss(ApplyContext $ctx, Tree $tree, array $paths): void
    {
        foreach ($paths as $top) {
            $block = Tree::blockAt($tree->blocks(), $top);
            if ($block === null) {
                continue;
            }
            foreach (Tree::preorder([$block]) as $e) {
                $css = (Writer::pendingAttrs($e['block']) ?? [])['style']['css'] ?? null;
                if (is_string($css) && trim($css) !== '') {
                    $p = $e['path'] === '0' ? $top : $top . substr($e['path'], 1);
                    $ctx->warn(Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS, ['where' => 'block ' . $p], $ctx->i, $p, 'style.css'));
                }
            }
        }
    }

    /**
     * Dot paths (`align`, `style.typography.textAlign`) whose value differs between two attribute sets.
     *
     * @return list<string>
     */
    public static function changedPaths(array $before, array $after, string $prefix = ''): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            $a = $before[$k] ?? null;
            $b = $after[$k] ?? null;
            if (is_array($a) && is_array($b) && !array_is_list($a) && !array_is_list($b)) {
                array_push($out, ...self::changedPaths($a, $b, $p));
            } elseif (self::canonical([$a]) !== self::canonical([$b])) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @param list<string> $changed */
    private static function touches(string $key, array $changed): bool
    {
        foreach ($changed as $c) {
            if ($c === $key || str_starts_with($c, $key . '.') || str_starts_with($key, $c . '.')) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function styleWarnings(string $name, array $attrs, string $path): array
    {
        try {
            return $this->styleCheck !== null
                ? ($this->styleCheck)($name, $attrs, $path)
                : (new \WPOS\GutenbergEngine\Kit\StyleCheck())->check($name, $attrs, $path);
        } catch (EngineError $e) {
            // Kit\StyleCheck is GB-STYLECHECK's; until it lands the write carries no style warnings.
            if ($e->isNotImplemented()) {
                return [];
            }
            throw $e;
        }
    }

    private function sideloaded(array $attrs, string $name): array
    {
        if ($this->sideload !== null) {
            return ($this->sideload)($attrs, $name);
        }
        // 03 §8: the external media URL of the node goes to the media library first (Media::sideload, dedupe),
        // then the block points at the attachment; a failure refuses the write (gb_media_error).
        $key = $name === 'core/media-text' ? 'mediaUrl' : (isset($attrs['url']) ? 'url' : (isset($attrs['src']) ? 'src' : null));
        $url = $key !== null && is_string($attrs[$key] ?? null) ? $attrs[$key] : null;
        if ($url === null || preg_match('#^https?://#i', $url) !== 1) {
            return $attrs;
        }
        $uploads = function_exists('wp_get_upload_dir') ? (string) (wp_get_upload_dir()['baseurl'] ?? '') : '';
        if ($uploads !== '' && str_starts_with($url, $uploads)) {
            return $attrs;
        }
        $item = ['url' => $url];
        if (is_string($attrs['alt'] ?? null) && $attrs['alt'] !== '') {
            $item['alt'] = $attrs['alt'];
        }
        $done = (new \WPOS\GutenbergEngine\Media())->sideload([$item], true);
        $media = \WPOS\GutenbergEngine\Media::imageAttributes((array) ($done['items'][0] ?? []));
        if ($media === []) {
            throw new EngineError(ErrorCodes::GB_MEDIA_ERROR, ['url' => $url, 'reason' => 'no attachment']);
        }
        if ($name === 'core/media-text') {
            return array_merge($attrs, ['mediaId' => $media['id'], 'mediaUrl' => $media['url'] ?? $url, 'mediaType' => $attrs['mediaType'] ?? 'image']);
        }
        if ($name === 'core/image') {
            return array_merge($attrs, $media);
        }
        return array_merge($attrs, ['id' => $media['id'], $key => $media['url'] ?? $url]);
    }

    private function materialized(ApplyContext $ctx, string $path, string $job, string $html): array
    {
        try {
            return $this->materialize !== null
                ? ($this->materialize)($ctx->doc, $ctx->baseHash, $job, $path, $html)
                : (new \WPOS\GutenbergEngine\Markup\Materializer())->accept($ctx->doc, $ctx->baseHash, $job, $path, $html);
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'materialize write-back (set with job, GB-MATERIALIZE)', 'path' => $path]);
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Tree surgery (pure)
    // ------------------------------------------------------------------

    /** Whether an op changed the tree: content bytes, or a block marked for new markup. */
    private static function changed(Tree $before, Tree $after): bool
    {
        if ($before->serialize() !== $after->serialize()) {
            return true;
        }
        $made = static fn (Tree $t): int => count(array_filter(Tree::preorder($t->blocks()), static fn (array $e): bool => isset($e['block'][Writer::KEY_MAKE])));
        return $made($before) !== $made($after) || self::makes($before) !== self::makes($after);
    }

    private static function makes(Tree $t): string
    {
        $out = [];
        foreach (Tree::preorder($t->blocks()) as $e) {
            if (isset($e['block'][Writer::KEY_MAKE])) {
                $out[$e['path']] = $e['block'][Writer::KEY_MAKE];
            }
        }
        return (string) json_encode($out);
    }

    /**
     * $tree with the block at $path replaced by $with (a block, or fn(block): block).
     *
     * @param array<string,mixed>|callable $with
     */
    private static function replaceAt(Tree $tree, string $path, array|callable $with): Tree
    {
        $steps = (array) Tree::steps($path);
        $blocks = $tree->blocks();
        $n = 0;
        foreach ($blocks as $k => $b) {
            if (!is_array($b) || Tree::isGap($b)) {
                continue;
            }
            if ($n++ === $steps[0]) {
                $blocks[$k] = self::replaceIn($b, array_slice($steps, 1), $with);
                return Tree::derive($tree, $blocks);
            }
        }
        throw new EngineError(ErrorCodes::GB_BLOCK_NOT_FOUND, ['address' => $path, 'doc' => 'the document']);
    }

    /** @param list<int> $steps */
    private static function replaceIn(array $block, array $steps, array|callable $with): array
    {
        if ($steps === []) {
            return is_callable($with) ? $with($block) : $with;
        }
        $inner = Tree::innerOf($block);
        $s = array_shift($steps);
        $inner[$s] = self::replaceIn($inner[$s], $steps, $with);
        $block['innerBlocks'] = $inner;
        return $block;
    }

    /**
     * Strip KEY_MARK and give the path of the block that carried it.
     *
     * @return array{0:Tree,1:string}
     */
    private static function unmark(Tree $tree): array
    {
        foreach (Tree::preorder($tree->blocks()) as $entry) {
            if (isset($entry['block'][ApplyContext::KEY_MARK])) {
                $tree = self::replaceAt($tree, $entry['path'], static function (array $b): array {
                    unset($b[ApplyContext::KEY_MARK]);
                    return $b;
                });
                return [$tree, $entry['path']];
            }
        }
        throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'moved block lost']);
    }

    /** The new block in the old one's place, its bid tag and ref carried. */
    private static function carry(array $old, array $new): array
    {
        foreach ([Tree::KEY_INDEX, Tree::KEY_REF] as $k) {
            if (array_key_exists($k, $old)) {
                $new[$k] = $old[$k];
            }
        }
        return $new;
    }

    /** $block with metadata set (removed when empty): a delimiter-only change, bytes kept. */
    private static function withMeta(array $block, array $meta): array
    {
        return Writer::changeAttrs($block, static function (array $attrs) use ($meta): array {
            if ($meta === []) {
                unset($attrs['metadata']);
            } else {
                $attrs['metadata'] = $meta;
            }
            return $attrs;
        });
    }

    /**
     * A copy's pattern-overrides bindings removed, at every depth (03 §2.6).
     *
     * @param list<string> $dropped paths whose binding was dropped
     */
    private static function dropOverrides(array $block, string $path, array &$dropped): array
    {
        return Patterns::dropOverrides($block, $path, $dropped);
    }

    /**
     * The row of an op that placed new nodes: first path, all paths for several, the single node's ref.
     *
     * @param list<string> $paths
     * @param list<mixed> $nodes
     * @return array<string,mixed>
     */
    private static function placedRow(array $paths, array $nodes): array
    {
        $row = ['path' => $paths[0]];
        if (count($paths) > 1) {
            $row['paths'] = $paths;
        }
        if (count($nodes) === 1 && is_string($nodes[0]['ref'] ?? null)) {
            $row['ref'] = $nodes[0]['ref'];
        }
        return $row;
    }

    /** Parent path (null = root) and index of a path. @return array{0:?string,1:int} */
    private static function split(string $path): array
    {
        $at = strrpos($path, '.');
        return $at === false ? [null, (int) $path] : [substr($path, 0, $at), (int) substr($path, $at + 1)];
    }

    /** The index a position names among $parent's children (TreeOps checks the range). */
    private static function index(Tree $tree, ?string $parent, int|string $position): int|string
    {
        if (is_int($position)) {
            return $position;
        }
        if ($position === 'first') {
            return 0;
        }
        if ($parent === null) {
            return count(Tree::nodesOf($tree->blocks()));
        }
        $block = Tree::blockAt($tree->blocks(), $parent);
        return $block === null ? $position : count(Tree::innerOf($block));
    }

    /** @return list<string> */
    private static function span(?string $parent, int|string $at, int $count): array
    {
        $out = [];
        for ($k = 0; $k < $count; $k++) {
            $out[] = ($parent === null ? '' : $parent . '.') . ((int) $at + $k);
        }
        return $out;
    }

    private static function canonical(array $attrs): string
    {
        $sort = static function ($v) use (&$sort) {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($sort, $v);
        };
        return (string) json_encode($sort($attrs));
    }

    /** $html with exactly $n INNER markers (an existing layout kept, else the slots at the empty element). */
    private static function withMarkers(string $html, int $n): string
    {
        if (substr_count($html, Tree::INNER_MARKER) === $n) {
            return $html;
        }
        $html = str_replace(Tree::INNER_MARKER, '', $html);
        if ($n === 0) {
            return $html;
        }
        $at = TreeOps::emptySlot($html);
        return substr($html, 0, $at) . implode('', array_fill(0, $n, Tree::INNER_MARKER)) . substr($html, $at);
    }

    private static function transformUnsupported(string $from, string $to, ?string $reason = null): EngineError
    {
        $supported = [];
        foreach (self::TRANSFORMS as $f => $tos) {
            foreach ($tos as $t) {
                $supported[] = "{$f} → {$t}";
            }
        }
        $data = ['from' => $from, 'to' => $to, 'supported' => $supported];
        if ($reason !== null) {
            $data['reason'] = $reason;
        }
        return new EngineError(ErrorCodes::GB_TRANSFORM_UNSUPPORTED, $data);
    }

    /** $e with the op index and the document in its data (01 §3.1), the reason prefixed with the op. */
    private static function withOp(EngineError $e, int $i, string $doc): EngineError
    {
        $data = $e->data();
        foreach ($data as $k => $v) {
            if ($v === 'the document') {
                $data[$k] = $doc;
            }
        }
        $data['i'] ??= $i;
        if (in_array($e->errorCode(), [ErrorCodes::GB_BLOCK_NOT_FOUND, ErrorCodes::GB_UNKNOWN_BLOCK, ErrorCodes::GB_AMBIGUOUS_SELECTOR, ErrorCodes::GB_CONFLICT], true)) {
            $data['doc'] = $doc;
        }
        if ($e->errorCode() === ErrorCodes::GB_INVALID_INPUT && isset($data['reason']) && !str_starts_with((string) $data['reason'], 'op ')) {
            $data['reason'] = "op {$i}: " . $data['reason'];
        }
        return new EngineError($e->errorCode(), $data, null, $e);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
