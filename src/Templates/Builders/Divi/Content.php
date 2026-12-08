<?php
/**
 * Divi page data, as pure functions over the raw `post_content` string (no WordPress calls). Divi 4 keeps a layout as shortcodes
 * ([et_pb_section]...), Divi 5 as blocks (<!-- wp:divi/section -->...). Neither is parsed into another shape: the content travels as it is
 * and only the values a restore must change are touched (an upload address, a library item's id), so what comes out is the layout the
 * creator built, still editable in Divi.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Templates\Builders\Gutenberg\Blocks;

if (!defined('ABSPATH')) {
    exit;
}

final class Content {

    /** Does this content hold a Divi layout (4 or 5)? */
    public static function uses(string $content): bool {
        return strpos($content, '[et_pb_') !== false || strpos($content, '<!-- wp:divi/') !== false;
    }

    /** 'divi-5' when the content is Divi 5 blocks, else 'divi-4'. */
    public static function flavor(string $content): string {
        return strpos($content, '<!-- wp:divi/') !== false ? 'divi-5' : 'divi-4';
    }

    /**
     * Every address under the uploads path in the content, on any host (a site is often reached by another address than the one the
     * content was written with).
     *
     * @return string[]
     */
    public static function uploadUrls(string $content, string $uploadsUrl): array {
        $path = Blocks::uploadsPath($uploadsUrl);
        if ($path === '' || strpos($content, $path . '/') === false) {
            return [];
        }
        $found = [];
        // the address may appear JSON-escaped (https:\/\/...) inside Divi 5 attributes: undo that for the search only
        $plain = str_replace('\\/', '/', $content);
        if (preg_match_all('#https?://[^/\s"\'<>)\\\\,\]\[|]+' . preg_quote($path, '#') . '/[^\s"\'<>)\\\\,\]\[|]+#', $plain, $m)) {
            foreach ($m[0] as $u) {
                $found[$u] = true;
            }
        }
        return array_keys($found);
    }

    /** The content with addresses swapped (longest first, in one pass). Both the plain and the JSON-escaped spelling are covered. @param array<string,string> $map */
    public static function swapUrls(string $content, array $map): string {
        if (!$map) {
            return $content;
        }
        $both = [];
        foreach ($map as $from => $to) {
            $both[$from] = $to;
            $both[str_replace('/', '\\/', $from)] = str_replace('/', '\\/', $to);
        }
        return strtr($content, $both);
    }

    /** Library items (global modules) the content points at: global_module="N" and global_parent="N". @return int[] */
    public static function refs(string $content): array {
        $out = [];
        if (preg_match_all('/\bglobal_(?:module|parent)="(\d{1,12})"/', $content, $m)) {
            foreach ($m[1] as $n) {
                $out[(int) $n] = true;
            }
        }
        return array_map('intval', array_keys($out));
    }

    /**
     * The content with library references pointed at the new items. A reference with no new item is removed (the module then keeps its
     * own content, as an ordinary module), so it never names some other post on this site.
     *
     * @param array<int,int> $refMap old id => new id
     */
    public static function remapRefs(string $content, array $refMap, bool $dropUnmapped = true): string {
        return (string) preg_replace_callback('/\s?\bglobal_(module|parent)="(\d{1,12})"/', static function (array $m) use ($refMap, $dropUnmapped): string {
            $old = (int) $m[2];
            if (isset($refMap[$old])) {
                return ' global_' . $m[1] . '="' . $refMap[$old] . '"';
            }
            return $dropUnmapped ? '' : $m[0];
        }, $content);
    }

    /**
     * The bodies of the code modules ([et_pb_code], [et_pb_fullwidth_code]): raw HTML that Divi prints as it is. Divi often stores them
     * base64-encoded, so a body that decodes to text is returned decoded as well. @return string[]
     */
    public static function codeBodies(string $content): array {
        $out = [];
        if (preg_match_all('#\[(et_pb_code|et_pb_fullwidth_code)\b[^\]]*\](.*?)\[/\1\]#s', $content, $m)) {
            foreach ($m[2] as $body) {
                $out[] = $body;
                $flat = preg_replace('/\s+/', '', $body) ?? '';
                if (strlen($flat) >= 16 && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $flat) === 1) {
                    $dec = base64_decode($flat, true);
                    if ($dec !== false && $dec !== '') {
                        $out[] = $dec;
                    }
                }
            }
        }
        return $out;
    }
}
