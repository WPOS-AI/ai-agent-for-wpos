<?php
/**
 * Widget Registry
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;

/**
 * Registry for managing and registering widgets with Elementor
 */
class WidgetRegistry {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Widget factory
     */
    private WidgetFactory $factory;

    /**
     * Programmatically registered widgets
     */
    private array $programmaticWidgets = [];

    /**
     * Memoized getAllActive(), instance-scoped, so registerAll() and
     * registerCompoundElements() do not run the same query twice on a load
     * where both fire.
     *
     * Elementor does not promise when that is: each manager fires its hook
     * lazily, on its own first use, so other code — including a widget being
     * saved, when an MCP batch runs tools in-process — can run between the
     * two. The memo is therefore dropped on wpos_widget_updated (see
     * Plugin), which the repository fires on every create, update and
     * delete, rather than trusted for the life of the request.
     */
    private ?array $activeDbWidgetsCache = null;

    /**
     * Constructor
     *
     * @param WidgetRepository $repository Widget repository
     * @param WidgetFactory $factory Widget factory
     */
    public function __construct(WidgetRepository $repository, WidgetFactory $factory) {
        $this->repository = $repository;
        $this->factory = $factory;
    }

    /**
     * Register a widget programmatically
     *
     * @param array $data Widget data
     * @return WidgetDefinition
     */
    public function register(array $data): WidgetDefinition {
        // Create definition from array
        $definition = WidgetDefinition::fromArray($data);

        // Store in factory for later retrieval
        WidgetFactory::storeDefinition($definition);

        // Store in programmatic widgets array
        $this->programmaticWidgets[$definition->getName()] = $definition;

        /**
         * Filter the widget definition after registration
         *
         * @param WidgetDefinition $definition The widget definition
         * @param string $name The widget name
         */
        return apply_filters('wpos/widget/definition', $definition, $definition->getName());
    }

    /**
     * Register all widgets with Elementor
     *
     * @param \Elementor\Widgets_Manager $widgets_manager Elementor widgets manager
     */
    public function registerAll($widgets_manager): void {
        // Register database widgets
        $db_widgets = $this->activeDbWidgets();

        foreach ($db_widgets as $definition) {
            $this->registerWidget($widgets_manager, $definition);
        }

        // Register programmatic widgets
        foreach ($this->programmaticWidgets as $definition) {
            $this->registerWidget($widgets_manager, $definition);
        }

        /* Elementor 4.3+: the same widgets again as V4 atomic elements
           (`ewb-<name>`), which is the only generation Elementor's own
           abilities can list, style and edit. The classic `ewb_<name>` types
           above stay registered, so pages that already reference them are
           untouched. A widget whose compile produced a compound pair is not
           registered here at all — it registers on elements_manager instead,
           via registerCompoundElements() below. */
        Atomic::registry()->registerAll(
            $widgets_manager,
            array_merge($db_widgets, array_values($this->programmaticWidgets)),
            !$this->repository->lastActiveReadFailed()
        );
    }

    /**
     * Register the element half of any widget compiled compound: a multi-field
     * repeater's parent and its per-row child (see AtomicCompiler,
     * CompiledCompoundBase). Called on a different WordPress hook than
     * registerAll() — Elementor asks widgets_manager and elements_manager for
     * their types separately, and a type registered on the wrong one never
     * appears in the panel or the abilities.
     *
     * @param \Elementor\Elements_Manager $elements_manager
     */
    public function registerCompoundElements($elements_manager): void {
        // Off, or not runnable here: no query, no manifest, nothing at all.
        if (!Atomic::registry()->available()) {
            return;
        }

        $db_widgets = $this->activeDbWidgets();

        Atomic::registry()->registerCompoundAll(
            $elements_manager,
            array_merge($db_widgets, array_values($this->programmaticWidgets)),
            !$this->repository->lastActiveReadFailed()
        );
    }

    /**
     * Every widget the atomic compiler handles: active database widgets and
     * programmatic ones — what registerAll() and registerCompoundElements()
     * compile, and what `wp wpos-atomic recompile` must match.
     *
     * @return WidgetDefinition[]
     */
    public function atomicDefinitions(): array {
        return array_merge($this->activeDbWidgets(), array_values($this->programmaticWidgets));
    }

    /**
     * Drop the memoized active-widget list; the next read queries again.
     */
    public function forgetActiveWidgets(): void {
        $this->activeDbWidgetsCache = null;
    }

    /**
     * @return WidgetDefinition[]
     */
    private function activeDbWidgets(): array {
        if ($this->activeDbWidgetsCache === null) {
            $this->activeDbWidgetsCache = $this->repository->getAllActive();
        }

        return $this->activeDbWidgetsCache;
    }

    /**
     * Register a single widget with Elementor
     *
     * @param \Elementor\Widgets_Manager $widgets_manager Elementor widgets manager
     * @param WidgetDefinition $definition Widget definition
     */
    private function registerWidget($widgets_manager, WidgetDefinition $definition): void {
        try {
            // One data-driven class for every widget; the instance carries its definition
            $widget = $this->factory->createWidgetInstance($definition);

            // Register with Elementor
            // Handle both old and new Elementor API
            if (method_exists($widgets_manager, 'register')) {
                $widgets_manager->register($widget);
            } else {
                $widgets_manager->register_widget_type($widget);
            }
        } catch (\Throwable $e) {
            // Log error but continue with other widgets
            \error_log(sprintf(
                'WPOS: Failed to register widget "%s": %s',
                $definition->getName(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Unregister a widget from Elementor
     *
     * @param string $name Widget name
     */
    public function unregister(string $name): void {
        $widgets_manager = \Elementor\Plugin::instance()->widgets_manager;

        $elementor_name = 'ewb_' . $name;

        if (method_exists($widgets_manager, 'unregister')) {
            $widgets_manager->unregister($elementor_name);
        } else {
            $widgets_manager->unregister_widget_type($elementor_name);
        }

        // Remove from programmatic widgets
        unset($this->programmaticWidgets[$name]);
    }

    /**
     * Get all registered widgets (both DB and programmatic)
     *
     * @return array Array of WidgetDefinition objects
     */
    public function getAll(): array {
        $db_widgets = $this->repository->getAllActive();
        return array_merge($db_widgets, array_values($this->programmaticWidgets));
    }

    /**
     * Check if a widget is registered
     *
     * @param string $name Widget name
     * @return bool
     */
    public function isRegistered(string $name): bool {
        // Check programmatic widgets
        if (isset($this->programmaticWidgets[$name])) {
            return true;
        }

        // Check database
        $widget = $this->repository->findByName($name);
        return $widget !== null && $widget->isActive();
    }

    /**
     * Get a widget definition by name
     *
     * @param string $name Widget name
     * @return WidgetDefinition|null
     */
    public function get(string $name): ?WidgetDefinition {
        // Check programmatic widgets first
        if (isset($this->programmaticWidgets[$name])) {
            return $this->programmaticWidgets[$name];
        }

        // Fall back to database
        return $this->repository->findByName($name);
    }

    /**
     * Get programmatic widgets only
     *
     * @return array Array of WidgetDefinition objects
     */
    public function getProgrammaticWidgets(): array {
        return $this->programmaticWidgets;
    }

    /**
     * Clear programmatic widgets
     */
    public function clearProgrammaticWidgets(): void {
        $this->programmaticWidgets = [];
        WidgetFactory::clearDefinitions();
    }
}
