<?php
/**
 * Pure tree edits for gb_apply and gb_build: insert, move, copy, remove, wrap, unwrap (03 §2). Every
 * op returns a new Tree; the input tree is never changed, so a failing op leaves it as it was.
 *
 * Rules this class owns (the rest are the caller's, see below):
 * - Paths are the running state's (01 §3.1). A missing path is gb_block_not_found; a missing or
 *   malformed position, or a move into the block itself or a descendant, is gb_invalid_input.
 * - `position` is an index among the parent's children (0…count), "first" or "last". For move,
 *   the index counts the parent's children after the block left, as the Elementor engine's move.
 * - innerContent (01 §4): an inserted child takes a slot next to its siblings, separated by the
 *   separator the container already has between children (the first one found), else "\n\n";
 *   top-level blocks are separated by "\n\n" gaps. A removed child takes one adjacent
 *   whitespace-only separator with it; any other markup between children is kept. The top level
 *   is kept in re-parse form (Tree::normalizeTop), so paths match what parse_blocks() will see.
 * - An empty container (no inner blocks) gets its slot from, in order: a null slot in its
 *   innerContent, the INNER_MARKER in its markup, else the innermost empty element at the end
 *   of its markup (`<div class="wp-block-group"></div>`, a cover's inner container), else just
 *   before its last closing tag. The markup path (02 §1) gives better slots; callers that have
 *   it pass a block with a null slot or the marker.
 * - Decision C (01 §4): a block inside an unknown block cannot be inserted, moved out, removed,
 *   wrapped or unwrapped (that changes the unknown block), and an unknown block cannot be
 *   unwrapped (gb_unknown_block). Unknown blocks themselves can be moved, copied and wrapped
 *   with their bytes. Removing a subtree that holds unknown blocks needs dropUnknown (the op's
 *   `drop_unknown`); unknownNames() lists them for gb_unknown_dropped. New blocks of an
 *   unregistered type are gb_unknown_type.
 * - gb_bad_nesting for what no block type can allow: children under core/freeform, a freeform
 *   (null-name) block anywhere but the top level.
 * - copy keeps bytes but drops `anchor` (an HTML id) from every copied registered block: the
 *   delimiter attribute and the root element's id (03 §2.6). Copies carry no bid/ref keys.
 *
 * Not here: block-type nesting, locks and L0 (Tree\Rules, Validate), placement by sibling and
 * address resolution (Ops\ApplyExecutor with Document\Addressing), unwrap's refusal of blocks
 * without children is here but its nesting check is the caller's, and the pattern-overrides
 * binding drop of copy inside a pattern document (the caller knows the document kind).
 *
 * Owner: GB-TREE. Spec: 03 §2, 01 §4.
 *
 * @package WPOS\GutenbergEngine\Tree
 */

namespace WPOS\GutenbergEngine\Tree;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class TreeOps
{
    /** Pseudo block name of the document root while editing (never stored). */
    private const ROOT = '#root';

    /** Temporary key marking a move destination while the moved block leaves. */
    private const KEY_DEST = 'wpos:dest';

    /** References whose children live elsewhere (03 §2.9). */
    private const REFERENCES = ['core/block', 'core/template-part'];

    /**
     * @param bool $dropUnknown remove() may delete unknown blocks (gb_apply `drop_unknown`, 01 §4)
     * @param string $doc the document reference, for error data
     */
    public function __construct(
        private readonly bool $dropUnknown = false,
        private readonly string $doc = '',
    ) {
    }

    /**
     * Insert parse_blocks()-shaped blocks under $parent (null = root) at $position (index, "first",
     * "last").
     */
    public function insert(Tree $tree, ?string $parent, int|string $position, array $blocks): Tree
    {
        $blocks = array_values($blocks);
        if ($blocks === []) {
            throw EngineError::invalidInput('insert needs at least one block');
        }
        foreach ($blocks as $k => $block) {
            $blocks[$k] = $this->checkNew($tree, $block, $parent);
        }
        $root = self::toRoot($tree->blocks());
        $steps = $this->container($tree, $root, $parent);
        $root = self::update($root, $steps, function (array $holder) use ($position, $blocks): array {
            return self::insertChildren($holder, $this->index($position, count(Tree::innerOf($holder))), $blocks);
        });

        return Tree::derive($tree, self::fromRoot($root));
    }

