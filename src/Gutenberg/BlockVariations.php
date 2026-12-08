<?php
/**
 * Block Variations Manager
 *
 * Manages pre-designed layout variations for Gutenberg blocks
 *
 * @package WPOS
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

use WPOS\Widget\WidgetDefinition;

/**
 * Provides pre-designed variations for widgets as Gutenberg block patterns
 */
class BlockVariations {

    /**
     * Get variations for a widget
     *
     * @param WidgetDefinition $definition Widget definition
     * @return array Array of block variations
     */
    public static function getVariations(WidgetDefinition $definition): array {
        $widgetName = $definition->getName();

        // Check if widget has custom variations defined
        $customVariations = $definition->getMetadata('variations') ?? [];
        if (!empty($customVariations)) {
            return self::processVariations($customVariations, $widgetName);
        }

        // Check for built-in variations based on widget name or type
        $builtInVariations = self::getBuiltInVariations($widgetName);
        if (!empty($builtInVariations)) {
            return self::processVariations($builtInVariations, $widgetName);
        }

        // No variations available
        return [];
    }

    /**
     * Get built-in variations for common widget patterns
     *
     * @param string $widgetName Widget name
     * @return array Array of variation definitions
     */
    private static function getBuiltInVariations(string $widgetName): array {
        // Hero section variations
        if (strpos($widgetName, 'hero') !== false) {
            return [
                [
                    'name' => 'hero-centered',
                    'title' => __('Centered Hero', 'ai-agent-for-wpos'),
                    'description' => __('Hero with centered text and call-to-action', 'ai-agent-for-wpos'),
                    'icon' => 'align-center',
                    'isDefault' => true,
                    'attributes' => [
                        'align' => 'center',
                        'text_align' => 'center',
                        'heading_size' => 'xxl',
                    ],
                    'innerBlocks' => [],
                ],
                [
                    'name' => 'hero-split',
                    'title' => __('Split Layout Hero', 'ai-agent-for-wpos'),
                    'description' => __('Hero with text on left, image on right', 'ai-agent-for-wpos'),
                    'icon' => 'columns',
                    'attributes' => [
                        'layout' => 'split',
                        'align' => 'wide',
                        'text_align' => 'left',
                    ],
                    'innerBlocks' => [],
                ],
                [
                    'name' => 'hero-fullscreen',
                    'title' => __('Fullscreen Hero', 'ai-agent-for-wpos'),
                    'description' => __('Full viewport height hero section', 'ai-agent-for-wpos'),
                    'icon' => 'cover-image',
                    'attributes' => [
                        'height' => '100vh',
                        'align' => 'full',
                        'text_align' => 'center',
                    ],
                    'innerBlocks' => [],
                ],
            ];
        }

        // Card/testimonial variations
        if (strpos($widgetName, 'card') !== false || strpos($widgetName, 'testimonial') !== false) {
            return [
                [
                    'name' => 'card-basic',
                    'title' => __('Basic Card', 'ai-agent-for-wpos'),
                    'description' => __('Simple card with image, title, and description', 'ai-agent-for-wpos'),
                    'icon' => 'id-alt',
                    'isDefault' => true,
                    'attributes' => [
                        'style' => 'basic',
                        'image_position' => 'top',
                    ],
                ],
                [
                    'name' => 'card-horizontal',
                    'title' => __('Horizontal Card', 'ai-agent-for-wpos'),
                    'description' => __('Card with image on the side', 'ai-agent-for-wpos'),
                    'icon' => 'align-pull-left',
                    'attributes' => [
                        'style' => 'horizontal',
                        'image_position' => 'left',
                    ],
                ],
                [
                    'name' => 'card-overlay',
                    'title' => __('Overlay Card', 'ai-agent-for-wpos'),
                    'description' => __('Card with text overlaying the image', 'ai-agent-for-wpos'),
                    'icon' => 'cover-image',
                    'attributes' => [
                        'style' => 'overlay',
                        'overlay_opacity' => 0.5,
                    ],
                ],
            ];
        }

        // Grid/listing variations
        if (strpos($widgetName, 'grid') !== false || strpos($widgetName, 'posts') !== false || strpos($widgetName, 'list') !== false) {
            return [
                [
                    'name' => 'grid-2-col',
                    'title' => __('2 Column Grid', 'ai-agent-for-wpos'),
                    'description' => __('Grid with 2 columns', 'ai-agent-for-wpos'),
                    'icon' => 'grid-view',
                    'isDefault' => true,
                    'attributes' => [
                        'columns' => 2,
                        'columns_tablet' => 2,
                        'columns_mobile' => 1,
                    ],
                ],
                [
                    'name' => 'grid-3-col',
                    'title' => __('3 Column Grid', 'ai-agent-for-wpos'),
                    'description' => __('Grid with 3 columns', 'ai-agent-for-wpos'),
                    'icon' => 'grid-view',
                    'attributes' => [
                        'columns' => 3,
                        'columns_tablet' => 2,
                        'columns_mobile' => 1,
                    ],
                ],
                [
                    'name' => 'grid-4-col',
                    'title' => __('4 Column Grid', 'ai-agent-for-wpos'),
                    'description' => __('Grid with 4 columns', 'ai-agent-for-wpos'),
                    'icon' => 'grid-view',
                    'attributes' => [
                        'columns' => 4,
                        'columns_tablet' => 2,
                        'columns_mobile' => 1,
                    ],
                ],
            ];
        }

        // Feature/service box variations
        if (strpos($widgetName, 'feature') !== false || strpos($widgetName, 'service') !== false) {
            return [
                [
                    'name' => 'feature-icon-top',
                    'title' => __('Icon Top', 'ai-agent-for-wpos'),
                    'description' => __('Feature with icon above text', 'ai-agent-for-wpos'),
                    'icon' => 'star-filled',
                    'isDefault' => true,
                    'attributes' => [
                        'icon_position' => 'top',
                        'text_align' => 'center',
                    ],
                ],
                [
                    'name' => 'feature-icon-left',
                    'title' => __('Icon Left', 'ai-agent-for-wpos'),
                    'description' => __('Feature with icon beside text', 'ai-agent-for-wpos'),
                    'icon' => 'align-pull-left',
                    'attributes' => [
                        'icon_position' => 'left',
                        'text_align' => 'left',
                    ],
                ],
            ];
        }

        return [];
    }

