<?php
namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

/**
 * Maps WPOS group controls to Divi's get_advanced_fields_config() structure.
 *
 * Handles: typography, border, box_shadow, background, text_shadow.
 * Converts WPOS CSS selectors ({{WRAPPER}}, #{{uc_id}}) to Divi's %%order_class%%.
 */
class DiviAdvancedFieldMapper {

    /**
     * Map widget controls to Divi advanced_fields_config.
     *
     * @param array $controls Widget controls (may be nested in sections)
     * @return array Divi advanced_fields_config
     */
    public static function mapControls(array $controls): array {
        $flat = self::flattenControls($controls);

        $config = [
            // Always enable responsive visibility toggle
            'disabled_on' => [
                'include' => true,
            ],
            // Always enable margin/padding with !important
            'margin_padding' => [
                'css' => [
                    'important' => 'all',
                ],
            ],
        ];

        foreach ($flat as $control) {
            $type = $control['type'] ?? '';
            $name = $control['name'] ?? '';

            if (empty($name)) {
                continue;
            }

            switch ($type) {
                case 'typography':
                    $selector = self::convertSelector($control['selector'] ?? '%%order_class%%');
                    if (!isset($config['fonts'])) {
                        $config['fonts'] = [];
                    }
                    $config['fonts'][$name] = [
                        'label' => $control['label'] ?? ucfirst(str_replace('_', ' ', $name)),
                        'css'   => [
                            'main' => $selector,
                        ],
                    ];
                    // Add font size range if specified
                    if (!empty($control['range'])) {
                        $config['fonts'][$name]['font_size'] = [
                            'range_settings' => [
                                'min'  => (string) ($control['range']['min'] ?? '1'),
                                'max'  => (string) ($control['range']['max'] ?? '100'),
                                'step' => (string) ($control['range']['step'] ?? '1'),
                            ],
                        ];
                    }
                    break;

                case 'border':
                    $selector = self::convertSelector($control['selector'] ?? '%%order_class%%');
                    if (!isset($config['borders'])) {
                        $config['borders'] = [];
                    }
                    $config['borders'][$name] = [
                        'label_prefix' => $control['label'] ?? ucfirst(str_replace('_', ' ', $name)),
                        'css' => [
                            'main' => [
                                'border_radii'  => $selector,
                                'border_styles' => $selector,
                            ],
                        ],
                    ];
                    break;

                case 'box_shadow':
                    $selector = self::convertSelector($control['selector'] ?? '%%order_class%%');
                    if (!isset($config['box_shadow'])) {
                        $config['box_shadow'] = [];
                    }
                    $config['box_shadow'][$name] = [
                        'label' => $control['label'] ?? ucfirst(str_replace('_', ' ', $name)),
                        'css'   => [
                            'main' => $selector,
                        ],
                    ];
                    break;

                case 'background':
                    $selector = self::convertSelector($control['selector'] ?? '%%order_class%%');
                    // Divi only supports one background config entry
                    $config['background'] = [
                        'css' => [
                            'main' => $selector,
                        ],
                    ];
                    break;

                case 'text_shadow':
                    $selector = self::convertSelector($control['selector'] ?? '%%order_class%%');
                    if (!isset($config['text_shadow'])) {
                        $config['text_shadow'] = [];
                    }
                    $config['text_shadow'][$name] = [
                        'label' => $control['label'] ?? ucfirst(str_replace('_', ' ', $name)),
                        'css'   => [
                            'main' => $selector,
                        ],
                    ];
                    break;
            }
        }

        // Disable groups that are not used by this widget
        if (!isset($config['fonts'])) {
            $config['fonts'] = false;
        }
        if (!isset($config['background'])) {
            $config['background'] = false;
        }

        return $config;
    }

    /**
     * Convert WPOS CSS selector to Divi selector format.
     *
     * WPOS uses: "{{WRAPPER}} .title" or "#{{uc_id}} .title"
     * Divi uses:     "%%order_class%% .title"
     *
     * @param string $selector WPOS selector
     * @return string Divi selector
     */
    private static function convertSelector(string $selector): string {
        $selector = str_replace('{{WRAPPER}}', '%%order_class%%', $selector);
        // Handle #{{uc_id}} pattern (with optional # prefix)
        $selector = preg_replace('/#?\{\{uc_id\}\}/', '%%order_class%%', $selector);
        return $selector;
    }

    /**
     * Flatten nested controls (recurse into sections).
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
