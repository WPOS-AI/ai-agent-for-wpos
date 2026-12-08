<?php
/**
 * Tree edits on native element arrays (02 §3.1): on Elementor 4.3+ through
 * Elementor's Core\Utils\Document\Document_Mutator (called, never copied:
 * insert_at, move, remove, patch_settings, find_by_id, build_ref_index), on
 * older Elementor through the port of V3 Abilities src/Tree (files under
 * Driver/V3/Ported/, owned by the same task). Nesting is checked by Nesting
 * on every insert, move and copy, before the backend's own checks.
 *
 * Shared by both backends, so both give the same tree:
 * - placement (03 §2): parent (null = root) + position (index, "first",
 *   "last"; an index past the end appends) or before/after a sibling (the
 *   sibling's parent; a different explicit parent is el_invalid_input);
 *   for move the index counts the new parent's children after the node left
 *   (Document_Mutator::move removes, then inserts);
 * - ids (01 §2): new nodes keep a valid supplied id or get a minted one
 *   (7 lowercase hex, unique in the document, Ported\IdMinter, pre-order);
 *   copies get fresh ids at every depth. Document_Mutator::duplicate and
 *   insert_subtree are not used: they mint with Utils::generate_random_string
 *   without checking the document's ids, and duplicate cannot place the copy
 *   anywhere but right after the original (Elementor 4.3.5
 *   core/utils/document/document-mutator.php:169-183, :308-333);
 * - `ref` mapped to the id and stripped at every depth.
 *
 * Every method is pure over the arrays it gets: no saving here (Writer saves).
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Driver\V3\Ported\IdMinter;
use WPOS\ElementorEngine\Driver\V3\Ported\TreeOps;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Ops\Placement;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Tree
{
    public const BACKEND_MUTATOR = 'mutator';
    public const BACKEND_PORTED = 'ported';

    /** Elementor 4.3.5 core/utils/document/document-mutator.php */
    private const MUTATOR_CLASS = '\\Elementor\\Core\\Utils\\Document\\Document_Mutator';

    /** Document_Mutator's name for the root parent (Elementor 4.3.5 document-mutator.php:15 DOCUMENT_ROOT). */
    private const MUTATOR_ROOT = 'document';

    /** Ids the engine accepts on input (01 §2). */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    private const REF_MAX = 64;

    /** @var object|null Document_Mutator instance, built on first use */
    private ?object $mutator = null;

    private ?TreeOps $ported = null;

    /**
     * @param string|null $backend force "mutator" or "ported" (tests compare the two); null = detect
     * @param \Closure|null $randomInt (int $min, int $max): int id source for minting; random_int by default
     * @param \Closure|null $nestingCheck (?array $parent, array $child): void, replaces Nesting::check (unit tests)
     */
    public function __construct(
        private readonly Nesting $nesting = new Nesting(),
        private readonly ?string $backend = null,
        private readonly ?\Closure $randomInt = null,
        private readonly ?\Closure $nestingCheck = null,
    ) {
    }

    /** mutator when Document_Mutator exists, else ported (02 §1 v3.writer). */
    public function backend(): string
    {
        if ($this->backend !== null) {
            if ($this->backend === self::BACKEND_MUTATOR && !self::mutatorAvailable()) {
                throw EngineError::make(ErrorCodes::EL_INTERNAL, ['reason' => 'Document_Mutator is not available']);
            }
            return $this->backend === self::BACKEND_MUTATOR ? self::BACKEND_MUTATOR : self::BACKEND_PORTED;
        }
        return self::mutatorAvailable() ? self::BACKEND_MUTATOR : self::BACKEND_PORTED;
    }

    /**
     * Whether Elementor's Document_Mutator (Elementor 4.3+,
     * core/utils/document/document-mutator.php, Elementor 4.3.5) can be used:
     * the class with every method the engine calls, and a booted Plugin.
     */
    public static function mutatorAvailable(): bool
    {
        if (!class_exists(self::MUTATOR_CLASS)) {
            return false;
        }
        foreach (['instance', 'insert_at', 'move', 'remove', 'patch_settings', 'find_by_id', 'build_ref_index'] as $method) {
            if (!method_exists(self::MUTATOR_CLASS, $method)) {
                return false;
            }
        }
        // Document_Mutator::instance() reads Plugin::$instance->elements_manager and ->widgets_manager (Elementor 4.3.5 document-mutator.php:30-35).
        return class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->elements_manager);
    }

    /**
     * Insert nodes. Missing ids are minted (7 lowercase hex, unique in the
     * document, 01 §2); `ref` is mapped to the minted id and stripped.
     * `ids` lists the inserted top-level nodes' ids in order; `refs` covers
     * every depth.
     *
     * @param list<array<string,mixed>> $tree
     * @param list<array<string,mixed>> $nodes
     * @return array{tree:list<array<string,mixed>>,ids:list<string>,refs:array<string,string>}
     * @throws EngineError el_element_not_found, el_bad_nesting, el_duplicate_id, el_bad_node
     *
     * @see spec/elementor-engine/03-operations.md §2 (add)
     */
    public function insert(array $tree, array $nodes, Placement $at): array
    {
        $tree = array_values($tree);
        if ($nodes === []) {
            throw EngineError::invalidInput('add needs at least one node');
        }
        $minter = new IdMinter($this->randomInt, $this->ids($tree));
        $refs = [];
        $prepared = [];
        foreach (array_values($nodes) as $i => $node) {
            $prepared[] = $this->prepareNew($node, 'nodes[' . $i . ']', $minter, $refs);
        }

        [$parent, $index] = $this->resolve($tree, $at, null);
        $parentNode = $parent === null ? null : TreeOps::find($tree, $parent);

        $ids = [];
        foreach ($prepared as $k => $node) {
            $this->checkNesting($parentNode, $node);
            $this->checkSubtree($node);
            $tree = $this->backendInsert($tree, $parent, $index + $k, $node);
            $ids[] = (string) $node['id'];
        }

        return ['tree' => $tree, 'ids' => $ids, 'refs' => $refs];
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found, el_bad_nesting, el_invalid_input
     */
    public function move(array $tree, string $id, Placement $to): array
    {
        $tree = array_values($tree);
        $loc = TreeOps::locate($tree, $id);
        if ($loc === null) {
            throw TreeOps::notFound($id);
        }
        [$currentParent, , $node] = $loc;

        if ($to->bySibling() && ($to->before ?? $to->after) === $id) {
            throw EngineError::invalidInput('an element cannot be moved before or after itself', ['id' => $id]);
        }
        $dest = $this->destination($tree, $to, $currentParent);
        if ($dest !== null && ($dest === $id || TreeOps::contains($node, $dest))) {
            throw EngineError::invalidInput('an element cannot be moved into itself or its own descendants', ['id' => $id, 'parent' => $dest]);
        }

        // The index counts the new parent's children after the node left (Document_Mutator::move, Elementor 4.3.5 document-mutator.php:143-161).
        $without = TreeOps::remove($tree, $id);
        [$dest, $index] = $this->resolve($without, $to, $currentParent);
        $this->checkNesting($dest === null ? null : TreeOps::find($without, $dest), $node);

        if ($this->backend() === self::BACKEND_MUTATOR && $dest !== self::MUTATOR_ROOT) {
            // Document_Mutator::move( $tree, $id, $new_parent_id, $index ), Elementor 4.3.5 document-mutator.php:143.
            return $this->unwrap($this->mutator()->move($tree, $id, $dest ?? self::MUTATOR_ROOT, $index), $dest ?? $id, TreeOps::typeName($dest === null ? null : TreeOps::find($without, $dest)), $node);
        }
        return $this->ported()->move($tree, $id, $dest, $index);
    }

    /**
     * Copy with fresh ids; default placement right after the original (03 §2).
     *
     * @param list<array<string,mixed>> $tree
     * @return array{tree:list<array<string,mixed>>,id:string}
     * @throws EngineError el_element_not_found, el_bad_nesting
     */
    public function copy(array $tree, string $id, Placement $to): array
    {
        $tree = array_values($tree);
        $loc = TreeOps::locate($tree, $id);
        if ($loc === null) {
            throw TreeOps::notFound($id);
        }
        [$parent, $at, $node] = $loc;

        if (!$to->parentGiven && !$to->bySibling() && $to->position === null) {
            $index = $at + 1;
        } else {
            [$parent, $index] = $this->resolve($tree, $to, $parent);
        }

        $minter = new IdMinter($this->randomInt, $this->ids($tree));
        $copy = self::remint($node, $minter);
        $this->checkNesting($parent === null ? null : TreeOps::find($tree, $parent), $copy);

        return ['tree' => $this->backendInsert($tree, $parent, $index, $copy), 'id' => (string) $copy['id']];
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found
     */
    public function remove(array $tree, string $id): array
    {
        $tree = array_values($tree);
        if ($this->backend() === self::BACKEND_MUTATOR) {
            // Document_Mutator::remove( $tree, $id ), Elementor 4.3.5 document-mutator.php:126.
            return $this->unwrap($this->mutator()->remove($tree, $id), $id);
        }
        return TreeOps::remove($tree, $id);
    }

    /**
     * mode patch: merge keys, null deletes a key (the engine removes nulls
     * itself, Document_Mutator::patch_settings would store them); replace:
     * swap the whole settings object (02 §3.3). Nulls never reach the tree.
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $settings
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found, el_invalid_input
     */
    public function setSettings(array $tree, string $id, array $settings, string $mode = 'patch'): array
    {
        if ($mode !== 'patch' && $mode !== 'replace') {
            throw EngineError::invalidInput('mode must be patch or replace', ['mode' => $mode]);
        }
        $tree = array_values($tree);
        $node = $this->find($tree, $id);
        if ($node === null) {
            throw TreeOps::notFound($id);
        }
        $values = [];
        $deletes = [];
        foreach ($settings as $key => $value) {
            if ($value === null) {
                $deletes[] = $key;
            } else {
                $values[$key] = $value;
            }
        }

        if ($this->backend() === self::BACKEND_MUTATOR) {
            $mutator = $this->mutator();
            if ($mode === 'patch') {
                // Document_Mutator::patch_settings (array_merge), Elementor 4.3.5 document-mutator.php:284, :489.
                $tree = $this->unwrap($mutator->patch_settings($tree, $id, $values), $id);
                if ($deletes === []) {
                    return $tree;
                }
            }
            // Document_Mutator::build_ref_index( &$tree, $id ) gives [ $id => &$node ], Elementor 4.3.5 document-mutator.php:43.
            $index = $mutator->build_ref_index($tree, $id);
            if (!isset($index[$id])) {
                throw TreeOps::notFound($id);
            }
            if ($mode === 'replace') {
                $index[$id]['settings'] = $values;
            } else {
                foreach ($deletes as $key) {
                    unset($index[$id]['settings'][$key]);
                }
            }
            unset($index);
            return $tree;
        }

        if ($mode === 'replace') {
            return TreeOps::withSettings($tree, $id, $values);
        }
        $merged = array_merge(is_array($node['settings'] ?? null) ? $node['settings'] : [], $values);
        foreach ($deletes as $key) {
            unset($merged[$key]);
        }
        return TreeOps::withSettings($tree, $id, $merged);
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return array<string,mixed>|null the node, or null
     */
    public function find(array $tree, string $id): ?array
    {
        if ($this->backend() === self::BACKEND_MUTATOR) {
            // Document_Mutator::find_by_id( $tree, $id ), Elementor 4.3.5 document-mutator.php:67.
            $found = $this->mutator()->find_by_id(array_values($tree), $id);
            return is_array($found) ? $found : null;
        }
        return TreeOps::find($tree, $id);
    }

    /**
     * The nesting check insert() makes for one top-level node, without
     * inserting anything: el_bad_nesting when $child could not sit directly
     * under $parent (null = the document root) of $tree (02 §3.2).
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $child
     * @throws EngineError el_element_not_found, el_bad_nesting
     */
    public function checkChildOf(array $tree, ?string $parent, array $child): void
    {
        $parentNode = null;
        if ($parent !== null) {
            $parentNode = TreeOps::find($tree, $parent);
            if ($parentNode === null) {
                throw TreeOps::notFound($parent);
            }
        }
        $this->checkNesting($parentNode, $child);
    }

    /**
     * Id of $id's parent; null for a root node.
     *
     * @param list<array<string,mixed>> $tree
     * @throws EngineError el_element_not_found
     */
    public function parentOf(array $tree, string $id): ?string
    {
        $loc = TreeOps::locate($tree, $id);
        if ($loc === null) {
            throw TreeOps::notFound($id);
        }
        return $loc[0];
    }

    /**
     * A fresh 7-hex id not in $taken (01 §2).
     *
     * @param list<string> $taken
     */
    public function mintId(array $taken): string
    {
        return (new IdMinter($this->randomInt, $taken))->next();
    }

    /**
     * Every id at any depth, in document order.
     *
     * @param list<array<string,mixed>> $tree
     * @return list<string>
     */
    public function ids(array $tree): array
    {
        $ids = [];
        foreach (TreeOps::preorder(array_values($tree)) as $node) {
            $id = TreeOps::idOf($node);
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @param list<array<string,mixed>> $tree */
    public function count(array $tree): int
    {
        return count(TreeOps::preorder(array_values($tree)));
    }

    /**
     * Ids of nodes that are new or changed between $before and $after
     * (byte-identical nodes are not revalidated, 02 §3.4). A node counts as
     * changed when its own data (every key but `elements`) differs, keys,
     * order and types included; a node whose only change is below it, or its
     * position, is not changed. Document order of $after, no repeats.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return list<string>
     */
    public function changedIds(array $before, array $after): array
    {
        $old = [];
        foreach (TreeOps::preorder(array_values($before)) as $node) {
            $id = TreeOps::idOf($node);
            if ($id !== '' && !isset($old['i' . $id])) {
                $old['i' . $id] = self::own($node);
            }
        }
        $changed = [];
        foreach (TreeOps::preorder(array_values($after)) as $node) {
            $id = TreeOps::idOf($node);
            if ($id === '' || isset($changed['i' . $id])) {
                continue;
            }
            if (!isset($old['i' . $id]) || $old['i' . $id] !== self::own($node)) {
                $changed['i' . $id] = $id;
            }
        }
        return array_values($changed);
    }

    /**
     * A parent type's allowed_child_types from Elementor's elements manager,
     * as Document_Mutator::check_child_type_allowed reads it (Elementor 4.3.5
     * document-mutator.php:457-464); null when Elementor cannot tell.
     *
     * @return list<string>|null
     */
    public static function allowedChildTypes(string $elType): ?array
    {
        if ($elType === '' || !class_exists('\\Elementor\\Plugin') || !isset(\Elementor\Plugin::$instance->elements_manager)) {
            return null;
        }
        // Elements_Manager::get_element_types( $element_name ), Elementor 4.3.5 includes/managers/elements.php:206.
        $element = \Elementor\Plugin::$instance->elements_manager->get_element_types($elType);
        if (!is_object($element) || !method_exists($element, 'get_config')) {
            return null;
        }
        $config = $element->get_config();
        $allowed = is_array($config) ? ($config['allowed_child_types'] ?? null) : null;
        return is_array($allowed) ? array_values(array_filter($allowed, 'is_string')) : null;
    }

    /**
     * Where a placement points, before any index: the sibling's parent, the
     * given parent, or $default (null = root).
     *
     * @param list<array<string,mixed>> $tree
     * @throws EngineError el_element_not_found, el_invalid_input
     */
    private function destination(array $tree, Placement $at, ?string $default): ?string
    {
        if ($at->bySibling()) {
            $sibling = (string) ($at->before ?? $at->after);
            $loc = TreeOps::locate($tree, $sibling);
            if ($loc === null) {
                throw TreeOps::notFound($sibling);
            }
            if ($at->parentGiven && $at->parent !== $loc[0]) {
                throw EngineError::invalidInput('the before/after element is not a child of parent', [
                    'sibling' => $sibling,
                    'parent' => $at->parent,
                ]);
            }
            return $loc[0];
        }
        $parent = $at->parentGiven ? $at->parent : $default;
        if ($parent !== null && TreeOps::find($tree, $parent) === null) {
            throw TreeOps::notFound($parent);
        }
        return $parent;
    }

    /**
     * [parent id or null, index] of a placement on $tree.
     *
     * @param list<array<string,mixed>> $tree
     * @return array{0:?string,1:int}
     * @throws EngineError el_element_not_found, el_invalid_input
     */
    private function resolve(array $tree, Placement $at, ?string $default): array
    {
        $parent = $this->destination($tree, $at, $default);
        $children = TreeOps::children($tree, $parent);
        if ($at->bySibling()) {
            $sibling = (string) ($at->before ?? $at->after);
            foreach ($children as $i => $child) {
                if (TreeOps::idOf($child) === $sibling) {
                    return [$parent, $at->before !== null ? $i : $i + 1];
                }
            }
            throw TreeOps::notFound($sibling);
        }
        return [$parent, self::position($at->position, count($children))];
    }

    /**
     * Index for a position among $count children: "last" (default) or past
     * the end appends, "first" is 0 (03 §2).
     *
     * @throws EngineError el_invalid_input
     */
    private static function position(int|string|null $position, int $count): int
    {
        if ($position === null || $position === 'last') {
            return $count;
        }
        if ($position === 'first') {
            return 0;
        }
        if (is_int($position) && $position >= 0) {
            return min($position, $count);
        }
        throw EngineError::invalidInput('position must be an index >= 0, "first" or "last"', ['position' => $position]);
    }

    /**
     * A new node from input: shape checks, supplied or minted id (pre-order),
     * ref mapped and stripped, at every depth.
     *
     * @param array<string,string> $refs
     * @return array<string,mixed>
     * @throws EngineError el_bad_node, el_duplicate_id, el_invalid_input
     */
    private function prepareNew(mixed $node, string $path, IdMinter $minter, array &$refs): array
    {
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            throw self::badNode($path, 'a node must be an object');
        }
        $name = isset($node['ref']) && is_string($node['ref']) && $node['ref'] !== '' ? $node['ref'] : $path;
        $elType = $node['elType'] ?? null;
        if (!is_string($elType) || $elType === '') {
            throw self::badNode($name, 'elType is missing');
        }
        if (array_key_exists('widgetType', $node) && (!is_string($node['widgetType']) || $node['widgetType'] === '')) {
            throw self::badNode($name, 'widgetType must be a non-empty string');
        }
        if ($elType === 'widget' && !isset($node['widgetType'])) {
            throw self::badNode($name, 'a widget needs widgetType');
        }
        if (array_key_exists('settings', $node) && !is_array($node['settings'])) {
            throw self::badNode($name, 'settings must be an object');
        }
        if (array_key_exists('elements', $node) && (!is_array($node['elements']) || !array_is_list($node['elements']))) {
            throw self::badNode($name, 'elements must be an array');
        }

        $ref = null;
        if (array_key_exists('ref', $node)) {
            $ref = $node['ref'];
            if (!is_string($ref) || $ref === '' || strlen($ref) > self::REF_MAX) {
                throw self::badNode($path, 'ref must be a string of 1 to ' . self::REF_MAX . ' characters');
            }
            if (isset($refs[$ref])) {
                throw EngineError::invalidInput('ref "' . $ref . '" is used twice', ['ref' => $ref]);
            }
            unset($node['ref']);
        }

        if (array_key_exists('id', $node)) {
            $id = $node['id'];
            if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
                throw self::badNode($name, 'id must match ^[A-Za-z0-9_-]{1,64}$');
            }
            if ($minter->isReserved($id)) {
                throw EngineError::make('el_duplicate_id', ['id' => $id]);
            }
            $minter->reserve($id);
        } else {
            $id = $minter->next();
            $node = ['id' => $id] + $node;
        }
        if ($ref !== null) {
            $refs[$ref] = $id;
        }

        if (isset($node['elements'])) {
            foreach ($node['elements'] as $k => $child) {
                $node['elements'][$k] = $this->prepareNew($child, $path . '.elements[' . $k . ']', $minter, $refs);
            }
        }
        return $node;
    }

    /**
     * Fresh ids at every depth of a copy, in pre-order; `ref` stripped.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function remint(array $node, IdMinter $minter): array
    {
        unset($node['ref']);
        if (array_key_exists('id', $node)) {
            $node['id'] = $minter->next();
        } else {
            $node = ['id' => $minter->next()] + $node;
        }
        if (isset($node['elements']) && is_array($node['elements'])) {
            foreach ($node['elements'] as $k => $child) {
                if (is_array($child)) {
                    $node['elements'][$k] = self::remint($child, $minter);
                }
            }
        }
        return $node;
    }

    /**
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     */
    private function checkNesting(?array $parent, array $child): void
    {
        if ($this->nestingCheck !== null) {
            ($this->nestingCheck)($parent, $child);
            return;
        }
        $this->nesting->check($parent, $child);
    }

    /**
     * Top-down nesting of a new subtree.
     *
     * @param array<string,mixed> $node
     */
    private function checkSubtree(array $node): void
    {
        foreach (TreeOps::kidsOf($node) as $child) {
            $this->checkNesting($node, $child);
            $this->checkSubtree($child);
        }
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    private function backendInsert(array $tree, ?string $parent, int $index, array $node): array
    {
        // A real element may be called "document"; Document_Mutator would read it as the root (Elementor 4.3.5 document-mutator.php:96), so the port inserts.
        if ($this->backend() === self::BACKEND_MUTATOR && $parent !== self::MUTATOR_ROOT) {
            // Document_Mutator::insert_at( $tree, $parent_id, $index, $element ), Elementor 4.3.5 document-mutator.php:91.
            return $this->unwrap($this->mutator()->insert_at($tree, $parent ?? self::MUTATOR_ROOT, $index, $node), $parent ?? '', TreeOps::typeName($parent === null ? null : TreeOps::find($tree, $parent)), $node);
        }
        return $this->ported()->insertAt($tree, $parent, $index, $node);
    }

    /**
     * A Document_Mutator result: the tree, or its WP_Error as an engine error
     * (elementor_not_found => el_element_not_found, elementor_invalid_parent
     * => el_bad_nesting; Elementor 4.3.5 document-mutator.php:113-117,
     * :374-378, :442-450, :473-477).
     *
     * @param array<string,mixed>|null $child
     * @return list<array<string,mixed>>
     */
    private function unwrap(mixed $result, string $notFoundId, ?string $parentName = null, ?array $child = null): array
    {
        if (is_array($result)) {
            return array_values($result);
        }
        if (class_exists('\\WP_Error') && $result instanceof \WP_Error) {
            $code = (string) $result->get_error_code();
            if ($code === 'elementor_not_found') {
                throw TreeOps::notFound($notFoundId);
            }
            if ($code === 'elementor_invalid_parent') {
                throw EngineError::make('el_bad_nesting', [
                    'child' => TreeOps::typeName($child ?? []),
                    'parent' => $parentName ?? TreeOps::ROOT_NAME,
                    'elementor_message' => $result->get_error_message(),
                ]);
            }
            throw EngineError::make(ErrorCodes::EL_INTERNAL, ['elementor_code' => $code, 'elementor_message' => $result->get_error_message()]);
        }
        throw EngineError::make(ErrorCodes::EL_INTERNAL, ['reason' => 'Document_Mutator returned no tree']);
    }

    private function mutator(): object
    {
        if ($this->mutator === null) {
            $class = self::MUTATOR_CLASS;
            // Document_Mutator::instance(), Elementor 4.3.5 core/utils/document/document-mutator.php:30.
            $this->mutator = $class::instance();
        }
        return $this->mutator;
    }

    private function ported(): TreeOps
    {
        if ($this->ported === null) {
            $this->ported = new TreeOps(self::allowedChildTypes(...));
        }
        return $this->ported;
    }

    /**
     * A node's own data: every key but its children.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function own(array $node): array
    {
        unset($node['elements']);
        return $node;
    }

    private static function badNode(string $refOrIndex, string $reason): EngineError
    {
        return EngineError::make('el_bad_node', ['ref_or_index' => $refOrIndex, 'reason' => $reason]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
