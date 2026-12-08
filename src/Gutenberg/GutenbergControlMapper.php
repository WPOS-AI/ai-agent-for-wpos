<?php
/**
 * Gutenberg Control Mapper
 *
 * Maps EWB widget controls to Gutenberg block attributes and control configurations.
 *
 * @package WPOS
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

/**
 * Maps EWB controls to Gutenberg equivalents
 */
class GutenbergControlMapper {

    /**
     * Map of EWB control types to Gutenberg attribute types
     */
    private const TYPE_MAP = [
        // Simple text controls
        'text'           => 'string',
        'textarea'       => 'string',
        'wysiwyg'        => 'string',
        'code'           => 'string',
        'hidden'         => 'string',

        // Numeric controls
        'number'         => 'number',

        // Boolean controls
        'switcher'       => 'boolean',

        // Selection controls
        'select'         => 'string',
        'select2'        => 'string',
        'choose'         => 'string',
        'radio'          => 'string',

        // Color controls
        'color'          => 'string',

        // Media controls - objects with id and url
        'image'          => 'object',
        'media'          => 'object',
        'gallery'        => 'array',
        'icon'           => 'object',
        'icons'          => 'object',

        // Complex controls - objects
        'slider'         => 'object',
        'dimensions'     => 'object',
        'gaps'           => 'object',
        'url'            => 'object',
        'link'           => 'object',
        'date_time'      => 'string',

        // Group controls - objects with multiple properties
        'typography'     => 'object',
        'border'         => 'object',
        'background'     => 'object',
        'box_shadow'     => 'object',
        'text_shadow'    => 'object',
        'image_size'     => 'object',
        'css_filter'     => 'object',
        'position'       => 'object',

        // Repeater - array of objects
        'repeater'       => 'array',
    ];

    /**
     * Map of EWB control types to Gutenberg component names
     */
    private const COMPONENT_MAP = [
        'text'           => 'TextControl',
        'textarea'       => 'TextareaControl',
        'wysiwyg'        => 'RichText',
        'number'         => 'NumberControl',
        'code'           => 'CodeControl',
        'hidden'         => 'HiddenControl',

        'select'         => 'SelectControl',
        'select2'        => 'ComboboxControl',
        'choose'         => 'ButtonGroup',
        'radio'          => 'RadioControl',

        'switcher'       => 'ToggleControl',

        'color'          => 'ColorControl',

        'image'          => 'MediaControl',
        'media'          => 'MediaControl',
        'gallery'        => 'GalleryControl',
        'icon'           => 'IconControl',
        'icons'          => 'IconControl',

        'slider'         => 'SliderControl',
        'dimensions'     => 'DimensionsControl',
        'gaps'           => 'GapsControl',
        'url'            => 'LinkControl',
        'link'           => 'LinkControl',
        'date_time'      => 'DateTimeControl',

        'typography'     => 'TypographyControl',
        'border'         => 'BorderControl',
        'background'     => 'BackgroundControl',
        'box_shadow'     => 'BoxShadowControl',
        'text_shadow'    => 'TextShadowControl',
        'image_size'     => 'ImageSizeControl',
        'css_filter'     => 'CssFilterControl',
        'position'       => 'PositionControl',

        'repeater'       => 'RepeaterControl',

        // Structure controls
        'section'        => 'PanelBody',
        'tab'            => 'TabPanel',
        'heading'        => 'Heading',
        'divider'        => 'Divider',
    ];

    /**
     * Convert EWB controls to Gutenberg block attributes schema
     *
     * @param array $controls EWB control definitions
     * @return array Gutenberg attributes schema
     */
    public function mapControlsToAttributes(array $controls): array {
        $attributes = [];

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // If it's a structure control (section/tab), process its nested controls
            if ($this->isStructureControl($type) && isset($control['controls']) && is_array($control['controls'])) {
                $nestedAttributes = $this->mapControlsToAttributes($control['controls']);
                $attributes = array_merge($attributes, $nestedAttributes);
                continue;
            }

            $name = $control['name'] ?? '';
            if (empty($name)) {
                continue;
            }

            $attributes[$name] = $this->mapSingleAttribute($control);
        }

