<?php
/**
 * block.json data of the Layout generator blocks, WordPress 7.1.5, as the editor registers them
 * (wp.blocks.getBlockType(name).supports and the attribute defaults, recorded by
 * spec/gutenberg-engine/tools/wp-runtime; LayoutTest compares SUPPORTS with the oracle fixtures). The generator
 * is pure (02 §3), so it carries the supports it was proven with instead of reading the registry; a site whose
 * types differ has another fingerprint and does not use it (Markup\Fingerprint).
 *
 * Owner: GB-GEN-LAYOUT (P3-M). Generated data.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

final class LayoutTables
{
    /** @var array<string, array> block => supports */
    public const SUPPORTS = [
        'core/group' => [
            '__experimentalOnEnter' => true,
            '__experimentalOnMerge' => true,
            '__experimentalSettings' => true,
            'align' => [
                'wide',
                'full',
            ],
            'anchor' => true,
            'ariaLabel' => true,
            'html' => false,
            'background' => [
                'backgroundImage' => true,
                'backgroundSize' => true,
                'gradient' => true,
                '__experimentalDefaultControls' => [
                    'backgroundImage' => true,
                    'gradient' => true,
                ],
            ],
            'color' => [
                'gradients' => true,
                'heading' => true,
                'button' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'shadow' => true,
            'spacing' => [
                'margin' => [
                    'top',
                    'bottom',
                ],
                'padding' => true,
                'blockGap' => true,
                '__experimentalDefaultControls' => [
                    'padding' => true,
                    'blockGap' => true,
                ],
            ],
            'dimensions' => [
                'minHeight' => true,
                'minWidth' => true,
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'position' => [
                'sticky' => true,
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'layout' => [
                'allowSizingOnChildren' => true,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/columns' => [
            'anchor' => true,
            'align' => [
                'wide',
                'full',
            ],
            'html' => false,
            'color' => [
                'gradients' => true,
                'link' => true,
                'heading' => true,
                'button' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'blockGap' => [
                    '__experimentalDefault' => '2em',
                    'sides' => [
                        'horizontal',
                        'vertical',
                    ],
                ],
                'margin' => [
                    'top',
                    'bottom',
                ],
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'padding' => true,
                    'blockGap' => true,
                ],
            ],
            'layout' => [
                'allowSwitching' => false,
                'allowInheriting' => false,
                'allowEditing' => false,
                'default' => [
                    'type' => 'flex',
                    'flexWrap' => 'nowrap',
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'shadow' => true,
        ],
        'core/column' => [
            '__experimentalOnEnter' => true,
            'anchor' => true,
            'reusable' => false,
            'html' => false,
            'color' => [
                'gradients' => true,
                'heading' => true,
                'button' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'shadow' => true,
            'spacing' => [
                'blockGap' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'padding' => true,
                    'blockGap' => true,
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'layout' => true,
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/cover' => [
            'anchor' => true,
            'align' => true,
            'html' => false,
            'shadow' => true,
            'spacing' => [
                'padding' => true,
                'margin' => [
                    'top',
                    'bottom',
                ],
                'blockGap' => true,
                '__experimentalDefaultControls' => [
                    'padding' => true,
                    'blockGap' => true,
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'color' => [
                'heading' => true,
                'text' => true,
                'background' => false,
                '__experimentalSkipSerialization' => [
                    'gradients',
                ],
                'enableContrastChecker' => false,
            ],
            'dimensions' => [
                'aspectRatio' => true,
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'layout' => [
                'allowJustification' => false,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'filter' => [
                'duotone' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/media-text' => [
            'anchor' => true,
            'align' => [
                'wide',
                'full',
            ],
            'html' => false,
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'color' => [
                'gradients' => true,
                'heading' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/buttons' => [
            'anchor' => true,
            'align' => [
                'wide',
                'full',
            ],
            'html' => false,
            '__experimentalExposeControlsToChildren' => true,
            'color' => [
                'gradients' => true,
                'text' => false,
                '__experimentalDefaultControls' => [
                    'background' => true,
                ],
            ],
            'spacing' => [
                'blockGap' => [
                    'horizontal',
                    'vertical',
                ],
                'padding' => true,
                'margin' => [
                    'top',
                    'bottom',
                ],
                '__experimentalDefaultControls' => [
                    'blockGap' => true,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'layout' => [
                'allowSwitching' => false,
                'allowInheriting' => false,
                'default' => [
                    'type' => 'flex',
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'listView' => true,
            'contentRole' => true,
        ],
        'core/button' => [
            'anchor' => true,
            'splitting' => true,
            'align' => false,
            'alignWide' => false,
            'color' => [
                '__experimentalSkipSerialization' => true,
                'gradients' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'dimensions' => [
                'width' => true,
                '__experimentalSkipSerialization' => [
                    'width',
                ],
                '__experimentalDefaultControls' => [
                    'width' => true,
                ],
            ],
            'typography' => [
                '__experimentalSkipSerialization' => [
                    'fontSize',
                    'lineHeight',
                    'textAlign',
                    'fontFamily',
                    'fontWeight',
                    'fontStyle',
                    'textTransform',
                    'textDecoration',
                    'letterSpacing',
                ],
                'fontSize' => true,
                'lineHeight' => true,
                'textAlign' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontWeight' => true,
                '__experimentalFontStyle' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalWritingMode' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'reusable' => false,
            'shadow' => [
                '__experimentalSkipSerialization' => true,
            ],
            'spacing' => [
                '__experimentalSkipSerialization' => true,
                'padding' => [
                    'horizontal',
                    'vertical',
                ],
                '__experimentalDefaultControls' => [
                    'padding' => true,
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
                '__experimentalSkipSerialization' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/social-links' => [
            'align' => [
                'left',
                'center',
                'right',
            ],
            'anchor' => true,
            'html' => false,
            '__experimentalExposeControlsToChildren' => true,
            'layout' => [
                'allowSwitching' => false,
                'allowInheriting' => false,
                'allowVerticalAlignment' => false,
                'default' => [
                    'type' => 'flex',
                ],
            ],
            'color' => [
                'enableContrastChecker' => false,
                'background' => true,
                'gradients' => true,
                'text' => false,
                '__experimentalDefaultControls' => [
                    'background' => false,
                ],
            ],
            'spacing' => [
                'blockGap' => [
                    'horizontal',
                    'vertical',
                ],
                'margin' => true,
                'padding' => true,
                'units' => [
                    'px',
                    'em',
                    'rem',
                    'vh',
                    'vw',
                ],
                '__experimentalDefaultControls' => [
                    'blockGap' => true,
                    'margin' => true,
                    'padding' => false,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            '__experimentalBorder' => [
                'radius' => true,
                'color' => true,
                'width' => true,
                'style' => true,
                '__experimentalDefaultControls' => [
                    'radius' => true,
                    'color' => true,
                    'width' => true,
                    'style' => true,
                ],
            ],
            'contentRole' => true,
            'listView' => true,
        ],
    ];

    /** @var array<string, array> block => attribute defaults */
    public const DEFAULTS = [
        'core/group' => [
            'tagName' => 'div',
        ],
        'core/columns' => [
            'isStackedOnMobile' => true,
        ],
        'core/column' => [],
        'core/cover' => [
            'useFeaturedImage' => false,
            'alt' => '',
            'hasParallax' => false,
            'isRepeated' => false,
            'dimRatio' => 100,
            'backgroundType' => 'image',
            'isDark' => true,
            'tagName' => 'div',
            'allowedVideoProviders' => [
                'youtube',
                'vimeo',
                'videopress',
                'animoto',
                'tiktok',
                'wordpress-tv',
            ],
        ],
        'core/media-text' => [
            'align' => 'none',
            'mediaAlt' => '',
            'mediaPosition' => 'left',
            'mediaWidth' => 50,
            'isStackedOnMobile' => true,
            'useFeaturedImage' => false,
        ],
        'core/buttons' => [],
        'core/button' => [
            'tagName' => 'a',
            'type' => 'button',
        ],
        'core/social-links' => [
            'openInNewTab' => false,
            'showLabels' => false,
        ],
    ];
}
