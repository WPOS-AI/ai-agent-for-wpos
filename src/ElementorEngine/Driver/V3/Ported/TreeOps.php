<?php
/**
 * Tree primitives on native element arrays for Elementor without
 * Document_Mutator (02 §3.1 "older Elementor"): the port of V3 Abilities
 * src/Tree/Batch.php (locate, search, children, set_children, preorder,
 * contains, move "index after removing the element", delete), reduced to the
 * associative arrays the engine uses and without the strict-mode rules of the
 * original (SC-12, nested items, atomic immovability, truncated write-back).
 *
 * The results match Elementor's Core\Utils\Document\Document_Mutator
 * (Elementor 4.3.5 core/utils/document/document-mutator.php) byte for byte:
 * same splice semantics (index past the end appends, :355-365), same
 * "elements" key added to a parent that had none (:386), same
 * array_merge for settings (:489), and the same two structure checks
 * reimplemented (02 §3.1): a widget may not sit at the document root
 * (check_document_root_child_allowed, :437-451) nor hold children
 * (:373-379), and a parent's allowed_child_types (check_child_type_allowed,
 * :456-481) when Elementor can tell them.
 *
 * Pure: no WordPress, no Elementor. Parent ids are strings, null = the root.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Ported
 */

namespace WPOS\ElementorEngine\Driver\V3\Ported;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class TreeOps
{
    /** Name of the document root in errors. */
    public const ROOT_NAME = 'document';

    /** @var (callable(string):?array<int,string>)|null elType => allowed_child_types, null/[] = any */
    private $allowedChildTypes;

    /** @param (callable(string):?array<int,string>)|null $allowedChildTypes */
    public function __construct(?callable $allowedChildTypes = null)
    {
        $this->allowedChildTypes = $allowedChildTypes;
    }

    /**
     * First node with $id in pre-order, or null.
     *
     * @param list<array<string,mixed>> $tree
     * @return array<string,mixed>|null
     */
    public static function find(array $tree, string $id): ?array
    {
        $at = self::locate($tree, $id);
        return $at === null ? null : $at[2];
    }