    /**
     * Move the block at $path with its children.
     */
    public function move(Tree $tree, string $path, ?string $parent, int|string $position): Tree
    {
        $root = self::toRoot($tree->blocks());
        $from = $this->existing($root, $path);
        $block = self::at($root, $from);
        $this->checkUnknownAncestors($tree, $root, array_slice($from, 0, -1), 'move a block out of');
        $to = $this->container($tree, $root, $parent);
        if ($parent !== null && array_slice($to, 0, count($from)) === $from) {
            throw EngineError::invalidInput('a block cannot be moved into itself or its own descendants', ['path' => $path, 'parent' => $parent]);
        }
        $this->checkPlacement($block, $to === [] ? null : self::at($root, $to));

        if ($to !== []) {
            $root = self::update($root, $to, static fn (array $b): array => [self::KEY_DEST => true] + $b);
        }
        [$root, $moved] = self::detach($root, $from);
        $to = $to === [] ? [] : self::find($root, static fn (array $b): bool => isset($b[self::KEY_DEST]));
        $root = self::update($root, $to, function (array $holder) use ($position, $moved): array {
            unset($holder[self::KEY_DEST]);
            return self::insertChildren($holder, $this->index($position, count(Tree::innerOf($holder))), [$moved]);
        });

        return Tree::derive($tree, self::fromRoot($root));
    }

    /**
     * Copy the block at $path with its children.
     */
    public function copy(Tree $tree, string $path, ?string $parent, int|string $position): Tree
    {
        $root = self::toRoot($tree->blocks());
        $block = self::at($root, $this->existing($root, $path));
        $to = $this->container($tree, $root, $parent);
        $this->checkPlacement($block, $to === [] ? null : self::at($root, $to));
        $copy = self::copied($tree, $block);
        $root = self::update($root, $to, function (array $holder) use ($position, $copy): array {
            return self::insertChildren($holder, $this->index($position, count(Tree::innerOf($holder))), [$copy]);
        });

        return Tree::derive($tree, self::fromRoot($root));
    }

    /**
     * Remove the block at $path with its children.
     */
    public function remove(Tree $tree, string $path): Tree
    {
        $root = self::toRoot($tree->blocks());
        $steps = $this->existing($root, $path);
        $this->checkUnknownAncestors($tree, $root, array_slice($steps, 0, -1), 'remove a block from');
        $names = Tree::unknownNames($tree, self::at($root, $steps));
        if ($names !== [] && !$this->dropUnknown) {
            throw $this->unknownBlock($names, 'removing them needs drop_unknown:true');
        }
        [$root] = self::detach($root, $steps);

        return Tree::derive($tree, self::fromRoot($root));
    }

    /**
     * Wrap consecutive siblings $paths in $wrapper (a parse_blocks()-shaped container).
     */
    public function wrap(Tree $tree, array $paths, array $wrapper): Tree
    {
        $paths = array_values($paths);
        if ($paths === []) {
            throw EngineError::invalidInput('wrap needs at least one target');
        }
        $root = self::toRoot($tree->blocks());
        $all = [];
        foreach ($paths as $p) {
            $all[] = $this->existing($root, (string) $p);
        }
        $parent = array_slice($all[0], 0, -1);
        $first = (int) end($all[0]);
        foreach ($all as $k => $steps) {
            if (array_slice($steps, 0, -1) !== $parent || end($steps) !== $first + $k) {
                throw EngineError::invalidInput('wrap targets must be consecutive siblings in document order', ['targets' => $paths]);
            }
        }
        $this->checkUnknownAncestors($tree, $root, $parent, 'wrap blocks inside');

        $wrapper = $this->checkNew($tree, $wrapper, null, true);
        if (Tree::innerOf($wrapper) !== []) {
            throw EngineError::invalidInput('the wrapper must not have inner blocks; the targets become its children');
        }
        $targets = [];
        foreach ($all as $steps) {
            $targets[] = self::at($root, $steps);
            $this->checkPlacement(self::at($root, $steps), $wrapper);
        }
        $wrapped = self::insertChildren($wrapper, 0, $targets, Tree::SEPARATOR);

        $root = self::update($root, $parent, static function (array $holder) use ($first, $all, $wrapped): array {
            for ($i = count($all) - 1; $i >= 0; $i--) {
                [$holder] = self::removeChild($holder, $first + $i);
            }
            return self::insertChildren($holder, $first, [$wrapped]);
        });

        return Tree::derive($tree, self::fromRoot($root));
    }

