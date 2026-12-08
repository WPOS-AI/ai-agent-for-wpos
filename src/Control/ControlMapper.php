<?php
/**
 * Control Mapper
 *
 * @package WPOS
 */

namespace WPOS\Control;

defined('ABSPATH') || exit;

use Elementor\Widget_Base;
use Elementor\Controls_Manager;
use Elementor\Repeater;

/**
 * Maps JSON control configuration to Elementor controls
 */
class ControlMapper {

    /**
     * Widget instance
     */
    private Widget_Base $widget;

    /**
     * Whether a controls section is currently open on the widget. Elementor
     * calls wp_die() (uncatchable, ends the request) when a section is started
     * inside another, or a control is added outside any section, so the mapper
     * tracks this itself and never lets either happen.
     */
    private bool $sectionOpen = false;

    /**
     * Whether the open section was opened by the mapper itself (to hold loose
     * controls) rather than declared by the widget. A declared section closes
     * an auto one; a declared section nested in another is flattened into it.
     */
    private bool $sectionAuto = false;

    /**
     * How many auto sections have been opened, for unique section ids.
     */
    private int $autoSections = 0;

    /**
     * Section ids the widget declares itself, so an auto section never takes
     * one (two sections with one id would overwrite each other's controls).
     *
     * @var array<string,true>
     */
    private array $declaredSectionIds = [];

    /**
     * Constructor
     *
     * @param Widget_Base $widget Elementor widget instance
     */
    public function __construct(Widget_Base $widget) {
        $this->widget = $widget;
    }

    /**
     * Map controls from configuration array
     *
     * @param array $controls Control configuration
     */
    public function mapControls(array $controls): void {
        $this->sectionOpen = false;
        $this->sectionAuto = false;
        $this->autoSections = 0;
        $this->declaredSectionIds = [];
        $this->collectSectionIds($controls);

        try {
            foreach ($controls as $control) {
                // A stored control list can hold junk (strings, numbers, null).
                if (!is_array($control)) {
                    continue;
                }

                // Anything that is not itself a section needs one around it:
                // loose controls (with or without other sections alongside) are
                // gathered into an auto "Content" section.
                if (!ControlTypes::isSection($this->typeOf($control))) {
                    $this->ensureSection();
                }

                $this->mapControl($control);
            }
        } catch (\Throwable $e) {
            // Leave the widget balanced: the caller's fallback (an error notice
            // section) would otherwise start a section inside this open one,
            // which is the wp_die() this class exists to avoid.
            $this->closeSection();
            throw $e;
        }

        $this->closeSection();
    }

    /**
     * Open an auto "Content" section unless one is already open.
     */
    private function ensureSection(): void {
        if ($this->sectionOpen) {
            return;
        }

        do {
            $this->autoSections++;
            $id = $this->autoSections === 1 ? 'ewb_content_section' : 'ewb_content_section_' . $this->autoSections;
        } while (isset($this->declaredSectionIds[$id]));

        $this->widget->start_controls_section(
            $id,
            [
                'label' => __('Content', 'ai-agent-for-wpos'),
                'tab' => Controls_Manager::TAB_CONTENT,
            ]
        );
        $this->sectionOpen = true;
        $this->sectionAuto = true;
    }