    /**
     * [parent id or null for the root, index among its children, node] of the
     * first node with $id in pre-order (Batch::locate/search), or null.
     *
     * @param list<array<string,mixed>> $tree
     * @return array{0:?string,1:int,2:array<string,mixed>}|null
     */
    public static function locate(array $tree, string $id, ?string $parent = null): ?array
    {
        foreach (array_values($tree) as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (self::idOf($node) === $id) {
                return [$parent, $i, $node];
            }
            $kids = self::kidsOf($node);
            if ($kids !== []) {
                $found = self::locate($kids, $id, self::idOf($node));
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Children of a parent (null: the root).
     *
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found
     */
    public static function children(array $tree, ?string $parent): array
    {
        if ($parent === null) {
            return array_values($tree);
        }
        $node = self::find($tree, $parent);
        if ($node === null) {
            throw self::notFound($parent);
        }
        return self::kidsOf($node);
    }

    /**
     * Whether $needle sits anywhere below $node (Batch::contains).
     *
     * @param array<string,mixed> $node
     */
    public static function contains(array $node, string $needle): bool
    {
        foreach (self::kidsOf($node) as $kid) {
            if (self::idOf($kid) === $needle || self::contains($kid, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Nodes of a list and their descendants, in pre-order (Batch::preorder).
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function preorder(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $out[] = $node;
            foreach (self::preorder(self::kidsOf($node)) as $below) {
                $out[] = $below;
            }
        }
        return $out;
    }

    /**
     * Insert one node (ids already set) under $parent at $index (null or past
     * the end appends), with the mutator's two structure checks.
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found, el_bad_nesting
     */
    public function insertAt(array $tree, ?string $parent, ?int $index, array $node): array
    {
        if ($parent === null) {
            if (($node['elType'] ?? '') === 'widget') {
                throw self::badNesting(null, $node);
            }
            return self::splice(array_values($tree), $index, $node);
        }
        $result = $this->insertInto(array_values($tree), $parent, $index, $node);
        if ($result === null) {
            throw self::notFound($parent);
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found
     */
    public static function remove(array $tree, string $id): array
    {
        $result = self::removeFrom(array_values($tree), $id);
        if ($result === null) {
            throw self::notFound($id);
        }
        return $result;
    }

    /**
     * Remove then insert: $index counts the new parent's children after the
     * node left (Batch::move, and Document_Mutator::move :143-161).
     *
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found, el_bad_nesting
     */
    public function move(array $tree, string $id, ?string $parent, ?int $index): array
    {
        $node = self::find($tree, $id);
        if ($node === null) {
            throw self::notFound($id);
        }
        return $this->insertAt(self::remove($tree, $id), $parent, $index, $node);
    }

    /**
     * Replace a node's settings object.
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $settings
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found
     */
    public static function withSettings(array $tree, string $id, array $settings): array
    {
        $result = self::mapNode(array_values($tree), $id, static function (array $node) use ($settings): array {
            $node['settings'] = $settings;
            return $node;
        });
        if ($result === null) {
            throw self::notFound($id);
        }
        return $result;
    }

    /**
     * Merge settings as Document_Mutator::patch_settings does (array_merge, :489).
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $partial
     * @return list<array<string,mixed>>
     * @throws EngineError el_element_not_found
     */
    public static function patchSettings(array $tree, string $id, array $partial): array
    {
        $result = self::mapNode(array_values($tree), $id, static function (array $node) use ($partial): array {
            $node['settings'] = array_merge(is_array($node['settings'] ?? null) ? $node['settings'] : [], $partial);
            return $node;
        });
        if ($result === null) {
            throw self::notFound($id);
        }
        return $result;
    }

    /** @param array<string,mixed> $node */
    public static function idOf(array $node): string
    {
        $id = $node['id'] ?? '';
        return is_string($id) || is_int($id) ? (string) $id : '';
    }

    /**
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    public static function kidsOf(array $node): array
    {
        $kids = $node['elements'] ?? [];
        if (!is_array($kids)) {
            return [];
        }
        return array_values(array_filter($kids, 'is_array'));
    }

    /**
     * The name Elementor shows for a node: its widgetType, else its elType
     * (Document_Mutator::check_child_type_allowed :470).
     *
     * @param array<string,mixed>|null $node null = the document root
     */
    public static function typeName(?array $node): string
    {
        if ($node === null) {
            return self::ROOT_NAME;
        }
        foreach (['widgetType', 'elType'] as $key) {
            if (isset($node[$key]) && is_string($node[$key]) && $node[$key] !== '') {
                return $node[$key];
            }
        }
        return '';
    }

    public static function notFound(string $id): EngineError
    {
        return EngineError::make(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $id]);
    }

    /**
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     */
    public static function badNesting(?array $parent, array $child): EngineError
    {
        return EngineError::make('el_bad_nesting', [
            'child' => self::typeName($child),
            'parent' => self::typeName($parent),
        ]);
    }

    /**
     * Document_Mutator::splice_into (:355-365).
     *
     * @param list<array<string,mixed>> $children
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    private static function splice(array $children, ?int $index, array $node): array
    {
        if ($index === null || $index >= count($children)) {
            $children[] = $node;
            return $children;
        }
        array_splice($children, max(0, $index), 0, [$node]);
        return $children;
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>|null null when $parent is not in $tree
     */
    private function insertInto(array $tree, string $parent, ?int $index, array $node): ?array
    {
        foreach ($tree as $i => $current) {
            if (!is_array($current)) {
                continue;
            }
            if (self::idOf($current) === $parent) {
                if (($current['elType'] ?? null) === 'widget') {
                    throw self::badNesting($current, $node);
                }
                $this->checkAllowedChild($current, $node);
                $current['elements'] = self::splice(is_array($current['elements'] ?? null) ? array_values($current['elements']) : [], $index, $node);
                $tree[$i] = $current;
                return $tree;
            }
            if (!empty($current['elements']) && is_array($current['elements'])) {
                $result = $this->insertInto(array_values($current['elements']), $parent, $index, $node);
                if ($result !== null) {
                    $current['elements'] = $result;
                    $tree[$i] = $current;
                    return $tree;
                }
            }
        }
        return null;
    }

    /**
     * check_child_type_allowed (:456-481): the parent's allowed_child_types,
     * when known and not empty, must list the child's widgetType or elType.
     *
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    private function checkAllowedChild(array $parent, array $child): void
    {
        if ($this->allowedChildTypes === null) {
            return;
        }
        $allowed = call_user_func($this->allowedChildTypes, (string) ($parent['elType'] ?? ''));
        if (!is_array($allowed) || $allowed === []) {
            return;
        }
        if (!in_array(self::typeName($child), $allowed, true)) {
            throw self::badNesting($parent, $child);
        }
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>|null
     */
    private static function removeFrom(array $tree, string $id): ?array
    {
        foreach ($tree as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (self::idOf($node) === $id) {
                array_splice($tree, $i, 1);
                return $tree;
            }
            if (!empty($node['elements']) && is_array($node['elements'])) {
                $result = self::removeFrom(array_values($node['elements']), $id);
                if ($result !== null) {
                    $node['elements'] = $result;
                    $tree[$i] = $node;
                    return $tree;
                }
            }
        }
        return null;
    }

    /**
     * Apply $fn to the first node with $id in pre-order.
     *
     * @param list<array<string,mixed>> $tree
     * @param callable(array<string,mixed>):array<string,mixed> $fn
     * @return list<array<string,mixed>>|null
     */
    private static function mapNode(array $tree, string $id, callable $fn): ?array
    {
        foreach ($tree as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (self::idOf($node) === $id) {
                $tree[$i] = $fn($node);
                return $tree;
            }
            if (!empty($node['elements']) && is_array($node['elements'])) {
                $result = self::mapNode(array_values($node['elements']), $id, $fn);
                if ($result !== null) {
                    $node['elements'] = $result;
                    $tree[$i] = $node;
                    return $tree;
                }
            }
        }
        return null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
