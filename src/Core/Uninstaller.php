<?php
/**
 * Plugin cleanup: scheduled events on deactivation, and the uninstall routine.
 *
 * Deliberately free of the plugin's autoloader and of every other class in it:
 * uninstall.php runs when WordPress deletes the plugin, with the plugin NOT
 * loaded, so this file has to work on its own.
 *
 * What runs when:
 *
 *  - Deactivation  -> clearScheduledEvents(). The plugin's cron events used to
 *    outlive it: WordPress went on firing hooks nobody listened to, forever.
 *  - Deletion      -> uninstall(). Nothing at all while another copy of the
 *    plugin (the other edition) is still installed: the data is shared.
 *    Otherwise ALWAYS: the cron events again and the plugin's
 *    transients, which are only caches. Only when the site owner has opted in:
 *    the plugin's tables and options too.
 *
 * DATA IS NEVER REMOVED BY DEFAULT. The widget tables hold hours of the site
 * owner's work, and "Delete" in the Plugins screen is also what an update
 * failure, a plugin conflict hunt or a host migration looks like from the
 * outside. Data removal happens only when the owner has asked for it, either by
 *
 *     define('WPOS_REMOVE_DATA_ON_UNINSTALL', true);   // wp-config.php
 *
 * or by setting the option (WP-CLI: `wp option update
 * wpos_remove_data_on_uninstall 1`) before deleting the plugin. The
 * constant wins over the option, in both directions: defining it false keeps
 * the data whatever the option says.
 *
 * The owner can also tick "Remove all WPOS data when the plugin is deleted" in
 * Settings, which sets the same option.
 *
 * "This plugin's" is, under the current wpos* names AND the pre-rename
 * wpcursor* names (RenameMigration leaves an old name in place when the new
 * one was taken, and a site can be deleted before it ever ran the move):
 * tables named {prefix}wpos_* / {prefix}wpcursor_*; options named wpos_* /
 * wpcursor_*; transients and site transients named wpos_*, wpcursor_* and
 * ewb_*; user meta named wpos_* / _wpos_* / wpcursor_* / _wpcursor_*, also
 * behind a user-option blog prefix (licence keys, handoff grants, UI prefs);
 * post meta named _wpos_* / _wpcursor_*; Site Agent leads (wpos_agent_lead
 * posts, which hold visitor contact details) with their meta; and the upload
 * folders listed in UPLOAD_DIRS. Nothing else on the site is touched.
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class Uninstaller
{
    /** wp-config.php constant that opts in to data removal. */
    public const REMOVE_DATA_CONSTANT = 'WPOS_REMOVE_DATA_ON_UNINSTALL';

    /** Option that opts in to data removal when the constant is not defined. */
    public const REMOVE_DATA_OPTION = 'wpos_remove_data_on_uninstall';

    /** The same option under its pre-rename name (a site deleted before the rename migration ran). */
    public const LEGACY_REMOVE_DATA_OPTION = 'wpcursor_ewb_remove_data_on_uninstall';

    /**
     * Every cron hook this plugin schedules (tests/matrix/cron.json). A hook is
     * unscheduled whatever arguments its events were scheduled with.
     */
    public const CRON_HOOKS = [
        'wpos_daily_cleanup',
        'wpos_revalidate_license',
        'wpos_transfer_run_job',
        'wpos_transfer_media_tick',
        'wpos_migration_run_job',
        'wpos_seo_indexnow_ping',
        // Undo ledger: daily purge of expired entries.
        'wpos_undo_cleanup',
        // SEO incumbent backfill: self-rescheduling single event.
        'wpos_seo_incumbent_backfill',
        // llms.txt: debounced rebuild after a content change.
        'wpos_llms_regenerate',
        // SEO stored facts: ONE argument-less, self-rescheduling batch event that drains a capped queue (never rendered on a visitor request).
        'wpos_seo_refresh_facts',
        // Site Agents: content and skills sync, lead webhook retries, weekly digest.
        'wpos_site_agents_sync',
        'wpos_site_agents_skills_sync',
        'wpos_site_agents_webhook',
        'wpos_site_agents_digest',
        // PG-100: re-encryption under the current key after a key change (single, self-rescheduling).
        'wpos_reencrypt_under_current_key',
    ];

    /**
     * The same hooks under their pre-rename names (RenameMigration reschedules
     * them, but a site can be deleted before it ever ran the new code).
     */
    public const LEGACY_CRON_HOOKS = [
        'wpcursor_ewb_daily_cleanup',
        'wpcursor_revalidate_license',
        'wpcursor_transfer_run_job',
        'wpcursor_transfer_media_tick',
        'wpcursor_migration_run_job',
        'wpcursor_seo_indexnow_ping',
        'wpcursor_seo_incumbent_backfill',
        'wpcursor_llms_regenerate',
        'wpcursor_ewb_seo_refresh_facts',
        'wpcursor_site_agents_sync',
        'wpcursor_site_agents_skills_sync',
        'wpcursor_site_agents_webhook',
        'wpcursor_site_agents_digest',
        'wpcursor_reencrypt_under_current_key',
    ];

    /**
     * Table-name stems (after the prefix) that belong to this plugin: every
     * `wpos_*` table, and the pre-rename `wpcursor_*` ones (RenameMigration
     * leaves an old table in place when the new name is taken).
     */
    private const TABLE_STEMS = ['wpos_', 'wpcursor_'];

    /** Option-name stems that belong to this plugin, new and pre-rename. */
    private const OPTION_STEMS = ['wpos_', 'wpcursor_'];

    /** Transient-name stems that belong to this plugin, new and pre-rename. */
    private const TRANSIENT_STEMS = ['wpos_', 'wpcursor_', 'ewb_'];

    /** User-meta stems this plugin writes (licence key, handoff grants, UI prefs, dismissed notices), new and pre-rename. */
    private const USER_META_STEMS = ['wpos_', '_wpos_', 'wpcursor_', '_wpcursor_'];

    /** Post type of Site Agent leads (SiteAgents::LEAD_POST_TYPE). */
    private const LEAD_POST_TYPE = 'wpos_agent_lead';

    /** Folders under wp-content/uploads that belong to this plugin. */
    public const UPLOAD_DIRS = [
        'wpos',
        'wpos-tpl-fonts',
        'wpos-mcp-sessions',
        'wpos-acf-sessions',
        'wpos-migration',
        'wpos-transfer',
        // Pre-rename names (kept in place when a move failed or was not attempted).
        'wpcursor-migration',
        'wpcursor-transfer',
        'wpcursor-ewb',
        'wpcursor-tpl-fonts',
        'wpcursor-mcp-sessions',
        'wpcursor-acf-sessions',
        'wpos-llms-backup',
    ];

    /**
     * Unschedule every event of this plugin: on the current site, or on every
     * site of the network when $allSites is true (network deactivation).
     */
    public static function clearScheduledEvents(bool $allSites = false): void
    {
        self::eachSite($allSites, static function (): void {
            foreach (array_merge(self::CRON_HOOKS, self::LEGACY_CRON_HOOKS) as $hook) {
                if (function_exists('wp_unschedule_hook')) {
                    wp_unschedule_hook($hook);
                } elseif (function_exists('wp_clear_scheduled_hook')) {
                    wp_clear_scheduled_hook($hook);
                }
            }
        });
    }

    /**
     * Whether the site owner has asked for the plugin's data to go with it.
     */
    public static function removeDataRequested(): bool
    {
        if (defined(self::REMOVE_DATA_CONSTANT)) {
            return (bool) constant(self::REMOVE_DATA_CONSTANT);
        }

        $value = get_option(self::REMOVE_DATA_OPTION, null);
        if ($value === null || $value === false) {
            $value = get_option(self::LEGACY_REMOVE_DATA_OPTION, false);
        }

        return (bool) $value;
    }

    /**
     * The uninstall routine (uninstall.php). On a network it runs once for
     * every site, since each has its own cron entries, transients and tables.
     */
    public static function uninstall(): void
    {
        // The direct build (wpcursor-ewb) and the WordPress.org build
        // (ai-agent-for-wpos) share every table, option, transient and cron
        // event. Deleting one copy while the other is still installed must
        // leave all of it to the copy that stays: removing the free plugin
        // from a site that runs the paid one wiped the paid one's licence,
        // snippets and widgets when data removal was switched on.
        if (self::otherCopyInstalled()) {
            return;
        }

        self::eachSite(true, static function (): void {
            self::uninstallSite();
        });
    }

    /**
     * Whether another copy of this plugin (either edition, any folder) is
     * installed besides the one being deleted (WP_UNINSTALL_PLUGIN).
     */
    public static function otherCopyInstalled(): bool
    {
        if (!function_exists('get_plugins')) {
            if (!defined('ABSPATH') || !is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
                return false;
            }
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $self = defined('WP_UNINSTALL_PLUGIN') ? (string) WP_UNINSTALL_PLUGIN : '';
        foreach (array_keys((array) get_plugins()) as $file) {
            // Main file names of both editions (wpcursor-ewb.php is the direct
            // build's fixed main file, REBRAND.md constraint 1).
            if ($file !== $self && preg_match('~(^|/)(wpcursor-ewb|ai-agent-for-wpos|wpos-ai-agent)\.php$~', (string) $file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Uninstall the current site.
     */
    public static function uninstallSite(): void
    {
        // Always: what the plugin scheduled, and what it merely cached.
        self::clearScheduledEvents();
        self::deleteTransients();

        // Only on request: what the site owner made.
        if (!self::removeDataRequested()) {
            return;
        }

        self::deleteLeads();
        self::dropTables();
        self::deleteOptions();
        self::deleteBackfillPostMeta();
        self::deleteUserMeta();
        self::deleteUploadDirs();
    }

    /**
     * Post meta stems this plugin writes on the owner's posts: every `_wpos_*`
     * and `_wpos_*` key (SEO backfill markers, widget/agent bookkeeping), and
     * `_ewb_elementor_snapshots`, the copies the removed ElementorSnapshot class
     * left behind (corrupt and never read).
     */
    private const POST_META_STEMS = ['_wpos_', '_wpcursor_', '_ewb_elementor_snapshots'];

    /**
     * Delete every post meta row this plugin wrote (POST_META_STEMS). Nothing
     * else in post meta is touched. Returns the number of rows removed.
     */
    public static function deleteBackfillPostMeta(): int
    {
        global $wpdb;

        $removed = 0;
        foreach (self::POST_META_STEMS as $stem) {
            $result = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($stem) . '%'
            ));
            $removed += is_int($result) ? $result : 0;
        }

        return $removed;
    }

    /**
     * Delete Site Agent leads (wpos_agent_lead posts) with their meta. They hold
     * visitor names, emails and messages. Returns the number of posts deleted.
     */
    public static function deleteLeads(): int
    {
        global $wpdb;

        $deleted = 0;
        do {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 200",
                self::LEAD_POST_TYPE
            ));
            $ids = array_map('intval', (array) $ids);
            foreach ($ids as $id) {
                if (function_exists('wp_delete_post') && wp_delete_post($id, true)) {
                    $deleted++;
                    continue;
                }
                // wp_delete_post refused (or is unavailable): remove the rows directly.
                $wpdb->delete($wpdb->postmeta, ['post_id' => $id], ['%d']);
                $wpdb->delete($wpdb->posts, ['ID' => $id], ['%d']);
                $deleted++;
            }
        } while ($ids !== []);

        return $deleted;
    }

    /**
     * Delete this plugin's user meta (USER_META_STEMS): the per-user licence
     * key `wpos_license_key` (and its per-blog variants), handoff grants,
     * UI language/direction, announcements state, dismissed notices. Returns
     * the number of rows removed.
     */
    public static function deleteUserMeta(): int
    {
        global $wpdb;

        $removed = 0;
        foreach (self::USER_META_STEMS as $stem) {
            $result = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($stem) . '%'
            ));
            $removed += is_int($result) ? $result : 0;
        }
        // User options carry a blog prefix ({base_prefix}[N_]wpos_*), so the
        // stem is not at the start of the key.
        $base = (string) $wpdb->base_prefix;
        foreach ((array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like($base) . '%'
        )) as $key) {
            if (is_string($key) && preg_match('/^' . preg_quote($base, '/') . '(\\d+_)?_?(wpos|wpcursor)_/', $key)) {
                $result = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", $key));
                $removed += is_int($result) ? $result : 0;
            }
        }
        if ($removed > 0 && function_exists('wp_cache_flush_group')) {
            wp_cache_flush_group('user_meta');
        }

        return $removed;
    }

    /**
     * Delete this plugin's folders under wp-content/uploads (UPLOAD_DIRS),
     * through WP_Filesystem. Returns the folders removed.
     *
     * @return string[]
     */
    public static function deleteUploadDirs(): array
    {
        global $wp_filesystem;

        if (!function_exists('wp_upload_dir')) {
            return [];
        }
        $uploads = wp_upload_dir(null, false);
        $base = isset($uploads['basedir']) ? rtrim((string) $uploads['basedir'], '/\\') : '';
        if ($base === '') {
            return [];
        }

        if (!function_exists('WP_Filesystem') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('WP_Filesystem') || !WP_Filesystem() || !$wp_filesystem) {
            return [];
        }

        $removed = [];
        foreach (self::UPLOAD_DIRS as $dir) {
            $path = $base . '/' . $dir;
            if ($wp_filesystem->is_dir($path) && $wp_filesystem->delete($path, true)) {
                $removed[] = $dir;
            }
        }

        return $removed;
    }

    /**
     * Delete the plugin's transients (and their timeout rows). Returns the
     * number of rows removed.
     */
    public static function deleteTransients(): int
    {
        return self::deleteOptionRows(self::TRANSIENT_STEMS, ['_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_']);
    }

    /**
     * Delete the plugin's options. Returns the number of rows removed.
     */
    public static function deleteOptions(): int
    {
        return self::deleteOptionRows(self::OPTION_STEMS, ['']);
    }

    /**
     * Drop the plugin's tables of the current site. Returns their names.
     *
     * @return string[]
     */
    public static function dropTables(): array
    {
        global $wpdb;

        $dropped = [];
        foreach (self::TABLE_STEMS as $stem) {
            $like = $wpdb->esc_like($wpdb->prefix . $stem) . '%';
            $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
            foreach ((array) $tables as $table) {
                // Belt and braces: the name came from the database, but it is
                // about to be interpolated into DDL.
                if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    continue;
                }
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
                $dropped[] = $table;
            }
        }

        return $dropped;
    }

    /**
     * Delete the matching rows, then the object-cache copies of them.
     *
     * A raw DELETE removes the rows from MySQL and leaves WordPress's caches
     * alone: the per-option entry, `alloptions` (every autoloaded option, as
     * one entry) and `notoptions`. With a persistent object cache those
     * outlive the request, so get_option() went on returning a deleted value
     * — the DB version among them, and a reinstall's migrator then saw the
     * current version and skipped recreating the tables it had just dropped.
     * The caches are dropped for every deleted name, and `alloptions` /
     * `notoptions` as a whole (both are rebuilt from the table on next use).
     * A transient held only in an external object cache has no row to find;
     * those are caches and expire on their own.
     *
     * @param string[] $stems    option-name stems to match
     * @param string[] $prefixes leading text WordPress puts before the stem
     */
    private static function deleteOptionRows(array $stems, array $prefixes): int
    {
        global $wpdb;

        $names = [];
        foreach ($prefixes as $prefix) {
            foreach ($stems as $stem) {
                $like = $wpdb->esc_like($prefix . $stem) . '%';
                foreach ((array) $wpdb->get_col($wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $like
                )) as $name) {
                    if (is_string($name)) {
                        $names[$name] = true;
                    }
                }
            }
        }

        $removed = 0;
        foreach (array_keys($names) as $name) {
            $result = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ));
            $removed += is_int($result) ? $result : 0;
            self::forgetCachedOption($name);
        }

        if ($names !== [] && function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }

        return $removed;
    }

    /** Drop the object-cache copies of one option (and of the transient it may hold). */
    private static function forgetCachedOption(string $name): void
    {
        if (!function_exists('wp_cache_delete')) {
            return;
        }

        wp_cache_delete($name, 'options');
        foreach (['_transient_timeout_', '_transient_'] as $prefix) {
            if (strpos($name, $prefix) === 0) {
                wp_cache_delete(substr($name, strlen($prefix)), 'transient');
                break;
            }
        }
    }

    /**
     * Run $callback for the current site, or for every site of the network.
     */
    private static function eachSite(bool $allSites, callable $callback): void
    {
        if (
            $allSites
            && function_exists('is_multisite') && is_multisite()
            && function_exists('get_sites') && function_exists('switch_to_blog')
        ) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blogId) {
                switch_to_blog((int) $blogId);
                try {
                    $callback();
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }

        $callback();
    }
}
