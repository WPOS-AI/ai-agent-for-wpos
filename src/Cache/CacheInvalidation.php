<?php
/**
 * Cache Invalidation Hooks
 *
 * @package WPOS
 */

namespace WPOS\Cache;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;
use WPOS\Template\DatabaseCache;

/**
 * Manages cache invalidation on content updates
 */
class CacheInvalidation {

    /**
     * Cache manager instance
     *
     * @var CacheManager
     */
    private CacheManager $cacheManager;

    /**
     * Constructor
     */
    public function __construct() {
        $this->cacheManager = new CacheManager();
        $this->registerHooks();
    }

    /**
     * Register WordPress hooks for cache invalidation
     */
    private function registerHooks(): void {
        // Widget updates (Layer 1 + 2 + 3)
        add_action('wpos_widget_updated', [$this, 'invalidateWidgetCache'], 10, 1);

        // Post updates (Layer 4: Datasource results). The hooks that fire
        // while the write is still in progress only mark the post; the bump
        // happens once the write is complete, so a list rebuilt in between
        // (before meta / featured_media / the trash status are stored) is
        // still retired.
        add_action('save_post', [$this, 'markPostPending'], 10, 1);
        add_action('wp_trash_post', [$this, 'markPostPending'], 10, 1);
        add_action('delete_post', [$this, 'markPostPending'], 10, 1);
        // REST / block-editor saves write meta and featured_media after
        // save_post; wp_after_insert_post fires once those are stored.
        add_action('wp_after_insert_post', [$this, 'invalidateForPost'], 10, 1);
        add_action('deleted_post', [$this, 'retirePendingPost'], 10, 1);
        // save_post with no wp_after_insert_post after it (a plugin firing
        // save_post itself, wp_insert_post(..., fire_after_hooks: false)
        // whose caller never fires it): bump once when the request ends.
        add_action('shutdown', [$this, 'flushPendingPosts'], 10, 0);

        // Term updates (affects category/tag queries)
        add_action('edited_term', [$this, 'invalidateDatasourceCache'], 10, 1);
        add_action('delete_term', [$this, 'invalidateDatasourceCache'], 10, 1);

        // MenuSource and OptionsSource read live and cache nothing, so menu and
        // option writes have nothing to invalidate. The updated_option hook
        // also ran a pattern delete (a KEYS scan on Redis, two DELETE ... LIKE
        // queries on transients) on every option write on the site, and must
        // never bump a generation: that bump is itself an option write.
    }

