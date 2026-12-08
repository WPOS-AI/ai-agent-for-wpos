<?php
/**
 * Media generators (02 §3, group Media): the save() markup of the core blocks in BLOCKS, ported from
 * packages/block-library/src/<block>/save.js (Gutenberg 89408c2b, the source of WordPress 7.1.5's
 * block-library.js) and proven byte-equal to the editor by the oracle fixtures
 * (tests/fixtures/gutenberg-engine/generators/7.1, MediaTest). core/image keeps its server render callback
 * (lightbox) at render time; its saved markup is static (CoreSave `markup`).
 *
 * Not claimed (covers() false): rich-text values RichText does not normalize; core/gallery with
 * `dynamicContent` (images resolved at render time: save() keeps only the caption and drops the inner blocks,
 * which the slot model cannot express).
 *
 * Owner: GB-GEN-MEDIA. Spec: 02 §3, §6.2.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Markup\Element;
use WPOS\GutenbergEngine\Markup\RichText;
use WPOS\GutenbergEngine\Markup\Supports;

final class Media extends CoreGenerator
{
    /** 02 §3 coverage of this group. */
    public const BLOCKS = [
        'core/image',
        'core/gallery',
        'core/video',
        'core/audio',
        'core/file',
        'core/embed',
    ];

    protected static function supportsTable(): array
    {
        return MediaTables::SUPPORTS;
    }

    protected static function defaultsTable(): array
    {
        return MediaTables::DEFAULTS;
    }

    protected function render(string $name, array $a, int $n): string
    {
        switch ($name) {
            case 'core/image':
                return $this->image($a);
            case 'core/gallery':
                return $this->gallery($a, $n);
            case 'core/video':
                return $this->video($a);
            case 'core/audio':
                if (!self::truthy($a['src'] ?? null)) {
                    return '';
                }
                $audio = Element::el('audio', [
                    'controls' => 'controls',
                    'src' => $a['src'],
                    'autoPlay' => $a['autoplay'] ?? null,
                    'loop' => $a['loop'] ?? null,
                    'preload' => $a['preload'] ?? null,
                ]);
                return Element::el('figure', $this->wrapper($name, $a), $audio . $this->caption($a));
            case 'core/file':
                return $this->file($a);
            case 'core/embed':
                return $this->embed($a);
        }
        return '';
    }

    /** image/save.js. */
    private function image(array $a): string
    {
        $border = Supports::borderClassesAndStyles($a);
        $shadow = Supports::shadowStyles($a);
        $width = $a['width'] ?? null;
        $height = $a['height'] ?? null;
        $sizeSlug = $a['sizeSlug'] ?? null;
        $id = $a['id'] ?? null;
        $classes = Supports::clsx([
            ['alignnone', ($a['align'] ?? null) === 'none'],
            ['size-' . self::scalar($sizeSlug), self::truthy($sizeSlug)],
            ['is-resized', self::truthy($width) || self::truthy($height)],
            ['has-custom-border', self::truthy($border['className']) || $border['style'] !== []],
        ]);
        $imageClasses = Supports::clsx($border['className'], [['wp-image-' . self::scalar($id), self::truthy($id)]]);
        $focal = $a['focalPoint'] ?? null;
        $scale = $a['scale'] ?? null;
        $style = array_merge($border['style'], $shadow, [
            'aspectRatio' => $a['aspectRatio'] ?? null,
            'objectFit' => $scale,
            'objectPosition' => self::truthy($focal) && self::truthy($scale) ? self::mediaPosition($focal) : null,
        ]);
        $hasWidth = array_key_exists('width', $a);
        $hasHeight = array_key_exists('height', $a);
        if ($hasWidth || $hasHeight) {
            if ($width === 'auto') {
                $style['width'] = 'auto';
            } elseif ($hasWidth && $width !== null) {
                $style['width'] = is_int($width) || is_float($width) ? Element::number($width) . 'px' : $width;
            }
            if ($height === 'auto' || !$hasHeight || $height === null) {
                $style['height'] = 'auto';
            } else {
                $style['height'] = is_int($height) || is_float($height) ? Element::number($height) . 'px' : $height;
            }
        }
        $img = Element::el('img', [
            'src' => $a['url'] ?? null,
            'alt' => $a['alt'] ?? null,
            'className' => $imageClasses !== '' ? $imageClasses : null,
            'style' => $style,
            'title' => $a['title'] ?? null,
            'role' => self::truthy($a['isDecorative'] ?? null) ? 'none' : null,
        ]);
        if (self::truthy($a['href'] ?? null)) {
            $img = Element::el('a', [
                'className' => $a['linkClass'] ?? null,
                'href' => $a['href'],
                'target' => $a['linkTarget'] ?? null,
                'rel' => self::truthy($a['rel'] ?? null) ? $a['rel'] : null,
            ], $img);
        }
        $bindings = is_array($a['metadata']['bindings'] ?? null) ? $a['metadata']['bindings'] : [];
        $caption = $this->rich('caption', $a['caption'] ?? null);
        $display = !RichText::isEmpty($caption) || self::truthy($bindings['caption'] ?? null)
            || (($bindings['__default']['source'] ?? null) === 'core/pattern-overrides');
        if ($display) {
            $img .= Element::el('figcaption', ['className' => Supports::elementClass('caption')], $caption);
        }
        return Element::el('figure', $this->wrapper('core/image', $a, ['className' => $classes]), $img);
    }

    /** gallery/save.js. */
    private function gallery(array $a, int $n): string
    {
        $caption = $this->rich('caption', $a['caption'] ?? null);
        $captionEl = !RichText::isEmpty($caption)
            ? Element::el('figcaption', ['className' => 'blocks-gallery-caption ' . Supports::elementClass('caption')], $caption)
            : '';
        if (self::truthy($a['dynamicContent'] ?? null)) {
            $this->unclaim('core/gallery dynamicContent drops its inner blocks from save()');
            return $captionEl;
        }
        $columns = $a['columns'] ?? null;
        $className = Supports::clsx('has-nested-images', [
            ['columns-' . self::scalar($columns), array_key_exists('columns', $a)],
            ['columns-default', !array_key_exists('columns', $a)],
            ['is-cropped', self::truthy($a['imageCrop'] ?? null)],
        ]);
        return Element::el('figure', $this->wrapper('core/gallery', $a, ['className' => $className]), self::slots($n) . $captionEl);
    }

    /** video/save.js and video/tracks.js. */
    private function video(array $a): string
    {
        $content = '';
        $src = $a['src'] ?? null;
        if (self::truthy($src)) {
            $width = $a['width'] ?? null;
            $height = $a['height'] ?? null;
            $ratio = self::truthy($width) && self::truthy($height) ? self::scalar($width) . ' / ' . self::scalar($height) : null;
            $tracks = '';
            foreach ((array) ($a['tracks'] ?? []) as $track) {
                if (!is_array($track)) {
                    continue;
                }
                unset($track['id']);
                $tracks .= Element::el('track', $track);
            }
            $preload = $a['preload'] ?? null;
            $content .= Element::el('video', [
                'autoPlay' => $a['autoplay'] ?? null,
                'controls' => $a['controls'] ?? null,
                'loop' => $a['loop'] ?? null,
                'muted' => $a['muted'] ?? null,
                'poster' => $a['poster'] ?? null,
                'preload' => $preload !== 'metadata' ? $preload : null,
                'src' => $src,
                'playsInline' => $a['playsInline'] ?? null,
                'width' => $width,
                'height' => $height,
                'style' => $ratio !== null ? ['aspectRatio' => $ratio] : null,
            ], $tracks);
        }
        return Element::el('figure', $this->wrapper('core/video', $a), $content . $this->caption($a));
    }

    /** file/save.js. */
    private function file(array $a): string
    {
        $href = $a['href'] ?? null;
        if (!self::truthy($href)) {
            return '';
        }
        $fileName = $this->rich('fileName', $a['fileName'] ?? null);
        $hasName = !RichText::isEmpty($fileName);
        $label = $hasName ? $fileName : 'PDF embed';
        $describedBy = $hasName ? ($a['fileId'] ?? null) : null;
        $out = '';
        if (self::truthy($a['displayPreview'] ?? null)) {
            $h = $a['previewHeight'] ?? null;
            $out .= Element::el('object', [
                'className' => 'wp-block-file__embed',
                'data' => $href,
                'type' => 'application/pdf',
                'style' => ['width' => '100%', 'height' => ($h === null ? 'undefined' : self::scalar($h)) . 'px'],
                'aria-label' => $label,
            ]);
        }
        if ($hasName) {
            $target = $a['textLinkTarget'] ?? null;
            $out .= Element::el('a', [
                'id' => $describedBy,
                'href' => $a['textLinkHref'] ?? null,
                'target' => $target,
                'rel' => self::truthy($target) ? 'noreferrer noopener' : null,
            ], $fileName);
        }
        if (self::truthy($a['showDownloadButton'] ?? null)) {
            $out .= Element::el('a', [
                'href' => $href,
                'className' => 'wp-block-file__button ' . Supports::elementClass('button'),
                'download' => true,
                'aria-describedby' => $describedBy,
            ], $this->rich('downloadButtonText', $a['downloadButtonText'] ?? null));
        }
        return Element::el('div', $this->wrapper('core/file', $a), $out);
    }

    /** embed/save.js. */
    private function embed(array $a): string
    {
        $url = $a['url'] ?? null;
        if (!self::truthy($url)) {
            return '';
        }
        $type = $a['type'] ?? null;
        $provider = $a['providerNameSlug'] ?? null;
        $className = Supports::clsx('wp-block-embed', [
            ['is-type-' . self::scalar($type), self::truthy($type)],
            ['is-provider-' . self::scalar($provider), self::truthy($provider)],
            ['wp-block-embed-' . self::scalar($provider), self::truthy($provider)],
        ]);
        $wrapper = Element::el('div', ['className' => 'wp-block-embed__wrapper'], Element::text("\n" . self::scalar($url) . "\n"));
        return Element::el('figure', $this->wrapper('core/embed', $a, ['className' => $className]), $wrapper . $this->caption($a));
    }

    /** The `figcaption.wp-element-caption` of video, audio and embed. */
    private function caption(array $a): string
    {
        $caption = $this->rich('caption', $a['caption'] ?? null);
        return RichText::isEmpty($caption) ? '' : Element::el('figcaption', ['className' => Supports::elementClass('caption')], $caption);
    }

    /** image/utils.js mediaPosition(). */
    private static function mediaPosition($focal): string
    {
        $x = is_array($focal) ? (float) ($focal['x'] ?? 0) : 0.5;
        $y = is_array($focal) ? (float) ($focal['y'] ?? 0) : 0.5;
        return Element::number(floor($x * 100 + 0.5)) . '% ' . Element::number(floor($y * 100 + 0.5)) . '%';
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