        return $attributes;
    }

    /**
     * Map a single control to its Gutenberg attribute definition
     *
     * @param array $control EWB control definition
     * @return array Gutenberg attribute definition
     */
    private function mapSingleAttribute(array $control): array {
        $type = $control['type'] ?? 'text';
        $gutenbergType = self::TYPE_MAP[$type] ?? 'string';

        $attribute = [
            'type' => $gutenbergType,
        ];

        // Add default value if specified
        if (isset($control['default'])) {
            $attribute['default'] = $this->normalizeDefault($control['default'], $type);
        }

        return $attribute;
    }

    /**
     * Normalize default value based on control type
     *
     * @param mixed  $default Default value
     * @param string $type    Control type
     * @return mixed Normalized default
     */
    private function normalizeDefault($default, string $type) {
        switch ($type) {
            case 'switcher':
                return $default === 'yes' || $default === true || $default === '1';

            case 'slider':
                // Ensure slider default is object with size and unit
                if (is_array($default)) {
                    return $default;
                }
                return ['size' => $default, 'unit' => 'px'];

            case 'image':
            case 'media':
                // Ensure media default is object with id and url
                if (is_array($default)) {
                    return $default;
                }
                return ['id' => 0, 'url' => ''];

            case 'link':
            case 'url':
                // Ensure link default is object
                if (is_array($default)) {
                    return $default;
                }
                return ['url' => $default ?? '', 'is_external' => false, 'nofollow' => false];

            case 'gallery':
            case 'repeater':
                return is_array($default) ? $default : [];

            case 'typography':
                return is_array($default) ? $default : [];

            case 'dimensions':
                if (is_array($default)) {
                    return $default;
                }
                return [
                    'top'      => '',
                    'right'    => '',
                    'bottom'   => '',
                    'left'     => '',
                    'unit'     => 'px',
                    'isLinked' => true,
                ];

            default:
                return $default;
        }
    }

    /**
     * Get control configurations for JavaScript
     *
     * @param array $controls EWB control definitions
     * @return array Control configurations for JS
     */
    public function getControlsConfig(array $controls): array {
        $result = [];

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // Handle sections/tabs - include them with their nested controls
            if ($this->isStructureControl($type)) {
                $sectionConfig = [
                    'name' => $control['name'] ?? '',
                    'type' => $type,
                    'component' => $type === 'section' ? 'PanelBody' : 'TabPanel',
                    'label' => $control['label'] ?? '',
                    'isOpen' => true,
                ];

                // Recursively process nested controls
                if (isset($control['controls']) && is_array($control['controls'])) {
                    $sectionConfig['controls'] = $this->getControlsConfig($control['controls']);
                }

                $result[] = $sectionConfig;
            } else {
                // Regular control
                $mapped = $this->mapSingleControl($control);
                if ($mapped !== null) {
                    $result[] = $mapped;
                }
            }
        }

        return $result;
    }

    /**
     * Map a single control to its JavaScript configuration
     *
     * @param array $control EWB control definition
     * @return array|null JS control configuration
     */
    public function mapSingleControl(array $control): ?array {
        $type = $control['type'] ?? '';

        // Skip unsupported control types
        if (empty($type) || $type === 'raw_html') {
            return null;
        }

        $component = self::COMPONENT_MAP[$type] ?? null;
        if (!$component) {
            return null;
        }

        $config = [
            'name'      => $control['name'] ?? '',
            'type'      => $type,
            'component' => $component,
            'label'     => $control['label'] ?? '',
        ];

        // Add optional properties
        if (!empty($control['description'])) {
            $config['help'] = $control['description'];
        }

        if (isset($control['default'])) {
            $config['default'] = $this->normalizeDefault($control['default'], $type);
        }

        if (!empty($control['placeholder'])) {
            $config['placeholder'] = $control['placeholder'];
        }

        // Type-specific properties
        $config = $this->addTypeSpecificProps($config, $control);

        // Add condition if present
        if (!empty($control['condition'])) {
            $config['condition'] = $control['condition'];
        }

        return $config;
    }

    /**
     * Add type-specific properties to control config
     *
     * @param array $config  Current config
     * @param array $control Original control
     * @return array Updated config
     */
    private function addTypeSpecificProps(array $config, array $control): array {
        $type = $control['type'] ?? '';

        switch ($type) {
            case 'select':
            case 'select2':
            case 'radio':
            case 'choose':
                if (!empty($control['options'])) {
                    $config['options'] = $this->formatSelectOptions($control['options']);
                }
                if (!empty($control['multiple'])) {
                    $config['multiple'] = true;
                }
                break;

            case 'number':
            case 'slider':
                if (isset($control['min'])) {
                    $config['min'] = $control['min'];
                }
                if (isset($control['max'])) {
                    $config['max'] = $control['max'];
                }
                if (isset($control['step'])) {
                    $config['step'] = $control['step'];
                }
                if (!empty($control['size_units'])) {
                    $config['units'] = $control['size_units'];
                }
                break;

            case 'color':
                if (!empty($control['alpha'])) {
                    $config['enableAlpha'] = true;
                }
                break;

            case 'image':
            case 'media':
                if (!empty($control['media_types'])) {
                    $config['allowedTypes'] = $control['media_types'];
                }
                break;

            case 'gallery':
                $config['multiple'] = true;
                if (!empty($control['media_types'])) {
                    $config['allowedTypes'] = $control['media_types'];
                }
                break;

            case 'link':
            case 'url':
                if (isset($control['show_external'])) {
                    $config['showExternal'] = $control['show_external'];
                }
                if (isset($control['show_nofollow'])) {
                    $config['showNofollow'] = $control['show_nofollow'];
                }
                break;

            case 'repeater':
                if (!empty($control['fields']) && is_array($control['fields'])) {
                    $config['fields'] = $this->getControlsConfig($control['fields']);
                }
                if (!empty($control['title_field'])) {
                    $config['titleField'] = $control['title_field'];
                }
                break;

            case 'typography':
                $config['fields'] = [
                    'font_family', 'font_size', 'font_weight',
                    'line_height', 'letter_spacing', 'text_transform',
                    'text_decoration', 'font_style',
                ];
                if (!empty($control['typography_fields'])) {
                    $config['fields'] = $control['typography_fields'];
                }
                break;

            case 'dimensions':
                $config['sides'] = ['top', 'right', 'bottom', 'left'];
                if (!empty($control['allowed_dimensions'])) {
                    $config['sides'] = $control['allowed_dimensions'];
                }
                if (!empty($control['size_units'])) {
                    $config['units'] = $control['size_units'];
                }
                break;

            case 'border':
                $config['fields'] = ['width', 'style', 'color', 'radius'];
                break;

            case 'background':
                $config['fields'] = ['color', 'image', 'position', 'size', 'repeat', 'attachment'];
                break;

            case 'box_shadow':
            case 'text_shadow':
                $config['fields'] = ['color', 'horizontal', 'vertical', 'blur', 'spread'];
                break;

            case 'css_filter':
                $config['fields'] = ['brightness', 'contrast', 'saturation', 'hue', 'blur', 'opacity'];
                break;

            case 'section':
                $config['isOpen'] = !empty($control['expanded']) || ($control['expanded'] ?? true);
                break;

            case 'tab':
                if (!empty($control['tabs'])) {
                    $config['tabs'] = $control['tabs'];
                }
                break;
        }

        return $config;
    }

    /**
     * Format select options for Gutenberg
     *
     * @param array $options EWB options array
     * @return array Gutenberg options format
     */
    private function formatSelectOptions(array $options): array {
        $formatted = [];

        foreach ($options as $value => $label) {
            if (is_array($label)) {
                // Already in object format
                $formatted[] = $label;
            } else {
                $formatted[] = [
                    'value' => (string) $value,
                    'label' => $label,
                ];
            }
        }

        return $formatted;
    }

    /**
     * Check if control type is a structure control (non-data)
     *
     * @param string $type Control type
     * @return bool
     */
    private function isStructureControl(string $type): bool {
        return in_array($type, ['section', 'tab', 'heading', 'divider', 'popover_toggle'], true);
    }

    /**
     * Map Elementor icon class to Dashicon or SVG
     *
     * @param string $elementorIcon Elementor icon class (e.g., 'eicon-code')
     * @return string Dashicon name or SVG
     */
    public function mapIcon(string $elementorIcon): string {
        // Map common Elementor icons to Dashicons
        $iconMap = [
            'eicon-code'           => 'editor-code',
            'eicon-text'           => 'editor-textcolor',
            'eicon-image'          => 'format-image',
            'eicon-gallery'        => 'format-gallery',
            'eicon-video'          => 'video-alt3',
            'eicon-button'         => 'button',
            'eicon-heading'        => 'heading',
            'eicon-divider'        => 'minus',
            'eicon-spacer'         => 'editor-expand',
            'eicon-icon'           => 'star-filled',
            'eicon-star'           => 'star-filled',
            'eicon-form'           => 'feedback',
            'eicon-posts-grid'     => 'grid-view',
            'eicon-posts-carousel' => 'slides',
            'eicon-post-list'      => 'list-view',
            'eicon-slider-push'    => 'slides',
            'eicon-accordion'      => 'editor-justify',
            'eicon-tabs'           => 'table-col-after',
            'eicon-toggle'         => 'editor-ul',
            'eicon-menu-bar'       => 'menu',
            'eicon-nav-menu'       => 'menu-alt',
            'eicon-search'         => 'search',
            'eicon-social-icons'   => 'share',
            'eicon-map'            => 'location-alt',
            'eicon-counter'        => 'performance',
            'eicon-countdown'      => 'clock',
            'eicon-animation'      => 'visibility',
            'eicon-kit-details'    => 'info',
        ];

        // Remove 'eicon-' prefix if present
        $key = str_replace('eicon-', '', $elementorIcon);

        // Return mapped icon or default
        return $iconMap[$elementorIcon] ?? $iconMap['eicon-' . $key] ?? 'block-default';
    }

    /**
     * Get list of supported control types
     *
     * @return array
     */
    public function getSupportedTypes(): array {
        return array_keys(self::TYPE_MAP);
    }

    /**
     * Get component name for a control type
     *
     * @param string $type EWB control type
     * @return string|null Gutenberg component name
     */
    public function getComponentName(string $type): ?string {
        return self::COMPONENT_MAP[$type] ?? null;
    }
}