    /**
     * Invalidate cache for a specific widget
     *
     * Clears:
     * - Layer 1: Widget definition cache
     * - Layer 3: Control CSS cache
     *
     * Layer 2 (the Twig compilation cache) is NOT cleared here: its entries are
     * content-addressed (keyed by a hash of the template source), so an edited
     * widget compiles to a new entry and the old one is simply never asked for
     * again. Wiping every compiled template on each save made a save cost every
     * other widget a recompile and, while files were being deleted and rewritten
     * under live traffic, could leave a request including a missing or partial
     * file. Superseded entries are pruned by age instead (pruneTwigCache()).
     *
     * @param int $widgetId Widget ID
     */
    public function invalidateWidgetCache(int $widgetId): void {
        // Layer 1: Delete widget definition cache
        $this->cacheManager->delete('ewb_widget_def_' . $widgetId);

        // Layer 2: no wipe (see above) — only age out superseded entries
        $this->pruneTwigCache();

        // Layer 3: Delete control CSS cache
        // Since we use hash-based keys, we need to delete all CSS cache
        $this->cacheManager->deletePattern('ewb_control_css_*');
        $this->cacheManager->deletePattern('ewb_responsive_css_*');

        // The pattern deletes above reach nothing on the transient backend or
        // Memcached; a new generation number retires the entries on every one.
        CacheManager::bumpCssGeneration();

        // The pages that place this widget keep their own rendered copy (see
        // WidgetDependents); without this a widget-only change never reaches them.
        // Inside a bulk write this waits for the COMMIT: the row is not final
        // yet, the name lookup must not cache it, and a purge before the commit
        // lets the edge re-cache the old page.
        \WPOS\Database\WidgetRepository::afterCommit(static function () use ($widgetId): void {
            try {
                $name = null;
                if ($widgetId > 0) {
                    $widget = (new \WPOS\Database\WidgetRepository())->getFresh($widgetId);
                    $name = $widget ? $widget->getName() : null;
                }
                WidgetDependents::refresh($name);
            } catch (\Throwable $e) {
                \error_log('[wpos] widget dependents refresh failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * Post types no data-source list can return: WordPress internals that are
     * never queried as content. Anything else (including CPTs that are not
     * publicly_queryable, e.g. testimonials) may back a PostsSource list,
     * whose post_type comes straight from the widget config.
     */
    private const NON_LIST_POST_TYPES = [
        'revision',
        'nav_menu_item',
        'oembed_cache',
        'customize_changeset',
        'custom_css',
        'user_request',
    ];

    /**
     * Posts whose write already retired the lists in this request.
     *
     * A single save fires save_post and then wp_after_insert_post; the
     * generation is bumped once, on the second.
     *
     * @var array<int, true>
     */
    private static array $retiredForPost = [];

    /**
     * Posts marked by save_post / wp_trash_post / delete_post whose write
     * has not completed (no wp_after_insert_post / deleted_post yet).
     *
     * @var array<int, true>
     */
    private static array $pendingPosts = [];

    /**
     * A post write has started: remember the post, bump once it completes.
     *
     * The post is classified here, while it still exists (delete_post runs
     * before the row is removed).
     *
     * @param int $postId Post ID
     */
    public function markPostPending(int $postId): void {
        if (isset(self::$retiredForPost[$postId]) || !self::postCanBeListed($postId)) {
            return;
        }
        self::$pendingPosts[$postId] = true;
    }

    /**
     * Retire the cached lists for a completed post write, unless the post
     * cannot be in one (wp_after_insert_post).
     *
     * Revisions, autosaves and WordPress-internal types (nav_menu_item,
     * oembed_cache, wp_global_styles, ...) are skipped: each bump is an option
     * write and cold-starts every cached list on the site. The generation is
     * bumped at most once per post per request.
     *
     * @param int $postId Post ID
     */
    public function invalidateForPost(int $postId): void {
        if (isset(self::$retiredForPost[$postId])) {
            return;
        }
        if (!isset(self::$pendingPosts[$postId]) && !self::postCanBeListed($postId)) {
            return;
        }
        $this->retire([$postId]);
    }

    /**
     * deleted_post: the row is gone, so only a post delete_post marked counts.
     *
     * @param int $postId Post ID
     */
    public function retirePendingPost(int $postId): void {
        if (isset(self::$pendingPosts[$postId])) {
            $this->retire([$postId]);
        }
    }

    /**
     * shutdown: posts whose write never reached wp_after_insert_post or
     * deleted_post. One bump covers all of them.
     */
    public function flushPendingPosts(): void {
        if (self::$pendingPosts !== []) {
            $this->retire(array_keys(self::$pendingPosts));
        }
    }

    /**
     * @param int[] $postIds
     */
    private function retire(array $postIds): void {
        foreach ($postIds as $postId) {
            self::$retiredForPost[$postId] = true;
            unset(self::$pendingPosts[$postId]);
        }
        $this->invalidateDatasourceCache($postIds[0]);
    }

    private static function postCanBeListed(int $postId): bool {
        if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return false;
        }
        $postType = get_post_type($postId);

        return is_string($postType) && self::listCanInclude($postType);
    }

    /**
     * Whether a data-source list could include posts of this type.
     */
    private static function listCanInclude(string $postType): bool {
        if (in_array($postType, self::NON_LIST_POST_TYPES, true)) {
            return false;
        }
        // wp_template, wp_template_part, wp_global_styles, wp_navigation,
        // wp_block, wp_font_family, wp_font_face, ...: core's own internals.
        return strpos($postType, 'wp_') !== 0;
    }

    /**
     * Forget which posts already retired the lists (tests, long-running CLI).
     *
     * @internal
     */
    public static function resetPostGuard(): void {
        self::$retiredForPost = [];
        self::$pendingPosts = [];
    }

    /**
     * Invalidate datasource cache when posts are updated
     *
     * Clears Layer 4: Datasource results cache
     *
     * @param int $postId Post ID
     */
    public function invalidateDatasourceCache(int $postId): void {
        // We don't know which queries include this post, so retire every list.
        // A new generation does it on every backend; the old pattern delete
        // reached nothing on Memcached or the transient backend (see
        // CacheManager::dsGeneration()).
        CacheManager::bumpDsGeneration();
    }

    /**
     * Clear all EWB cache
     *
     * Useful for debugging or manual cache clearing
     */
    public function clearAllCache(): void {
        // Clear this cache's key families, not every ewb_* name: the
        // RateLimiter's counters and the API response transients share the prefix.
        $this->cacheManager->clearCacheFamilies();
        CacheManager::bumpCssGeneration();
        CacheManager::bumpDsGeneration();

        // Layer 2: Clear DB-backed Twig compilation cache + temp files
        $this->clearTwigCache();
    }

    /**
     * Transient that throttles the Twig cache prune to once a day.
     */
    public const TWIG_PRUNE_TRANSIENT = 'wpos_twig_pruned';

    /**
     * Age out superseded Twig cache entries, at most once a day.
     *
     * Never throws: this runs inside a widget save.
     */
    private function pruneTwigCache(): void {
        if (get_transient(self::TWIG_PRUNE_TRANSIENT)) {
            return;
        }
        set_transient(self::TWIG_PRUNE_TRANSIENT, 1, 86400);

        try {
            (new DatabaseCache())->prune();
        } catch (\Throwable $e) {
            \error_log('WPOS: Twig cache prune failed: ' . $e->getMessage());
        }
    }

    /**
     * Clear Twig compilation cache (both filesystem and DB modes)
     *
     * Wipes everything. Only for an explicit "clear all" (clearAllCache()),
     * never for a single widget save.
     */
    private function clearTwigCache(): void {
        // Filesystem mode: wp-content/cache/ewb-twig/
        $this->clearDirectory(DatabaseCache::getFilesystemDir());

        // DB mode: truncate table + clean temp files
        global $wpdb;
        $table = Schema::getTableName(Schema::TABLE_TWIG_CACHE);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema constant
        $wpdb->query("DELETE FROM `{$table}`");

        $this->clearDirectory(DatabaseCache::getTmpDir());
    }

    /**
     * Delete all .php files in a directory, except its index.php: in the
     * private DB-mode directory that is the file that keeps the directory
     * from being listed (PrivateDir), not a cached template.
     */
    private function clearDirectory(string $dir): void {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            if (basename($file) !== 'index.php') {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Get cache statistics
     *
     * @return array Cache stats
     */
    public function getCacheStats(): array {
        return $this->cacheManager->getStats();
    }
}
