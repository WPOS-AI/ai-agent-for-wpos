<?php
/**
 * Layout generators (02 §3, group Layout): the save() markup of the core blocks in BLOCKS, ported from
 * packages/block-library/src/<block>/save.js (Gutenberg 89408c2b, the source of WordPress 7.1.5's
 * block-library.js) and proven byte-equal to the editor by the oracle fixtures
 * (tests/fixtures/gutenberg-engine/generators/7.1, LayoutTest). Group's row, stack and grid variations are
 * `layout` attributes, which are render time only (02 §6.2), so they save like any group.
 *
 * Not claimed (covers() false): rich-text values RichText does not normalize.
 *
 * Owner: GB-GEN-LAYOUT. Spec: 02 §3, §6.2.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Markup\Element;
use WPOS\GutenbergEngine\Markup\Supports;

final class Layout extends CoreGenerator
{
    /** 02 §3 coverage of this group. */
    public const BLOCKS = [
        'core/group',
        'core/columns',
        'core/column',
        'core/cover',
        'core/media-text',
        'core/buttons',
        'core/button',
        'core/social-links',
    ];

    /** cover/shared.js POSITION_CLASSNAMES. */
    private const POSITION_CLASSNAMES = [
        'top left' => 'is-position-top-left',
        'top center' => 'is-position-top-center',
        'top right' => 'is-position-top-right',
        'center left' => 'is-position-center-left',
        'center center' => 'is-position-center-center',
        'center' => 'is-position-center-center',
        'center right' => 'is-position-center-right',
        'bottom left' => 'is-position-bottom-left',
        'bottom center' => 'is-position-bottom-center',
        'bottom right' => 'is-position-bottom-right',
    ];

    protected static function supportsTable(): array
    {
        return LayoutTables::SUPPORTS;
    }

    protected static function defaultsTable(): array
    {
        return LayoutTables::DEFAULTS;
    }

    protected function render(string $name, array $a, int $n): string
    {
        switch ($name) {
            case 'core/group':
                $tag = is_string($a['tagName'] ?? null) && $a['tagName'] !== '' ? $a['tagName'] : 'div';
                return Element::el($tag, $this->wrapper($name, $a), self::slots($n));
            case 'core/columns':
                $va = $a['verticalAlignment'] ?? null;
                $props = $this->wrapper($name, $a, ['className' => Supports::clsx([
                    ['are-vertically-aligned-' . $va, self::truthy($va)],
                    ['is-not-stacked-on-mobile', !self::truthy($a['isStackedOnMobile'] ?? null)],
                ])]);
                return Element::el('div', $props, self::slots($n));
            case 'core/column':
                return $this->column($a, $n);
            case 'core/cover':
                return $this->cover($a, $n);
            case 'core/media-text':
                return $this->mediaText($a, $n);
            case 'core/buttons':
                $props = $this->wrapper($name, $a, ['className' => Supports::clsx([
                    ['has-custom-font-size', self::truthy($a['fontSize'] ?? null) || self::truthy($a['style']['typography']['fontSize'] ?? null)],
                ])]);
                return Element::el('div', $props, self::slots($n));
            case 'core/button':
                return $this->button($a);
            case 'core/social-links':
                $props = $this->wrapper($name, $a, ['className' => Supports::clsx($a['size'] ?? null, [
                    ['has-visible-labels', self::truthy($a['showLabels'] ?? null)],
                    ['has-icon-color', self::truthy($a['iconColorValue'] ?? null)],
                    ['has-icon-background-color', self::truthy($a['iconBackgroundColorValue'] ?? null)],
                ])]);
                return Element::el('ul', $props, self::slots($n));
        }
        return '';
    }

    /** column/save.js. */
    private function column(array $a, int $n): string
    {
        $va = $a['verticalAlignment'] ?? null;
        $width = $a['width'] ?? null;
        $style = null;
        $widthString = is_string($width) ? $width : ((is_int($width) || is_float($width)) ? Element::number($width) : '');
        if (self::truthy($width) && preg_match('/\d/', $widthString)) {
            if (is_int($width) || is_float($width)) {
                $basis = Element::number($width) . '%';
            } else {
                $basis = $width;
                if (substr($width, -1) === '%') {
                    // Math.round( Number.parseFloat( width ) * 1e12 ) / 1e12 + '%'
                    $f = self::parseFloat($width);
                    $basis = $f === null ? 'NaN%' : Element::number(floor($f * 1000000000000 + 0.5) / 1000000000000) . '%';
                }
            }
            $style = ['flexBasis' => $basis];
        }
        $props = $this->wrapper('core/column', $a, [
            'className' => Supports::clsx([['is-vertically-aligned-' . $va, self::truthy($va)]]),
            'style' => $style,
        ]);
        return Element::el('div', $props, self::slots($n));
    }

    /** cover/save.js. */
    private function cover(array $a, int $n): string
    {
        $overlayClass = Supports::colorClass('background-color', $a['overlayColor'] ?? null);
        $gradientClass = Supports::gradientClass($a['gradient'] ?? null);
        $mh = $a['minHeight'] ?? null;
        $minHeight = self::truthy($mh) && self::truthy($a['minHeightUnit'] ?? null)
            ? (is_string($mh) ? $mh : Element::number($mh)) . $a['minHeightUnit'] : $mh;
        $backgroundType = $a['backgroundType'] ?? null;
        $hasParallax = $a['hasParallax'] ?? null;
        $isRepeated = $a['isRepeated'] ?? null;
        $isImg = !(self::truthy($hasParallax) || self::truthy($isRepeated));
        $url = $a['url'] ?? null;
        $focal = $a['focalPoint'] ?? null;
        $objectPosition = self::truthy($focal) && $isImg ? self::mediaPosition($focal) : null;
        $contentPosition = $a['contentPosition'] ?? null;
        $center = !self::truthy($contentPosition) || $contentPosition === 'center center' || $contentPosition === 'center';
        $classes = Supports::clsx([
            ['is-light', !self::truthy($a['isDark'] ?? null)],
            ['has-parallax', self::truthy($hasParallax)],
            ['is-repeated', self::truthy($isRepeated)],
            ['has-custom-content-position', !$center],
        ], $center ? '' : (self::POSITION_CLASSNAMES[$contentPosition] ?? null));
        $id = $a['id'] ?? null;
        $sizeSlug = $a['sizeSlug'] ?? null;
        $imgClasses = Supports::clsx('wp-block-cover__image-background', self::truthy($id) ? 'wp-image-' . self::scalar($id) : null, [
            ['size-' . self::scalar($sizeSlug), self::truthy($sizeSlug)],
            ['has-parallax', self::truthy($hasParallax)],
            ['is-repeated', self::truthy($isRepeated)],
        ]);
        $alt = $a['alt'] ?? null;
        $children = '';
        if (!self::truthy($a['useFeaturedImage'] ?? null) && $backgroundType === 'image' && self::truthy($url)) {
            if ($isImg) {
                $children .= Element::el('img', [
                    'className' => $imgClasses,
                    'alt' => $alt,
                    'src' => $url,
                    'style' => ['objectPosition' => $objectPosition],
                    'data-object-fit' => 'cover',
                    'data-object-position' => $objectPosition,
                ]);
            } else {
                $children .= Element::el('div', [
                    'role' => self::truthy($alt) ? 'img' : null,
                    'aria-label' => self::truthy($alt) ? $alt : null,
                    'className' => $imgClasses,
                    'style' => ['backgroundPosition' => self::mediaPosition($focal), 'backgroundImage' => 'url(' . $url . ')'],
                ]);
            }
        }
        if ($backgroundType === 'video' && self::truthy($url)) {
            $children .= Element::el('video', [
                'className' => 'wp-block-cover__video-background intrinsic-ignore',
                'autoPlay' => true,
                'muted' => true,
                'loop' => true,
                'playsInline' => true,
                'src' => $url,
                'poster' => $a['poster'] ?? null,
                'style' => ['objectPosition' => $objectPosition],
                'data-object-fit' => 'cover',
                'data-object-position' => $objectPosition,
            ]);
        }
        if ($backgroundType === 'embed-video' && self::truthy($url)) {
            $children .= Element::el('figure', ['className' => 'wp-block-cover__video-background wp-block-cover__embed-background wp-block-embed'],
                Element::el('div', ['className' => 'wp-block-embed__wrapper'], Element::text((string) $url)));
        }
        $dim = $a['dimRatio'] ?? null;
        $gradientValue = self::truthy($a['gradient'] ?? null) ? $a['gradient'] : ($a['customGradient'] ?? null);
        $dimClass = ($dim === 50 || $dim === null) ? null : 'has-background-dim-' . Element::number(10 * floor((float) $dim / 10 + 0.5));
        $children .= Element::el('span', [
            'aria-hidden' => 'true',
            'className' => Supports::clsx('wp-block-cover__background', $overlayClass, $dimClass, [
                ['has-background-dim', $dim !== null],
                ['wp-block-cover__gradient-background', self::truthy($url) && self::truthy($gradientValue) && $dim !== 0],
                ['has-background-gradient', self::truthy($gradientValue)],
                [(string) $gradientClass, self::truthy($gradientClass)],
            ]),
            'style' => [
                'backgroundColor' => !self::truthy($overlayClass) ? ($a['customOverlayColor'] ?? null) : null,
                'background' => self::truthy($a['customGradient'] ?? null) ? $a['customGradient'] : null,
            ],
        ]);
        $children .= Element::el('div', ['className' => 'wp-block-cover__inner-container'], self::slots($n));
        $tag = is_string($a['tagName'] ?? null) && $a['tagName'] !== '' ? $a['tagName'] : 'div';
        $props = $this->wrapper('core/cover', $a, [
            'className' => $classes,
            'style' => ['minHeight' => self::truthy($minHeight) ? $minHeight : null],
        ]);
        return Element::el($tag, $props, $children);
    }

    /** media-text/save.js. */
    private function mediaText(array $a, int $n): string
    {
        $slug = self::truthy($a['mediaSizeSlug'] ?? null) ? $a['mediaSizeSlug'] : 'full';
        $mediaId = $a['mediaId'] ?? null;
        $mediaType = $a['mediaType'] ?? null;
        $mediaUrl = $a['mediaUrl'] ?? null;
        $isImage = self::truthy($mediaId) && $mediaType === 'image';
        $imageClasses = Supports::clsx([
            ['wp-image-' . self::scalar($mediaId), $isImage],
            ['size-' . self::scalar($slug), $isImage],
        ]);
        $position = [];
        if (self::truthy($a['imageFill'] ?? null) && self::truthy($mediaUrl)) {
            $f = $a['focalPoint'] ?? null;
            $position = ['objectPosition' => self::truthy($f)
                ? Element::number(self::round(($f['x'] ?? 0) * 100)) . '% ' . Element::number(self::round(($f['y'] ?? 0) * 100)) . '%'
                : '50% 50%'];
        }
        $image = self::truthy($mediaUrl) ? Element::el('img', [
            'src' => $mediaUrl,
            'alt' => $a['mediaAlt'] ?? null,
            'className' => $imageClasses !== '' ? $imageClasses : null,
            'style' => $position,
        ]) : '';
        if (self::truthy($a['href'] ?? null)) {
            $image = Element::el('a', [
                'className' => $a['linkClass'] ?? null,
                'href' => $a['href'],
                'target' => $a['linkTarget'] ?? null,
                'rel' => self::truthy($a['rel'] ?? null) ? $a['rel'] : null,
            ], $image);
        }
        $media = '';
        if ($mediaType === 'image') {
            $media = $image;
        } elseif ($mediaType === 'video') {
            $media = Element::el('video', ['controls' => true, 'src' => $mediaUrl]);
        }
        $right = ($a['mediaPosition'] ?? null) === 'right';
        $va = $a['verticalAlignment'] ?? null;
        $className = Supports::clsx([
            ['has-media-on-the-right', $right],
            ['is-stacked-on-mobile', self::truthy($a['isStackedOnMobile'] ?? null)],
            ['is-vertically-aligned-' . $va, self::truthy($va)],
            ['is-image-fill-element', self::truthy($a['imageFill'] ?? null)],
        ]);
        $width = $a['mediaWidth'] ?? null;
        $columns = null;
        if ($width !== 50) {
            $w = $width === null ? 'undefined' : (is_string($width) ? $width : Element::number($width));
            $columns = $right ? 'auto ' . $w . '%' : $w . '% auto';
        }
        $props = $this->wrapper('core/media-text', $a, ['className' => $className, 'style' => ['gridTemplateColumns' => $columns]]);
        $figure = Element::el('figure', ['className' => 'wp-block-media-text__media'], $media);
        $content = Element::el('div', ['className' => 'wp-block-media-text__content'], self::slots($n));
        return Element::el('div', $props, $right ? $content . $figure : $figure . $content);
    }

    /** button/save.js. */
    private function button(array $a): string
    {
        $tag = self::truthy($a['tagName'] ?? null) ? $a['tagName'] : 'a';
        $isButton = $tag === 'button';
        $type = self::truthy($a['type'] ?? null) ? $a['type'] : 'button';
        $border = Supports::borderClassesAndStyles($a);
        $color = Supports::colorClassesAndStyles($a);
        $typo = Supports::typographyClassesAndStyles($a);
        $classes = Supports::clsx('wp-block-button__link', $color['className'], $border['className'], $typo['className'], [
            ['no-border-radius', ($a['style']['border']['radius'] ?? null) === 0],
            ['has-custom-font-size', self::truthy($a['fontSize'] ?? null) || self::truthy($a['style']['typography']['fontSize'] ?? null)],
        ], Supports::elementClass('button'));
        $style = array_merge($border['style'], $color['style'], Supports::spacingStyles($a), Supports::shadowStyles($a), $typo['style']);
        $style['writingMode'] = null;
        $link = Element::el($tag, [
            'type' => $isButton ? $type : null,
            'className' => $classes,
            'href' => $isButton ? null : ($a['url'] ?? null),
            'title' => $a['title'] ?? null,
            'style' => $style,
            'target' => $isButton ? null : ($a['linkTarget'] ?? null),
            'rel' => $isButton ? null : ($a['rel'] ?? null),
        ], $this->rich('text', $a['text'] ?? null));
        return Element::el('div', $this->wrapper('core/button', $a), $link);
    }

    /** cover/shared.js mediaPosition(). */
    private static function mediaPosition($focal): string
    {
        $x = is_array($focal) ? ($focal['x'] ?? 0.5) : 0.5;
        $y = is_array($focal) ? ($focal['y'] ?? 0.5) : 0.5;
        return Element::number(self::round((float) $x * 100)) . '% ' . Element::number(self::round((float) $y * 100)) . '%';
    }

    /** Math.round(). */
    private static function round(float $v): float
    {
        return floor($v + 0.5);
    }

    /** Number.parseFloat() of a string, or null for NaN. */
    private static function parseFloat(string $s): ?float
    {
        if (!preg_match('/^\s*([+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)/', $s, $m)) {
            return null;
        }
        return (float) $m[1];
    }

    /** A JS template-literal value. */
    private static function scalar($v): string
    {
        if (is_int($v) || is_float($v)) {
            return Element::number($v);
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        return (string) $v;
    }
}
