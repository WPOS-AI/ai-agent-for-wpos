<?php
namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

use WPOS\Control\TabNormalizer;
use WPOS\Widget\WidgetDefinition;

/**
 * Maps WPOS control types to Divi get_fields() entries.
 *
 * Handles all 24 control types: data controls become Divi field definitions,
 * group controls (typography, border, etc.) are skipped here (handled by DiviAdvancedFieldMapper),
 * and structural controls (section, divider, heading) become toggle groupings.
 */
class DiviControlMapper {

    /**
     * Field-name prefix for every WPOS control mapped into Divi's
     * `get_fields()` array. Without this, a widget control named
     * `text_color` / `background_color` / `custom_padding` collides
     * with Divi's auto-generated advanced-tab fields and silently
     * loses its value (Divi's internal field merge picks the wrong one).
     *
     * `diviPropsToSettings()` strips the prefix when reading values back
     * out at render time, so widget templates still see the original
     * control names — this is purely a Divi-side namespacing.
     */
    public const FIELD_PREFIX = 'wpc_';

    /**
     * Controls that map to Divi fields (data controls).
     * WPOS type => [divi_type, value_format]
     */
    private const TYPE_MAP = [
        'text'      => ['type' => 'text'],
        'textarea'  => ['type' => 'textarea'],
        'wysiwyg'   => ['type' => 'tiny_mce'],
        'number'    => ['type' => 'range'],
        'select'    => ['type' => 'select'],
        'switcher'  => ['type' => 'yes_no_button'],
        'color'     => ['type' => 'color-alpha'],
        'dimensions'=> ['type' => 'custom_padding'],
        'slider'    => ['type' => 'range'],
        'media'     => ['type' => 'upload'],
        'gallery'   => ['type' => 'text'],
        'icon'      => ['type' => 'text'],
        'url'       => ['type' => 'text'],
        'date_time' => ['type' => 'text'],
        'repeater'  => ['type' => 'textarea'],
    ];

    /**
     * Group controls handled by DiviAdvancedFieldMapper (skip in get_fields).
     */
    private const GROUP_CONTROLS = [
        'typography', 'border', 'background', 'box_shadow', 'text_shadow',
    ];

    /**
     * Structural controls (no data value).
     */
    private const STRUCTURAL_CONTROLS = [
        'section', 'divider', 'heading',
    ];

    /**
     * Map widget controls to Divi get_fields() array.
     *
     * @param array  $controls Widget controls
     * @param string $currentToggle Current toggle slug for grouping
     * @param string $currentTab    Tab of the enclosing section (a control's own `tab` wins)
     * @return array Divi field definitions keyed by field name
     */
    public static function mapControlsToFields(array $controls, string $currentToggle = 'general', string $currentTab = 'content'): array {
        $fields = [];

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';
            $name = $control['name'] ?? '';

            // Sections → recurse into children with the section as toggle
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                $toggleSlug = !empty($name) ? $name : $currentToggle;
                // The section's tab is inherited by its controls: extractToggles()
                // files this section's toggle under that tab, so its fields must
                // sit in the same tab or the toggle would be empty and the fields orphaned.
                $sectionTab = TabNormalizer::normalize($control['tab'] ?? null, $currentTab);
                $nested = self::mapControlsToFields($control['controls'], $toggleSlug, $sectionTab);
                $fields = array_merge($fields, $nested);
                continue;
            }

            // Skip group controls (handled by DiviAdvancedFieldMapper)
            if (in_array($type, self::GROUP_CONTROLS, true)) {
                continue;
            }

            // Skip structural controls
            if (in_array($type, self::STRUCTURAL_CONTROLS, true)) {
                continue;
            }

            // Skip controls without a name
            if (empty($name)) {
                continue;
            }

            // Handle gaps before TYPE_MAP check: split into two range fields
            if ($type === 'gaps') {
                $tab = self::resolveTab($control, $currentTab);
                $baseField = [
                    'toggle_slug' => $currentToggle,
                    'tab_slug'    => $tab,
                    'type'        => 'range',
                    'range_settings' => ['min' => '0', 'max' => '100', 'step' => '1'],
                ];
                $rowKey    = self::FIELD_PREFIX . $name . '_row_gap';
                $columnKey = self::FIELD_PREFIX . $name . '_column_gap';
                $fields[$rowKey] = array_merge($baseField, [
                    'label'   => ($control['label'] ?? 'Gaps') . ' — Row Gap',
                    'default' => $control['default']['row_gap'] ?? '0',
                ]);
                $fields[$columnKey] = array_merge($baseField, [
                    'label'   => ($control['label'] ?? 'Gaps') . ' — Column Gap',
                    'default' => $control['default']['column_gap'] ?? '0',
                ]);
                continue;
            }

            // Skip unknown types
            if (!isset(self::TYPE_MAP[$type])) {
                continue;
            }

            $diviType = self::TYPE_MAP[$type]['type'];
            $tab = self::resolveTab($control, $currentTab);

