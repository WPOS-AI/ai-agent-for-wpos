<?php
/**
 * gb_media and sideload (03 §8): external URLs → attachments, so blocks get a real attachment id, sizeSlug
 * and wp-image-N class (the class itself comes from the core/image generator, Markup\Core\Media).
 *
 * - Each item is fetched with download_url() (wp-admin/includes/file.php), which uses wp_safe_remote_get(),
 *   so private and loopback addresses are refused (wp-includes/http.php wp_http_validate_url), and attached
 *   with media_handle_sideload() (wp-admin/includes/media.php) as the acting user. Only types
 *   wp_check_filetype_and_ext() allows (the upload checks of wp_handle_sideload, wp-admin/includes/file.php),
 *   at most wp_max_upload_size() bytes (wp-includes/media.php).
 * - `alt` is stored in `_wp_attachment_image_alt`, `title` as the post title, `caption` as the excerpt.
 * - With `dedupe` an attachment sideloaded earlier from the same URL (meta `_wpos_gb_source_url`) is reused.
 * - A failed item reports `gb_media_error`; the call is `partial` when some items succeeded, and refused with
 *   `gb_media_error` when none did.
 *
 * Owner: GB-GEN-MEDIA. Spec: 03 §8; contract contracts/tools/gb_media.json.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Media
{
    /** Meta key of the URL an attachment was sideloaded from (03 §8). */
    public const SOURCE_META = '_wpos_gb_source_url';

    /** Seconds download_url() may take per item. */
    private const TIMEOUT = 30;

    /**
     * The gb_media result: {outcome, items: [{url, ref?, outcome, attachment_id, src, sizes, mime, alt} |
     * {url, ref?, outcome: failed, error}], warnings}.
     *
     * @param list<array{url:string,alt?:string,title?:string,caption?:string,ref?:string}> $items
     */
    public function sideload(array $items, bool $dedupe): array
    {
        if (function_exists('current_user_can') && !current_user_can('upload_files')) {
            throw EngineError::make('gb_forbidden', ['doc' => 'the media library', 'capability' => 'upload_files']);
        }
        self::loadAdminIncludes();
        $rows = [];
        $saved = 0;
        $reused = 0;
        $failed = 0;
        foreach ($items as $item) {
            $url = (string) ($item['url'] ?? '');
            $row = ['url' => $url];
            if (isset($item['ref'])) {
                $row['ref'] = (string) $item['ref'];
            }
            try {
                $existing = $dedupe ? self::findBySource($url) : null;
                if ($existing !== null) {
                    $rows[] = $row + ['outcome' => 'reused'] + self::describe($existing);
                    $reused++;
                    continue;
                }
                $id = self::sideloadOne($url, $item);
                $rows[] = $row + ['outcome' => 'saved'] + self::describe($id);
                $saved++;
            } catch (EngineError $e) {
                $rows[] = $row + ['outcome' => 'failed', 'error' => $e->envelope()['error']];
                $failed++;
            }
        }
        if ($failed > 0 && $saved + $reused === 0) {
            $first = null;
            foreach ($rows as $r) {
                if ($r['outcome'] === 'failed') {
                    $first = $r;
                    break;
                }
            }
            $blocked = array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'failed' && ($r['error']['code'] ?? null) !== 'gb_media_blocked') === [];
            throw EngineError::make($blocked ? 'gb_media_blocked' : 'gb_media_error', [
                'url' => $first['url'] ?? '',
                'reason' => $first['error']['data']['reason'] ?? 'failed',
                'items' => $rows,
            ]);
        }
        $outcome = $failed > 0 ? 'partial' : ($saved > 0 ? 'saved' : 'noop');
        return ['outcome' => $outcome, 'items' => $rows, 'warnings' => []];
    }

    /**
     * Image block attributes for a sideloaded item (03 §8 `sideload: true`): `id`, `sizeSlug` ($preferred when
     * that size exists, else `full`) and the `url` of that size. Pure static helper for the write path; the
     * generator adds `wp-image-<id>` from `id`.
     *
     * @param array{attachment_id?:int,src?:string,sizes?:array} $item a gb_media result item
     * @return array{id?:int,sizeSlug?:string,url?:string}
     */
    public static function imageAttributes(array $item, string $preferred = 'large'): array
    {
        if (!isset($item['attachment_id'])) {
            return [];
        }
        $sizes = is_array($item['sizes'] ?? null) ? $item['sizes'] : [];
        $slug = isset($sizes[$preferred]['url']) ? $preferred : 'full';
        $url = $sizes[$slug]['url'] ?? ($item['src'] ?? null);
        $out = ['id' => (int) $item['attachment_id'], 'sizeSlug' => $slug];
        if (is_string($url) && $url !== '') {
            $out['url'] = $url;
        }
        return $out;
    }

    /** The attachment previously sideloaded from $url, or null. */
    public static function findBySource(string $url): ?int
    {
        $ids = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'suppress_filters' => true,
            'meta_query' => [['key' => self::SOURCE_META, 'value' => $url]],
        ]);
        return $ids ? (int) $ids[0] : null;
    }

    private static function sideloadOne(string $url, array $item): int
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw self::error($url, 'the URL is not an http(s) URL');
        }
        // wp_safe_remote_get() (reject_unsafe_urls) refuses private and loopback hosts.
        $tmp = download_url($url, self::TIMEOUT);
        if (is_wp_error($tmp)) {
            if (self::blocked($tmp)) {
                throw EngineError::make('gb_media_blocked', ['url' => $url, 'reason' => rtrim($tmp->get_error_message(), '.')]);
            }
            throw self::error($url, $tmp->get_error_message());
        }
        try {
            $size = (int) @filesize($tmp);
            if ($size <= 0) {
                throw self::error($url, 'the download is empty');
            }
            if ($size > wp_max_upload_size()) {
                throw self::error($url, sprintf('the file is %d bytes, over the upload limit of %d', $size, wp_max_upload_size()));
            }
            $name = self::fileName($url, $tmp);
            $check = wp_check_filetype_and_ext($tmp, $name);
            if (empty($check['type']) || empty($check['ext'])) {
                throw self::error($url, 'the file type is not allowed');
            }
            if (!empty($check['proper_filename'])) {
                $name = $check['proper_filename'];
            }
            $post = [];
            if (isset($item['caption'])) {
                $post['post_excerpt'] = (string) $item['caption'];
            }
            $title = isset($item['title']) ? (string) $item['title'] : null;
            $file = ['name' => $name, 'tmp_name' => $tmp, 'size' => $size];
            $id = media_handle_sideload($file, 0, $title, $post);
            if (is_wp_error($id)) {
                throw self::error($url, $id->get_error_message());
            }
            $tmp = null; // moved into the uploads directory by media_handle_sideload
        } finally {
            if (is_string($tmp) && file_exists($tmp)) {
                wp_delete_file($tmp);
            }
        }
        $id = (int) $id;
        // Part of the undo run (EVAL-F1): wp_insert_attachment() fires add_attachment, not wp_insert_post, so the
        // ledger saw only its meta. Undo of a post_created attachment is wp_delete_post( , true ) →
        // wp_delete_attachment(), which removes its files too.
        if (class_exists('\\WPOS\\Undo\\UndoRecorder')) {
            \WPOS\Undo\UndoRecorder::capture('post_created', $id, '', null, 'attachment #' . $id . ' ' . $name);
        }
        update_post_meta($id, self::SOURCE_META, $url);
        if (isset($item['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field((string) $item['alt']));
        }
        return $id;
    }

    /**
     * The file name to attach: the URL's base name, with the extension of the detected type when the name
     * has none (a URL such as https://example.com/photo?id=3).
     */
    private static function fileName(string $url, string $tmp): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $base = sanitize_file_name(rawurldecode(wp_basename($path)));
        if ($base === '' || $base === '.') {
            $base = 'media';
        }
        if (pathinfo($base, PATHINFO_EXTENSION) === '') {
            $mime = function_exists('wp_get_image_mime') ? wp_get_image_mime($tmp) : false;
            $ext = null;
            if (is_string($mime)) {
                foreach (wp_get_mime_types() as $exts => $m) {
                    if ($m === $mime) {
                        $ext = explode('|', $exts)[0];
                        break;
                    }
                }
            }
            $base .= '.' . ($ext ?? 'bin');
        }
        return $base;
    }

    /** @return array{attachment_id:int,src:string,sizes:array,mime:string,alt:string} */
    private static function describe(int $id): array
    {
        $src = (string) wp_get_attachment_url($id);
        $meta = wp_get_attachment_metadata($id);
        $sizes = [];
        if (is_array($meta) && isset($meta['width'], $meta['height'])) {
            $sizes['full'] = ['url' => $src, 'width' => (int) $meta['width'], 'height' => (int) $meta['height']];
        }
        foreach ((is_array($meta['sizes'] ?? null) ? $meta['sizes'] : []) as $slug => $s) {
            $img = wp_get_attachment_image_src($id, (string) $slug);
            if (is_array($img)) {
                $sizes[(string) $slug] = ['url' => (string) $img[0], 'width' => (int) $img[1], 'height' => (int) $img[2]];
            }
        }
        return [
            'attachment_id' => $id,
            'src' => $src,
            'sizes' => $sizes === [] ? new \stdClass() : $sizes,
            'mime' => (string) get_post_mime_type($id),
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
        ];
    }

    /**
     * A download the site itself refuses: WP_Http::request()'s block_request() (WP_HTTP_BLOCK_EXTERNAL without
     * the host in WP_ACCESSIBLE_HOSTS, wp-includes/class-wp-http.php) or wp_safe_remote_get()'s reject_unsafe_urls
     * (wp_http_validate_url(): "A valid URL was not provided."). Retrying cannot help.
     */
    public static function blocked(\WP_Error $e): bool
    {
        return in_array('http_request_not_executed', $e->get_error_codes(), true)
            || str_contains($e->get_error_message(), 'User has blocked requests through HTTP')
            || ($e->get_error_code() === 'http_request_failed' && str_contains($e->get_error_message(), 'A valid URL was not provided'));
    }

    private static function error(string $url, string $reason): EngineError
    {
        return EngineError::make('gb_media_error', ['url' => $url, 'reason' => $reason]);
    }

    private static function loadAdminIncludes(): void
    {
        if (!defined('ABSPATH')) {
            return;
        }
        foreach (['file.php', 'media.php', 'image.php'] as $f) {
            if (is_file(ABSPATH . 'wp-admin/includes/' . $f)) {
                require_once ABSPATH . 'wp-admin/includes/' . $f;
            }
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
