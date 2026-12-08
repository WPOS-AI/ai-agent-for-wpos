<?php
/**
 * Block-type nesting and locking rules: parent, ancestor, allowedBlocks, supports.multiple, lock and
 * templateLock (03 §5.1, §2.15).
 *
 * Nesting (03 §5.1 rule 2), read from the registered WP_Block_Type (wp-includes/class-wp-block-type.php:
 * `parent`, `ancestor`, `allowed_blocks` 6.5+, `supports`):
 * - `parent`: the direct parent must be one of the listed types; such a block cannot sit at the root;
 * - `ancestor`: one of the listed types must be somewhere above it;
 * - the parent type's `allowedBlocks` (block.json) lists the only types it accepts directly. A parent's
 *   `allowedBlocks` *attribute* (core/group, core/column, ... declare one) is the instance's own list; it
 *   needs the parent's attributes, so Validate\Structural checks it with allowedByAttribute().
 * The child's type is checked first (03 §4.1 "type checked before nesting"): an unregistered child is a
 * problem of its own, never a nesting answer about its parent.
 *
 * Locks (03 §2.15), as the block editor honours them (@wordpress/block-editor store selectors
 * canRemoveBlock / canMoveBlock / canInsertBlockType and getTemplateLock; **unverified** against the JS
 * here):
 * - the block's own `lock` attribute (a global attribute, WP_Block_Type::GLOBAL_ATTRIBUTES):
 *   `remove` refuses remove, replace, unwrap and transform of the block; `move` refuses move and wrap;
 * - the template lock of the block's container: the nearest ancestor whose `templateLock` attribute is
 *   set (`false` unlocks and stops the inheritance). `all` refuses inserting, removing and moving its
 *   children (and so replace, unwrap, transform and wrap); `insert` refuses inserting and removing (moving
 *   inside the container stays allowed); `contentOnly` refuses everything but `set_content` (an attribute
 *   change limited to the child's `role: content` attributes, see contentAttributes()).
 * Actions (ACTIONS): for `insert`, $path names the container the new block goes into ("" = the document
 * root, which has no template lock); for every other action $path names the block acted on. A move
 * checks `move` on the block and `insert` on its new container; a wrap checks `wrap` on each wrapped block.
 *
 * Owner: GB-RULES. Spec: 03 §5.1, §2.15.
 *
 * @package WPOS\GutenbergEngine\Tree
 */

namespace WPOS\GutenbergEngine\Tree;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Rules
{
    /** The actions checkLock() knows. */
    public const ACTIONS = ['insert', 'remove', 'move', 'replace', 'unwrap', 'transform', 'wrap', 'set', 'set_content'];

    /** Actions the block's own lock.remove refuses (03 §2.15). */
    private const REMOVE_LIKE = ['remove', 'replace', 'unwrap', 'transform'];

    /** Actions the block's own lock.move refuses. */
    private const MOVE_LIKE = ['move', 'wrap'];

    /** What each templateLock value of the container refuses for its children. */
    private const TEMPLATE_LOCKS = [
        'all' => ['insert', 'remove', 'move', 'replace', 'unwrap', 'transform', 'wrap'],
        'insert' => ['insert', 'remove', 'replace', 'unwrap', 'transform', 'wrap'],
        'contentOnly' => ['insert', 'remove', 'move', 'replace', 'unwrap', 'transform', 'wrap', 'set'],
    ];

    /** @var \Closure(string): ?array */
    private \Closure $types;

    /** @var array<string,?array> */
    private array $cache = [];

    /**
     * @param (\Closure(string): ?array)|null $types the facts of a registered block type
     *        (`{parent, ancestor, allowed_blocks, supports, attributes}`), null when unregistered; default
     *        WP_Block_Type_Registry (tests pass their own)
     */
    public function __construct(?\Closure $types = null)
    {
        $this->types = $types ?? static fn (string $name): ?array => self::registeredType($name);
    }

    /**
     * Allowed children that a block's edit component gives InnerBlocks rather than block.json (the editor's
     * block list settings): wp-includes/js/dist/block-library.js navigation-submenu/edit ALLOWED_BLOCKS
     * (:50924-50929, 7.1.5).
     */
    public const EDITOR_ALLOWED_BLOCKS = [
        'core/navigation-submenu' => ['core/navigation-link', 'core/navigation-submenu', 'core/page-list', 'core/loginout'],
    ];

