<?php
/**
 * The raw Elementor reads behind SchemaBuilder (port of V3 Abilities
 * src/Schema/Source.php), behind an interface so the builder is pure and
 * unit-testable. ElementorSource is the live implementation; implementations
 * never cache (SchemaBuilder memoises per instance, SchemaCache persists).
 *
 * `$type` is a V3 widget name or a layout element type (section, column,
 * container).
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

interface Source
{
    /** Whether Elementor is loaded. */
    public function available(): bool;

    /**
     * Registered V3 widget names, in registration order; atomic (V4) widgets
     * and Elementor's internal common-controls widgets are left out.
     *
     * @return list<string>
     */
    public function widgetNames(): array;

    /**
     * Registered V3 layout element types among section, column, container.
     *
     * @return list<string>
     */
    public function elementTypes(): array;

    /**
     * Panel metadata of a type. May throw.
     *
     * @return array{title:string,categories:list<string>,keywords:list<string>,show_in_panel:bool,source:string}
     */
    public function meta(string $type): array;

    /**
     * The full control stack (own, style and common controls) as
     * Controls_Stack::get_controls() returns it. May throw.
     *
     * @return array<int|string,mixed>
     */
    public function controls(string $type): array;

    /**
     * A control type's settings, null when the type is not registered.
     *
     * @return array<string,mixed>|null
     */
    public function controlType(string $type): ?array;

    /**
     * Active non-desktop devices, in Responsive::DEVICE_ORDER.
     *
     * @return list<string>
     */
    public function devices(): array;

    /**
     * Whether control args are trimmed in this request (Elementor optimises
     * controls outside the editor and REST): labels, options, tabs, units and
     * ranges are then unknown.
     */
    public function trimmed(): bool;
}
