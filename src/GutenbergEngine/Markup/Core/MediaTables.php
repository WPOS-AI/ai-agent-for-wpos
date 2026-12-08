<?php
/**
 * block.json data of the Media generator blocks, WordPress 7.1.5, as the editor registers them
 * (wp.blocks.getBlockType(name).supports and the attribute defaults, recorded by
 * spec/gutenberg-engine/tools/wp-runtime; MediaTest compares SUPPORTS with the oracle fixtures). The generator
 * is pure (02 §3), so it carries the supports it was proven with instead of reading the registry; a site whose
 * types differ has another fingerprint and does not use it (Markup\Fingerprint).
 *
 * Owner: GB-GEN-MEDIA (P3-M). Generated data.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

final class MediaTables
{
    /** @var array<string, array> block => supports */
    public const SUPPORTS = [
        'core/image' => [
            'interactivity' => true,
            'align' => [
                'left',
                'center',
                'right',
                'wide',
                'full',
            ],
            'anchor' => true,
            'color' => [
                'text' => false,
                'background' => false,
            ],
            'filter' => [
                'duotone' => true,
            ],
            'spacing' => [
                'margin' => true,
            ],
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'width' => true,
                '__experimentalSkipSerialization' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                    'width' => true,
                ],
            ],
            'shadow' => [
                '__experimentalSkipSerialization' => true,
            ],
        ],
        'core/gallery' => [
            'anchor' => true,
            'align' => true,
            '__experimentalBorder' => [
                'radius' => true,
                'color' => true,
                'width' => true,
                'style' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'radius' => true,
                ],
            ],
            'html' => false,
            'units' => [
                'px',
                'em',
                'rem',
                'vh',
                'vw',
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                'blockGap' => [
                    'sides' => [
                        'horizontal',
                        'vertical',
                    ],
                    '__experimentalDefault' => 'var( --wp--style--gallery-gap-default, var( --gallery-block--gutter-size, var( --wp--style--block-gap, 0.5em ) ) )',
                ],
                '__experimentalDefaultControls' => [
                    'blockGap' => true,
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'color' => [
                'text' => false,
                'background' => true,
                'gradients' => true,
            ],
            'layout' => [
                'allowSwitching' => false,
                'allowInheriting' => false,
                'allowEditing' => false,
                'default' => [
                    'type' => 'flex',
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'listView' => true,
        ],
        'core/video' => [
            'anchor' => true,
            'align' => true,
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/audio' => [
            'anchor' => true,
            'align' => true,
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/file' => [
            'anchor' => true,
            'align' => true,
            'spacing' => [
                'margin' => true,
                'padding' => true,
            ],
            'color' => [
                'gradients' => true,
                'link' => true,
                'text' => false,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'link' => true,
                ],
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
            'interactivity' => true,
        ],
        'core/embed' => [
            'anchor' => true,
            'align' => true,
            'spacing' => [
                'margin' => true,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
    ];

    /** @var array<string, array> block => attribute defaults */
    public const DEFAULTS = [
        'core/image' => [
            'alt' => '',
            'isDecorative' => false,
        ],
        'core/gallery' => [
            'images' => [],
            'ids' => [],
            'navigationButtonType' => 'icon',
            'shortCodeTransforms' => [],
            'imageCrop' => true,
            'randomOrder' => false,
            'fixedHeight' => true,
            'sizeSlug' => 'large',
            'allowResize' => false,
            'aspectRatio' => 'auto',
        ],
        'core/video' => [
            'controls' => true,
            'preload' => 'metadata',
            'tracks' => [],
        ],
        'core/audio' => [],
        'core/file' => [
            'showDownloadButton' => true,
            'previewHeight' => 600,
        ],
        'core/embed' => [
            'allowResponsive' => true,
            'responsive' => false,
            'previewable' => true,
        ],
    ];
}
