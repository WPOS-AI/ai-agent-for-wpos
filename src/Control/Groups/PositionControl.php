<?php
/**
 * Position Control Group
 *
 * Provides positioning controls for absolute/relative positioning
 *
 * @package WPOS
 */

namespace WPOS\Control\Groups;

defined('ABSPATH') || exit;

use Elementor\Controls_Manager;

/**
 * Position Control Group
 *
 * Adds controls for CSS positioning: position type, offsets (top/right/bottom/left), and z-index
 */
class PositionControl {

    /**
     * Add position controls to a widget
     *
     * @param \Elementor\Widget_Base $widget Widget instance
     * @param array $config Control configuration
     * @return void
     */
    public static function addControls($widget, array $config): void {
        $name = $config['name'] ?? 'position';
        $label = $config['label'] ?? 'Position';
        $selector = $config['selector'] ?? '{{WRAPPER}}';
        $responsive = $config['responsive'] ?? false;
        $excludePosition = $config['exclude_position'] ?? [];

        // Position type control
        if (!in_array('position', $excludePosition)) {
            $positionName = $name . '_type';
            $widget->add_control(
                $positionName,
                [
                    'label' => $label . ' Type',
                    'type' => Controls_Manager::SELECT,
                    'default' => 'relative',
                    'options' => [
                        'static' => __('Static', 'ai-agent-for-wpos'),
                        'relative' => __('Relative', 'ai-agent-for-wpos'),
                        'absolute' => __('Absolute', 'ai-agent-for-wpos'),
                        'fixed' => __('Fixed', 'ai-agent-for-wpos'),
                        'sticky' => __('Sticky', 'ai-agent-for-wpos'),
                    ],
                    'selectors' => [
                        $selector => 'position: {{VALUE}};',
                    ],
                    'render_type' => 'template',
                ]
            );
        }

        // Top offset
        if (!in_array('top', $excludePosition)) {
            $topName = $name . '_top';
            if ($responsive) {
                $widget->add_responsive_control(
                    $topName,
                    [
                        'label' => __('Top Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'top: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            } else {
                $widget->add_control(
                    $topName,
                    [
                        'label' => __('Top Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'top: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            }
        }

        // Right offset
        if (!in_array('right', $excludePosition)) {
            $rightName = $name . '_right';
            if ($responsive) {
                $widget->add_responsive_control(
                    $rightName,
                    [
                        'label' => __('Right Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'right: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            } else {
                $widget->add_control(
                    $rightName,
                    [
                        'label' => __('Right Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'right: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            }
        }

        // Bottom offset
        if (!in_array('bottom', $excludePosition)) {
            $bottomName = $name . '_bottom';
            if ($responsive) {
                $widget->add_responsive_control(
                    $bottomName,
                    [
                        'label' => __('Bottom Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'bottom: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            } else {
                $widget->add_control(
                    $bottomName,
                    [
                        'label' => __('Bottom Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'bottom: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            }
        }

        // Left offset
        if (!in_array('left', $excludePosition)) {
            $leftName = $name . '_left';
            if ($responsive) {
                $widget->add_responsive_control(
                    $leftName,
                    [
                        'label' => __('Left Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'left: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            } else {
                $widget->add_control(
                    $leftName,
                    [
                        'label' => __('Left Offset', 'ai-agent-for-wpos'),
                        'type' => Controls_Manager::SLIDER,
                        'size_units' => ['px', 'em', '%', 'vw', 'vh'],
                        'range' => [
                            'px' => ['min' => -1000, 'max' => 1000, 'step' => 1],
                            'em' => ['min' => -100, 'max' => 100, 'step' => 0.1],
                            '%' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vw' => ['min' => -100, 'max' => 100, 'step' => 1],
                            'vh' => ['min' => -100, 'max' => 100, 'step' => 1],
                        ],
                        'selectors' => [
                            $selector => 'left: {{SIZE}}{{UNIT}};',
                        ],
                        'condition' => [
                            $name . '_type!' => 'static',
                        ],
                        'render_type' => 'template',
                    ]
                );
            }
        }

        // Z-index control
        if (!in_array('z_index', $excludePosition)) {
            $zIndexName = $name . '_z_index';
            $widget->add_control(
                $zIndexName,
                [
                    'label' => __('Z-Index', 'ai-agent-for-wpos'),
                    'type' => Controls_Manager::NUMBER,
                    'min' => -999,
                    'max' => 999,
                    'step' => 1,
                    'selectors' => [
                        $selector => 'z-index: {{VALUE}};',
                    ],
                    'condition' => [
                        $name . '_type!' => 'static',
                    ],
                    'render_type' => 'template',
                ]
            );
        }
    }

    /**
     * Parse position control configuration
     *
     * @param array $config Raw control configuration
     * @return array Parsed configuration for Gutenberg
     */
    public static function parseConfig(array $config): array {
        $name = $config['name'] ?? 'position';
        $responsive = $config['responsive'] ?? false;

        return [
            'type' => 'position',
            'name' => $name,
            'label' => $config['label'] ?? 'Position',
            'responsive' => $responsive,
            'selector' => $config['selector'] ?? '{{WRAPPER}}',
            'controls' => [
                $name . '_type',
                $name . '_top',
                $name . '_right',
                $name . '_bottom',
                $name . '_left',
                $name . '_z_index',
            ],
        ];
    }
}
