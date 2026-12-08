<?php
/**
 * Making Elementor believe a database it did not build.
 *
 * A migration moves rows. Elementor is not rows — it is rows plus three things
 * derived from them, none of which survive the move, and each of which fails
 * SILENTLY and in a way that looks like something else:
 *
 * 1. `_elementor_edit_mode`. Elementor's FRONTEND only swaps `_elementor_data`
 *    in for `post_content` when this meta says `builder`; the EDITOR reads
 *    `_elementor_data` directly and never looks at it. Lose the meta — a
 *    postmeta row dropped by a partial copy, a page rebuilt row-by-row rather
 *    than cloned — and the page renders `the_content()`, which for an
 *    Elementor page is the empty string. The result is the single most
 *    confusing symptom in this system: a blank page on the front end that is
 *    PERFECT in the editor. Repaired by `ensureBuilderMode()`.
 *
 * 2. Compiled CSS. Elementor writes one stylesheet per post into uploads and
 *    remembers the path in `_elementor_css`. Those files were compiled on the
 *    SOURCE, against the source's URL and the source's post ids. Kept, the
 *    destination serves another install's stylesheets; deleted, Elementor
 *    recompiles each page the first time it is viewed.
 *
 * 3. This plugin's own caches. Widget definitions are cached for an hour and
 *    Twig templates are compiled to `wp-content/cache/ewb-twig/` and kept
 *    forever. Both are keyed on ids that the migration has just reassigned.
 *
 * Called from both paths that can replace this site's content — `Finalise`
 * (whole-site clone) and `TransferApi::rebuildSite()` (page transfer) — so
 * that the two cannot drift apart on which of the three they remembered.
 *
 * @package WPOS
 */

namespace WPOS\Elementor;

