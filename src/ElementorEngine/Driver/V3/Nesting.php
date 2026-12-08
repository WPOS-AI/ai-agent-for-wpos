<?php
/**
 * Nesting rules (02 §3.1-3.2): Elementor's check_document_root_child_allowed
 * and check_child_type_allowed (allowed_child_types), plus the parent's
 * protected _get_default_child_type( $child ) must return a type (called
 * through a ReflectionMethod shim covered by the contract test, 08 §3), and
 * a widget has no children. Failure is el_bad_nesting.
 *
 * The decision is split in two so it can be tested without WordPress:
 *
 *  - facts: what Elementor says about a parent/child pair (is the child type
 *    registered, the parent's allowed_child_types, the name of the type its
 *    _get_default_child_type( $child ) returns, whether the parent is a nesting
 *    widget). Read live from Elementor when it is loaded; otherwise emulated
 *    from the 4.3.5 source by staticFacts().
 *  - decide(): the rule over those facts, mirroring Elementor 4.3.5:
 *      root   no widget (Document_Mutator::check_document_root_child_allowed), no
 *             column (07 hint; the editor's root sortable takes sections), only
 *             registered element types (editor Document.isValidChild)
 *      widget only a nesting widget (Widget_Nested_Base) holds children, and only
 *             containers (editor NestedModelBase.isValidChild)
 *      any    the parent's allowed_child_types, when not empty (mutator)
 *      any    _get_default_child_type( $child ) returns the child's own type: a
 *             section returns "column" for every child, so a section only takes
 *             columns; a column returns false for a column or a V4 element
 *      column an inner column takes no section (one level of inner sections)
 *      other  container and V4 elements take no section or column (editor
 *             Container / AtomicElementBaseModel.isValidChild)
 *
 * The oracle fixture tests/fixtures/elementor-engine/nesting-oracle.json holds
 * the facts recorded from Elementor 4.3.5 (tests/Api/Elementor/NestingOracleTest)
 * and the expected verdict of every pair (08 §2).
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Nesting
{
    /** Label of the document root in errors (07 el_bad_nesting). */
    public const ROOT_LABEL = 'document';

    /**
     * Element types (not widgets) Elementor 4.3.5 registers with the Atomic
     * Editor on, and their allowed_child_types (the config key read by
     * Document_Mutator::check_child_type_allowed, E4.3.5
     * core/utils/document/document-mutator.php:456-480). Used only when
     * Elementor is not loaded.
     *
     * E4.3.5 includes/managers/elements.php init_elements; allowed lists from
     * modules/atomic-widgets/elements/atomic-tabs/atomic-tabs-menu/atomic-tabs-menu.php:108-110,
     * atomic-tabs/atomic-tabs-content-area/atomic-tabs-content-area.php:103-105,
     * atomic-accordion/atomic-accordion.php:174, atomic-accordion/atomic-accordion-item/atomic-accordion-item.php:107,
     * atomic-accordion/atomic-accordion-item-header/atomic-accordion-item-header.php:122,
     * atomic-background-video/atomic-background-video.php:286,
     * atomic-background-video/atomic-background-video-controls/atomic-background-video-controls.php:137.
     *
     * @var array<string,list<string>>
     */
    public const STATIC_ELEMENT_TYPES = [
        'section' => [],
        'column' => [],
        'container' => [],
        'e-div-block' => [],
        'e-flexbox' => [],
        'e-grid' => [],
        'e-tabs' => [],
        'e-tabs-menu' => ['e-tab', 'container'],
        'e-tab' => [],
        'e-tabs-content-area' => ['e-tab-content', 'container'],
        'e-tab-content' => [],
        'e-accordion' => ['e-accordion-item'],
        'e-accordion-item' => ['e-accordion-item-header', 'e-accordion-item-content'],
        'e-accordion-item-header' => ['e-accordion-item-title', 'e-accordion-item-icon'],
        'e-accordion-item-title' => [],
        'e-accordion-item-icon' => [],
        'e-accordion-item-content' => [],
        'e-background-video' => ['e-background-video-content', 'e-background-video-controls'],
        'e-background-video-content' => [],
        'e-background-video-controls' => ['e-background-video-play', 'e-background-video-pause'],
        'e-background-video-play' => [],
        'e-background-video-pause' => [],
        'e-form' => [],
        'e-form-success-message' => [],
        'e-form-error-message' => [],
    ];

    /**
     * Widgets that extend Widget_Nested_Base (they hold containers). Used only
     * when Elementor is not loaded. E4.3.5 modules/nested-tabs/widgets/nested-tabs.php:30,
     * modules/nested-accordion/widgets/nested-accordion.php:39; Pro 4.3.2
     * modules/mega-menu/widgets/mega-menu.php:32, modules/nested-carousel/widgets/nested-carousel.php:24,
     * modules/off-canvas/widgets/off-canvas.php:21.
     */
    public const STATIC_NESTED_WIDGETS = ['nested-tabs', 'nested-accordion', 'mega-menu', 'nested-carousel', 'off-canvas'];

    /** @var (\Closure(?array<string,mixed>, array<string,mixed>): array<string,mixed>)|null */
    private ?\Closure $facts;

    /**
     * @param (callable(?array<string,mixed>, array<string,mixed>): array<string,mixed>)|null $facts
     *        facts provider (shape in decide()); null = live Elementor when
     *        loaded, else staticFacts()
     */
    public function __construct(?callable $facts = null)
    {
        $this->facts = $facts !== null ? \Closure::fromCallable($facts) : null;
    }

    /**
     * @param array<string,mixed>|null $parent null = document root
     * @param array<string,mixed> $child
     * @throws EngineError el_bad_nesting
     *
     * @see spec/elementor-engine/02-drivers.md §3.2
     */
    public function check(?array $parent, array $child): void
    {
        if ($this->allowed($parent, $child)) {
            return;
        }
        $data = ['child' => self::label($child), 'parent' => $parent === null ? self::ROOT_LABEL : self::label($parent)];
        if (isset($child['id']) && is_string($child['id']) && $child['id'] !== '') {
            $data['child_id'] = $child['id'];
        }
        if ($parent !== null && isset($parent['id']) && is_string($parent['id']) && $parent['id'] !== '') {
            $data['parent_id'] = $parent['id'];
        }
        throw new EngineError(ErrorCodes::EL_BAD_NESTING, $data);
    }

    /**
     * Whether $child may sit in $parent, without throwing (the nesting oracle
     * of 08 §2 is tested against this).
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     */
    public function allowed(?array $parent, array $child): bool
    {
        return self::decide($parent, $child, $this->factsFor($parent, $child));
    }

    /**
     * Check a whole subtree, top-down. Inner sections and columns are judged
     * by position (a section in a column is inner; the columns of an inner
     * section are inner), not by their stored isInner flags; $parent itself
     * keeps its flag.
     *
     * @param array<string,mixed>|null $parent
     * @param list<array<string,mixed>> $children
     * @throws EngineError el_bad_nesting
     */
    public function checkTree(?array $parent, array $children): void
    {
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue; // malformed nodes are el_bad_node, reported by the writer
            }
            $this->check($parent, $child);
            $kids = $child['elements'] ?? [];
            if (!is_array($kids) || $kids === []) {
                continue;
            }
            $self = $child;
            $inner = self::innerByPosition($parent, $child);
            if ($inner !== null) {
                $self['isInner'] = $inner;
            }
            unset($self['elements']);
            $this->checkTree($self, array_values($kids));
        }
    }

    /**
     * The nesting rule over Elementor's facts about one pair (pure).
     *
     * $facts: child_registered (bool), parent_registered (bool), parent_nested
     * (bool: parent is a Widget_Nested_Base), allowed_child_types (list of
     * types; empty = any), default_child_type (?string: get_name() of what the
     * parent's _get_default_child_type( $child ) returns, null when falsy).
     * For the root only child_registered is read.
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     * @param array<string,mixed> $facts
     */
    public static function decide(?array $parent, array $child, array $facts): bool
    {
        if (empty($facts['child_registered'])) {
            return false;
        }
        $childEl = self::elType($child);
        $childType = self::typeKey($child);

        if ($parent === null) {
            // E4.3.5 core/utils/document/document-mutator.php:437-451 (no widget at the root);
            // editor Document.isValidChild (assets/js/editor.js, 4.3.5) takes registered element types only.
            return $childEl !== 'widget' && $childEl !== 'column';
        }
        if (empty($facts['parent_registered'])) {
            return false;
        }

        $parentEl = self::elType($parent);
        $default = isset($facts['default_child_type']) && is_string($facts['default_child_type']) && $facts['default_child_type'] !== ''
            ? $facts['default_child_type'] : null;

        if ($parentEl === 'widget') {
            // E4.3.5 document-mutator.php:375-380 refuses children of a widget; nesting widgets
            // (modules/nested-elements/base/widget-nested-base.php:75-77) take containers
            // (editor NestedModelBase.isValidChild, assets/js/nested-elements.js 4.3.5).
            return !empty($facts['parent_nested']) && $childEl === 'container' && $default === 'container';
        }

        // E4.3.5 document-mutator.php:456-480: allowed_child_types, when not empty.
        $allowed = is_array($facts['allowed_child_types'] ?? null) ? $facts['allowed_child_types'] : [];
        if ($allowed !== [] && !in_array($childType, $allowed, true)) {
            return false;
        }

        // 02 §3.2: _get_default_child_type( $child ) must return a type, and it must be the
        // child's own: E4.3.5 includes/elements/section.php:1592-1594 answers "column" for any child.
        if ($default === null || $default !== $childType) {
            return false;
        }

        if ($parentEl === 'section') {
            return true;
        }
        if ($parentEl === 'column') {
            // One level of inner sections: editor Column.isValidChild (assets/js/editor.js 4.3.5) and
            // the panel offer no inner section inside an inner column.
            return !($childEl === 'section' && !empty($parent['isInner']));
        }

        // Container and V4 elements: editor Container / AtomicElementBaseModel.isValidChild
        // (assets/js/editor.js, assets/js/atomic-widgets-editor.js 4.3.5) refuse sections and columns.
        return $childEl !== 'section' && $childEl !== 'column';
    }

    /**
     * Elementor's facts emulated from the 4.3.5 source, for use without
     * Elementor (pure). Any non-empty widgetType counts as registered.
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     * @return array{child_registered:bool,parent_registered:bool,parent_nested:bool,allowed_child_types:list<string>,default_child_type:?string}
     */
    public static function staticFacts(?array $parent, array $child): array
    {
        $types = self::STATIC_ELEMENT_TYPES;
        $childEl = self::elType($child);
        $childWidget = self::widgetType($child);
        $facts = [
            'child_registered' => $childEl === 'widget' ? $childWidget !== '' : isset($types[$childEl]),
            'parent_registered' => true,
            'parent_nested' => false,
            'allowed_child_types' => [],
            'default_child_type' => null,
        ];
        if ($parent === null) {
            return $facts;
        }

        $parentEl = self::elType($parent);
        $parentWidget = self::widgetType($parent);
        if ($parentEl === 'widget') {
            $facts['parent_registered'] = $parentWidget !== '';
            $facts['parent_nested'] = in_array($parentWidget, self::STATIC_NESTED_WIDGETS, true);
            if ($facts['parent_nested']) {
                // E4.3.5 modules/nested-elements/base/widget-nested-base.php:75-77
                $facts['default_child_type'] = isset($types[$childEl]) ? $childEl : null;
            } elseif ($facts['parent_registered']) {
                // E4.3.5 includes/base/widget-base.php:863-865
                $facts['default_child_type'] = 'section';
            }
            return $facts;
        }
        if (!isset($types[$parentEl])) {
            $facts['parent_registered'] = false;
            return $facts;
        }
        $facts['allowed_child_types'] = $types[$parentEl];

        switch ($parentEl) {
            case 'section':
                // E4.3.5 includes/elements/section.php:1592-1594
                $facts['default_child_type'] = 'column';
                break;
            case 'column':
                // E4.3.5 includes/elements/column.php:1072-1088
                if ($childEl === 'section' || $childEl === 'container') {
                    $facts['default_child_type'] = $childEl;
                } elseif ($childWidget !== '') {
                    $facts['default_child_type'] = $childWidget;
                }
                break;
            default:
                // Container and Atomic_Element_Base: E4.3.5 includes/elements/container.php:336-346,
                // modules/atomic-widgets/elements/base/atomic-element-base.php:245-255
                if (isset($types[$childEl])) {
                    $facts['default_child_type'] = $childEl;
                } elseif ($childWidget !== '') {
                    $facts['default_child_type'] = $childWidget;
                }
        }
        return $facts;
    }

    /**
     * The name a node goes by in errors and in allowed_child_types: the
     * widgetType of a widget, else the elType (pure).
     *
     * @param array<string,mixed> $node
     */
    public static function label(array $node): string
    {
        $type = self::typeKey($node);
        return $type !== '' ? $type : 'unknown';
    }

    /**
     * Whether a child is inner by its position under $parent, for sections and
     * columns; null for other types (pure).
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     */
    public static function innerByPosition(?array $parent, array $child): ?bool
    {
        $childEl = self::elType($child);
        $parentEl = $parent === null ? '' : self::elType($parent);
        if ($childEl === 'section') {
            return $parentEl === 'column';
        }
        if ($childEl === 'column') {
            return $parentEl === 'section' && !empty($parent['isInner']);
        }
        return null;
    }

    /**
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     * @return array<string,mixed>
     */
    private function factsFor(?array $parent, array $child): array
    {
        if ($this->facts !== null) {
            return ($this->facts)($parent, $child);
        }
        if (self::elementorLoaded()) {
            return self::liveFacts($parent, $child);
        }
        return self::staticFacts($parent, $child);
    }

    private static function elementorLoaded(): bool
    {
        // E4.3.5 includes/plugin.php: Plugin::$instance holds elements_manager / widgets_manager.
        return class_exists('\Elementor\Plugin', false)
            && isset(\Elementor\Plugin::$instance)
            && isset(\Elementor\Plugin::$instance->elements_manager, \Elementor\Plugin::$instance->widgets_manager);
    }

    /**
     * Facts read from the running Elementor.
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     * @return array{child_registered:bool,parent_registered:bool,parent_nested:bool,allowed_child_types:list<string>,default_child_type:?string}
     */
    private static function liveFacts(?array $parent, array $child): array
    {
        $facts = [
            'child_registered' => self::instance(self::elType($child), self::widgetType($child)) !== null,
            'parent_registered' => true,
            'parent_nested' => false,
            'allowed_child_types' => [],
            'default_child_type' => null,
        ];
        if ($parent === null) {
            return $facts;
        }

        $instance = self::instance(self::elType($parent), self::widgetType($parent));
        if ($instance === null) {
            $facts['parent_registered'] = false;
            return $facts;
        }
        // E4.3.5 modules/nested-elements/base/widget-nested-base.php:14 (abstract class Widget_Nested_Base)
        $facts['parent_nested'] = class_exists('\Elementor\Modules\NestedElements\Base\Widget_Nested_Base', false)
            && $instance instanceof \Elementor\Modules\NestedElements\Base\Widget_Nested_Base;

        if (self::elType($parent) !== 'widget') {
            // E4.3.5 core/utils/document/document-mutator.php:457-464 reads get_config()['allowed_child_types']
            // of element types only; widget configs are not consulted (and are expensive to build).
            $config = method_exists($instance, 'get_config') ? $instance->get_config() : [];
            $allowed = is_array($config) && is_array($config['allowed_child_types'] ?? null) ? $config['allowed_child_types'] : [];
            $facts['allowed_child_types'] = array_values(array_filter($allowed, 'is_string'));
        }

        // column.php:1073 reads $element_data['elType'] unguarded: always pass the key.
        $facts['default_child_type'] = self::defaultChildType($instance, $child + ['elType' => '']);
        return $facts;
    }

    /**
     * The registered type instance of a node, or null.
     */
    private static function instance(string $elType, string $widgetType): ?object
    {
        if ($elType === '') {
            return null;
        }
        $plugin = \Elementor\Plugin::$instance;
        if ($elType === 'widget') {
            // E4.3.5 includes/managers/widgets.php:355-365 (null when unregistered)
            $found = $widgetType !== '' ? $plugin->widgets_manager->get_widget_types($widgetType) : null;
        } else {
            // E4.3.5 includes/managers/elements.php:206-216 (null when unregistered)
            $found = $plugin->elements_manager->get_element_types($elType);
        }
        return is_object($found) ? $found : null;
    }

    /**
     * get_name() of what the parent's protected _get_default_child_type( $child )
     * returns, after Elementor's elementor/element/get_child_type filter, or
     * null when falsy (the ReflectionMethod shim of 02 §3.2; the contract test
     * of 08 §3 covers that the method still exists with this signature).
     *
     * @param array<string,mixed> $child
     */
    private static function defaultChildType(object $instance, array $child): ?string
    {
        try {
            // E4.3.5 includes/base/element-base.php:218 (abstract protected _get_default_child_type( array $element_data ))
            $method = new \ReflectionMethod($instance, '_get_default_child_type');
            $type = $method->invoke($instance, $child);
            if (!$type) {
                return null;
            }
            // E4.3.5 includes/base/element-base.php:1546-1568 (get_child_type applies this filter)
            if (function_exists('apply_filters')) {
                $type = apply_filters('elementor/element/get_child_type', $type, $child, $instance);
            }
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_object($type) || !method_exists($type, 'get_name')) {
            return null;
        }
        $name = $type->get_name();
        return is_string($name) && $name !== '' ? $name : null;
    }

    /** @param array<string,mixed> $node */
    private static function elType(array $node): string
    {
        return isset($node['elType']) && is_string($node['elType']) ? $node['elType'] : '';
    }

    /** @param array<string,mixed> $node */
    private static function widgetType(array $node): string
    {
        return isset($node['widgetType']) && is_string($node['widgetType']) ? $node['widgetType'] : '';
    }

    /** @param array<string,mixed> $node */
    private static function typeKey(array $node): string
    {
        $el = self::elType($node);
        return $el === 'widget' ? self::widgetType($node) : $el;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
