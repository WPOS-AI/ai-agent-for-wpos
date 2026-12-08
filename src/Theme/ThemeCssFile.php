<?php
/**
 * Theme CSS file
 *
 * Stores the active theme's front-end CSS as a static file in uploads, named
 * by a hash of its content, so browsers and CDNs cache it instead of every
 * page carrying ~13 KB of inline CSS (PG-018). A changed theme produces a new
 * file name, so no stale copy can be served; old files are pruned lazily.
 *
 * Every failure (offloaded uploads, read-only disk, no upload URL) returns
 * null and the caller falls back to inline output.
 *
 * @package WPOS\Theme
 */

namespace WPOS\Theme;

defined('ABSPATH') || exit;

class ThemeCssFile {

    /** Directory under uploads. Public: the files are plain stylesheets. */
    public const DIR = 'wpos-theme-css';

    /**
     * Superseded files younger than this are kept: full-page caches may still
     * serve HTML that links them.
     */
    private const KEEP_SECONDS = 604800; // 7 days

    /** Hard cap on files kept in the directory, current file included. */
    private const MAX_FILES = 50;

    private ?string $dir;
    private ?string $url;

    /**
     * @param string|null $dir Absolute directory to write to (default: uploads/wpos-theme-css)
     * @param string|null $url Public URL of that directory
     */
    public function __construct(?string $dir = null, ?string $url = null) {
        if ($dir === null || $url === null) {
            [$dir, $url] = self::uploadsLocation();
        }
        $this->dir = $dir !== null ? rtrim($dir, '/\\') : null;
        $this->url = $url !== null ? rtrim($url, '/') : null;
    }

    /**
     * File name for a given CSS string.
     */
    public static function fileName(string $css): string {
        return 'theme-' . substr(hash('sha256', $css), 0, 16) . '.css';
    }

    /**
     * Public URL of the file holding $css, writing it first if it does not
     * exist yet. Null when the file can't be written or served.
     */
    public function url(string $css): ?string {
        if ($css === '' || $this->dir === null || $this->url === null) {
            return null;
        }
        $name = self::fileName($css);
        $path = $this->dir . '/' . $name;
        if (!$this->isWritten($path, $css) && !$this->write($path, $css)) {
            return null;
        }
        return $this->url . '/' . $name;
    }

    /**
     * Write the file for $css (if missing) and prune superseded files.
     * Called when a theme is saved. Returns whether the file is in place.
     */
    public function regenerate(string $css): bool {
        if ($this->url($css) === null) {
            return false;
        }
        $this->prune(self::fileName($css));
        return true;
    }

    /**
     * Delete superseded theme-*.css files that are older than KEEP_SECONDS, and
     * any beyond MAX_FILES (oldest first). Never deletes $keep.
     */
    public function prune(string $keep): void {
        if ($this->dir === null || !is_dir($this->dir)) {
            return;
        }
        $files = glob($this->dir . '/theme-*.css') ?: [];
        $mtimes = [];
        foreach ($files as $file) {
            if (basename($file) !== $keep) {
                $mtimes[$file] = (int) @filemtime($file);
            }
        }
        arsort($mtimes); // newest first
        $cutoff = time() - self::KEEP_SECONDS;
        $rank = 1; // the current file takes one slot
        foreach ($mtimes as $file => $mtime) {
            $rank++;
            if ($mtime < $cutoff || $rank > self::MAX_FILES) {
                wp_delete_file($file);
            }
        }
    }

    public function directory(): ?string {
        return $this->dir;
    }

    private function isWritten(string $path, string $css): bool {
        return is_file($path) && @filesize($path) === strlen($css);
    }

    private function write(string $path, string $css): bool {
        if (!is_dir($this->dir) && !wp_mkdir_p($this->dir)) {
            return false;
        }
        if (!is_file($this->dir . '/index.php')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($this->dir . '/index.php', "<?php // Silence is golden.\n");
        }

        // Write to a temp file and rename, so a concurrent request never links
        // a half-written stylesheet.
        $tmp = $path . '.' . uniqid('', true) . '.tmp';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        $written = @file_put_contents($tmp, $css, LOCK_EX);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace of the plugin-owned stylesheet; WP_Filesystem::move() is not atomic.
        if ($written !== strlen($css) || !@rename($tmp, $path)) {
            wp_delete_file($tmp);
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Sets 0644 on the plugin's own generated stylesheet after the atomic rename.
        @chmod($path, 0644);
        return true;
    }

    /**
     * Uploads dir + URL for theme CSS, or [null, null] when uploads are
     * offloaded to a stream wrapper (S3 and the like): a stat per page view
     * there is a remote request, so those sites keep inline output.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function uploadsLocation(): array {
        if (!function_exists('wp_upload_dir')) {
            return [null, null];
        }
        $uploads = wp_upload_dir(null, false);
        $basedir = (string) ($uploads['basedir'] ?? '');
        $baseurl = (string) ($uploads['baseurl'] ?? '');
        if (!empty($uploads['error']) || $basedir === '' || $baseurl === '') {
            return [null, null];
        }
        if (function_exists('wp_is_stream') && wp_is_stream($basedir)) {
            return [null, null];
        }
        if (function_exists('set_url_scheme')) {
            $baseurl = set_url_scheme($baseurl);
        }
        return [$basedir . '/' . self::DIR, $baseurl . '/' . self::DIR];
    }
}
