<?php
/**
 * Widget Factory
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

/**
 * Creates Elementor widget instances for widget definitions.
 *
 * Every custom widget is an instance of the one data-driven class WidgetBase.
 * Elementor identifies a widget type by its get_name(), not its class, so no
 * per-widget class is needed: each instance carries the name of its
 * definition and resolves it from the static map below.
 *
 * How an instance finds its definition (WidgetBase::loadDefinition):
 *  1. the constructor args key ARG_WIDGET. The registered "type instance" gets
 *     it from createWidgetInstance(); Elementor keeps a type instance's args
 *     as its default args and merges them into the args of every element
 *     instance it creates with `new $class($data, $args)`
 *     (Elements_Manager::create_element_instance()).
 *  2. the element data's `widgetType` ("ewb_<name>"), which Elementor always
 *     passes when it instantiates a saved widget.
 *  3. a legacy class name WPCEWB_Widget_<suffix> (old subclasses, tests).
 *
 * Earlier versions declared a class per widget by writing and including a
 * generated PHP file (in uploads or the temp directory). That is gone; stale
 * files a previous version left in the old widget-classes upload folder are
 * never read again and are left alone.
 */
class WidgetFactory {

    /**
     * Constructor-args key that carries the widget (definition) name.
     */
    public const ARG_WIDGET = 'wpos_widget';

    /**
     * Widget definition storage, keyed by widget name.
     */
    private static array $definitions = [];

    /**
     * The class every custom widget is an instance of.
     *
     * Kept for callers of the old API: the returned class is shared by every
     * widget, so instantiate it through createWidgetInstance() (or pass
     * widgetArgs() as the constructor args) so it knows its definition.
     *
     * @param WidgetDefinition $definition Widget definition
     * @return string Fully qualified class name
     */
    public function createWidgetClass(WidgetDefinition $definition): string {
        self::storeDefinition($definition);
        return WidgetBase::class;
    }

    /**
     * Create the widget instance that Elementor registers for a definition.
     *
     * @param WidgetDefinition $definition Widget definition
     * @return WidgetBase
     */
    public function createWidgetInstance(WidgetDefinition $definition): WidgetBase {
        self::storeDefinition($definition);

        $widget = new WidgetBase([], self::widgetArgs($definition));
        // Belt and braces: the constructor resolved it from the map already.
        $widget->setDefinition($definition);

        return $widget;
    }

    /**
     * Constructor args that bind a WidgetBase instance to a definition.
     *
     * @param WidgetDefinition $definition Widget definition
     * @return array
     */
    public static function widgetArgs(WidgetDefinition $definition): array {
        return [self::ARG_WIDGET => $definition->getName()];
    }

    /**
     * Get a stored widget definition by name
     *
     * @param string $name Widget name
     * @return WidgetDefinition|null
     */
    public static function getDefinition(string $name): ?WidgetDefinition {
        return self::$definitions[$name] ?? null;
    }

    /**
     * Get a stored widget definition by its Elementor name ("ewb_<name>").
     *
     * @param string $elementorName Elementor widget type
     * @return WidgetDefinition|null
     */
    public static function getDefinitionByElementorName(string $elementorName): ?WidgetDefinition {
        $name = self::nameFromElementorName($elementorName);
        return $name === null ? null : self::getDefinition($name);
    }

    /**
     * The widget name an Elementor widget type stands for, or null when the
     * type is not one of ours.
     */
    public static function nameFromElementorName(string $elementorName): ?string {
        if (!str_starts_with($elementorName, 'ewb_') || strlen($elementorName) <= 4) {
            return null;
        }
        return substr($elementorName, 4);
    }

    /**
     * Store a widget definition
     *
     * @param WidgetDefinition $definition Widget definition
     */
    public static function storeDefinition(WidgetDefinition $definition): void {
        self::$definitions[$definition->getName()] = $definition;
    }

    /**
     * Get all stored definitions
     *
     * @return array Array of WidgetDefinition objects
     */
    public static function getAllDefinitions(): array {
        return self::$definitions;
    }

    /**
     * Clear all stored definitions
     */
    public static function clearDefinitions(): void {
        self::$definitions = [];
    }
}
