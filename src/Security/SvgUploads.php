<?php
/**
 * SVG uploads through WordPress's own uploaders (PG-046).
 *
 * The plugin's own upload paths already clean SVGs (SvgUploadGuard, hooked
 * around each call by WpEndpoints::withExtendedMediaMimes()). This class covers
 * every other path that ends in wp_handle_upload() / wp_handle_sideload(): the
 * wp-admin Media Library, the block editor and Elementor uploaders, ACF image
 * and file fields, media_sideload_image() from any plugin.
 *
 * Two independent parts:
 *
 *   - Always on: a late `wp_handle_upload_prefilter` and
 *     `wp_handle_sideload_prefilter` that runs every .svg through
 *     SvgUploadGuard, whoever made SVG an allowed type (this setting, another
 *     plugin, a snippet). Unsafe SVGs are refused for users without
 *     `unfiltered_html` and stored cleaned for those with it; an SVG that
 *     cannot be parsed is refused for everyone. When nothing allows SVG,
 *     WordPress refuses the type anyway, so this changes nothing there.
 *
 *   - Opt-in (off by default): "Allow SVG uploads" adds image/svg+xml to the
 *     allowed upload types for users who can `upload_files`, and fixes the
 *     file-type check WordPress otherwise fails on many SVGs.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class SvgUploads
{
    /** '1' / '0'. Absent = off. */
    public const OPTION = 'wpos_svg_uploads_enabled';

    public const MIME = 'image/svg+xml';

    /**
     * After every other plugin's prefilter (Safe SVG and the like run at 10),
     * and after the plugin's own per-call one at 9999, which keeps its refusal
     * message for its REST response; re-cleaning an already clean SVG is a no-op.
     */
    public const PREFILTER_PRIORITY = 10000;

    public static function init(): void
    {
        add_filter('wp_handle_upload_prefilter', [self::class, 'prefilter'], self::PREFILTER_PRIORITY);
        add_filter('wp_handle_sideload_prefilter', [self::class, 'prefilter'], self::PREFILTER_PRIORITY);
        add_filter('upload_mimes', [self::class, 'filterUploadMimes'], 10, 2);
        add_filter('wp_check_filetype_and_ext', [self::class, 'filterFiletype'], 10, 5);
    }

    public static function isEnabled(): bool
    {
        $value = get_option(self::OPTION, false);
        return $value === true || $value === 1 || $value === '1';
    }

    /**
     * `wp_handle_upload_prefilter` / `wp_handle_sideload_prefilter`.
     *
     * @param mixed $file
     * @return mixed
     */
    public static function prefilter($file)
    {
        return is_array($file) ? SvgUploadGuard::filterSideload($file) : $file;
    }

    /**
     * `upload_mimes`.
     *
     * @param mixed $mimes
     * @param mixed $user int|WP_User|null, as WordPress passes it
     * @return mixed
     */
    public static function filterUploadMimes($mimes, $user = null)
    {
        if (!is_array($mimes)) {
            return $mimes;
        }
        return self::addSvgMime($mimes, self::isEnabled(), self::userCanUpload($user));
    }

    /**
     * `wp_check_filetype_and_ext`. finfo reports SVGs as image/svg+xml,
     * text/xml, text/plain or text/html depending on the file, and WordPress's
     * real-mime cross-check refuses the last three. Only applied while the
     * setting is on and SVG is in the caller's allowed types.
     *
     * @param mixed $data
     * @param mixed $file
     * @param mixed $filename
     * @param mixed $mimes
     * @param mixed $realMime
     * @return mixed
     */
    public static function filterFiletype($data, $file, $filename, $mimes = null, $realMime = null)
    {
        if (!is_array($data) || !self::isEnabled()) {
            return $data;
        }
        if (!is_array($mimes)) {
            $mimes = function_exists('get_allowed_mime_types') ? get_allowed_mime_types() : [];
        }
        return self::fixSvgFiletype($data, (string) $filename, $mimes);
    }

    /**
     * Pure: the allowed-types map with SVG added when the setting is on and the
     * user may upload.
     *
     * @param array<string,string> $mimes
     * @return array<string,string>
     */
    public static function addSvgMime(array $mimes, bool $enabled, bool $canUpload): array
    {
        if ($enabled && $canUpload && !self::svgAllowed($mimes)) {
            $mimes['svg'] = self::MIME;
        }
        return $mimes;
    }

    /**
     * Pure: force ext/type for a .svg file when SVG is an allowed type.
     *
     * @param array<string,mixed> $data
     * @param array<string,string> $mimes
     * @return array<string,mixed>
     */
    public static function fixSvgFiletype(array $data, string $filename, array $mimes): array
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'svg' || !self::svgAllowed($mimes)) {
            return $data;
        }
        $data['ext']  = 'svg';
        $data['type'] = self::MIME;
        return $data;
    }

    /** @param array<string,string> $mimes */
    private static function svgAllowed(array $mimes): bool
    {
        foreach ($mimes as $exts => $mime) {
            if ($mime === self::MIME && in_array('svg', explode('|', strtolower((string) $exts)), true)) {
                return true;
            }
        }
        return false;
    }

    /** @param mixed $user */
    private static function userCanUpload($user): bool
    {
        if ($user !== null && $user !== 0 && function_exists('user_can')) {
            return (bool) user_can($user, 'upload_files');
        }
        return function_exists('current_user_can') && current_user_can('upload_files');
    }
}
