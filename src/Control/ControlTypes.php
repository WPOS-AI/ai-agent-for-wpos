<?php
/**
 * Control Types Constants
 *
 * @package WPOS
 */

namespace WPOS\Control;

defined('ABSPATH') || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Typography;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Background;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Text_Shadow;
use Elementor\Group_Control_Image_Size;
use Elementor\Group_Control_Css_Filter;
use WPOS\Control\Groups\PositionControl;

/**
 * Control type mapping and constants
 */
class ControlTypes {

    /**
     * Map of simple config types to Elementor control types
     */
    const TYPE_MAP = [
        // Basic input types
        'text' => Controls_Manager::TEXT,
        'textarea' => Controls_Manager::TEXTAREA,
        'wysiwyg' => Controls_Manager::WYSIWYG,
        'number' => Controls_Manager::NUMBER,
        'hidden' => Controls_Manager::HIDDEN,
        'raw_html' => Controls_Manager::RAW_HTML,

        // Selection types
        'select' => Controls_Manager::SELECT,
        'select2' => Controls_Manager::SELECT2,
        'switcher' => Controls_Manager::SWITCHER,
        'choose' => Controls_Manager::CHOOSE,
        'button' => Controls_Manager::BUTTON,

        // Media types
        'image' => Controls_Manager::MEDIA,
        'media' => Controls_Manager::MEDIA,
        'gallery' => Controls_Manager::GALLERY,
        'icon' => Controls_Manager::ICONS,
        'icons' => Controls_Manager::ICONS,

        // Advanced types
        'color' => Controls_Manager::COLOR,
        'slider' => Controls_Manager::SLIDER,
        'dimensions' => Controls_Manager::DIMENSIONS,
        'gaps' => Controls_Manager::GAPS,
        'url' => Controls_Manager::URL,
        'link' => Controls_Manager::URL,
        'date_time' => Controls_Manager::DATE_TIME,
        'code' => Controls_Manager::CODE,
        'font' => Controls_Manager::FONT,
        'animation' => Controls_Manager::ANIMATION,
        'hover_animation' => Controls_Manager::HOVER_ANIMATION,
        'entrance_animation' => Controls_Manager::ANIMATION,
        'exit_animation' => Controls_Manager::EXIT_ANIMATION,

        // Repeater
        'repeater' => Controls_Manager::REPEATER,

        // Deprecated but still useful
        'heading' => Controls_Manager::HEADING,
        'divider' => Controls_Manager::DIVIDER,
        'popover_toggle' => Controls_Manager::POPOVER_TOGGLE,

        // Structure (not real controls but markers)
        'section' => '_section',
        'tab' => '_tab',
    ];

    /**
     * Group controls mapping
     */
    const GROUP_CONTROLS = [
        'typography' => Group_Control_Typography::class,
        'border' => Group_Control_Border::class,
        'background' => Group_Control_Background::class,
        'box_shadow' => Group_Control_Box_Shadow::class,
        'text_shadow' => Group_Control_Text_Shadow::class,
        'image_size' => Group_Control_Image_Size::class,
        'css_filter' => Group_Control_Css_Filter::class,
        'position' => PositionControl::class,
    ];

    /**
     * Tab mapping
     */
    const TAB_MAP = [
        'content' => Controls_Manager::TAB_CONTENT,
        'style' => Controls_Manager::TAB_STYLE,
        'advanced' => Controls_Manager::TAB_ADVANCED,
    ];

    /**
     * Get Elementor control type from config type
     *
     * @param string $type Config type
     * @return string|null Elementor control type or null if not found
     */
    public static function getElementorType(string $type): ?string {
        $type = strtolower($type);
        return self::TYPE_MAP[$type] ?? null;
    }

    /**
     * Check if type is a group control
     *
     * @param string $type Config type
     * @return bool
     */
    public static function isGroupControl(string $type): bool {
        return isset(self::GROUP_CONTROLS[strtolower($type)]);
    }

    /**
     * Get group control class
     *
     * @param string $type Config type
     * @return string|null
     */
    public static function getGroupControlClass(string $type): ?string {
        return self::GROUP_CONTROLS[strtolower($type)] ?? null;
    }

    /**
     * Get Elementor tab constant
     *
     * @param mixed $tab Tab name (anything else falls back to content)
     * @return string
     */
    public static function getTab($tab): string {
        return self::TAB_MAP[TabNormalizer::normalize($tab)];
    }

    /**
     * Check if type is a section marker
     *
     * @param string $type Config type
     * @return bool
     */
    public static function isSection(string $type): bool {
        return strtolower($type) === 'section';
    }

    /**
     * Get default value for a control type
     *
     * @param string $type Control type
     * @return mixed
     */
    public static function getDefaultValue(string $type) {
        $defaults = [
            'text' => '',
            'textarea' => '',
            'wysiwyg' => '',
            'number' => 0,
            'select' => '',
            'switcher' => '',
            'color' => '',
            'slider' => ['size' => 0, 'unit' => 'px'],
            'dimensions' => ['top' => '', 'right' => '', 'bottom' => '', 'left' => '', 'unit' => 'px', 'isLinked' => true],
            'gaps' => ['row' => '', 'column' => '', 'unit' => 'px', 'isLinked' => true],
            'url' => ['url' => '', 'is_external' => false, 'nofollow' => false],
            'image' => ['url' => '', 'id' => ''],
            'gallery' => [],
            'icon' => ['value' => '', 'library' => ''],
            'repeater' => [],
        ];

        return $defaults[strtolower($type)] ?? '';
    }

    /**
     * Get all available control types for documentation/UI
     *
     * @return array
     */
    public static function getAllTypes(): array {
        return [
            'Basic' => [
                'text' => 'Text Input',
                'textarea' => 'Textarea',
                'wysiwyg' => 'WYSIWYG Editor',
                'number' => 'Number',
                'hidden' => 'Hidden',
            ],
            'Selection' => [
                'select' => 'Dropdown Select',
                'select2' => 'Select2 (Searchable)',
                'switcher' => 'Toggle Switch',
                'choose' => 'Icon Choose',
            ],
            'Media' => [
                'image' => 'Image',
                'gallery' => 'Gallery',
                'icon' => 'Icon Picker',
            ],
            'Advanced' => [
                'color' => 'Color Picker',
                'slider' => 'Slider',
                'dimensions' => 'Dimensions',
                'gaps' => 'Gaps (Row/Column Spacing)',
                'url' => 'URL / Link',
                'date_time' => 'Date/Time',
                'code' => 'Code Editor',
            ],
            'Groups' => [
                'typography' => 'Typography',
                'border' => 'Border',
                'background' => 'Background',
                'box_shadow' => 'Box Shadow',
                'text_shadow' => 'Text Shadow',
            ],
            'Structure' => [
                'repeater' => 'Repeater',
                'divider' => 'Divider',
                'heading' => 'Heading',
            ],
        ];
    }
}
