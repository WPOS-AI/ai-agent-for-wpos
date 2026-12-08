<?php
/**
 * block.json data of the Text generator blocks, WordPress 7.1.5, as the editor registers them
 * (wp.blocks.getBlockType(name).supports and the attribute defaults, recorded by
 * spec/gutenberg-engine/tools/wp-runtime; TextTest compares SUPPORTS with the oracle fixtures). The generator
 * is pure (02 §3), so it carries the supports it was proven with instead of reading the registry; a site whose
 * types differ has another fingerprint and does not use it (Markup\Fingerprint).
 *
 * Owner: GB-GEN-TEXT (P3-M). Generated data.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

final class TextTables
{
    /** @var array<string, array> block => supports */
    public const SUPPORTS = [
        'core/paragraph' => [
            'align' => [
                'wide',
                'full',
            ],
            'splitting' => true,
            'anchor' => true,
            'className' => false,
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
            ],
            'color' => [
                'gradients' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                'textAlign' => true,
                'textColumns' => true,
                'textIndent' => true,
                '__experimentalFontFamily' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalFontStyle' => true,
                '__experimentalFontWeight' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalTextTransform' => true,
                '__experimentalWritingMode' => true,
                'fitText' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            '__experimentalSelector' => 'p',
            '__unstablePasteTextInline' => true,
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/heading' => [
            'align' => [
                'wide',
                'full',
            ],
            'anchor' => true,
            'className' => true,
            'splitting' => true,
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
            ],
            'color' => [
                'gradients' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                'textAlign' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontStyle' => true,
                '__experimentalFontWeight' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalWritingMode' => true,
                'fitText' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            '__unstablePasteTextInline' => true,
            '__experimentalSlashInserter' => true,
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/list' => [
            'anchor' => true,
            'html' => false,
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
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
            'color' => [
                'gradients' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            '__unstablePasteTextInline' => true,
            '__experimentalOnMerge' => true,
            '__experimentalSlashInserter' => true,
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'listView' => true,
        ],
        'core/list-item' => [
            'anchor' => true,
            'html' => false,
            'className' => false,
            'splitting' => true,
            '__experimentalBorder' => [
                'color' => true,
                'radius' => true,
                'style' => true,
                'width' => true,
            ],
            'color' => [
                'gradients' => true,
                'link' => true,
                'background' => true,
                '__experimentalDefaultControls' => [
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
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
        ],
        'core/quote' => [
            'anchor' => true,
            'align' => [
                'left',
                'right',
                'wide',
                'full',
            ],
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
            'dimensions' => [
                'minHeight' => true,
                '__experimentalDefaultControls' => [
                    'minHeight' => false,
                ],
            ],
            '__experimentalOnEnter' => true,
            '__experimentalOnMerge' => true,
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
            'color' => [
                'gradients' => true,
                'heading' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'layout' => [
                'allowEditing' => false,
            ],
            'spacing' => [
                'blockGap' => true,
                'padding' => true,
                'margin' => true,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/pullquote' => [
            'anchor' => true,
            'align' => [
                'left',
                'right',
                'wide',
                'full',
            ],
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
                'background' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'dimensions' => [
                'minHeight' => true,
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                'textAlign' => true,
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
            '__experimentalStyle' => [
                'typography' => [
                    'fontSize' => '1.5em',
                    'lineHeight' => '1.6',
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/code' => [
            'align' => [
                'wide',
            ],
            'anchor' => true,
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
            'spacing' => [
                'margin' => [
                    'top',
                    'bottom',
                ],
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            '__experimentalBorder' => [
                'radius' => true,
                'color' => true,
                'width' => true,
                'style' => true,
                '__experimentalDefaultControls' => [
                    'width' => true,
                    'color' => true,
                ],
            ],
            'color' => [
                'text' => true,
                'background' => true,
                'gradients' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/preformatted' => [
            'anchor' => true,
            'color' => [
                'gradients' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'padding' => true,
                'margin' => true,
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
        ],
        'core/verse' => [
            'anchor' => true,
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
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'dimensions' => [
                'minHeight' => true,
                '__experimentalDefaultControls' => [
                    'minHeight' => false,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                '__experimentalFontFamily' => true,
                'lineHeight' => true,
                'textAlign' => true,
                '__experimentalFontStyle' => true,
                '__experimentalFontWeight' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalWritingMode' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            '__experimentalBorder' => [
                'radius' => true,
                'width' => true,
                'color' => true,
                'style' => true,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/details' => [
            '__experimentalOnEnter' => true,
            'align' => [
                'wide',
                'full',
            ],
            'anchor' => true,
            'color' => [
                'gradients' => true,
                'link' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            '__experimentalBorder' => [
                'color' => true,
                'width' => true,
                'style' => true,
            ],
            'html' => false,
            'spacing' => [
                'margin' => true,
                'padding' => true,
                'blockGap' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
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
            'layout' => [
                'allowEditing' => false,
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
            'allowedBlocks' => true,
        ],
        'core/table' => [
            'anchor' => true,
            'align' => true,
            'color' => [
                '__experimentalSkipSerialization' => true,
                'gradients' => true,
                '__experimentalDefaultControls' => [
                    'background' => true,
                    'text' => true,
                ],
            ],
            'spacing' => [
                'margin' => true,
                'padding' => true,
                '__experimentalDefaultControls' => [
                    'margin' => false,
                    'padding' => false,
                ],
            ],
            'typography' => [
                'fontSize' => true,
                'lineHeight' => true,
                '__experimentalFontFamily' => true,
                '__experimentalFontStyle' => true,
                '__experimentalFontWeight' => true,
                '__experimentalLetterSpacing' => true,
                '__experimentalTextTransform' => true,
                '__experimentalTextDecoration' => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            '__experimentalBorder' => [
                '__experimentalSkipSerialization' => true,
                'color' => true,
                'style' => true,
                'width' => true,
                '__experimentalDefaultControls' => [
                    'color' => true,
                    'style' => true,
                    'width' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/separator' => [
            'anchor' => true,
            'align' => [
                'center',
                'wide',
                'full',
            ],
            'color' => [
                'enableContrastChecker' => false,
                '__experimentalSkipSerialization' => true,
                'gradients' => true,
                'background' => true,
                'text' => false,
                '__experimentalDefaultControls' => [
                    'background' => true,
                ],
            ],
            'spacing' => [
                'margin' => [
                    'top',
                    'bottom',
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
        'core/spacer' => [
            'anchor' => true,
            'spacing' => [
                'margin' => [
                    'top',
                    'bottom',
                ],
                '__experimentalDefaultControls' => [
                    'margin' => true,
                ],
            ],
            'interactivity' => [
                'clientNavigation' => true,
            ],
        ],
    ];

    /** @var array<string, array> block => attribute defaults */
    public const DEFAULTS = [
        'core/paragraph' => [
            'dropCap' => false,
        ],
        'core/heading' => [
            'level' => 2,
        ],
        'core/list' => [
            'ordered' => false,
            'values' => '',
        ],
        'core/list-item' => [],
        'core/quote' => [
            'value' => '',
        ],
        'core/pullquote' => [],
        'core/code' => [],
        'core/preformatted' => [],
        'core/verse' => [],
        'core/details' => [
            'showContent' => false,
        ],
        'core/table' => [
            'hasFixedLayout' => true,
            'head' => [],
            'body' => [],
            'foot' => [],
        ],
        'core/separator' => [
            'opacity' => 'alpha-channel',
            'tagName' => 'hr',
        ],
        'core/spacer' => [
            'height' => '100px',
        ],
    ];
}