    /**
     * Names of the controls in a list, at any depth.
     *
     * @param array $controls Control list
     * @return string[]
     */
    private function controlNames(array $controls): array {
        $names = [];
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $name = $control['name'] ?? $control['id'] ?? null;
            if (is_scalar($name)) {
                $names[] = (string) $name;
            }
            if (is_array($control['controls'] ?? null)) {
                $names = array_merge($names, $this->controlNames($control['controls']));
            }
        }
        return $names;
    }

    /**
     * Remember the ids of every declared section, at any depth.
     *
     * @param array $controls Control list
     */
    private function collectSectionIds(array $controls): void {
        foreach ($controls as $control) {
            if (!is_array($control) || !ControlTypes::isSection($this->typeOf($control))) {
                continue;
            }
            $id = $control['name'] ?? $control['id'] ?? null;
            if (is_scalar($id) && (string) $id !== '') {
                $this->declaredSectionIds[(string) $id] = true;
            }
            if (is_array($control['controls'] ?? null)) {
                $this->collectSectionIds($control['controls']);
            }
        }
    }

    /**
     * Close the open section, if any.
     */
    private function closeSection(): void {
        if ($this->sectionOpen) {
            $this->widget->end_controls_section();
        }
        $this->sectionOpen = false;
        $this->sectionAuto = false;
    }

    /**
     * A control's type as a string ('' when it is missing or not a string).
     *
     * @param array $control Control configuration
     * @return string
     */
    private function typeOf(array $control): string {
        $type = $control['type'] ?? '';
        return is_string($type) ? $type : '';
    }

    /**
     * Map a single control or section
     *
     * @param array $control Control configuration
     */
    private function mapControl(array $control): void {
        $type = $this->typeOf($control);

        // Handle sections
        if (ControlTypes::isSection($type)) {
            $this->mapSection($control);
            return;
        }

        // Handle group controls
        if (ControlTypes::isGroupControl($type)) {
            $this->mapGroupControl($control);
            return;
        }

        // Handle repeater
        if (strtolower($type) === 'repeater') {
            $this->mapRepeater($control);
            return;
        }

        // Handle regular controls
        $this->mapRegularControl($control);
    }

    /**
     * Map a section with its controls
     *
     * A section declared inside another declared section is flattened into
     * it: its controls are mapped into the enclosing section and its own tab
     * is not used (the enclosing section's tab wins). This is what the
     * Gutenberg, Divi, atomic and Twig paths do with the same widget, and it
     * avoids Elementor's wp_die() on a nested start_controls_section().
     *
     * @param array $section Section configuration
     */
    private function mapSection(array $section): void {
        $controls = is_array($section['controls'] ?? null) ? $section['controls'] : [];

        if ($this->sectionOpen && !$this->sectionAuto) {
            foreach ($controls as $control) {
                if (is_array($control)) {
                    $this->mapControl($control);
                }
            }
            return;
        }

        // A declared section ends the auto section that was gathering loose controls.
        $this->closeSection();

        $section_id = $section['name'] ?? $section['id'] ?? 'section_' . uniqid();
        $section_id = is_scalar($section_id) ? (string) $section_id : 'section_' . uniqid();
        // Elementor keeps sections and controls in one stack, so a section
        // named like one of its own controls (the seeded team/testimonials/FAQ
        // widgets: section 'members' holding repeater 'members') made Elementor
        // refuse the control. A section id is never saved in content.
        if (in_array($section_id, $this->controlNames($controls), true)) {
            $section_id .= '_section';
        }
        $tab = ControlTypes::getTab($section['tab'] ?? 'content');

        $this->widget->start_controls_section(
            $section_id,
            [
                'label' => is_scalar($section['label'] ?? null) ? (string) $section['label'] : 'Section',
                'tab' => $tab,
            ]
        );
        $this->sectionOpen = true;
        $this->sectionAuto = false;

        // Map controls within section
        foreach ($controls as $control) {
            if (is_array($control)) {
                $this->mapControl($control);
            }
        }

        $this->closeSection();
    }

    /**
     * Map a regular control
     *
     * @param array $control Control configuration
     */
    private function mapRegularControl(array $control): void {
        $rawType = $control['type'] ?? 'text';
        $type = is_string($rawType) ? ControlTypes::getElementorType($rawType) : null;

        // Unknown types, and structural markers ('section' / 'tab' map to
        // '_section' / '_tab': they are not real Elementor controls).
        if ($type === null || $type[0] === '_') {
            return;
        }

        $name = $control['name'] ?? 'control_' . uniqid();
        $args = $this->buildControlArgs($control, $type);

        // Check for responsive control
        if (!empty($control['responsive'])) {
            $this->widget->add_responsive_control($name, $args);
        } else {
            $this->widget->add_control($name, $args);
        }
    }

    /**
     * Map a group control
     *
     * @param array $control Control configuration
     */
    private function mapGroupControl(array $control): void {
        $class = ControlTypes::getGroupControlClass($control['type']);

        if ($class === null) {
            return;
        }

        // Special handling for position control (custom implementation)
        if ($control['type'] === 'position') {
            $config = [
                'name' => $control['name'] ?? 'position',
                'label' => $control['label'] ?? 'Position',
                'selector' => $control['selector'] ?? '{{WRAPPER}}',
                'responsive' => $control['responsive'] ?? false,
                'exclude_position' => $control['exclude'] ?? [],
            ];
            $class::addControls($this->widget, $config);
            return;
        }

        $name = $control['name'] ?? 'group_' . uniqid();

        $args = [
            'name' => $name,
            'label' => $control['label'] ?? '',
            'selector' => $control['selector'] ?? '{{WRAPPER}}',
        ];

        // Add condition if present
        if (!empty($control['condition'])) {
            $args['condition'] = $control['condition'];
        }

        // Add exclude for typography
        if (!empty($control['exclude'])) {
            $args['exclude'] = $control['exclude'];
        }

        // Add fields_options for customizing group fields
        if (!empty($control['fields_options'])) {
            $args['fields_options'] = $control['fields_options'];
        }

        $this->widget->add_group_control($class::get_type(), $args);
    }

    /**
     * Map a repeater control
     *
     * @param array $control Control configuration
     */
    private function mapRepeater(array $control): void {
        $name = $control['name'] ?? 'items';
        $repeater = new Repeater();

        // Add fields to repeater
        $fields = is_array($control['fields'] ?? null) ? $control['fields'] : [];
        foreach ($fields as $field) {
            if (is_array($field)) {
                $this->mapRepeaterField($repeater, $field);
            }
        }

        $title_field = $control['title_field'] ?? '';

        $this->widget->add_control(
            $name,
            [
                'label' => $control['label'] ?? 'Items',
                'type' => Controls_Manager::REPEATER,
                'fields' => $repeater->get_controls(),
                'default' => is_array($control['default'] ?? null) ? $control['default'] : [],
                'title_field' => $title_field,
                'prevent_empty' => $control['prevent_empty'] ?? false,
            ]
        );
    }

    /**
     * Map a field within a repeater
     *
     * @param Repeater $repeater Repeater instance
     * @param array $field Field configuration
     */
    private function mapRepeaterField(Repeater $repeater, array $field): void {
        $rawType = $field['type'] ?? 'text';
        $type = is_string($rawType) ? ControlTypes::getElementorType($rawType) : null;

        if ($type === null || $type[0] === '_') {
            return;
        }

        $name = $field['name'] ?? 'field_' . uniqid();
        $args = $this->buildControlArgs($field, $type);

        $repeater->add_control($name, $args);
    }

    /**
     * Build control arguments array
     *
     * @param array $control Control configuration
     * @param string $type Elementor control type
     * @return array
     */
    private function buildControlArgs(array $control, string $type): array {
        $args = [
            'type' => $type,
            'label' => $control['label'] ?? '',
        ];

        // Default value. Controls whose value is an array (slider, dimensions,
        // ...) are given a scalar default often enough (`default: 10`) that it
        // is coerced to the shape Elementor expects: handing it through makes
        // Elementor raise a TypeError while building the panel.
        if (isset($control['default'])) {
            $default = $this->coerceDefault($control['default'], $type);
            if ($default !== null) {
                $args['default'] = $default;
            }
        }

        // Placeholder
        if (!empty($control['placeholder'])) {
            $args['placeholder'] = $control['placeholder'];
        }

        // Description
        if (!empty($control['description'])) {
            $args['description'] = $control['description'];
        }

        // Label block
        if (isset($control['label_block'])) {
            $args['label_block'] = (bool) $control['label_block'];
        }

        // Separator
        if (!empty($control['separator'])) {
            $args['separator'] = $control['separator'];
        }

        // Condition
        if (!empty($control['condition'])) {
            $args['condition'] = $control['condition'];
        }

        // Conditions (advanced)
        if (!empty($control['conditions'])) {
            $args['conditions'] = $control['conditions'];
        }

        // Selectors for CSS binding
        if (!empty($control['selectors'])) {
            $args['selectors'] = $control['selectors'];
        }

        // Selector (shorthand)
        if (!empty($control['selector'])) {
            $args['selector'] = $control['selector'];
        }

        // Force preview refresh for style controls
        // Controls with selectors affect visual appearance and need template re-render
        if (!empty($control['selectors']) || !empty($control['selector'])) {
            $args['render_type'] = 'template';
        }

        // Also force refresh for content controls that affect HTML structure
        $contentTypes = [
            \Elementor\Controls_Manager::TEXT,
            \Elementor\Controls_Manager::TEXTAREA,
            \Elementor\Controls_Manager::WYSIWYG,
            \Elementor\Controls_Manager::CODE,
            \Elementor\Controls_Manager::MEDIA,
            \Elementor\Controls_Manager::GALLERY,
            \Elementor\Controls_Manager::URL,
        ];
        if (in_array($type, $contentTypes)) {
            $args['render_type'] = 'template';
        }

        // Add type-specific args
        $args = $this->addTypeSpecificArgs($args, $control, $type);

        return $args;
    }

    /**
     * Add type-specific arguments
     *
     * @param array $args Base arguments
     * @param array $control Control configuration
     * @param string $type Elementor control type
     * @return array
     */
    private function addTypeSpecificArgs(array $args, array $control, string $type): array {
        switch ($type) {
            case Controls_Manager::SELECT:
            case Controls_Manager::SELECT2:
                $args['options'] = is_array($control['options'] ?? null) ? $control['options'] : [];
                if ($type === Controls_Manager::SELECT2) {
                    $args['multiple'] = $control['multiple'] ?? false;
                    // A multiple select holds a list; a lone scalar default is one item of it.
                    if (!empty($args['multiple']) && isset($args['default']) && !is_array($args['default'])) {
                        $args['default'] = [$args['default']];
                    }
                }
                break;

            case Controls_Manager::CHOOSE:
                $args['options'] = $this->buildChooseOptions(is_array($control['options'] ?? null) ? $control['options'] : []);
                $args['toggle'] = $control['toggle'] ?? true;
                break;

            case Controls_Manager::SLIDER:
                $args['range'] = $control['range'] ?? [
                    'px' => ['min' => 0, 'max' => 100, 'step' => 1],
                ];
                $args['size_units'] = $control['size_units'] ?? ['px', 'em', '%'];
                break;

            case Controls_Manager::DIMENSIONS:
                $args['size_units'] = $control['size_units'] ?? ['px', 'em', '%'];
                $args['allowed_dimensions'] = $control['allowed_dimensions'] ?? ['top', 'right', 'bottom', 'left'];
                break;

            case Controls_Manager::GAPS:
                $args['size_units'] = $control['size_units'] ?? ['px', 'em', '%', 'rem'];
                // GAPS control has row and column properties
                break;

            case Controls_Manager::NUMBER:
                if (isset($control['min'])) $args['min'] = $control['min'];
                if (isset($control['max'])) $args['max'] = $control['max'];
                if (isset($control['step'])) $args['step'] = $control['step'];
                break;

            case Controls_Manager::MEDIA:
                $args['media_types'] = $control['media_types'] ?? ['image'];
                if (!empty($control['dynamic'])) {
                    $args['dynamic'] = ['active' => true];
                }
                // Elementor expects MEDIA default as array, not string
                if (isset($args['default']) && !is_array($args['default'])) {
                    $args['default'] = [
                        'url' => is_string($args['default']) ? $args['default'] : '',
                        'id' => '',
                    ];
                }
                break;

            case Controls_Manager::GALLERY:
                $args['show_label'] = $control['show_label'] ?? true;
                break;

            case Controls_Manager::ICONS:
                $args['fa4compatibility'] = $control['fa4compatibility'] ?? '';
                $args['skin'] = $control['skin'] ?? 'inline';
                break;

            case Controls_Manager::URL:
                $args['show_external'] = $control['show_external'] ?? true;
                // Handle default - convert string to array format if needed
                $default = $control['default'] ?? '';
                if (is_string($default)) {
                    $args['default'] = [
                        'url' => $default,
                        'is_external' => false,
                        'nofollow' => false,
                    ];
                } elseif (is_array($default)) {
                    $args['default'] = array_merge([
                        'url' => '',
                        'is_external' => false,
                        'nofollow' => false,
                    ], $default);
                } else {
                    $args['default'] = [
                        'url' => '',
                        'is_external' => false,
                        'nofollow' => false,
                    ];
                }
                if (!empty($control['dynamic'])) {
                    $args['dynamic'] = ['active' => true];
                }
                break;

            case Controls_Manager::SWITCHER:
                $args['return_value'] = $control['return_value'] ?? 'yes';
                $args['label_on'] = $control['label_on'] ?? __('Yes', 'ai-agent-for-wpos');
                $args['label_off'] = $control['label_off'] ?? __('No', 'ai-agent-for-wpos');
                break;

            case Controls_Manager::COLOR:
                if (!empty($control['global'])) {
                    $args['global'] = $control['global'];
                }
                if (!empty($control['alpha'])) {
                    $args['alpha'] = true;
                }
                break;

            case Controls_Manager::CODE:
                $args['language'] = $control['language'] ?? 'html';
                $args['rows'] = $control['rows'] ?? 10;
                break;

            case Controls_Manager::RAW_HTML:
                $args['raw'] = $control['raw'] ?? $control['content'] ?? '';
                $args['content_classes'] = $control['content_classes'] ?? '';
                break;

            case Controls_Manager::HEADING:
                $args['separator'] = $control['separator'] ?? 'before';
                break;

            case Controls_Manager::DATE_TIME:
                $args['picker_options'] = $control['picker_options'] ?? [];
                break;

            case Controls_Manager::ANIMATION:
            case Controls_Manager::EXIT_ANIMATION:
                // No special args needed
                break;
        }

        // Add dynamic tag support
        if (!empty($control['dynamic'])) {
            $args['dynamic'] = is_array($control['dynamic']) ? $control['dynamic'] : ['active' => true];
        }

        // Add global support
        if (isset($control['global'])) {
            $args['global'] = $control['global'];
        }

        // Add render type
        if (!empty($control['render_type'])) {
            $args['render_type'] = $control['render_type'];
        }

        // Add frontend available
        if (isset($control['frontend_available'])) {
            $args['frontend_available'] = $control['frontend_available'];
        }

        return $args;
    }

    /**
     * Coerce a control's default to the shape its Elementor type expects.
     *
     * Only the array-valued types are touched; a scalar that cannot be read
     * as a usable value for them (e.g. the string "big" on a slider) yields
     * null, meaning "no default", rather than a shape Elementor would choke on.
     *
     * @param mixed  $default Raw default from the widget config
     * @param string $type    Elementor control type
     * @return mixed The default to use, or null to leave it out
     */
    private function coerceDefault($default, string $type) {
        switch ($type) {
            case Controls_Manager::SLIDER:
                if (is_array($default)) {
                    return $default;
                }
                if (is_int($default) || is_float($default) || (is_string($default) && is_numeric($default))) {
                    return ['size' => $default + 0, 'unit' => 'px'];
                }
                if (is_string($default) && preg_match('/^\s*(-?\d*\.?\d+)\s*(px|em|rem|%|vh|vw|vmin|vmax|pt)?\s*$/i', $default, $m)) {
                    return ['size' => $m[1] + 0, 'unit' => strtolower($m[2] ?? '') ?: 'px'];
                }
                return null;

            case Controls_Manager::DIMENSIONS:
                if (is_array($default)) {
                    return $default;
                }
                if (is_int($default) || is_float($default) || (is_string($default) && is_numeric($default))) {
                    $v = $default + 0;
                    return ['top' => $v, 'right' => $v, 'bottom' => $v, 'left' => $v, 'unit' => 'px', 'isLinked' => true];
                }
                return null;

            case Controls_Manager::GAPS:
                if (is_array($default)) {
                    return $default;
                }
                if (is_int($default) || is_float($default) || (is_string($default) && is_numeric($default))) {
                    $v = $default + 0;
                    return ['row' => $v, 'column' => $v, 'unit' => 'px', 'isLinked' => true];
                }
                return null;

            case Controls_Manager::ICONS:
                if (is_array($default)) {
                    return $default;
                }
                return is_string($default) ? ['value' => $default, 'library' => ''] : null;

            case Controls_Manager::GALLERY:
            case Controls_Manager::REPEATER:
                return is_array($default) ? $default : [];
        }

        return $default;
    }

    /**
     * Build choose control options
     *
     * @param array $options Raw options
     * @return array
     */
    private function buildChooseOptions(array $options): array {
        $built = [];

        foreach ($options as $key => $option) {
            if (is_string($option)) {
                // Simple format: 'left' => 'Left'
                $built[$key] = [
                    'title' => $option,
                    'icon' => 'eicon-' . $key,
                ];
            } elseif (is_array($option)) {
                // Full format
                $built[$key] = [
                    'title' => $option['title'] ?? $option['label'] ?? $key,
                    'icon' => $option['icon'] ?? 'eicon-' . $key,
                ];
            }
        }

        return $built;
    }
}