    /**
     * Process and format variations for WordPress block editor
     *
     * @param array $variations Raw variation definitions
     * @param string $widgetName Widget name
     * @return array Processed variations
     */
    private static function processVariations(array $variations, string $widgetName): array {
        $processed = [];

        foreach ($variations as $variation) {
            if (empty($variation['name']) || empty($variation['title'])) {
                continue;
            }

            $processed[] = [
                'name' => $variation['name'],
                'title' => $variation['title'],
                'description' => $variation['description'] ?? '',
                'icon' => $variation['icon'] ?? 'admin-generic',
                'isDefault' => $variation['isDefault'] ?? false,
                'attributes' => $variation['attributes'] ?? [],
                'innerBlocks' => $variation['innerBlocks'] ?? [],
                'example' => $variation['example'] ?? null,
                'scope' => $variation['scope'] ?? ['inserter', 'transform'],
                'keywords' => $variation['keywords'] ?? [],
            ];
        }

        return $processed;
    }

    /**
     * Register variations for a widget block
     *
     * This generates JavaScript code to register block variations
     *
     * @param string $blockName Full block name (with namespace)
     * @param array $variations Array of variation definitions
     * @return string JavaScript code to register variations
     */
    public static function generateVariationScript(string $blockName, array $variations): string {
        if (empty($variations)) {
            return '';
        }

        $variationsJson = wp_json_encode($variations);
        $safeBlockName = esc_js($blockName);

        return "(function(wp) {
    const { registerBlockVariation } = wp.blocks;
    const variations = {$variationsJson};

    variations.forEach(function(variation) {
        registerBlockVariation('{$safeBlockName}', variation);
    });
})(window.wp);";
    }

    /**
     * Get example preview for a variation
     *
     * @param array $variation Variation definition
     * @param string $widgetName Widget name
     * @return array|null Example definition for preview
     */
    public static function getVariationExample(array $variation, string $widgetName): ?array {
        if (isset($variation['example'])) {
            return $variation['example'];
        }

        // Generate default example based on attributes
        return [
            'attributes' => $variation['attributes'] ?? [],
            'viewportWidth' => 1200,
        ];
    }
}
