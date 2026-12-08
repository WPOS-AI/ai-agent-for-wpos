<?php
/**
 * Node version classification (01 §3): 4 (atomic), 3 (classic) or
 * "unknown" (type not registered here), decided by asking Elementor
 * (Utils::is_atomic on the instance its elements manager builds).
 *
 * "unknown" is the per-node rule of 01 §3: an element for which
 * Elements_Manager::create_element_instance() returns null
 * (core/base/document.php get_elements_raw_data, Elementor 4.3.5). Save()
 * also picks child types by parent context (e.g. a section's children are
 * always built as columns), which this per-node check does not model; the
 * nesting rules (Driver\V3\Nesting) cover that.
 *
 * Elementor is reached through two closures so the walking and the class
 * rules are unit-testable without WordPress; the defaults ask Elementor.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

final class NodeVersions
{
    public const UNKNOWN = 'unknown';

    /** Atomic check helper (modules/atomic-widgets/utils/utils.php, Elementor 4.3.5). */
    private const ATOMIC_UTILS = '\Elementor\Modules\AtomicWidgets\Utils\Utils';

    /** @var \Closure(array<string,mixed>): ?object */
    private \Closure $instantiate;

    /** @var \Closure(object): bool */
    private \Closure $isAtomic;

    /** @var \Closure(string, ?string): bool */
    private \Closure $registered;

    /**
     * @param \Closure|null $instantiate fn(array $node): ?object — Elementor's element instance, or null when it cannot build one
     * @param \Closure|null $isAtomic fn(object $instance): bool
     * @param \Closure|null $registered fn(string $elType, ?string $widgetType): bool
     */
    public function __construct(?\Closure $instantiate = null, ?\Closure $isAtomic = null, ?\Closure $registered = null)
    {
        $this->instantiate = $instantiate ?? static fn (array $node): ?object => self::elementorInstance($node);
        $this->isAtomic = $isAtomic ?? static fn (object $instance): bool => self::elementorIsAtomic($instance);
        $this->registered = $registered ?? static fn (string $elType, ?string $widgetType): bool => self::elementorRegistered($elType, $widgetType);
    }

    /**
     * @param array<string,mixed> $node
     * @return int|string 3, 4 or "unknown"
     *
     * @see spec/elementor-engine/01-document-model.md §3
     */
    public function classify(array $node): int|string
    {
        if (!self::wellFormed($node)) {
            return self::UNKNOWN;
        }
        // Children are not needed to decide the class; Elementor builds them lazily anyway
        // (includes/base/element-base.php get_children, Elementor 4.3.5).
        $instance = ($this->instantiate)(['elements' => []] + $node);
        if ($instance === null) {
            return self::UNKNOWN;
        }

        return ($this->isAtomic)($instance) ? 4 : 3;
    }

    /**
     * Which versions a tree holds: [], [3], [4] or [3,4] (01 §1 `versions`).
     *
     * @param list<array<string,mixed>> $tree
     * @return list<int>
     */
    public function versions(array $tree): array
    {
        $seen = [];
        $this->walk($tree, function (array $node, $class) use (&$seen): void {
            if (is_int($class)) {
                $seen[$class] = true;
            }
        });
        $versions = array_keys($seen);
        sort($versions);

        return $versions;
    }

    /**
     * Ids of unknown nodes at any depth (01 §3: el_unknown_node / el_unknown_dropped).
     * Children of an unknown node are walked too, so every unknown node is
     * listed; a node without a string id is listed as "".
     *
     * @param list<array<string,mixed>> $tree
     * @return list<string>
     */
    public function unknownIds(array $tree): array
    {
        $ids = [];
        $this->walk($tree, function (array $node, $class) use (&$ids): void {
            if ($class === self::UNKNOWN) {
                $ids[] = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
            }
        });

        return $ids;
    }

    /** Whether elType/widgetType names a registered type at all (03 §4.1 el_unknown_type). */
    public function isRegistered(string $elType, ?string $widgetType): bool
    {
        if ($elType === '' || ($elType === 'widget' && ($widgetType === null || $widgetType === ''))) {
            return false;
        }

        return ($this->registered)($elType, $elType === 'widget' ? $widgetType : null);
    }

    // ------------------------------------------------------------------

    /**
     * A node Elementor can be asked about: a non-empty string elType, and a
     * non-empty string widgetType when elType is widget (with no widgetType,
     * Elements_Manager::get_element would return the whole widget list,
     * includes/managers/elements.php, Elementor 4.3.5).
     *
     * @param array<string,mixed> $node
     */
    public static function wellFormed(array $node): bool
    {
        $elType = $node['elType'] ?? null;
        if (!is_string($elType) || $elType === '') {
            return false;
        }
        if ($elType === 'widget') {
            $widgetType = $node['widgetType'] ?? null;
            return is_string($widgetType) && $widgetType !== '';
        }

        return true;
    }

    /**
     * Depth-first walk over every node, children included (also under
     * unknown nodes). $visit gets the node and its class.
     *
     * @param list<mixed> $nodes
     * @param callable(array<string,mixed>, int|string): void $visit
     */
    private function walk(array $nodes, callable $visit): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $visit($node, $this->classify($node));
            if (isset($node['elements']) && is_array($node['elements'])) {
                $this->walk($node['elements'], $visit);
            }
        }
    }

    /** @param array<string,mixed> $node */
    private static function elementorInstance(array $node): ?object
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->elements_manager)) {
            return null;
        }
        try {
            // Elements_Manager::create_element_instance(): null when the type is not registered or
            // its constructor throws (includes/managers/elements.php, Elementor 3.0-4.3.5).
            // Controls_Stack::init reads $data['id'] unguarded (includes/base/controls-stack.php:2495,
            // Elementor 4.3.5): give id-less nodes (01 §2 input nodes may omit id) a placeholder.
            if (!isset($node['id']) || !is_string($node['id'])) {
                $node['id'] = '';
            }
            $instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance($node);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($instance) ? $instance : null;
    }

    private static function elementorIsAtomic(object $instance): bool
    {
        // Utils::is_atomic: Atomic_Element_Base or Atomic_Widget_Base (modules/atomic-widgets/utils/utils.php,
        // Elementor 4.3.5). Without the atomic module nothing is atomic.
        if (!class_exists(self::ATOMIC_UTILS) || !method_exists(self::ATOMIC_UTILS, 'is_atomic')) {
            return false;
        }

        return (bool) call_user_func([self::ATOMIC_UTILS, 'is_atomic'], $instance);
    }

    private static function elementorRegistered(string $elType, ?string $widgetType): bool
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->elements_manager)) {
            return false;
        }
        // Elements_Manager::get_element(): the registered element or widget type, or null
        // (includes/managers/elements.php, Elementor 4.3.5; feature-detected), else the older
        // get_element_types / widgets_manager->get_widget_types.
        $manager = \Elementor\Plugin::$instance->elements_manager;
        if (method_exists($manager, 'get_element')) {
            return is_object($manager->get_element($elType, $widgetType));
        }
        if ($elType === 'widget') {
            return is_object(\Elementor\Plugin::$instance->widgets_manager->get_widget_types((string) $widgetType));
        }

        return is_object($manager->get_element_types($elType));
    }
}
