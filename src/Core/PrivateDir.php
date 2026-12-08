<?php
/**
 * A directory for PHP files this plugin generates and later `include`s.
 *
 * A file the plugin includes is code the plugin runs, so it must not live
 * somewhere another account on the host can write to (a predictable path in
 * the shared, world-writable system temp directory is exactly that). These
 * directories sit under uploads/wpos/ (UploadDirs), owned by the site's own user,
 * and carry the deny files (.htaccess, index.php) so a web request cannot
 * reach them either.
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class PrivateDir
{
    private const DENY_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";

    /**
     * Path of uploads/wpos/<sub>, without creating it; null when
     * uploads is unusable.
     */
    public static function path(string $sub): ?string
    {
        if (!function_exists('wp_upload_dir')) {
            return null;
        }
        $uploads = wp_upload_dir();
        if (!is_array($uploads) || !empty($uploads['error']) || empty($uploads['basedir'])) {
            return null;
        }

        return UploadDirs::resolve((string) $uploads['basedir'], 'wpos') . '/' . trim($sub, '/');
    }

    /**
     * The directory, created (with the deny files) if needed; null when it
     * cannot be. Callers must treat null as "do not include anything".
     */
    public static function ensure(string $sub): ?string
    {
        $dir = self::path($sub);
        if ($dir === null) {
            return null;
        }
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return null;
        }
        if (!file_exists($dir . '/index.php')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }
        if (!is_readable($dir . '/.htaccess')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($dir . '/.htaccess', self::DENY_HTACCESS);
        }

        return $dir;
    }
}