    /**
     * Why $child cannot go under $parent (null = root) with $ancestors (outermost first), or null when it
     * can (type checked before nesting).
     *
     * $ancestors may or may not end with $parent; both are accepted.
     *
     * @param list<string> $ancestors
     */
    public function nestingProblem(string $child, ?string $parent, array $ancestors): ?string
    {
        $type = $this->type($child);
        if ($type === null) {
            return "block type \"{$child}\" is not registered";
        }
        $parents = self::names($type['parent'] ?? null);
        if ($parents !== null && $parent === null) {
            return 'it can only be placed directly inside ' . self::listOf($parents) . ', not at the top level';
        }
        $above = array_values(array_map('strval', $ancestors));
        if ($parent !== null && !in_array($parent, $above, true)) {
            $above[] = $parent;
        }
        $wanted = self::names($type['ancestor'] ?? null);
        if ($wanted !== null && array_intersect($wanted, $above) === []) {
            return 'it can only be placed somewhere inside ' . self::listOf($wanted);
        }
        if ($parent === null) {
            return null;
        }
        // The editor's rule (block-editor.js canInsertBlockTypeUnmemoized, 7.1.5): the block may go in when
        // neither side restricts it, or when either the parent's allowed blocks list it or its own `parent`
        // names the parent. A parent's allowed list is its block.json `allowedBlocks`, else the list its edit
        // component gives InnerBlocks (EDITOR_ALLOWED_BLOCKS, GB-NAV: navigation submenus hold links).
        $parentType = $this->type($parent);
        $allowed = $parentType === null ? null : self::names($parentType['allowed_blocks'] ?? null);
        $allowed ??= self::EDITOR_ALLOWED_BLOCKS[$parent] ?? null;
        $parentAllows = $allowed === null ? null : in_array($child, $allowed, true);
        $childAllows = $parents === null ? null : in_array($parent, $parents, true);
        if (($parentAllows === null && $childAllows === null) || $parentAllows === true || $childAllows === true) {
            return null;
        }
        if ($childAllows === false) {
            return 'it can only be placed directly inside ' . self::listOf($parents);
        }
        return "\"{$parent}\" accepts only " . self::listOf((array) $allowed) . ' as direct children';
        return null;
    }

