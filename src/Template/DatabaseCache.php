<?php
/**
 * Twig Cache with filesystem-first, DB fallback
 *
 * Prefers direct filesystem caching (fastest, opcache-friendly).
 * Falls back to DB-backed caching on restrictive hosts (WP Engine, etc.)
 * where wp-content is read-only.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Cache\CacheInterface;
use WPOS\Core\PrivateDir;
use WPOS\Database\Schema;

/**
 * Implements Twig CacheInterface with two modes, detected once at construction:
 *
 * Filesystem mode (preferred):
 *   write()        → temp file + rename (atomic) into wp-content/cache/ewb-twig/
 *   load()         → include_once from that directory
 *   getTimestamp() → filemtime()
 *
 * DB mode (fallback):
 *   write()        → wpdb INSERT + file in uploads/wpos/twig-cache (PrivateDir)
 *                    (atomic, same as above)
 *   load()         → DB row → file (rewritten unless it already holds exactly
 *                    the DB content) → include_once. A file is only ever
 *                    included after it has been compared with the DB content;
 *                    when no private directory is available nothing is
 *                    included and Twig compiles the template itself.
 *   getTimestamp() → DB SELECT
 *
 * Graceful degradation: if both modes fail, Twig recompiles from source
 * each request — identical to the previous `cache => false` behaviour.
 *
 * Entries are content-addressed: the key is a hash of Twig's template class
 * name, which Twig derives from the template's name AND source (plus Twig's
 * version and options). Changing a template therefore produces a NEW key; an
 * old entry is never served for new source, so saving a widget does not need
 * to (and no longer does) wipe the cache. Superseded entries are removed by
 * prune() once they are old.
 *
 * Writes are atomic: a compiled class is written to a sibling temp file
 * (LOCK_EX) and renamed over the key, so a concurrent request either finds no
 * file or a whole one — never a half-written PHP file to include (a parse
 * error there is a white screen of death for every page using the widget).
 */
class DatabaseCache implements CacheInterface {

    /** @var string wp-content/cache/ewb-twig — used in filesystem mode */
    private string $fsDir;

    /** @var bool Whether filesystem mode is active */
    private bool $useFilesystem;

    /** @var string DB table name (used in DB mode) */
    private string $table;


    /** Entries older than this are dropped by prune() (superseded or unused). */
    public const PRUNE_AFTER = 2592000; // 30 days

    /** An abandoned temp file (a writer died mid-write) is removed after this. */
    private const TEMP_MAX_AGE = 3600;

    /**
     * @param string|null $fsDir Override for the filesystem cache directory
     *                           (tests); defaults to wp-content/cache/ewb-twig
     */
    public function __construct(?string $fsDir = null) {
        $this->fsDir  = $fsDir ?? (WP_CONTENT_DIR . '/cache/ewb-twig');
        $this->table  = Schema::getTableName(Schema::TABLE_TWIG_CACHE);

        $this->useFilesystem = $this->detectFilesystemWritable();
    }

    /**
     * Generate a cache key for a template.
     *
     * In filesystem mode this returns a full file path (Twig expects this).
     * In DB mode it returns a SHA-256 hash used as DB primary key + tmp filename.
     */
    public function generateKey(string $name, string $className): string {
        $hash = hash('sha256', $className);

        if ($this->useFilesystem) {
            return $this->fsDir . '/' . $hash . '.php';
        }

        return $hash;
    }

    /**
     * Persist a compiled PHP class.
     */
    public function write(string $key, string $content): void {
        if ($this->useFilesystem) {
            if (!self::writeAtomically($key, $content)) {
                // Twig evals the compiled class for this request; later ones
                // use DB mode instead of failing the same way again.
                $this->rememberUnwritable();
            }
            return;
        }

        // DB mode
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->replace($this->table, [
            'cache_key'  => $key,
            'content'    => $content,
            'created_at' => time(),
        ], ['%s', '%s', '%d']);

        $this->writeTmpFile($key, $content);
    }

