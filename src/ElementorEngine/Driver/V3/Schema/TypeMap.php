<?php
/**
 * Elementor control type name → stored value shape (02 §3.3; port of V3
 * Abilities src/Schema/TypeMap.php). Keyed by control type NAME, never by
 * class, so an add-on that replaces a core type's class keeps the type mapped.
 * Type names are Elementor's Controls_Manager constants (Elementor 4.3.5
 * includes/managers/controls.php:31-330).
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class TypeMap
{
    /**
     * UI-only control types: no stored value, left out of the schema
     * (Elementor 4.3.5 includes/base/controls-stack.php:454-462 lists the
     * same UI types it strips when optimising).
     */
    public const UI_TYPES = ['section', 'tab', 'tabs', 'heading', 'divider', 'raw_html', 'button', 'alert', 'notice', 'deprecated_notice'];

    /** Repeater types: rows of field values. */
    public const REPEATER_TYPES = ['repeater', 'form-fields-repeater', 'nested-elements-repeater', 'fields_map'];

    /**
     * Types whose values are ids looked up on the site. Premium Addons 4.11.117: `premium-post-filter`
     * (includes/controls/premium-post-filter.php, a Control_Select2 whose options are post ids fetched by
     * the `premium_update_filter` AJAX action, assets/editor/js/controls-handlers.js:226-302) and
     * `premium-acf-selector` (ACF field keys fetched by `pa_acf_options`, controls-handlers.js:372-419).
     */
    public const LOOKUP_TYPES = ['query', 'template_query', 'eael-select2', 'ajaxselect2', 'ha_advanced_select2', 'widgetarea', 'premium-post-filter', 'premium-acf-selector'];

    /**
     * Types that make a schema `partial` although they are mapped:
     *  - `wp_widget`: the settings of a WordPress widget (`wp-widget-*`) are whatever that WP_Widget's
     *    own form() posts and update() keeps (Elementor 4.3.5 includes/widgets/wordpress.php), so no
     *    shape is knowable from Elementor;
     *  - `nested-elements-repeater`: its rows mirror the widget's child containers, which Elementor
     *    keeps in step from the children (modules/nested-elements/controls/control-nested-repeater.php),
     *    so the rows alone do not describe what a change does.
     */
    public const PARTIAL_TYPES = ['wp_widget', 'nested-elements-repeater'];

    /**
     * Keys a type's editor view writes into every repeater row without a control of its own.
     * Pro's `fields_map` rows: remote_id, remote_label, remote_type, remote_required, local_id
     * (modules/forms/controls/fields-map.php:12-19 and fields-map-control.js updateMap(), built into
     * assets/js/editor.js:2944-2962, Pro 4.3.2); remote_id and local_id are its two fields.
     */
    public const ROW_EDITOR_KEYS = [
        'fields_map' => [
            'remote_label' => ['type' => 'string'],
            'remote_type' => ['type' => 'string'],
            'remote_required' => ['type' => ['boolean', 'string']],
        ],
    ];

    /** The built-in map: control type => value shape (Fragments::value()). */
    public const BUILTIN = [
        'text' => 'string',
        'textarea' => 'string',
        'hidden' => 'string',
        'wysiwyg' => 'string',
        'code' => 'string',
        'number' => 'number',
        'slider' => 'slider',
        'dimensions' => 'dimensions',
        'gaps' => 'gaps',
        'choose' => 'option',
        'select' => 'option',
        'visual_choice' => 'option',
        'hover_animation' => 'option',
        'animation' => 'option',
        'exit_animation' => 'option',
        'select2' => 'select2',
        'switcher' => 'switch',
        'popover_toggle' => 'switch',
        'color' => 'string',
        'media' => 'media',
        'gallery' => 'gallery',
        'url' => 'url',
        'icons' => 'icons',
        'icon' => 'string',
        'font' => 'option',
        'date_time' => 'string',
        'box_shadow' => 'box_shadow',
        'text_shadow' => 'text_shadow',
        'image_dimensions' => 'image_dimensions',
        'repeater' => 'repeater',
        // Pro 4.3.2 modules/forms/controls/fields-repeater.php: a Control_Repeater, its fields declared by
        // the form widget and its field types (Field_Base::update_controls).
        'form-fields-repeater' => 'repeater',
        'nested-elements-repeater' => 'repeater',
        // Pro 4.3.2 modules/forms/controls/fields-map.php: a Control_Repeater (rows: ROW_EDITOR_KEYS).
        'fields_map' => 'repeater',
        // Subclasses of Control_Hover_Animation: one animation name or "" (hover-animation.php:129-131,
        // Elementor 4.3.5); their own get_animations() lists the names (ElementorSource::controlType()).
        // Pro 4.3.2 modules/slides/controls/control-slides-animation.php,
        // modules/mega-menu/controls/control-menu-dropdown-animation.php; Elementor 4.3.5
        // modules/floating-buttons/control/hover-animation-floating-buttons.php.
        'animation_slides_content' => 'option',
        'animation_menu_dropdown' => 'option',
        'hover_animation_contact_buttons' => 'option',
        // Pro 4.3.2 modules/theme-builder/classes/control-media-preview.php: a Control_Media.
        'media-preview' => 'media',
        // Premium Addons 4.11.117 includes/controls/: premium-select is a Control_Select2 whose options the
        // editor fills (widget selectors, Pinterest boards; controls-handlers.js:120-224), so its value is a
        // string or, with `multiple`, a list of strings; premium-tax-filter a Control_Select of taxonomy
        // slugs fetched by `premium_update_tax` (controls-handlers.js:304-370); premium-image-choose a
        // radio group over its `options` keys (pa-image-choose.php content_template(), a Base_Data_Control).
        'premium-select' => 'select2',
        'premium-tax-filter' => 'option',
        'premium-image-choose' => 'option',
        'premium-post-filter' => 'lookup',
        'premium-acf-selector' => 'lookup',
        'structure' => 'option',
        'query' => 'lookup',
        'template_query' => 'lookup',
        'eael-select2' => 'lookup',
        'ajaxselect2' => 'lookup',
        'ha_advanced_select2' => 'lookup',
        'widgetarea' => 'lookup',
        'wp_widget' => 'opaque',
    ];

    /** Keywords an add-on value shape may use (the safe subset). */
    private const SAFE_KEYWORDS = [
        'type', 'description', 'title', 'enum', 'properties', 'required', 'additionalProperties',
        'items', 'minItems', 'maxItems', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum',
        'default', 'format', 'anyOf',
    ];

    private const JSON_TYPES = ['string', 'number', 'integer', 'boolean', 'object', 'array', 'null'];

    /**
     * Add-on value shapes from the `wpos_el_schema_type_map` filter: type
     * name => JSON Schema fragment. Built-in and UI names keep their built-in
     * meaning; a non-array or unsafe entry is ignored.
     *
     * @param mixed $filtered the filter's return value
     * @return array<string,array<string,mixed>>
     */
    public static function customEntries($filtered): array
    {
        $out = [];
        if (!is_array($filtered)) {
            return $out;
        }
        foreach ($filtered as $type => $fragment) {
            $type = (string) $type;
            if ($type === '' || isset(self::BUILTIN[$type]) || in_array($type, self::UI_TYPES, true)) {
                continue;
            }
            if (is_array($fragment) && self::isSafe($fragment, true)) {
                $out[$type] = $fragment;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Completeness of a set of model controls: `partial` when any control
     * (repeater fields included) is opaque or unmapped, else `lookup` when
     * any is a lookup, else `full`.
     *
     * @param array<string,array<string,mixed>> $controls
     * @param array<string,array<string,mixed>> $custom
     */
    public static function completeness(array $controls, array $custom): string
    {
        $lookup = false;
        foreach ($controls as $control) {
            $type = (string) $control['type'];
            if (in_array($type, self::PARTIAL_TYPES, true) || (!isset(self::BUILTIN[$type]) && !isset($custom[$type]))) {
                return 'partial';
            }
            $lookup = $lookup || $control['lookup'] !== null;
            if (is_array($control['fields'])) {
                $inner = self::completeness($control['fields'], $custom);
                if ($inner === 'partial') {
                    return 'partial';
                }
                $lookup = $lookup || $inner === 'lookup';
            }
        }
        return $lookup ? 'lookup' : 'full';
    }

    /** @param array<int|string,mixed> $fragment */
    private static function isSafe(array $fragment, bool $typed): bool
    {
        if ($fragment === [] || array_is_list($fragment)) {
            return false;
        }
        foreach ($fragment as $keyword => $value) {
            if (!in_array((string) $keyword, self::SAFE_KEYWORDS, true) || !self::isSafeKeyword((string) $keyword, $value)) {
                return false;
            }
        }
        if (isset($fragment['anyOf'])) {
            return !isset($fragment['type']);
        }
        return !$typed || isset($fragment['type']);
    }

    /** @param mixed $value */
    private static function isSafeKeyword(string $keyword, $value): bool
    {
        switch ($keyword) {
            case 'type':
                if (is_string($value)) {
                    return in_array($value, self::JSON_TYPES, true);
                }
                return is_array($value) && $value !== [] && array_diff($value, self::JSON_TYPES) === [];
            case 'properties':
                if (!is_array($value)) {
                    return false;
                }
                foreach ($value as $sub) {
                    if (!is_array($sub) || !self::isSafe($sub, true)) {
                        return false;
                    }
                }
                return true;
            case 'items':
                return is_array($value) && self::isSafe($value, true);
            case 'anyOf':
                if (!is_array($value) || count($value) < 2) {
                    return false;
                }
                foreach ($value as $branch) {
                    if (!is_array($branch) || !self::isSafe($branch, true)) {
                        return false;
                    }
                }
                return true;
            case 'additionalProperties':
                return is_bool($value);
            case 'enum':
            case 'required':
                return is_array($value) && $value !== [] && array_filter($value, 'is_scalar') === $value;
            case 'description':
            case 'title':
            case 'pattern':
            case 'format':
                return is_string($value);
            case 'default':
                return true;
        }
        return is_int($value) || is_float($value);
    }
}