    /**
     * Refuse (gb_block_locked) when a lock forbids $action on the block at $path; $force overrides.
     *
     * @throws EngineError gb_block_locked {path, action}; gb_invalid_input for an unknown action;
     *         gb_block_not_found for a path that names no block
     */
    public function checkLock(Tree $tree, string $path, string $action, bool $force): void
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw EngineError::invalidInput("unknown lock action \"{$action}\"", ['action' => $action]);
        }
        if ($force) {
            return;
        }
        $blocks = $tree->blocks();
        if ($action === 'insert') {
            if ($path === '') {
                return;
            }
            $container = Tree::blockAt($blocks, $path);
            if ($container === null) {
                throw new EngineError(ErrorCodes::GB_BLOCK_NOT_FOUND, ['address' => $path, 'doc' => 'the document']);
            }
            $lock = self::templateLockOf(array_merge(self::ancestorsOf($blocks, $path), [$container]));
            if ($lock !== null && in_array('insert', self::TEMPLATE_LOCKS[$lock], true)) {
                throw self::locked($path, $action, 'templateLock ' . $lock);
            }
            return;
        }

        $block = Tree::blockAt($blocks, $path);
        if ($block === null) {
            throw new EngineError(ErrorCodes::GB_BLOCK_NOT_FOUND, ['address' => $path, 'doc' => 'the document']);
        }
        $own = Tree::attrsOf($block)['lock'] ?? null;
        if (is_array($own)) {
            if (!empty($own['remove']) && in_array($action, self::REMOVE_LIKE, true)) {
                throw self::locked($path, $action, 'lock.remove');
            }
            if (!empty($own['move']) && in_array($action, self::MOVE_LIKE, true)) {
                throw self::locked($path, $action, 'lock.move');
            }
        }
        $lock = self::templateLockOf(self::ancestorsOf($blocks, $path));
        if ($lock !== null && in_array($action, self::TEMPLATE_LOCKS[$lock], true)) {
            throw self::locked($path, $action, 'templateLock ' . $lock);
        }
    }

    /**
     * The `supports` of a registered type ([] when unregistered).
     *
     * @return array<string,mixed>
     */
    public function supports(string $name): array
    {
        $type = $this->type($name);
        return is_array($type['supports'] ?? null) ? $type['supports'] : [];
    }

    /**
     * The registered attribute schemas of a type (null when unregistered).
     *
     * @return array<string,array<string,mixed>>|null
     */
    public function attributes(string $name): ?array
    {
        $type = $this->type($name);
        if ($type === null) {
            return null;
        }
        return is_array($type['attributes'] ?? null) ? $type['attributes'] : [];
    }

    /** Whether a type is registered. */
    public function registered(string $name): bool
    {
        return $this->type($name) !== null;
    }

    /**
     * The attribute names of a type with `role: content` (or the older `__experimentalRole: content`), the
     * attributes contentOnly lets an editor change (03 §2.15).
     *
     * @return list<string>
     */
    public function contentAttributes(string $name): array
    {
        $out = [];
        foreach ((array) $this->attributes($name) as $key => $schema) {
            if (is_array($schema) && (($schema['role'] ?? null) === 'content' || ($schema['__experimentalRole'] ?? null) === 'content')) {
                $out[] = (string) $key;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Whether a parent instance's `allowedBlocks` attribute lets $child in: null when the attribute does
     * not restrict (absent, not a list, or the parent type declares no such attribute), else true/false.
     *
     * @param array<string,mixed> $parentAttrs
     * @param array<string,mixed>|null $parentSchemas the parent type's attribute schemas
     */
    public static function allowedByAttribute(array $parentAttrs, ?array $parentSchemas, string $child): ?bool
    {
        if ($parentSchemas === null || !isset($parentSchemas['allowedBlocks'])) {
            return null;
        }
        $list = $parentAttrs['allowedBlocks'] ?? null;
        if (!is_array($list) || ($list !== [] && !array_is_list($list))) {
            return null;
        }
        return in_array($child, array_map('strval', $list), true);
    }

    /**
     * The effective templateLock for children of the last block of $chain (outermost first): the
     * nearest block in the chain with a `templateLock` attribute; false/absent value unlocks.
     *
     * @param list<array<string,mixed>> $chain
     */
    public static function templateLockOf(array $chain): ?string
    {
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $attrs = Tree::attrsOf($chain[$i]);
            if (!array_key_exists('templateLock', $attrs)) {
                continue;
            }
            $v = $attrs['templateLock'];
            return is_string($v) && isset(self::TEMPLATE_LOCKS[$v]) ? $v : null;
        }
        return null;
    }

    /**
     * The blocks above $path, outermost first (the parse_blocks() shape).
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function ancestorsOf(array $blocks, string $path): array
    {
        $steps = Tree::steps($path);
        if ($steps === null) {
            return [];
        }
        $out = [];
        $list = Tree::nodesOf($blocks);
        foreach (array_slice($steps, 0, -1) as $step) {
            if (!isset($list[$step])) {
                return $out;
            }
            $out[] = $list[$step];
            $list = Tree::innerOf($list[$step]);
        }
        return $out;
    }

    /**
     * A type's facts from the registry (wp-includes/class-wp-block-type-registry.php get_registered).
     *
     * @return array{parent:?array,ancestor:?array,allowed_blocks:?array,supports:array,attributes:array}|null
     */
    public static function registeredType(string $name): ?array
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return null;
        }
        $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
        if (!$type instanceof \WP_Block_Type) {
            return null;
        }
        return [
            'parent' => is_array($type->parent ?? null) ? $type->parent : null,
            'ancestor' => is_array($type->ancestor ?? null) ? $type->ancestor : null,
            // WP_Block_Type::$allowed_blocks (6.5+, block.json allowedBlocks).
            'allowed_blocks' => property_exists($type, 'allowed_blocks') && is_array($type->allowed_blocks) ? $type->allowed_blocks : null,
            'supports' => is_array($type->supports ?? null) ? $type->supports : [],
            // Registered attributes include WP_Block_Type::GLOBAL_ATTRIBUTES and every attribute the supports
            // add (WP_Block_Supports::register_attributes, wp-includes/class-wp-block-supports.php).
            'attributes' => is_array($type->attributes ?? null) ? $type->attributes : [],
        ];
    }

    /** @return list<string>|null */
    private static function names(mixed $list): ?array
    {
        if (!is_array($list) || $list === []) {
            return null;
        }
        return array_values(array_map('strval', $list));
    }

    /** @param list<string> $names */
    private static function listOf(array $names): string
    {
        return implode(', ', array_map(static fn (string $n): string => '"' . $n . '"', $names));
    }

    private static function locked(string $path, string $action, string $by): EngineError
    {
        return new EngineError(ErrorCodes::GB_BLOCK_LOCKED, ['path' => $path, 'action' => $action, 'lock' => $by]);
    }

    private function type(string $name): ?array
    {
        if (!array_key_exists($name, $this->cache)) {
            $this->cache[$name] = ($this->types)($name);
        }
        return $this->cache[$name];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