            $field = [
                'label'       => $control['label'] ?? ucfirst(str_replace('_', ' ', $name)),
                'type'        => $diviType,
                'toggle_slug' => $currentToggle,
                'tab_slug'    => $tab,
            ];

            // Add description/help text
            if (!empty($control['description'])) {
                $field['description'] = $control['description'];
            }

            // Add default value (converted to Divi format)
            if (isset($control['default'])) {
                $field['default'] = self::convertDefaultToDivi($control['default'], $type);
            }

            // Type-specific field properties
            $field = self::addTypeSpecificProps($field, $control, $type);

            // Namespace under wpc_ to avoid collisions with Divi's
            // auto-generated advanced-tab fields (text_color, background_color, etc.).
            $fields[self::FIELD_PREFIX . $name] = $field;
        }

        return $fields;
    }

    /**
     * Build toggle slug configuration for Divi's settings_modal_toggles.
     *
     * Scans section controls to map them to Divi's tab→toggles structure.
     * WPOS 'content' tab → Divi 'general', 'style'/'advanced' → Divi 'advanced'.
     *
     * @param WidgetDefinition $def Widget definition
     * @return array Divi settings_modal_toggles config
     */
    public static function buildToggleSlugs(WidgetDefinition $def): array {
        $toggles = [
            'general'  => ['toggles' => []],
            'advanced' => ['toggles' => []],
        ];

        $controls = $def->getControls();
        self::extractToggles($controls, $toggles);

        // If no sections found, add a default toggle
        if (empty($toggles['general']['toggles'])) {
            $toggles['general']['toggles']['general'] = [
                'title' => 'General',
            ];
        }

        return $toggles;
    }

    /**
     * Recursively extract toggle definitions from controls.
     */
    private static function extractToggles(array $controls, array &$toggles, string $parentTab = 'content'): void {
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            if ($type === 'section') {
                $name  = $control['name'] ?? 'general';
                $label = $control['label'] ?? ucfirst(str_replace('_', ' ', $name));
                $tab   = TabNormalizer::normalize($control['tab'] ?? null, $parentTab);

                // Map WPOS tabs to Divi tab slugs
                $diviTab = TabNormalizer::toDivi($tab);

                $toggles[$diviTab]['toggles'][$name] = [
                    'title' => $label,
                ];

                // Recurse into nested sections
                if (!empty($control['controls']) && is_array($control['controls'])) {
                    self::extractToggles($control['controls'], $toggles, $tab);
                }
            }
        }
    }

    /**
     * Convert Divi props back to WPOS settings format at render time.
     *
     * @param array            $diviProps Divi module props (flat key→value)
     * @param WidgetDefinition $def       Widget definition
     * @return array WPOS-format settings
     */
    public static function diviPropsToSettings(array $diviProps, WidgetDefinition $def): array {
        $settings = [];
        $controls = self::flattenControls($def->getControls());

        foreach ($controls as $control) {
            $name = $control['name'] ?? '';
            $type = $control['type'] ?? '';

            if (empty($name)) {
                continue;
            }

            // Handle gaps (split fields). Look up under prefixed Divi keys
            // (the prefix is what mapControlsToFields wrote), but write the
            // result back to the un-prefixed widget setting name.
            if ($type === 'gaps') {
                $rowKey    = self::FIELD_PREFIX . $name . '_row_gap';
                $columnKey = self::FIELD_PREFIX . $name . '_column_gap';
                $rowGap    = $diviProps[$rowKey]    ?? $diviProps[$name . '_row_gap']    ?? ($control['default']['row_gap'] ?? '0');
                $columnGap = $diviProps[$columnKey] ?? $diviProps[$name . '_column_gap'] ?? ($control['default']['column_gap'] ?? '0');
                $settings[$name] = [
                    'row_gap'    => $rowGap,
                    'column_gap' => $columnGap,
                ];
                continue;
            }

            // Skip group controls (they're handled by Divi's advanced fields system)
            if (in_array($type, self::GROUP_CONTROLS, true)) {
                continue;
            }

            // Get value from Divi props (try prefixed first, fall back to
            // legacy unprefixed for any pages saved before v2.1.237) or
            // use the widget's default.
            $prefixedKey = self::FIELD_PREFIX . $name;
            if (array_key_exists($prefixedKey, $diviProps)) {
                $value = $diviProps[$prefixedKey];
            } elseif (array_key_exists($name, $diviProps)) {
                $value = $diviProps[$name];
            } else {
                $value = $control['default'] ?? '';
            }

            $settings[$name] = self::convertDiviValueToWpc($value, $type);
        }

        return $settings;
    }

    /**
     * Convert a single Divi value back to WPOS format.
     */
    private static function convertDiviValueToWpc($value, string $type) {
        switch ($type) {
            case 'switcher':
                return ($value === 'on') ? 'yes' : '';

            case 'slider':
            case 'number':
                if ($type === 'slider') {
                    $numeric = is_numeric($value) ? (float) $value : 0;
                    return ['size' => $numeric, 'unit' => 'px'];
                }
                return $value;

            case 'media':
                if (is_string($value)) {
                    if ($value === '') {
                        return ['id' => 0, 'url' => ''];
                    }
                    // Look up attachment ID so Twig templates that do
                    // {{ media.id|attachment_image }} (or anything keyed on
                    // ID) work for images selected via the Divi field.
                    // attachment_url_to_postid returns 0 if not found —
                    // graceful degradation, no fatal.
                    $attachmentId = function_exists('attachment_url_to_postid')
                        ? (int) attachment_url_to_postid($value)
                        : 0;
                    return ['id' => $attachmentId, 'url' => $value];
                }
                return $value;

            case 'dimensions':
                // Divi custom_padding format: "T|R|B|L"
                if (is_string($value) && strpos($value, '|') !== false) {
                    $parts = explode('|', $value);
                    return [
                        'top'    => $parts[0] ?? '',
                        'right'  => $parts[1] ?? '',
                        'bottom' => $parts[2] ?? '',
                        'left'   => $parts[3] ?? '',
                        'unit'   => 'px',
                    ];
                }
                return $value;

            case 'repeater':
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    return is_array($decoded) ? $decoded : [];
                }
                return is_array($value) ? $value : [];

            case 'url':
                if (is_string($value)) {
                    return ['url' => $value];
                }
                return $value;

            case 'gallery':
                if (is_string($value) && !empty($value)) {
                    return array_map('intval', explode(',', $value));
                }
                return is_array($value) ? $value : [];

            default:
                return $value;
        }
    }

    /**
     * Convert a WPOS default value to Divi format.
     */
    private static function convertDefaultToDivi($default, string $type): string {
        switch ($type) {
            case 'switcher':
                return ($default === 'yes' || $default === true || $default === '1') ? 'on' : 'off';

            case 'slider':
                if (is_array($default) && isset($default['size'])) {
                    return (string) $default['size'];
                }
                return (string) $default;

            case 'media':
                if (is_array($default) && isset($default['url'])) {
                    return $default['url'];
                }
                return '';

            case 'dimensions':
                if (is_array($default)) {
                    $t = $default['top'] ?? '';
                    $r = $default['right'] ?? '';
                    $b = $default['bottom'] ?? '';
                    $l = $default['left'] ?? '';
                    return "{$t}|{$r}|{$b}|{$l}";
                }
                return '';

            case 'repeater':
                return is_array($default) ? wp_json_encode($default) : '';

            case 'gallery':
                if (is_array($default)) {
                    return implode(',', $default);
                }
                return (string) $default;

            case 'url':
                if (is_array($default) && isset($default['url'])) {
                    return $default['url'];
                }
                return (string) ($default ?? '');

            default:
                return (string) ($default ?? '');
        }
    }

    /**
     * Add type-specific Divi field properties.
     */
    private static function addTypeSpecificProps(array $field, array $control, string $type): array {
        switch ($type) {
            case 'number':
            case 'slider':
                $min  = $control['min'] ?? ($control['range']['min'] ?? '0');
                $max  = $control['max'] ?? ($control['range']['max'] ?? '100');
                $step = $control['step'] ?? ($control['range']['step'] ?? '1');
                $field['range_settings'] = [
                    'min'  => (string) $min,
                    'max'  => (string) $max,
                    'step' => (string) $step,
                ];
                if ($type === 'slider' && !empty($control['size_units'])) {
                    $field['allowed_units'] = $control['size_units'];
                }
                break;

            case 'select':
                if (!empty($control['options'])) {
                    $field['options'] = $control['options'];
                }
                break;

            case 'switcher':
                $field['options'] = [
                    'off' => esc_html__('No', 'ai-agent-for-wpos'),
                    'on'  => esc_html__('Yes', 'ai-agent-for-wpos'),
                ];
                break;

            case 'media':
                $field['upload_button_text'] = esc_html__('Choose Image', 'ai-agent-for-wpos');
                $field['choose_text']        = esc_html__('Choose an Image', 'ai-agent-for-wpos');
                $field['update_text']        = esc_html__('Set As Image', 'ai-agent-for-wpos');
                break;

            case 'wysiwyg':
                $field['option_category'] = 'basic_option';
                break;

            case 'dimensions':
                $field['mobile_options'] = true;
                break;
        }

        return $field;
    }

    /**
     * Resolve the Divi tab slug for a control.
     */
    private static function resolveTab(array $control, string $inheritedTab = 'content'): string {
        return TabNormalizer::toDivi($control['tab'] ?? null, $inheritedTab);
    }

    /**
     * Flatten nested controls (recurse into sections) into a flat list.
     */
    private static function flattenControls(array $controls): array {
        $flat = [];
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                $flat = array_merge($flat, self::flattenControls($control['controls']));
            } else {
                $flat[] = $control;
            }
        }
        return $flat;
    }
}
