<?php
/**
 * Text generators (02 §3, group Text): the save() markup of the core blocks in BLOCKS, ported from
 * packages/block-library/src/<block>/save.js (Gutenberg 89408c2b, the source of WordPress 7.1.5's
 * block-library.js) and proven byte-equal to the editor by the oracle fixtures
 * (tests/fixtures/gutenberg-engine/generators/7.1, TextTest).
 *
 * Not claimed (covers() false, the block goes to the materializer): rich-text values RichText does not
 * normalize. A table without rows saves nothing (save() returns null), so its markup is '' (a void delimiter).
 *
 * Owner: GB-GEN-TEXT. Spec: 02 §3, §6.2.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Markup\Element;
use WPOS\GutenbergEngine\Markup\RichText;
use WPOS\GutenbergEngine\Markup\Supports;

final class Text extends CoreGenerator
{
    /** 02 §3 coverage of this group. */
    public const BLOCKS = [
        'core/paragraph',
        'core/heading',
        'core/list',
        'core/list-item',
        'core/quote',
        'core/pullquote',
        'core/code',
        'core/preformatted',
        'core/verse',
        'core/details',
        'core/table',
        'core/separator',
        'core/spacer',
    ];

    protected static function supportsTable(): array
    {
        return TextTables::SUPPORTS;
    }

    protected static function defaultsTable(): array
    {
        return TextTables::DEFAULTS;
    }

    protected function render(string $name, array $a, int $n): string
    {
        switch ($name) {
            case 'core/paragraph':
                // paragraph/save.js: no drop cap with centred (or, in LTR, right) text. The engine writes LTR
                // content (isRTL() is the editor's locale direction).
                $textAlign = $a['style']['typography']['textAlign'] ?? null;
                $dropCap = ($textAlign === 'right' || $textAlign === 'center') ? false : ($a['dropCap'] ?? null);
                $props = $this->wrapper($name, $a, [
                    'className' => Supports::clsx([['has-drop-cap', self::truthy($dropCap)]]),
                    'dir' => $a['direction'] ?? null,
                ]);
                return Element::el('p', $props, $this->rich('content', $a['content'] ?? null));
            case 'core/heading':
                $level = $a['level'] ?? 2;
                return Element::el('h' . (is_int($level) ? $level : Element::number($level)), $this->wrapper($name, $a), $this->rich('content', $a['content'] ?? null));
            case 'core/list':
                $ordered = self::truthy($a['ordered'] ?? null);
                $type = $a['type'] ?? null;
                $props = $this->wrapper($name, $a, [
                    'reversed' => $a['reversed'] ?? null,
                    'start' => $a['start'] ?? null,
                    'style' => ['listStyleType' => $ordered && $type !== 'decimal' ? $type : null],
                ]);
                return Element::el($ordered ? 'ol' : 'ul', $props, self::slots($n));
            case 'core/list-item':
                return Element::el('li', $this->wrapper($name, $a), $this->rich('content', $a['content'] ?? null) . self::slots($n));
            case 'core/quote':
                $props = $this->wrapper($name, $a, [
                    'className' => Supports::clsx([['has-text-align-' . ($a['textAlign'] ?? ''), self::truthy($a['textAlign'] ?? null)]]),
                ]);
                $citation = $this->rich('citation', $a['citation'] ?? null);
                return Element::el('blockquote', $props, self::slots($n) . (!RichText::isEmpty($citation) ? Element::el('cite', [], $citation) : ''));
            case 'core/pullquote':
                $citation = $this->rich('citation', $a['citation'] ?? null);
                $inner = Element::el('p', [], $this->rich('value', $a['value'] ?? null)) . (!RichText::isEmpty($citation) ? Element::el('cite', [], $citation) : '');
                return Element::el('figure', $this->wrapper($name, $a), Element::el('blockquote', [], $inner));
            case 'core/code':
                // code/save.js: escape( content.toHTMLString( { preserveWhiteSpace: true } ) ) (code/utils.js).
                $code = $this->rich('content', $a['content'] ?? null, true);
                $code = str_replace('[', '&#91;', $code);
                $code = (string) preg_replace('/^(\s*https?:)\/\/([^\s<>"]+\s*)$/m', '$1&#47;&#47;$2', $code, 1);
                return Element::el('pre', $this->wrapper($name, $a), Element::el('code', [], $code));
            case 'core/preformatted':
            case 'core/verse':
                return Element::el('pre', $this->wrapper($name, $a), $this->rich('content', $a['content'] ?? null));
            case 'core/details':
                $props = $this->wrapper($name, $a);
                $props['name'] = self::truthy($a['name'] ?? null) ? $a['name'] : null;
                $props['open'] = $a['showContent'] ?? null;
                // A rich-text attribute is a RichTextData object once created, so any given summary (even '') is
                // truthy in `attributes.summary ? … : 'Details'`.
                $summary = isset($a['summary']) ? $a['summary'] : 'Details';
                return Element::el('details', $props, Element::el('summary', [], $this->rich('summary', $summary)) . self::slots($n));
            case 'core/table':
                return $this->table($a);
            case 'core/separator':
                return $this->separator($a);
            case 'core/spacer':
                $selfStretch = $a['style']['layout']['selfStretch'] ?? null;
                $height = ($selfStretch === 'fill' || $selfStretch === 'fit') ? null : ($a['height'] ?? null);
                $props = $this->wrapper('core/spacer', $a, [
                    'style' => ['height' => self::spacingVar($height), 'width' => self::spacingVar($a['width'] ?? null)],
                    'aria-hidden' => true,
                ]);
                return Element::el('div', $props);
        }
        return '';
    }

    /** table/save.js. */
    private function table(array $a): string
    {
        $head = is_array($a['head'] ?? null) ? $a['head'] : [];
        $body = is_array($a['body'] ?? null) ? $a['body'] : [];
        $foot = is_array($a['foot'] ?? null) ? $a['foot'] : [];
        if (!$head && !$body && !$foot) {
            // save() returns null: the block is stored as a void delimiter, as the editor stores it.
            return '';
        }
        $color = Supports::colorClassesAndStyles($a);
        $border = Supports::borderClassesAndStyles($a);
        $classes = Supports::clsx($color['className'], $border['className'], [['has-fixed-layout', self::truthy($a['hasFixedLayout'] ?? null)]]);
        $sections = '';
        foreach (['head' => $head, 'body' => $body, 'foot' => $foot] as $type => $rows) {
            if (!$rows) {
                continue;
            }
            $trs = '';
            foreach ($rows as $row) {
                $cells = '';
                foreach ((array) ($row['cells'] ?? []) as $cell) {
                    $align = $cell['align'] ?? null;
                    $cellClass = Supports::clsx([['has-text-align-' . $align, self::truthy($align)]]);
                    $tag = is_string($cell['tag'] ?? null) && $cell['tag'] !== '' ? $cell['tag'] : null;
                    $content = $this->rich('cell', $cell['content'] ?? null);
                    $props = [
                        'className' => $cellClass !== '' ? $cellClass : null,
                        'data-align' => $align,
                        'scope' => $tag === 'th' ? ($cell['scope'] ?? null) : null,
                        'colSpan' => $cell['colspan'] ?? null,
                        'rowSpan' => $cell['rowspan'] ?? null,
                    ];
                    if ($tag === null) {
                        // RichText.Content without a tagName writes the value alone.
                        $cells .= $content;
                        continue;
                    }
                    $cells .= Element::el($tag, $props, $content);
                }
                $trs .= Element::el('tr', [], $cells);
            }
            $sections .= Element::el('t' . $type, [], $trs);
        }
        $table = Element::el('table', [
            'className' => $classes === '' ? null : $classes,
            'style' => array_merge($color['style'], $border['style']),
        ], $sections);
        $caption = $this->rich('caption', $a['caption'] ?? null);
        if (!RichText::isEmpty($caption)) {
            $table .= Element::el('figcaption', ['className' => Supports::elementClass('caption')], $caption);
        }
        return Element::el('figure', $this->wrapper('core/table', $a), $table);
    }

    /** separator/save.js. */
    private function separator(array $a): string
    {
        $bg = $a['backgroundColor'] ?? null;
        $custom = $a['style']['color']['background'] ?? null;
        $colorProps = Supports::colorClassesAndStyles($a);
        $colorClass = Supports::colorClass('color', $bg);
        $opacity = $a['opacity'] ?? null;
        $className = Supports::clsx([
            ['has-text-color', self::truthy($bg) || self::truthy($custom)],
            [(string) $colorClass, self::truthy($colorClass)],
            ['has-css-opacity', $opacity === 'css'],
            ['has-alpha-channel-opacity', $opacity === 'alpha-channel'],
        ], $colorProps['className']);
        $props = $this->wrapper('core/separator', $a, [
            'className' => $className,
            'style' => [
                'backgroundColor' => $colorProps['style']['backgroundColor'] ?? null,
                'color' => $colorClass ? null : $custom,
            ],
        ]);
        $tag = is_string($a['tagName'] ?? null) && $a['tagName'] !== '' ? $a['tagName'] : 'hr';
        return Element::el($tag, $props);
    }

    /** getSpacingPresetCssVar() (block-editor components/spacing-sizes-control/utils). */
    private static function spacingVar($value)
    {
        if (!self::truthy($value)) {
            return null;
        }
        if (is_string($value) && preg_match('/var:preset\|spacing\|(.+)/', $value, $m)) {
            return 'var(--wp--preset--spacing--' . $m[1] . ')';
        }
        return $value;
    }
}