    /**
     * Load (include_once) a compiled template class.
     */
    public function load(string $key): void {
        if ($this->useFilesystem) {
            $this->includeSafely($key);
            return;
        }

        // DB mode. The file is code that is about to run, so it is included
        // only once it is known to hold what the DB holds for this key. The
        // old fast path included whatever sat at a predictable path in the
        // world-writable system temp directory.
        $tmpFile = $this->getTmpPath($key);
        if ($tmpFile === null) {
            return; // no private directory: Twig compiles from source
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $content = $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema constant
            "SELECT content FROM `{$this->table}` WHERE cache_key = %s",
            $key
        ));

        if (!is_string($content) || $content === '') {
            return;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (!is_file($tmpFile) || !hash_equals($content, (string) @file_get_contents($tmpFile))) {
            if (!$this->writeTmpFile($key, $content)) {
                return;
            }
        }

        $this->includeSafely($tmpFile);
    }

    /**
     * Get the timestamp when a cache entry was written.
     *
     * Used by Twig's auto_reload to decide if the cached version
     * is still fresh relative to the template source.
     */
    public function getTimestamp(string $key): int {
        if ($this->useFilesystem) {
            return file_exists($key) ? (int) @filemtime($key) : 0;
        }

        // DB mode
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ts = $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema constant
            "SELECT created_at FROM `{$this->table}` WHERE cache_key = %s",
            $key
        ));

        return $ts ? (int) $ts : 0;
    }

    /**
     * Write $content to $path completely or not at all.
     *
     * The bytes go to a sibling temp file under an exclusive lock, are checked
     * for the full length (file_put_contents reports a short write, e.g. a full
     * disk, as a smaller count rather than false), and are then renamed over
     * $path. rename() is atomic on one filesystem, so a concurrent include sees
     * the old file, no file, or the new file — never a partial one.
     *
     * @return bool Whether $path now holds $content
     */
    public static function writeAtomically(string $path, string $content): bool {
        $dir = dirname($path);
        // Nothing below can work in a directory we cannot write: say so
        // without making PHP raise a warning (see quietly()).
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Probe of the plugin's own cache dir; must not trigger WP_Filesystem credential prompts.
        if (!is_dir($dir) || !is_writable($dir)) {
            return false;
        }

        return (bool) self::quietly(static function () use ($path, $content): bool {
            $temp    = $path . '.tmp-' . bin2hex(random_bytes(4));
            $written = file_put_contents($temp, $content, LOCK_EX);

            if ($written !== strlen($content)) {
                wp_delete_file($temp);
                return false;
            }
            // rename() can be refused where the directory is writable (a
            // destination owned by another account under a sticky bit, some
            // network mounts). Fall back to a copy over it, verified whole.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace of a plugin-owned cache file; WP_Filesystem::move() is not atomic.
            if (!rename($temp, $path)) {
                $copied = copy($temp, $path) && filesize($path) === strlen($content);
                wp_delete_file($temp);
                if (!$copied) {
                    return false;
                }
            }
            // A rewritten file (a tampered or truncated one replaced, see load())
            // must not be served from opcache as it was (#410's writeAtomic() did this; kept through the merge).
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }

            return true;
        });
    }

    /**
     * Run a filesystem step whose failure is expected and handled by the caller.
     *
     * `@` is not enough: since PHP 8 a suppressed warning still reaches every
     * installed error handler, and some of them (the widget test-render in
     * WidgetEndpoints) record any error as the render's result, so a cache
     * rename refused by the host appeared as `rename(...): Permission denied`
     * on widget_save. A handler installed here swallows the warning first.
     *
     * @return mixed what $fn returned, false when it threw
     */
    private static function quietly(callable $fn) {
        set_error_handler(static fn (): bool => true);
        try {
            return $fn();
        } catch (\Throwable $e) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Remove superseded entries and abandoned temp files.
     *
     * Because keys are content hashes, an entry only becomes garbage when a
     * template changes (its old hash is never asked for again). Anything not
     * written for PRUNE_AFTER seconds is dropped; one still in use is simply
     * recompiled and rewritten (atomically) on its next request. Files that
     * other requests are writing right now (fresh `.tmp-` files) are left alone.
     *
     * @param int $maxAge Age in seconds after which an entry is dropped
     * @return int Number of files removed
     */
    public function prune(int $maxAge = self::PRUNE_AFTER): int {
        $removed = 0;
        $now     = time();

        foreach ([$this->fsDir, PrivateDir::path('twig-cache')] as $dir) {
            if ($dir === null || !is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                // index.php is the private directory's deny file, not an entry.
                if (!is_file($file) || basename($file) === 'index.php') {
                    continue;
                }
                $age    = $now - (int) @filemtime($file);
                $isTemp = strpos(basename($file), '.tmp-') !== false;
                if ($age > ($isTemp ? self::TEMP_MAX_AGE : $maxAge) && \WPOS\Support\Files::delete($file)) {
                    $removed++;
                }
            }
        }

        if (!$this->useFilesystem && isset($GLOBALS['wpdb'])) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema constant
                "DELETE FROM `{$this->table}` WHERE created_at < %d",
                $now - $maxAge
            ));
        }

        return $removed;
    }

    /**
     * include_once a compiled class, treating a broken file as a cache miss.
     *
     * A file that cannot be included (unreadable, or a parse error from a
     * truncated write by an older version of this class) must not fatal the
     * request: it is deleted so the next compile replaces it, and Twig falls
     * back to compiling the template for this request.
     */
    private function includeSafely(string $file): void {
        if (!is_file($file)) {
            return;
        }

        try {
            include_once $file;
        } catch (\Throwable $e) {
            wp_delete_file($file);
        }
    }

    /**
     * Check whether the active mode is filesystem.
     *
     * Used by CacheInvalidation to know which paths to clean.
     */
    public function isFilesystemMode(): bool {
        return $this->useFilesystem;
    }

    /**
     * Get the filesystem cache directory path.
     */
    public static function getFilesystemDir(): string {
        return WP_CONTENT_DIR . '/cache/ewb-twig';
    }

    /**
     * Get the directory of the DB-mode class files (uploads/wpos/twig-cache, PrivateDir).
     * Empty string when uploads is unusable.
     */
    public static function getTmpDir(): string {
        return PrivateDir::path('twig-cache') ?? '';
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    /**
     * Test if wp-content/cache/ewb-twig/ is writable.
     *
     * Creates the directory if needed, writes a probe file, verifies,
     * and cleans up. Result is cached for the lifetime of this object.
     */
    private function detectFilesystemWritable(): bool {
        // A directory found unwritable is not re-probed on every request.
        $verdictKey = 'ewb_twig_fs_unwritable_' . md5($this->fsDir);
        if (function_exists('get_transient') && get_transient($verdictKey) !== false) {
            return false;
        }

        $ok = (bool) self::quietly(function (): bool {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Plugin-owned cache dir; direct call keeps mode 0755 and avoids WP_Filesystem credential prompts.
            if (!is_dir($this->fsDir) && !mkdir($this->fsDir, 0755, true) && !is_dir($this->fsDir)) {
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Probe of the plugin's own cache dir; must not trigger WP_Filesystem credential prompts.
            if (!is_writable($this->fsDir)) {
                return false;
            }

            // Write a probe file to confirm actual writability
            $probe = $this->fsDir . '/.probe-' . bin2hex(random_bytes(3));
            if (file_put_contents($probe, 'ok') === false) {
                return false;
            }
            wp_delete_file($probe);

            return true;
        });

        if (!$ok) {
            $this->rememberUnwritable();
        }

        return $ok;
    }

    /**
     * Remember for an hour that the filesystem directory cannot be written, so
     * the next requests go straight to DB mode.
     */
    private function rememberUnwritable(): void {
        if (function_exists('set_transient')) {
            set_transient('ewb_twig_fs_unwritable_' . md5($this->fsDir), 1, 3600);
        }
    }

    /**
     * Build the file path for a given cache key (DB mode only); null when the
     * key is not a SHA-256 hash (generateKey() only ever makes those) or there
     * is no private directory.
     */
    private function getTmpPath(string $key): ?string {
        if (!preg_match('/^[a-f0-9]{64}$/', $key)) {
            return null;
        }
        $dir = PrivateDir::ensure('twig-cache');

        return $dir === null ? null : $dir . '/' . $key . '.php';
    }

    /**
     * Write compiled PHP to its file for include_once (DB mode only).
     */
    private function writeTmpFile(string $key, string $content): bool {
        $file = $this->getTmpPath($key);
        if ($file === null || !self::writeAtomically($file, $content)) {
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return true;
    }
}