use WPOS\Cache\CacheInvalidation;
use WPOS\Core\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class PostMigrationRepair {

    /**
     * Run every repair, in order, never throwing.
     *
     * This runs at the end of a migration that has already succeeded. A repair
     * that raises takes a finished migration and reports it as a failure, so
     * each step is caught individually and degraded to a line in `errors` —
     * the caller shows those to the operator and the site still comes up.
     *
     * @return array{steps:array<int,string>, errors:array<int,string>, repaired_pages:int}
     */
    public static function run(array $onlyPostIds = []): array {
        $out = ['steps' => [], 'errors' => [], 'repaired_pages' => 0];

        try {
            $repaired = self::ensureBuilderMode($onlyPostIds);
            $out['repaired_pages'] = $repaired;
            if ($repaired > 0) {
                $out['steps'][] = sprintf(
                    're-flagged %d Elementor page(s) as builder content (they would have rendered blank)',
                    $repaired
                );
            }
        } catch (\Throwable $e) {
            $out['errors'][] = 'Elementor builder flag could not be repaired: ' . $e->getMessage();
        }

        try {
            if ($onlyPostIds === []) {
                self::clearCompiledCss();
                $out['steps'][] = 'cleared Elementor compiled CSS so each page recompiles on first view';
            } else {
                $cleared = self::clearImportedCss($onlyPostIds);
                $out['steps'][] = sprintf(
                    'cleared Elementor compiled CSS of the %d imported post(s) so each recompiles on first view',
                    $cleared
                );
            }
        } catch (\Throwable $e) {
            $out['errors'][] = 'Elementor CSS cache could not be cleared: ' . $e->getMessage();
        }

        try {
            self::clearWidgetCaches();
            $out['steps'][] = 'cleared WPOS widget and template caches';
        } catch (\Throwable $e) {
            $out['errors'][] = 'WPOS widget cache could not be cleared: ' . $e->getMessage();
        }

        return $out;
    }

    /* --------------------------------------------------------------- 1 of 3 */

    /**
     * Every post that HAS Elementor content, is not FLAGGED as having it, and
     * consequently renders NOTHING.
     *
     * Three conditions, and the third is what keeps this a repair rather than
     * an edit. `_elementor_data` is the content, `_elementor_edit_mode` is the
     * flag the front end reads, and an empty `post_content` is the symptom —
     * the page falls through to `the_content()` and serves the empty string.
     *
     * WITHOUT THE THIRD, THIS CHANGES WHAT A SITE SERVES. A page deliberately
     * taken off Elementor — "revert to the WordPress editor" — keeps its
     * `_elementor_data` and loses the flag, which is indistinguishable from the
     * damage being repaired here EXCEPT that its `post_content` is not empty
     * and it renders that content today. Re-flagging it would silently swap
     * what the site serves for an older stored layout, which no migration was
     * asked to do. A reverted page that is ALSO empty renders blank either way,
     * so repairing that one costs nothing.
     *
     * Revisions and autosaves carry `_elementor_data` too and are never served,
     * so they are excluded rather than repaired.
     *
     * `_elementor_version` is set alongside it because Elementor runs its data
     * upgrade routines off that value; absent, a page saved by a newer
     * Elementor can be re-processed by upgrade code meant for an older one.
     *
     * Idempotent — a second run finds nothing and changes nothing.
     *
     * @param array $onlyPostIds when given, no post outside this set is
     *                           touched. The page transfer passes the ids it
     *                           just wrote, so an import of five pages cannot
     *                           reach the destination's other thousand.
     * @return int posts repaired.
     */
    public static function ensureBuilderMode(array $onlyPostIds = []): int {
        global $wpdb;

        $scope  = '';
        $params = [];

        if ($onlyPostIds !== []) {
            $ints = array_values(array_unique(array_filter(array_map('intval', $onlyPostIds))));
            if ($ints === []) {
                return 0;
            }
            $scope    = ' AND p.ID IN (' . implode(', ', array_fill(0, count($ints), '%d')) . ')';
            $params   = $ints;
        }

        /* LEFT JOIN rather than NOT EXISTS: the row may be PRESENT and hold
           something other than `builder` (an interrupted "revert to WordPress
           editor" leaves it empty), and that case is just as blank as a
           missing row. */
        $sql = "SELECT d.post_id
                  FROM {$wpdb->postmeta} d
                  INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
                  LEFT JOIN {$wpdb->postmeta} m
                         ON m.post_id = d.post_id AND m.meta_key = '_elementor_edit_mode'
                 WHERE d.meta_key = '_elementor_data'
                   AND d.meta_value NOT IN ('', '[]', 'null')
                   AND TRIM(p.post_content) = ''
                   AND p.post_type <> 'revision'
                   AND p.post_status NOT IN ('auto-draft', 'inherit', 'trash')
                   AND (m.post_id IS NULL OR m.meta_value <> 'builder')" . $scope;

        $ids = $params === []
            ? $wpdb->get_col($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only $wpdb table names are interpolated; no user input.
            : $wpdb->get_col($wpdb->prepare($sql, ...$params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names from $wpdb plus a generated %d list; the ids are bound by prepare().

        if (empty($ids)) {
            return 0;
        }

        $version = defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : '';
        $count   = 0;

        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }

            update_post_meta($id, '_elementor_edit_mode', 'builder');

            if ($version !== '' && get_post_meta($id, '_elementor_version', true) === '') {
                update_post_meta($id, '_elementor_version', $version);
            }

            clean_post_cache($id);
            $count++;
        }

        return $count;
    }

    /* --------------------------------------------------------------- 2 of 3 */

    /**
     * Compiled stylesheets and the pointers to them.
     *
     * The two DELETEs are the floor: they work whether or not Elementor is
     * loaded on this request, which on the last request of a clone it may not
     * be. `files_manager->clear_cache()` does everything they do and more — its
     * global CSS, its element cache, its own bookkeeping — so it is preferred
     * when available and the DELETEs simply cost nothing when it ran.
     *
     * AND THE FILES THEMSELVES, whether or not Elementor is here to do it. A
     * source running a build older than the file denylist still sends
     * `uploads/elementor/css`, compiled against its own URL, and on a request
     * where Elementor is not loaded nothing else removes them. The meta above
     * makes Elementor recompile — but a file left on disk is served until it
     * does, and an absent one cannot be served with the source's address.
     *
     * WHEN THIS RUNS MATTERS, and the clone runs it twice: once as the
     * database lands (`db_reclaim`), before any file has arrived, and again at
     * `finalising`, after the file stage and the URL rewrite. It is the second
     * one that leaves the site clean, and verification does not count
     * `uploads/elementor/css` as migrated files — it is regenerated here, by
     * design, every time.
     *
     * WHOLE-SITE CLONE ONLY. Here every document on the install came from the
     * source, so the site-wide purge (including `files_manager->clear_cache()`,
     * whose `elementor/core/files/clear_cache` action also resets the atomic
     * global-class, default-style and component caches compiled on the
     * source: elementor/core/files/manager.php clear_cache(), Elementor 3.x to
     * 4.3.5) IS the set of documents touched. A page transfer, which lands
     * some posts on a site that keeps its own, goes through
     * `clearImportedCss()` instead.
     */
    private static function clearCompiledCss(): void {
        global $wpdb;

        /* `_elementor_element_cache` is the one that bites hardest and is the
           easiest to miss. Elementor keeps the RENDERED HTML of a page in it,
           so a page whose widgets were unavailable at the moment it was last
           viewed keeps serving that empty render for as long as the meta
           lives — fix the real cause, reload, and nothing changes, which reads
           as "the fix did not work". It has to go with the rest. */
        $wpdb->query(
            "DELETE FROM {$wpdb->postmeta}
              WHERE meta_key IN ('_elementor_css', '_elementor_page_assets', '_elementor_element_cache')"
        );
        /* `_` is a single-character wildcard in LIKE, so the pattern this looks
           like is not the pattern it is. Escaped, it matches the literal prefix
           and suffix and cannot reach a third party's option that happens to
           fit the shape. Through delete_option() so the options cache
           (alloptions) forgets them on this request too. */
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('_elementor_') . '%' . $wpdb->esc_like('_css')
        ));
        foreach ((array) $names as $name) {
            delete_option((string) $name);
        }

        if (did_action('elementor/loaded') && class_exists('\Elementor\Plugin')) {
            $elementor = \Elementor\Plugin::$instance;
            if ($elementor && isset($elementor->files_manager)
                && method_exists($elementor->files_manager, 'clear_cache')) {
                $elementor->files_manager->clear_cache();
            }
        }

        self::deleteCompiledCssFiles();
    }

    /**
     * The page-transfer counterpart of `clearCompiledCss()`: the caches of the
     * posts this import wrote, and nothing of the destination's other posts.
     *
     * Each id goes through `DocumentCss::clear()` (its post-<id>.css, its
     * `_elementor_css` / `_elementor_element_cache` / `_elementor_page_assets`
     * meta and its atomic local styles). The imported ids include the kit when
     * the transfer brought one, and the kit's own post-<kit>.css carries the
     * --e-global-* variables every page reads, so a page that stays keeps a
     * valid stylesheet that picks up the new globals.
     *
     * The `_elementor_*_css` options are kept from the old purge: they are not
     * any page's CSS but site-level output derived from the kit
     * (`_elementor_global_css`, Global_CSS::META_KEY in
     * elementor/core/files/css/global-css.php), which the transfer replaced.
     *
     * @param array $postIds the ids the transfer wrote.
     * @return int posts cleared.
     */
    public static function clearImportedCss(array $postIds): int {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), static function (int $id): bool {
            return $id > 0;
        })));
        foreach ($ids as $id) {
            DocumentCss::clear($id);
        }

        /* Through delete_option() rather than a bare DELETE so the options
           cache (alloptions) forgets them on this request too. */
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('_elementor_') . '%' . $wpdb->esc_like('_css')
        ));
        foreach ((array) $names as $name) {
            delete_option((string) $name);
        }

        return count($ids);
    }

    /**
     * Remove `uploads/elementor/css/*.css`, the floor under `clear_cache()`.
     *
     * Only `.css` files directly in that directory — the one place Elementor
     * writes compiled output — so nothing a person uploaded can be reached.
     *
     * @return int files removed.
     */
    public static function deleteCompiledCssFiles(): int {
        $uploads = wp_upload_dir(null, false);
        $base    = is_array($uploads) ? (string) ($uploads['basedir'] ?? '') : '';
        if ($base === '') {
            return 0;
        }

        $dir = rtrim(str_replace('\\', '/', $base), '/') . '/elementor/css';
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        foreach ((array) glob($dir . '/*.css') as $file) {
            if (is_string($file) && is_file($file)) {
                wp_delete_file($file);
                if (!file_exists($file)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /* --------------------------------------------------------------- 3 of 3 */

    /**
     * Widget definitions (1h TTL) and compiled Twig (kept forever).
     *
     * Taken from the container rather than constructed, because
     * `CacheInvalidation` registers WordPress hooks in its constructor and a
     * second instance would register a second copy of every one of them.
     */
    private static function clearWidgetCaches(): void {
        Plugin::instance()->get(CacheInvalidation::class)->clearAllCache();
    }
}
