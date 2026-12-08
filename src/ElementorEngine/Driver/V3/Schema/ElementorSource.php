<?php
/**
 * Live Source: reads widgets, layout elements, control stacks and control
 * types from the running Elementor (port of V3 Abilities
 * src/Schema/ElementorSource.php). Feature-detected by class and method,
 * never by version.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class ElementorSource implements Source
{
    /** The V3 layout element types this driver serves besides widgets. */
    public const ELEMENTS = ['section', 'column', 'container'];

    /**
     * Atomic (V4) widget base (Elementor 4.3.5
     * modules/atomic-widgets/elements/base/atomic-widget-base.php:13); V4
     * types are served by the V4 driver.
     */
    private const ATOMIC_BASE = 'Elementor\Modules\AtomicWidgets\Elements\Base\Atomic_Widget_Base';

    /**
     * Holder of the common controls appended to every widget, not a placeable
     * widget: `common-base`, `common`, `common-optimized` (Elementor 4.3.5
     * includes/widgets/common-base.php:16, includes/managers/widgets.php:78-82).
     */
    private const COMMON_BASE = 'Elementor\Widget_Common_Base';

    /**
     * Elementor's placeholder for Pro widgets while Pro is inactive (Elementor
     * 4.3.5 modules/promotions/widgets/pro-widget-promotion.php:11): it
     * renders nothing, so it is not offered.
     */
    private const PRO_PROMOTION = 'Elementor\Modules\Promotions\Widgets\Pro_Widget_Promotion';

    /** Base of the widgets WPOS registers from its own definitions (src/Widget/WidgetBase.php). */
    private const WPOS_WIDGET = 'WPOS\Widget\WidgetBase';

    /** Performance switch that merges the style stack (Elementor 4.3.5 core/frontend/performance.php:6). */
    private const PERFORMANCE = 'Elementor\Core\Frontend\Performance';

    public function available(): bool
    {
        return self::plugin() !== null;
    }

    /**
     * Widgets_Manager::get_widget_types() (Elementor 4.3.5
     * includes/managers/widgets.php:355), V4, common and promotion widgets
     * left out.
     */
    public function widgetNames(): array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            return [];
        }
        $types = $plugin->widgets_manager->get_widget_types();
        $names = [];
        foreach (is_array($types) ? $types : [] as $name => $widget) {
            $name = (string) $name;
            if (str_starts_with($name, 'e-') || !is_object($widget)
                || self::isA($widget, self::ATOMIC_BASE) || self::isA($widget, self::COMMON_BASE) || self::isA($widget, self::PRO_PROMOTION)) {
                continue;
            }
            $names[] = $name;
        }
        return $names;
    }

    /**
     * Elements_Manager::get_element_types($name), null when unregistered
     * (Elementor 4.3.5 includes/managers/elements.php:206-216); `container`
     * is registered only while its experiment is active.
     */
    public function elementTypes(): array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            return [];
        }
        $out = [];
        foreach (self::ELEMENTS as $type) {
            if (is_object($plugin->elements_manager->get_element_types($type))) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /**
     * Element_Base::get_title(), Widget_Base::get_categories() /
     * get_keywords() / show_in_panel() (Elementor 4.3.5
     * includes/base/widget-base.php:92, 106, 241); the source from the file
     * that declares the class.
     */
    public function meta(string $type): array
    {
        $element = $this->element($type);
        $widget = $element instanceof \Elementor\Widget_Base;
        $cats = $widget ? $element->get_categories() : ['layout'];
        $keywords = method_exists($element, 'get_keywords') ? $element->get_keywords() : [];
        return [
            'title' => (string) $element->get_title(),
            'categories' => array_values(array_map('strval', array_filter(is_array($cats) ? $cats : [], 'is_scalar'))),
            'keywords' => array_values(array_map('strval', array_filter(is_array($keywords) ? $keywords : [], 'is_scalar'))),
            'show_in_panel' => $widget ? (bool) $element->show_in_panel() : in_array($type, ['section', 'container'], true),
            'source' => self::sourceOf($element),
        ];
    }

    /**
     * Controls_Stack::get_controls() with the style stack merged: outside
     * the editor Elementor files controls with selectors in a separate stack
     * and merges it back only while Performance::is_use_style_controls() is
     * on (Elementor 4.3.5 includes/managers/controls.php:810-813,
     * includes/base/controls-stack.php:328). Widget_Base::get_stack() appends
     * the common widget's controls (includes/base/widget-base.php:185-197).
     * The switch is process-wide, so its previous value is restored.
     */
    public function controls(string $type): array
    {
        $element = $this->element($type);
        return self::withStyleControls(static function () use ($element): array {
            $controls = $element->get_controls();
            return is_array($controls) ? $controls : [];
        });
    }

    /**
     * Controls_Manager::get_control() (false when unregistered) and
     * Base_Object::get_settings() (Elementor 4.3.5
     * includes/managers/controls.php:647-651, core/base/base-object.php:39).
     * Animation controls hold no `options`; their list comes from the static
     * get_animations() (includes/controls/animation.php:61-78, 152-153;
     * hover-animation.php:55, 129-130).
     */
    public function controlType(string $type): ?array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            return null;
        }
        $control = $plugin->controls_manager->get_control($type);
        if (!$control instanceof \Elementor\Base_Control) {
            return null;
        }
        $settings = $control->get_settings();
        if (!is_array($settings)) {
            return null;
        }
        if (method_exists($control, 'get_animations')) {
            $options = ['' => ''];
            // Control_Animation offers "" (Default) and "none"; Control_Hover_Animation and its subclasses
            // only "" (None) (Elementor 4.3.5 includes/controls/animation.php:154-155, hover-animation.php:129).
            if (!$control instanceof \Elementor\Control_Hover_Animation) {
                $options['none'] = 'none';
            }
            $list = call_user_func([get_class($control), 'get_animations']);
            foreach (is_array($list) ? $list : [] as $key => $value) {
                if (is_array($value)) {
                    foreach (array_keys($value) as $name) {
                        $options[(string) $name] = (string) $name;
                    }
                    continue;
                }
                $options[(string) $key] = (string) $key;
            }
            $settings['options'] = $options;
        }
        return $settings;
    }

    /**
     * Breakpoints manager active breakpoints (Elementor 4.3.5
     * core/breakpoints/manager.php:115, 133-160; includes/plugin.php:683).
     */
    public function devices(): array
    {
        $plugin = self::plugin();
        if ($plugin === null || !isset($plugin->breakpoints) || !is_object($plugin->breakpoints) || !method_exists($plugin->breakpoints, 'get_active_breakpoints')) {
            return ['tablet', 'mobile'];
        }
        $active = $plugin->breakpoints->get_active_breakpoints();
        return Responsive::ordered(array_map('strval', array_keys(is_array($active) ? $active : [])), Responsive::DEVICE_ORDER);
    }

    /**
     * Whether this request's stacks are trimmed: probed on the heading
     * widget's `header_size` select, whose options Elementor drops when it
     * optimises (Elementor 4.3.5 includes/base/controls-stack.php:453-490,
     * includes/widgets/heading.php:232). Without a heading widget,
     * Performance::should_optimize_controls() (core/frontend/performance.php:20-31).
     */
    public function trimmed(): bool
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            return false;
        }
        $heading = $plugin->widgets_manager->get_widget_types('heading');
        if ($heading instanceof \Elementor\Widget_Base) {
            $control = self::withStyleControls(static fn () => $heading->get_controls('header_size'));
            if (is_array($control)) {
                return !is_array($control['options'] ?? null) || $control['options'] === [];
            }
        }
        $check = [self::PERFORMANCE, 'should_optimize_controls'];
        return is_callable($check) && (bool) call_user_func($check);
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    private static function withStyleControls(callable $work)
    {
        $set = [self::PERFORMANCE, 'set_use_style_controls'];
        $get = [self::PERFORMANCE, 'is_use_style_controls'];
        if (!is_callable($set)) {
            return $work();
        }
        $previous = is_callable($get) ? (bool) call_user_func($get) : false;
        call_user_func($set, true);
        try {
            return $work();
        } finally {
            call_user_func($set, $previous);
        }
    }

    /** @throws \RuntimeException when the type is not a V3 widget or layout element */
    private function element(string $type): \Elementor\Element_Base
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            throw new \RuntimeException('Elementor is not loaded.');
        }
        $element = in_array($type, self::ELEMENTS, true)
            ? $plugin->elements_manager->get_element_types($type)
            : $plugin->widgets_manager->get_widget_types($type);
        if (!$element instanceof \Elementor\Element_Base) {
            throw new \RuntimeException('Element type not registered.');
        }
        return $element;
    }

    /**
     * `core` for classes in Elementor's directory (ELEMENTOR_PATH), `pro` in
     * Elementor Pro's (ELEMENTOR_PRO_PATH), `wpos` for this plugin's widgets,
     * otherwise the plugin directory slug, `mu-plugins` or the theme slug;
     * `unknown` when none applies. Never a path.
     */
    public static function sourceOf(object $element): string
    {
        if (self::isA($element, self::WPOS_WIDGET) || str_starts_with(get_class($element), 'WPOS\\')) {
            return 'wpos';
        }
        $file = (new \ReflectionClass($element))->getFileName();
        if (!is_string($file)) {
            return 'unknown';
        }
        $file = self::normal($file);
        $roots = [];
        if (defined('ELEMENTOR_PRO_PATH')) {
            $roots['pro'] = (string) constant('ELEMENTOR_PRO_PATH');
        }
        if (defined('ELEMENTOR_PATH')) {
            $roots['core'] = (string) constant('ELEMENTOR_PATH');
        }
        foreach ($roots as $source => $root) {
            if ($root !== '' && str_starts_with($file, rtrim(self::normal($root), '/') . '/')) {
                return $source;
            }
        }
        $dirs = [
            'plugin' => defined('WP_PLUGIN_DIR') ? (string) constant('WP_PLUGIN_DIR') : '',
            'mu' => defined('WPMU_PLUGIN_DIR') ? (string) constant('WPMU_PLUGIN_DIR') : '',
            'theme' => function_exists('get_theme_root') ? (string) get_theme_root() : '',
        ];
        foreach ($dirs as $kind => $dir) {
            $dir = $dir === '' ? '' : rtrim(self::normal($dir), '/') . '/';
            if ($dir === '' || !str_starts_with($file, $dir)) {
                continue;
            }
            if ($kind === 'mu') {
                return 'mu-plugins';
            }
            $segment = strtok(substr($file, strlen($dir)), '/');
            return is_string($segment) ? (string) preg_replace('/\.php$/', '', $segment) : 'unknown';
        }
        return 'unknown';
    }

    private static function normal(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private static function isA(object $instance, string $class): bool
    {
        return class_exists($class, false) && $instance instanceof $class;
    }

    /** Plugin::$instance (Elementor 4.3.5 includes/plugin.php), or null. */
    private static function plugin(): ?\Elementor\Plugin
    {
        if (!class_exists('Elementor\Plugin', false)) {
            return null;
        }
        $plugin = \Elementor\Plugin::$instance;
        return $plugin instanceof \Elementor\Plugin ? $plugin : null;
    }
}
