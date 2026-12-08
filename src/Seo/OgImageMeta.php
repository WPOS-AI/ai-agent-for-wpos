<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * og:image structured properties (PG-033): og:image:width / :height / :type /
 * :alt for an og:image that is a local media-library attachment.
 *
 * Shared by the legacy SeoFrontend and the engine-path SeoEngineFrontend so both
 * heads print the same tags. The attachment is resolved from the stored
 * og_image_id first; only when that id doesn't own the printed file is the URL
 * looked up (attachment_url_to_postid, with a "-WxH" size suffix stripped for
 * sized URLs, cached per URL in the object cache). Width and height come from the
 * size whose URL is the one actually printed, so a "large" thumbnail URL gets the
 * large dimensions, not the original's. An id whose files don't include the
 * printed URL is ignored, so a stale og_image_id never mislabels another image.
 * Remote images (or anything unresolvable) print no extra tags.
 */
final class OgImageMeta
{
    /** Cache group/TTL for the URL -> attachment id lookup. */
    private const CACHE_GROUP = 'wpos_og_image';
    private const CACHE_TTL = 3600;

    /**
     * The image URL for a stored og_image_id, used when og_image itself is
     * empty. Same "large" size the thumbnail fallback prints. '' when the id is
     * not an image attachment.
     */
    public static function urlForId(int $attachmentId): string
    {
        if ($attachmentId <= 0) {
            return '';
        }
        try {
            if (!self::isImage($attachmentId)) {
                return '';
            }
            $url = \wp_get_attachment_image_url($attachmentId, 'large');

            return \is_string($url) ? $url : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The og:image:* meta lines for $url (newline-terminated), or '' when the
     * URL is not a resolvable local image attachment.
     */
    public static function tags(string $url, int $preferredId = 0): string
    {
        $info = self::resolve($url, $preferredId);
        if ($info === null) {
            return '';
        }

        $out = '';
        if ($info['width'] > 0 && $info['height'] > 0) {
            $out .= '<meta property="og:image:width" content="' . $info['width'] . '" />' . "\n";
            $out .= '<meta property="og:image:height" content="' . $info['height'] . '" />' . "\n";
        }
        if ($info['type'] !== '') {
            $out .= '<meta property="og:image:type" content="' . \esc_attr($info['type']) . '" />' . "\n";
        }
        if ($info['alt'] !== '') {
            $out .= '<meta property="og:image:alt" content="' . \esc_attr($info['alt']) . '" />' . "\n";
        }

        return $out;
    }

    /**
     * Resolve $url to an attachment and the dimensions/type of the exact file it
     * points at.
     *
     * @return array{id:int,width:int,height:int,type:string,alt:string}|null
     */
    public static function resolve(string $url, int $preferredId = 0): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        try {
            // The known id (og_image_id, or the thumbnail when that is the
            // fallback) is tried first: when it owns the printed file there is
            // no URL lookup at all. attachment_url_to_postid is a postmeta
            // meta_value query that WP core does not cache, so it only runs
            // when the id is missing or stale, and its answer is cached per URL.
            if ($preferredId > 0) {
                $info = self::infoFor($preferredId, $url);
                if ($info !== null) {
                    return $info;
                }
            }

            $found = self::lookupId($url);
            if ($found > 0 && $found !== $preferredId) {
                return self::infoFor($found, $url);
            }
        } catch (\Throwable $e) {
            // Head output must never fatal over optional image metadata.
        }

        return null;
    }

    /**
     * @return array{id:int,width:int,height:int,type:string,alt:string}|null
     */
    private static function infoFor(int $id, string $url): ?array
    {
        if (!self::isImage($id)) {
            return null;
        }
        $file = self::fileFor($id, $url);
        if ($file === null) {
            return null;
        }
        $alt = \get_post_meta($id, '_wp_attachment_image_alt', true);

        return [
            'id' => $id,
            'width' => $file['width'],
            'height' => $file['height'],
            'type' => $file['type'],
            'alt' => trim(\is_string($alt) ? $alt : ''),
        ];
    }

    /**
     * Attachment id for $url via attachment_url_to_postid (retried without a
     * "-WxH" size suffix), cached per URL in the object cache. A cached id is
     * still checked against the printed file by infoFor(), so a stale entry
     * can only cost the extra tags until it expires, never mislabel an image.
     */
    private static function lookupId(string $url): int
    {
        $key = md5(self::normalise($url));
        if (\function_exists('wp_cache_get')) {
            $hit = false;
            $cached = \wp_cache_get($key, self::CACHE_GROUP, false, $hit);
            if ($hit && \is_int($cached)) {
                return $cached;
            }
        }

        $found = (int) \attachment_url_to_postid($url);
        if ($found <= 0) {
            // attachment_url_to_postid only knows the full-size file; a sized
            // URL (photo-1024x683.jpg) resolves through its base name.
            $base = preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', self::stripQuery($url));
            if (\is_string($base) && $base !== self::stripQuery($url)) {
                $found = (int) \attachment_url_to_postid($base);
            }
        }
        $found = max(0, $found);

        if (\function_exists('wp_cache_set')) {
            \wp_cache_set($key, $found, self::CACHE_GROUP, self::CACHE_TTL);
        }

        return $found;
    }

    /**
     * Dimensions + mime of the attachment file (full or an intermediate size)
     * whose URL is $url; null when none of its files is $url.
     *
     * @return array{width:int,height:int,type:string}|null
     */
    private static function fileFor(int $id, string $url): ?array
    {
        $full = \wp_get_attachment_url($id);
        if (!\is_string($full) || $full === '') {
            return null;
        }
        $meta = \wp_get_attachment_metadata($id);
        $meta = \is_array($meta) ? $meta : [];
        $mime = (string) \get_post_mime_type($id);
        $want = self::normalise($url);

        if (self::normalise($full) === $want) {
            return [
                'width' => (int) ($meta['width'] ?? 0),
                'height' => (int) ($meta['height'] ?? 0),
                'type' => $mime,
            ];
        }

        $dir = substr(self::stripQuery($full), 0, (int) strrpos(self::stripQuery($full), '/') + 1);
        foreach ((array) ($meta['sizes'] ?? []) as $size) {
            if (!\is_array($size) || empty($size['file'])) {
                continue;
            }
            if (self::normalise($dir . $size['file']) === $want) {
                return [
                    'width' => (int) ($size['width'] ?? 0),
                    'height' => (int) ($size['height'] ?? 0),
                    // Sizes can be converted (e.g. WebP output); prefer the size's own mime.
                    'type' => (string) ($size['mime-type'] ?? $mime),
                ];
            }
        }

        return null;
    }

    private static function isImage(int $id): bool
    {
        return str_starts_with((string) \get_post_mime_type($id), 'image/');
    }

    private static function stripQuery(string $url): string
    {
        return (string) preg_replace('/[?#].*$/', '', $url);
    }

    /** Compare URLs ignoring scheme, query/fragment and host case. */
    private static function normalise(string $url): string
    {
        $url = self::stripQuery(html_entity_decode(trim($url), ENT_QUOTES));
        $url = (string) preg_replace('#^https?:#i', '', $url);

        return (string) preg_replace_callback('#^//[^/]+#', static fn (array $m): string => strtolower($m[0]), $url);
    }
}