    /**
     * Replace the container at $path with its children.
     */
    public function unwrap(Tree $tree, string $path): Tree
    {
        $root = self::toRoot($tree->blocks());
        $steps = $this->existing($root, $path);
        $block = self::at($root, $steps);
        $name = Tree::nameOf($block);
        if (Tree::isUnknown($tree, $block)) {
            throw $this->unknownBlock([$name], 'an unknown block cannot be unwrapped');
        }
        if (in_array($name, self::REFERENCES, true)) {
            throw EngineError::invalidInput("{$name} is a reference; its blocks live in another document", ['path' => $path, 'name' => $name]);
        }
        $children = Tree::innerOf($block);
        if ($children === []) {
            throw EngineError::invalidInput("block {$path} has no inner blocks to unwrap", ['path' => $path, 'name' => $name]);
        }
        $this->checkUnknownAncestors($tree, $root, array_slice($steps, 0, -1), 'unwrap a block inside');
        $at = (int) end($steps);
        $root = self::update($root, array_slice($steps, 0, -1), static function (array $holder) use ($at, $children): array {
            [$holder] = self::removeChild($holder, $at);
            return self::insertChildren($holder, $at, $children);
        });

        return Tree::derive($tree, self::fromRoot($root));
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The unregistered block names a remove of $path would drop (for gb_unknown_dropped).
     *
     * @return list<string>
     */
    public static function unknownNames(Tree $tree, string $path): array
    {
        $block = Tree::blockAt($tree->blocks(), $path);

        return $block === null ? [] : Tree::unknownNames($tree, $block);
    }

    /**
     * Offset in an empty container's markup where its first child goes: the innermost empty
     * element at the end of the markup (`<div class="wp-block-group"></div>`, the cover's
     * `__inner-container`, media-text's `__content`), else before the last closing tag, else
     * the end.
     */
    public static function emptySlot(string $html): int
    {
        if (preg_match_all('~<([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>(\s*)</\1\s*>~', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            $last = end($m);
            return $last[2][1];
        }
        if (preg_match_all('~</[a-zA-Z][a-zA-Z0-9-]*\s*>~', $html, $m, PREG_OFFSET_CAPTURE) > 0) {
            return end($m[0])[1];
        }

        return strlen($html);
    }

    // ------------------------------------------------------------------
    // Private: checks
    // ------------------------------------------------------------------

    /**
     * A new block (insert, wrap's wrapper): parse_blocks() shape with a registered name, its
     * innerContent normalized. Gives back the block.
     */
    private function checkNew(Tree $tree, mixed $block, ?string $parent, bool $wrapper = false): array
    {
        if (!is_array($block) || !array_key_exists('blockName', $block)) {
            throw EngineError::invalidInput('a block must have the parse_blocks() shape (blockName, attrs, innerBlocks, innerContent)');
        }
        $name = $block['blockName'];
        if ($name !== null && (!is_string($name) || $name === '')) {
            throw EngineError::invalidInput('blockName must be a block type name or null');
        }
        if ($name === null && ($parent !== null || $wrapper)) {
            throw $this->badNesting(Tree::FREEFORM, $wrapper ? '(wrapper)' : $parent, 'classic (freeform) content exists only at the top level');
        }
        if ($name !== null && Tree::isUnknown($tree, ['blockName' => $name])) {
            throw EngineError::make('gb_unknown_type', ['name' => $name]);
        }
        foreach (Tree::innerOf($block) as $child) {
            $this->checkNew($tree, $child, $name ?? Tree::FREEFORM);
        }
        $content = Tree::contentOf($block);
        $slots = count(array_filter($content, 'is_null'));
        $inner = count(Tree::innerOf($block));
        if ($slots !== $inner && !($wrapper && $inner === 0 && $slots === 1)) {
            throw EngineError::invalidInput("innerContent of {$name} has {$slots} slots for {$inner} inner blocks");
        }

        $block = Tree::withContent($block, $content);
        unset($block[Tree::KEY_INDEX]);

        return $block;
    }

    /** gb_bad_nesting for a block placed where no block type allows it. */
    private function checkPlacement(array $block, ?array $parent): void
    {
        if ($parent === null) {
            return;
        }
        if (($block['blockName'] ?? null) === null) {
            throw $this->badNesting(Tree::FREEFORM, Tree::nameOf($parent), 'classic (freeform) content exists only at the top level');
        }
    }

    /**
     * Steps of a parent address (null = root) that can take children.
     *
     * @return list<int>
     */
    private function container(Tree $tree, array $root, ?string $parent): array
    {
        if ($parent === null) {
            return [];
        }
        $steps = $this->existing($root, $parent);
        $block = self::at($root, $steps);
        if (($block['blockName'] ?? null) === null) {
            throw $this->badNesting('(block)', Tree::FREEFORM, 'classic (freeform) content has no inner blocks');
        }
        $this->checkUnknownAncestors($tree, $root, $steps, 'add a block to');

        return $steps;
    }

    /**
     * gb_unknown_block when the block at $steps (the root for []) or any ancestor is unknown.
     *
     * @param list<int> $steps
     */
    private function checkUnknownAncestors(Tree $tree, array $root, array $steps, string $action): void
    {
        $holder = $root;
        foreach ($steps as $step) {
            $holder = Tree::innerOf($holder)[$step];
            if (Tree::isUnknown($tree, $holder)) {
                throw $this->unknownBlock([Tree::nameOf($holder)], "cannot {$action} an unknown block");
            }
        }
    }

    /** @return list<int> */
    private function existing(array $root, string $path): array
    {
        $steps = Tree::steps($path);
        if ($steps === null) {
            throw EngineError::invalidInput("\"{$path}\" is not a block path", ['path' => $path]);
        }
        $holder = $root;
        foreach ($steps as $step) {
            $inner = Tree::innerOf($holder);
            if (!isset($inner[$step])) {
                throw EngineError::make('gb_block_not_found', ['address' => $path, 'doc' => $this->docLabel()]);
            }
            $holder = $inner[$step];
        }

        return $steps;
    }

    private function index(int|string $position, int $count): int
    {
        if ($position === 'first') {
            return 0;
        }
        if ($position === 'last') {
            return $count;
        }
        if (is_int($position) && $position >= 0 && $position <= $count) {
            return $position;
        }

        throw EngineError::invalidInput('position must be "first", "last" or an index from 0 to ' . $count, ['position' => $position, 'count' => $count]);
    }

    private function docLabel(): string
    {
        return $this->doc !== '' ? $this->doc : 'the document';
    }

    /** @param list<string> $names */
    private function unknownBlock(array $names, string $reason): EngineError
    {
        return EngineError::make('gb_unknown_block', ['doc' => $this->docLabel(), 'names' => $names, 'reason' => $reason]);
    }

    private function badNesting(string $child, ?string $parent, string $reason): EngineError
    {
        return EngineError::make('gb_bad_nesting', ['child' => $child, 'parent' => $parent ?? '(root)', 'reason' => $reason]);
    }

    // ------------------------------------------------------------------
    // Private: pure tree surgery
    // ------------------------------------------------------------------

    /**
     * The top level as one pseudo container: nodes are its inner blocks, gaps its strings.
     *
     * @param list<array<string,mixed>> $blocks
     */
    private static function toRoot(array $blocks): array
    {
        $inner = [];
        $content = [];
        foreach ($blocks as $block) {
            if (Tree::isGap($block)) {
                $content[] = Tree::html($block);
                continue;
            }
            $inner[] = $block;
            $content[] = null;
        }

        return Tree::withContent(['blockName' => self::ROOT, 'attrs' => [], 'innerBlocks' => $inner], $content);
    }

    /** @return list<array<string,mixed>> */
    private static function fromRoot(array $root): array
    {
        $inner = Tree::innerOf($root);
        $out = [];
        $i = 0;
        foreach (Tree::contentOf($root) as $chunk) {
            $out[] = $chunk === null ? $inner[$i++] : Tree::freeformBlock($chunk);
        }

        return Tree::normalizeTop($out);
    }

    /** @param list<int> $steps */
    private static function at(array $holder, array $steps): array
    {
        foreach ($steps as $step) {
            $holder = Tree::innerOf($holder)[$step];
        }

        return $holder;
    }

    /**
     * $holder with the block at $steps replaced by $fn(block).
     *
     * @param list<int> $steps
     * @param callable(array): array $fn
     */
    private static function update(array $holder, array $steps, callable $fn): array
    {
        if ($steps === []) {
            return $fn($holder);
        }
        $step = array_shift($steps);
        $inner = Tree::innerOf($holder);
        $inner[$step] = self::update($inner[$step], $steps, $fn);
        $holder['innerBlocks'] = $inner;

        return $holder;
    }

    /**
     * Steps of the first block (pre-order) matching $match; the root is never matched.
     *
     * @return list<int>
     */
    private static function find(array $holder, callable $match, array $prefix = []): array
    {
        foreach (Tree::innerOf($holder) as $i => $child) {
            if ($match($child)) {
                return [...$prefix, $i];
            }
            $found = self::find($child, $match, [...$prefix, $i]);
            if ($found !== []) {
                return $found;
            }
        }

        return [];
    }

    /**
     * Take the block at $steps out of the tree.
     *
     * @param list<int> $steps
     * @return array{0:array,1:array} new root, the detached block
     */
    private static function detach(array $root, array $steps): array
    {
        $at = (int) array_pop($steps);
        $removed = [];
        $root = self::update($root, $steps, static function (array $holder) use ($at, &$removed): array {
            [$holder, $removed] = self::removeChild($holder, $at);
            return $holder;
        });

        return [$root, $removed];
    }

    /**
     * Remove inner block $i with its slot and one adjacent whitespace-only separator.
     *
     * @return array{0:array,1:array}
     */
    private static function removeChild(array $holder, int $i): array
    {
        $inner = Tree::innerOf($holder);
        $content = Tree::contentOf($holder);
        $slots = array_keys(array_filter($content, 'is_null'));
        $pos = $slots[$i];
        $count = count($inner);

        $drop = [$pos];
        if ($i < $count - 1) {
            $next = $pos + 1;
            if (is_string($content[$next] ?? null) && $next < $slots[$i + 1] && trim($content[$next]) === '') {
                $drop[] = $next;
            }
        } elseif ($i > 0) {
            $prev = $pos - 1;
            if (is_string($content[$prev] ?? null) && $prev > $slots[$i - 1] && trim($content[$prev]) === '') {
                $drop[] = $prev;
            }
        }
        foreach ($drop as $k) {
            unset($content[$k]);
        }
        $removed = $inner[$i];
        array_splice($inner, $i, 1);
        $holder['innerBlocks'] = $inner;

        return [Tree::withContent($holder, array_values($content)), $removed];
    }

    /**
     * Insert $blocks as inner blocks $at, $at+1, … of $holder.
     *
     * @param list<array<string,mixed>> $blocks
     * @param string|null $separator null = the root's "\n\n" or the container's first separator
     */
    private static function insertChildren(array $holder, int $at, array $blocks, ?string $separator = null): array
    {
        $inner = Tree::innerOf($holder);
        $content = Tree::contentOf($holder);
        $isRoot = ($holder['blockName'] ?? null) === self::ROOT;
        $separator ??= $isRoot ? Tree::SEPARATOR : (self::separatorOf($content) ?? Tree::SEPARATOR);

        $run = [];
        foreach ($blocks as $k => $unused) {
            if ($k > 0) {
                $run[] = $separator;
            }
            $run[] = null;
        }

        if ($inner === []) {
            $content = self::slotted($content, $run, $isRoot);
        } else {
            $slots = array_keys(array_filter($content, 'is_null'));
            if ($at >= count($inner)) {
                array_splice($content, $slots[count($inner) - 1] + 1, 0, [$separator, ...$run]);
            } else {
                array_splice($content, $slots[$at], 0, [...$run, $separator]);
            }
        }
        array_splice($inner, $at, 0, $blocks);
        $holder['innerBlocks'] = $inner;

        return Tree::withContent($holder, $content);
    }

    /**
     * innerContent of an empty container with $run (slots and separators) in its slot.
     *
     * @param list<string|null> $content
     * @param list<string|null> $run
     * @return list<string|null>
     */
    private static function slotted(array $content, array $run, bool $isRoot): array
    {
        $slot = array_search(null, $content, true);
        if ($slot !== false) {
            array_splice($content, $slot, 1, $run);
            return $content;
        }
        $html = implode('', $content);
        if ($isRoot) {
            return trim($html) === '' ? [...$run, $html] : [$html, Tree::SEPARATOR, ...$run];
        }
        $marker = strpos($html, Tree::INNER_MARKER);
        if ($marker !== false) {
            return [substr($html, 0, $marker), ...$run, substr($html, $marker + strlen(Tree::INNER_MARKER))];
        }
        $at = self::emptySlot($html);

        return [substr($html, 0, $at), ...$run, substr($html, $at)];
    }

    /**
     * The first separator between two consecutive inner-block slots ('' when they touch), or null
     * when there are fewer than two.
     *
     * @param list<string|null> $content
     */
    private static function separatorOf(array $content): ?string
    {
        $slots = array_keys(array_filter($content, 'is_null'));
        if (count($slots) < 2) {
            return null;
        }
        $between = '';
        for ($k = $slots[0] + 1; $k < $slots[1]; $k++) {
            $between .= (string) $content[$k];
        }

        return $between;
    }

    /**
     * A copy of $block: bytes kept, anchors dropped from registered blocks, bid/ref keys removed
     * (03 §2.6). An unknown block and everything inside it keep every byte (decision C).
     */
    private static function copied(Tree $tree, array $block, bool $keepBytes = false): array
    {
        unset($block[Tree::KEY_INDEX], $block[Tree::KEY_REF], $block[self::KEY_DEST]);
        $keepBytes = $keepBytes || Tree::isUnknown($tree, $block);
        $name = $block['blockName'] ?? null;
        if (!$keepBytes && $name !== null && $name !== 'core/html') {
            $attrs = Tree::attrsOf($block);
            unset($attrs['anchor']);
            $block['attrs'] = $attrs;
            $content = Tree::contentOf($block);
            if (isset($content[0]) && is_string($content[0])) {
                // The anchor support saves the id on the block's root element (block-editor hooks/anchor.js).
                $content[0] = (string) preg_replace('~^(\s*<[a-zA-Z][a-zA-Z0-9-]*\b[^>]*?)\s+id="[^"]*"~', '$1', $content[0], 1);
            }
            $block = Tree::withContent($block, $content);
        }
        $inner = [];
        foreach (Tree::innerOf($block) as $child) {
            $inner[] = self::copied($tree, $child, $keepBytes);
        }
        $block['innerBlocks'] = $inner;

        return $block;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
