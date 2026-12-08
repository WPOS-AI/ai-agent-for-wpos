<?php
/**
 * Gutenberg block data, as pure functions over PARSED blocks (the arrays parse_blocks() returns): which attachments and addresses a page
 * uses, which blocks, which reusable blocks, and the same data with media and references pointed at what an import created.
 *
 * No WordPress calls here: the callers parse and serialise. The structure is never rewritten, only the values a restore must change
 * (an attachment id, an upload address, a reusable block's id), so what comes out is the same blocks the creator built.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

if (!defined('ABSPATH')) {
    exit;
}

final class Blocks {

    /** Blocks whose attributes name an attachment by id: block => attribute names (a value, or a list of values for `ids`). */
    const ID_ATTRS = [
        'core/image'      => ['id'],
        'core/cover'      => ['id'],
        'core/video'      => ['id'],
        'core/audio'      => ['id'],
        'core/file'       => ['id'],
        'core/media-text' => ['mediaId'],
        'core/gallery'    => ['ids'],
    ];

    const MAX_DEPTH = 60;

    /** @param array<int,array<string,mixed>> $blocks */
    public static function walk(array $blocks, callable $visit, int $depth = 0): void {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $visit($block);
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                self::walk($block['innerBlocks'], $visit, $depth + 1);
            }
        }
    }

    /**
     * Attachment ids the blocks use: the id attributes of the known media blocks, any {id, url} object whose url is an upload,
     * and wp-image-N / data-id classes in the markup. First appearance, no repeats.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return int[]
     */
    public static function mediaIds(array $blocks, string $uploadsUrl = ''): array {
        $ids = [];
        self::walk($blocks, static function (array $b) use (&$ids, $uploadsUrl): void {
            $name  = (string) ($b['blockName'] ?? '');
            $attrs = is_array($b['attrs'] ?? null) ? $b['attrs'] : [];
            foreach (self::ID_ATTRS[$name] ?? [] as $key) {
                if (!array_key_exists($key, $attrs)) {
                    continue;
                }
                foreach ((array) $attrs[$key] as $v) {
                    if (is_int($v) && $v > 0) {
                        $ids[$v] = true;
                    }
                }
            }
            self::idUrlObjects($attrs, $uploadsUrl, $ids);
            foreach (self::markup($b) as $html) {
                if (preg_match_all('/\bwp-image-(\d{1,12})\b|\bdata-id="(\d{1,12})"/', $html, $m)) {
                    foreach (array_merge($m[1], $m[2]) as $n) {
                        if ($n !== '' && (int) $n > 0) {
                            $ids[(int) $n] = true;
                        }
                    }
                }
            }
        });
        return array_map('intval', array_keys($ids));
    }

    /** {id: int, url: string-in-uploads} objects anywhere in the attributes (a cover or group background, a custom block's image). */
    private static function idUrlObjects($node, string $uploadsUrl, array &$ids, int $depth = 0): void {
        if (!is_array($node) || $depth > self::MAX_DEPTH) {
            return;
        }
        if (isset($node['id'], $node['url']) && is_int($node['id']) && $node['id'] > 0 && is_string($node['url']) && self::isUpload($node['url'], $uploadsUrl)) {
            $ids[$node['id']] = true;
        }
        foreach ($node as $v) {
            if (is_array($v)) {
                self::idUrlObjects($v, $uploadsUrl, $ids, $depth + 1);
            }
        }
    }

    /**
     * Every address under the uploads address, in attributes and markup (the images a block names only by address, and the sizes of one).
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return string[]
     */
    public static function uploadUrls(array $blocks, string $uploadsUrl): array {
        $path = self::uploadsPath($uploadsUrl);
        if ($path === '') {
            return [];
        }
        $found = [];
        // by PATH, on any host: a site is often reached by another address than the one its content was written with (a tunnel, www or not)
        $re    = '#https?://[^/\s"\'<>)\\\\,]+' . preg_quote($path, '#') . '/[^\s"\'<>)\\\\,]+#';
        $scan  = static function (string $s) use ($re, &$found): void {
            if (strpos($s, '/') !== false && preg_match_all($re, $s, $m)) {
                foreach ($m[0] as $u) {
                    $found[$u] = true;
                }
            }
        };
        self::walk($blocks, static function (array $b) use ($scan): void {
            self::strings(is_array($b['attrs'] ?? null) ? $b['attrs'] : [], $scan);
            foreach (self::markup($b) as $html) {
                $scan($html);
            }
        });
        return array_keys($found);
    }

    /** The path of the uploads address ("/wp-content/uploads"), or '' when it has none. */
    public static function uploadsPath(string $uploadsUrl): string {
        $p = $uploadsUrl === '' ? '' : (string) wp_parse_url($uploadsUrl, PHP_URL_PATH);
        return rtrim($p, '/');
    }

    /** Is this address a file under the uploads path, whatever its host? */
    public static function isUpload(string $url, string $uploadsUrl): bool {
        $path = self::uploadsPath($uploadsUrl);
        return $path !== '' && preg_match('#^https?://[^/]+' . preg_quote($path, '#') . '/#', $url) === 1;
    }

    /** The same address on this site's own uploads address (so the media library can find it); the address itself when it is not an upload. */
    public static function onThisSite(string $url, string $uploadsUrl): string {
        $path = self::uploadsPath($uploadsUrl);
        if ($path === '' || !self::isUpload($url, $uploadsUrl)) {
            return $url;
        }
        $pos = strpos($url, $path . '/');
        return rtrim($uploadsUrl, '/') . substr($url, $pos + strlen($path));
    }

    /**
     * Every string inside the blocks' DECODED attributes. A block's attributes are JSON in a comment, where "<" is written <: a script
     * hidden there is invisible to a search of the raw text, and a block that prints an attribute unescaped would print it.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return string[]
     */
    public static function attrStrings(array $blocks): array {
        $out = [];
        self::walk($blocks, static function (array $b) use (&$out): void {
            self::strings(is_array($b['attrs'] ?? null) ? $b['attrs'] : [], static function (string $s) use (&$out): void {
                if ($s !== '') {
                    $out[] = $s;
                }
            });
        });
        return $out;
    }

    /** The markup strings of one block (innerHTML and the non-null parts of innerContent). @return string[] */
    private static function markup(array $b): array {
        $out = [];
        if (isset($b['innerHTML']) && is_string($b['innerHTML'])) {
            $out[] = $b['innerHTML'];
        }
        foreach ((array) ($b['innerContent'] ?? []) as $part) {
            if (is_string($part)) {
                $out[] = $part;
            }
        }
        return $out;
    }

    private static function strings($node, callable $fn, int $depth = 0): void {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        if (is_string($node)) {
            $fn($node);
        } elseif (is_array($node)) {
            foreach ($node as $v) {
                self::strings($v, $fn, $depth + 1);
            }
        }
    }

    /**
     * Block names used, with counts.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return array<string,int>
     */
    public static function names(array $blocks): array {
        $out = [];
        self::walk($blocks, static function (array $b) use (&$out): void {
            $n = $b['blockName'] ?? null;
            if (is_string($n) && $n !== '') {
                $out[$n] = ($out[$n] ?? 0) + 1;
            }
        });
        ksort($out);
        return $out;
    }

    /** Block names that are not WordPress core's: they need a plugin or the theme to exist on the target site. @param array<string,int> $names @return string[] */
    public static function nonCore(array $names): array {
        $out = [];
        foreach (array_keys($names) as $n) {
            if (strpos($n, 'core/') !== 0 && strpos($n, 'core-embed/') !== 0) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** Reusable blocks (core/block) the blocks use: their ids. @param array<int,array<string,mixed>> $blocks @return int[] */
    public static function refs(array $blocks): array {
        $out = [];
        self::walk($blocks, static function (array $b) use (&$out): void {
            if (($b['blockName'] ?? '') === 'core/block' && isset($b['attrs']['ref']) && is_int($b['attrs']['ref']) && $b['attrs']['ref'] > 0) {
                $out[$b['attrs']['ref']] = true;
            }
        });
        return array_map('intval', array_keys($out));
    }

    /**
     * The blocks with media and references pointed at what an import created. Only what was imported is touched: an attachment id
     * with no new id keeps its value, an address with no new address keeps its text.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @param array<int,array{id:int,url:string}> $idMap  old attachment id => the new attachment
     * @param array<string,string>                $urlMap old address => new address
     * @param array<int,int>                      $refMap old reusable block id => new id
     * @param bool                                $dropUnmappedRefs remove a reusable-block reference that has no new id (it would name another post on this site)
     * @return array<int,array<string,mixed>>
     */
    public static function remap(array $blocks, array $idMap, array $urlMap, array $refMap, bool $dropUnmappedRefs = false, int $depth = 0): array {
        if ($depth > self::MAX_DEPTH) {
            return $blocks;
        }
        // longest address first: a sized copy must not be half-replaced by its original's shorter address
        uksort($urlMap, static fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                $out[] = $block;
                continue;
            }
            $name = (string) ($block['blockName'] ?? '');
            if ($dropUnmappedRefs && $name === 'core/block' && isset($block['attrs']['ref']) && is_int($block['attrs']['ref']) && !isset($refMap[$block['attrs']['ref']])) {
                continue;
            }
            if (isset($block['attrs']) && is_array($block['attrs'])) {
                $attrs = $block['attrs'];
                foreach (self::ID_ATTRS[$name] ?? [] as $key) {
                    if (!array_key_exists($key, $attrs)) {
                        continue;
                    }
                    if (is_array($attrs[$key])) {
                        $attrs[$key] = array_map(static fn($v) => is_int($v) && isset($idMap[$v]) ? $idMap[$v]['id'] : $v, $attrs[$key]);
                    } elseif (is_int($attrs[$key]) && isset($idMap[$attrs[$key]])) {
                        $attrs[$key] = $idMap[$attrs[$key]]['id'];
                    }
                }
                if ($name === 'core/block' && isset($attrs['ref']) && is_int($attrs['ref']) && isset($refMap[$attrs['ref']])) {
                    $attrs['ref'] = $refMap[$attrs['ref']];
                }
                $block['attrs'] = self::swapAttrs($attrs, $idMap, $urlMap);
            }
            foreach (['innerHTML'] as $k) {
                if (isset($block[$k]) && is_string($block[$k])) {
                    $block[$k] = self::swapMarkup($block[$k], $idMap, $urlMap);
                }
            }
            if (isset($block['innerContent']) && is_array($block['innerContent'])) {
                $block['innerContent'] = array_map(fn($p) => is_string($p) ? self::swapMarkup($p, $idMap, $urlMap) : $p, $block['innerContent']);
            }
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $block['innerBlocks'] = self::remap($block['innerBlocks'], $idMap, $urlMap, $refMap, $dropUnmappedRefs, $depth + 1);
            }
            $out[] = $block;
        }
        return $out;
    }

    /** Attribute values: {id,url} objects get the new attachment, every string gets its addresses swapped. */
    private static function swapAttrs($node, array $idMap, array $urlMap, int $depth = 0) {
        if ($depth > self::MAX_DEPTH) {
            return $node;
        }
        if (is_string($node)) {
            return self::swapUrls($node, $urlMap);
        }
        if (!is_array($node)) {
            return $node;
        }
        if (isset($node['id'], $node['url']) && is_int($node['id']) && is_string($node['url']) && isset($idMap[$node['id']])) {
            $node['id'] = $idMap[$node['id']]['id'];
        }
        foreach ($node as $k => $v) {
            $node[$k] = self::swapAttrs($v, $idMap, $urlMap, $depth + 1);
        }
        return $node;
    }

    private static function swapUrls(string $s, array $urlMap): string {
        if ($urlMap && strpos($s, '/') !== false) {
            $s = strtr($s, $urlMap);
        }
        return $s;
    }

    /** Markup: addresses swapped, and wp-image-N / data-id="N" pointed at the new attachment. */
    private static function swapMarkup(string $html, array $idMap, array $urlMap): string {
        $html = self::swapUrls($html, $urlMap);
        if ($idMap) {
            $html = (string) preg_replace_callback('/\bwp-image-(\d{1,12})\b/', static fn($m) => isset($idMap[(int) $m[1]]) ? 'wp-image-' . $idMap[(int) $m[1]]['id'] : $m[0], $html);
            $html = (string) preg_replace_callback('/\bdata-id="(\d{1,12})"/', static fn($m) => isset($idMap[(int) $m[1]]) ? 'data-id="' . $idMap[(int) $m[1]]['id'] . '"' : $m[0], $html);
        }
        return $html;
    }
}
