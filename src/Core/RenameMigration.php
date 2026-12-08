<?php
/**
 * One-time move of the plugin's stored names from `wpcursor*` to `wpos*`.
 *
 * Before the WPOS rename the plugin stored everything under `wpcursor_ewb_*`,
 * `wpcursor_*` and `_wpcursor_*` names. The code now reads and writes the
 * `wpos*` names (spec/wporg-free/RENAME-MAP.md), so existing data is moved
 * once, before anything reads it:
 *
 *  - options, transients and site transients (and multisite sitemeta)
 *  - post, user and term meta keys
 *  - the custom tables (RENAME TABLE)
 *  - scheduled cron events (rescheduled under the new hook, same args)
 *  - the private upload folders (UploadDirs::MOVABLE, via WP_Filesystem)
 *  - custom capabilities stored in the roles option
 *
 * WHEN. plugins_loaded at priority 0 (registered by the main file), before
 * Core\Plugin is built at priority 20, and again on activation. The fast path
 * is one autoloaded get_option() comparing the version marker.
 *
 * SAFETY.
 *  - Guarded by the marker option (wpos_rename_migrated = VERSION) and an
 *    atomic lock row with a TTL (INSERT IGNORE, compare-and-set takeover of a
 *    stale one), so two concurrent requests never both run it. A request that
 *    loses the lock waits for the marker (up to WAIT_SECONDS); if the move is
 *    still running after that it does not boot the plugin (isDeferred()),
 *    because booting on half-moved data writes defaults under the new names,
 *    and the collision rule would then strand the old values for good.
 *  - Every statement is safe to repeat: a name that was moved no longer
 *    matches, and an interrupted run is finished by the next request once the
 *    lock expires. The marker is written last.
 *  - COLLISION RULE: when the new name already exists, the new value wins,
 *    the old row is left exactly where it is, and the case is logged (option
 *    wpos_rename_log and the PHP error log). Nothing is ever overwritten or
 *    deleted. One exception, for tables only: a new-named table that exists
 *    but is EMPTY is one dbDelta created before the move (a request that ran
 *    the schema while another held the lock); it is dropped and the old table
 *    takes its place, so the data is not stranded behind an empty shell.
 *  - A fresh install has nothing to move and only gets the marker.
 *
 * MULTISITE. Per-site data (options, post/term meta, tables, cron, uploads,
 * roles) moves on the first request that loads each site. Network-wide data
 * (sitemeta, usermeta) moves once, under its own marker and lock.
 *
 * @package WPOS\Core
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class RenameMigration
{
    /** Bump to re-run the migration on every site (each step is idempotent). */
    public const VERSION = '1';

    /** Per-site marker: VERSION once the site's data has been moved. */
    public const MARKER = 'wpos_rename_migrated';

    /** Network marker (sitemeta + usermeta), a site option. */
    public const NETWORK_MARKER = 'wpos_rename_migrated_network';

    /** Lock options (value: expiry timestamp). */
    public const LOCK = 'wpos_rename_lock';
    public const NETWORK_LOCK = 'wpos_rename_network_lock';
    public const LOCK_TTL = 300;

    /** How long a request that lost the lock waits for the other one to finish. */
    public const WAIT_SECONDS = 15;

    /** Collision log (capped). */
    public const LOG_OPTION = 'wpos_rename_log';
    private const LOG_MAX = 200;

    /** Rows per meta UPDATE batch. */
    private const BATCH = 5000;

    /**
     * Old core name => new core name, where the naming rule would collide
     * (see RENAME-MAP.md, "Collisions"). The keys are pre-rename names.
     */
    public const OVERRIDES = [
        // Pre-2.x plaintext MCP key; the rule would land it on the live encrypted key.
        'wpcursor_ewb_mcp_api_key'   => 'wpos_mcp_api_key_legacy',
        // Legacy SEO table; the rule would land it on the SEO engine's own table.
        'wpcursor_ewb_seo_redirects' => 'wpos_seo_legacy_redirects',
    ];

    /** Wrappers WordPress puts in front of an option name. */
    private const OPTION_WRAPPER_RE = '(?:_site_transient_timeout_|_site_transient_|_transient_timeout_|_transient_|widget_)?';

    /** @var bool set while run() is working, so callers can tell a migration is mid-flight. */
    private static bool $running = false;

    /** @var bool another request is still moving the data: do not boot on it. */
    private static bool $deferred = false;

    /* ------------------------------------------------------------------
     * Pure name mapping (unit-tested: tests/Unit/Core/RenameMigrationTest.php)
     * ---------------------------------------------------------------- */

    /**
     * The new name of a bare pre-rename identifier, or null when $name is not
     * one: wpcursor_ewb_X => wpos_X, wpcursor_X => wpos_X, _wpcursor_X =>
     * _wpos_X, _wpcursor_ewb_X => _wpos_X, plus OVERRIDES.
     */
    public static function mapCore(string $name): ?string
    {
        if (isset(self::OVERRIDES[$name])) {
            return self::OVERRIDES[$name];
        }
        if (preg_match('/^(_?)wpcursor_ewb_(.+)$/', $name, $m)) {
            return $m[1] . 'wpos_' . $m[2];
        }
        if (preg_match('/^(_?)wpcursor_(.+)$/', $name, $m)) {
            return $m[1] . 'wpos_' . $m[2];
        }

        return null;
    }

    /**
     * The new name of an option / meta key / hook / table stem, keeping any
     * wrapper WordPress put in front of it (`_transient_`, `_site_transient_
     * timeout_`, a user-option blog prefix, ...). $wrapperRe is a regex
     * fragment matching the allowed wrappers; null when $name is not ours.
     */
    public static function mapName(string $name, string $wrapperRe = self::OPTION_WRAPPER_RE): ?string
    {
        if (!preg_match('/^(' . $wrapperRe . ')(_?wpcursor_.+)$/', $name, $m)) {
            return null;
        }
        $core = self::mapCore($m[2]);

        return $core === null ? null : $m[1] . $core;
    }

    /**
     * The collision rule as data: what to do with $old given whether its new
     * name is already taken. Returns ['action' => 'rename'|'keep_old'|'skip',
     * 'new' => ?string].
     */
    public static function plan(string $old, bool $newExists, string $wrapperRe = self::OPTION_WRAPPER_RE): array
    {
        $new = self::mapName($old, $wrapperRe);
        if ($new === null || $new === $old) {
            return ['action' => 'skip', 'new' => null];
        }

        return ['action' => $newExists ? 'keep_old' : 'rename', 'new' => $new];
    }

    /**
     * Whether option $name belongs to the plugin's own (pre-rename wpcursor)
     * namespace: a `wpcursor*` name, or the new name of one (RenameMap).
     * Options that were `wpos_*` all along (SEO engine, Gutenberg engine,
     * Site Agents, ...) are not. Used where the code used to ask "LIKE
     * 'wpcursor%'" (site clone, transfer).
     */
    public static function ownsOption(string $name): bool
    {
        if (strncmp($name, 'wpcursor', 8) === 0) {
            return true;
        }
        if (strncmp($name, 'wpos_', 5) !== 0 || strncmp($name, 'wpos_rename_', 12) === 0) {
            return false;
        }
        if (in_array($name, RenameMap::NAMES, true)) {
            return true;
        }
        foreach (RenameMap::PREFIXES as $prefix) {
            if (strncmp($name, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------
     * Entry points
     * ---------------------------------------------------------------- */

    /** plugins_loaded (priority 0): run unless this site is already done. */
    public static function maybeRun(): void
    {
        if (self::isComplete()) {
            return;
        }
        if (self::run()) {
            return;
        }
        self::waitForOtherRun();
    }

    /**
     * Whether this request lost the lock and the other request was still
     * moving the data when the wait ran out. The plugin is not booted then.
     */
    public static function isDeferred(): bool
    {
        return self::$deferred;
    }

    /**
     * Another request holds the lock: wait for its marker instead of running
     * the plugin on half-moved data. The options this request loaded before
     * the move are stale afterwards, so they are dropped from the cache.
     */
    private static function waitForOtherRun(): void
    {
        global $wpdb;

        $deadline = microtime(true) + self::WAIT_SECONDS;
        do {
            usleep(200000);
            $marker = self::db('get_var', 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::MARKER);
            if ((string) $marker === self::VERSION) {
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('notoptions', 'options');
                wp_cache_delete(self::MARKER, 'options');
                return;
            }
            // The other run ended without the marker (it failed): try again here.
            if (self::db('get_var', 'SELECT 1 FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK) === null) {
                if (self::run()) {
                    return;
                }
            }
        } while (microtime(true) < $deadline);

        self::$deferred = true;
    }

    /** Whether this site's data has been moved (cheap: one autoloaded option). */
    public static function isComplete(): bool
    {
        return (string) get_option(self::MARKER, '') === self::VERSION;
    }

    /** Whether a run is in progress in this request. */
    public static function isRunning(): bool
    {
        return self::$running;
    }

    /**
     * Move this site's data (and the network's, once). Safe to call at any
     * time; returns false when another request holds the lock.
     */
    public static function run(): bool
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }

        if (!self::acquire(self::LOCK, false)) {
            return false;
        }
        self::$running = true;
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        $changed = 0;
        try {
            if (self::networkPending()) {
                $changed += self::runNetwork();
            }
            $changed += self::renameOptions();
            $changed += self::renameMetaKeys($wpdb->postmeta, 'post_id', 'meta_id');
            $changed += self::renameMetaKeys($wpdb->termmeta, 'term_id', 'meta_id');
            $changed += self::renameTables();
            $changed += self::renameCapabilities();
            $changed += self::rescheduleCron();
            self::moveUploadDirs();

            if ($changed > 0) {
                self::retirePluginCache();
                self::flushCaches();
            }
            update_option(self::MARKER, self::VERSION, true);
        } catch (\Throwable $e) {
            // Leave the marker unset: the next request after the lock TTL
            // finishes the job (every step is idempotent).
            self::log('error', $e->getMessage());
        } finally {
            self::$running = false;
            delete_option(self::LOCK);
        }

        return true;
    }

    /* ------------------------------------------------------------------
     * Steps
     * ---------------------------------------------------------------- */

    /** Options and (site) transients of the current site. */
    private static function renameOptions(): int
    {
        global $wpdb;

        $names = self::db('get_col',
            'SELECT option_name FROM %i WHERE option_name LIKE %s',
            $wpdb->options,
            '%' . $wpdb->esc_like('wpcursor') . '%'
        );

        $moved = 0;
        foreach ((array) $names as $old) {
            $old = (string) $old;
            $new = self::mapName($old);
            if ($new === null) {
                continue;
            }
            // Check, then a plain single-table UPDATE. A multi-table
            // UPDATE ... JOIN is MySQL-only: the SQLite driver (Playground,
            // Studio) runs it as a no-op, which kept every option on its old
            // name. A new name written between the two statements makes the
            // UPDATE fail on the UNIQUE key, which also lands in "old kept".
            $exists = self::db('get_var', 'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $new) !== null;
            $done = !$exists && self::db('query',
                'UPDATE %i SET option_name = %s WHERE option_name = %s',
                $wpdb->options,
                $new,
                $old
            );
            if ($done) {
                $moved++;
            } else {
                self::log('option', $old . ' -> ' . $new . ': new name exists, old kept');
            }
        }

        return $moved;
    }

    /**
     * One meta table: every distinct `*wpcursor*` key is moved with one UPDATE
     * per batch of rows; a row whose object already has the new key keeps its
     * old key (collision rule). $wrapperRe allows a blog prefix for user meta.
     */
    private static function renameMetaKeys(string $table, string $objectColumn, string $idColumn, string $wrapperRe = ''): int
    {
        global $wpdb;

        $keys = self::db('get_col',
            'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
            $table,
            '%' . $wpdb->esc_like('wpcursor') . '%'
        );

        $moved = 0;
        foreach ((array) $keys as $old) {
            $old = (string) $old;
            $new = self::mapName($old, $wrapperRe);
            if ($new === null) {
                continue;
            }
            // No row has the new key yet (the normal case): plain UPDATEs by
            // primary key. The self-join below is only needed for collisions;
            // on a large table with stale statistics MySQL can plan it as a
            // scan per row (100k rows took minutes on a first request).
            $plain = self::db('get_var', 'SELECT 1 FROM %i WHERE meta_key = %s LIMIT 1', $table, $new) === null;
            $last = 0;
            do {
                $ids = array_map('intval', (array) self::db('get_col',
                    'SELECT %i FROM %i WHERE meta_key = %s AND %i > %d ORDER BY %i ASC LIMIT %d',
                    $idColumn,
                    $table,
                    $old,
                    $idColumn,
                    $last,
                    $idColumn,
                    self::BATCH
                ));
                if ($ids === []) {
                    break;
                }
                $last = max($ids);
                $in = implode(',', $ids); // integers only
                if ($plain) {
                    // $in is a list of intval()ed ids, safe to inline.
                    $result = self::db('query',
                        "UPDATE %i SET meta_key = %s WHERE %i IN ({$in}) AND meta_key = %s",
                        $table,
                        $new,
                        $idColumn,
                        $old
                    );
                    $moved += is_int($result) ? $result : 0;
                    continue;
                }
                // $in is a list of intval()ed ids, safe to inline.
                $result = self::db('query',
                    "UPDATE %i m LEFT JOIN %i n ON n.%i = m.%i AND n.meta_key = %s SET m.meta_key = %s WHERE m.%i IN ({$in}) AND m.meta_key = %s AND n.%i IS NULL",
                    $table,
                    $table,
                    $objectColumn,
                    $objectColumn,
                    $new,
                    $new,
                    $idColumn,
                    $old,
                    $idColumn
                );
                $moved += is_int($result) ? $result : 0;
            } while (count($ids) === self::BATCH);

            $left = (int) self::db('get_var', 'SELECT COUNT(*) FROM %i WHERE meta_key = %s', $table, $old);
            if ($left > 0) {
                self::log('meta', "{$table}: {$left} row(s) of {$old} kept, their object already has {$new}");
            }
        }

        return $moved;
    }

    /** Custom tables of the current site. */
    private static function renameTables(): int
    {
        global $wpdb;

        $prefix = (string) $wpdb->prefix;
        $tables = self::db('get_col', 'SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'wpcursor') . '%');

        $moved = 0;
        foreach ((array) $tables as $old) {
            $old = (string) $old;
            if (strpos($old, $prefix) !== 0 || !preg_match('/^[A-Za-z0-9_]+$/', $old)) {
                continue;
            }
            $stem = substr($old, strlen($prefix));
            $newStem = self::mapCore($stem);
            if ($newStem === null) {
                continue;
            }
            $new = $prefix . $newStem;

            if (self::tableExists($new)) {
                // An empty shell dbDelta made before the move: let the data in.
                $hasRows = self::db('get_var', 'SELECT 1 FROM %i LIMIT 1', $new);
                if ($hasRows !== null) {
                    self::log('table', "{$old} -> {$new}: new table has rows, old kept");
                    continue;
                }
                self::db('query', 'DROP TABLE %i', $new);
                self::log('table', "{$new} was empty; dropped so {$old} could take its name");
            }
            // SQLite has no RENAME TABLE: keep that expected failure out of
            // the error log, copyTable() below is its fallback.
            $suppress = $wpdb->suppress_errors(true);
            $renamed = self::db('query', 'RENAME TABLE %i TO %i', $old, $new) !== false;
            $wpdb->suppress_errors($suppress);
            if ($renamed || self::copyTable($old, $new)) {
                $moved++;
            } else {
                self::log('table', "{$old} -> {$new}: could not be renamed or copied, old kept");
            }
        }

        return $moved;
    }

    /**
     * Fallback when RENAME TABLE fails: the SQLite driver (Playground,
     * Studio) supports neither RENAME TABLE nor ALTER TABLE ... RENAME nor
     * CREATE TABLE ... LIKE. Recreate the table under the new name from
     * SHOW CREATE TABLE, copy the rows, and drop the old table only once
     * every row is in the new one.
     */
    private static function copyTable(string $old, string $new): bool
    {
        global $wpdb;

        $row = $wpdb->get_row(self::prepare('SHOW CREATE TABLE %i', $old), ARRAY_N); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by self::prepare().
        $create = is_array($row) ? (string) ($row[1] ?? '') : '';
        $head = 'CREATE TABLE `' . $old . '`';
        if (strpos($create, $head) !== 0) {
            return false;
        }
        // $old and $new are validated [A-Za-z0-9_] table names (renameTables()).
        $create = 'CREATE TABLE `' . $new . '`' . substr($create, strlen($head));
        if ($wpdb->query($create) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the server's own DDL for $old, renamed to a validated identifier.
            return false;
        }
        $copied = self::db('query', 'INSERT INTO %i SELECT * FROM %i', $new, $old);
        $count = static fn(string $t): int => (int) self::db('get_var', 'SELECT COUNT(*) FROM %i', $t);
        if ($copied === false || $count($new) !== $count($old)) {
            self::db('query', 'DROP TABLE %i', $new);
            return false;
        }
        self::db('query', 'DROP TABLE %i', $old);

        return true;
    }

    /** Custom capabilities stored in this site's roles option. */
    private static function renameCapabilities(): int
    {
        global $wpdb;

        $optionName = $wpdb->get_blog_prefix() . 'user_roles';
        $roles = get_option($optionName);
        if (!is_array($roles)) {
            return 0;
        }

        $moved = 0;
        foreach ($roles as $role => $data) {
            if (!is_array($data) || !isset($data['capabilities']) || !is_array($data['capabilities'])) {
                continue;
            }
            foreach ($data['capabilities'] as $cap => $grant) {
                $new = self::mapCore((string) $cap);
                if ($new === null) {
                    continue;
                }
                if (array_key_exists($new, $data['capabilities'])) {
                    self::log('capability', "{$role}: {$cap} -> {$new}: new cap exists, old kept");
                    continue;
                }
                $roles[$role]['capabilities'][$new] = $grant;
                unset($roles[$role]['capabilities'][$cap]);
                $moved++;
            }
        }
        if ($moved > 0) {
            update_option($optionName, $roles);
            if (function_exists('wp_roles')) {
                wp_roles()->for_site();
            }
        }

        return $moved;
    }

    /** Cron events: rescheduled under the new hook with the same time, schedule and args. */
    private static function rescheduleCron(): int
    {
        if (!function_exists('_get_cron_array')) {
            return 0;
        }
        $crons = _get_cron_array();
        if (!is_array($crons)) {
            return 0;
        }

        $moved = 0;
        foreach ($crons as $timestamp => $hooks) {
            if (!is_array($hooks)) {
                continue;
            }
            foreach ($hooks as $hook => $events) {
                $new = self::mapCore((string) $hook);
                if ($new === null || !is_array($events)) {
                    continue;
                }
                foreach ($events as $event) {
                    $args = isset($event['args']) && is_array($event['args']) ? $event['args'] : [];
                    $schedule = $event['schedule'] ?? false;
                    if (!wp_next_scheduled($new, $args)) {
                        if ($schedule) {
                            wp_schedule_event((int) $timestamp, (string) $schedule, $new, $args);
                        } else {
                            wp_schedule_single_event((int) $timestamp, $new, $args);
                        }
                    }
                    // Unschedule the old event only once the new one exists.
                    if (wp_next_scheduled($new, $args)) {
                        wp_unschedule_event((int) $timestamp, (string) $hook, $args);
                        $moved++;
                    } else {
                        self::log('cron', "{$hook} -> {$new}: could not reschedule, old kept");
                    }
                }
            }
        }

        return $moved;
    }

    /** Private upload folders (UploadDirs::MOVABLE); the others stay and are read in place. */
    private static function moveUploadDirs(): void
    {
        if (!function_exists('wp_upload_dir')) {
            return;
        }
        $uploads = wp_upload_dir(null, false);
        $base = is_array($uploads) && empty($uploads['error']) ? rtrim((string) ($uploads['basedir'] ?? ''), '/\\') : '';
        if ($base === '') {
            return;
        }

        $todo = [];
        foreach (UploadDirs::MOVABLE as $new) {
            $old = UploadDirs::legacyName($new);
            if ($old !== null && is_dir($base . '/' . $old) && !file_exists($base . '/' . $new)) {
                $todo[$old] = $new;
            }
        }
        if ($todo === []) {
            return;
        }

        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        // Only the direct method: anything else would need credentials this
        // request cannot ask for. The code reads the old folder meanwhile.
        if (!function_exists('get_filesystem_method') || get_filesystem_method([], $base) !== 'direct' || !WP_Filesystem()) {
            self::log('uploads', 'filesystem not writable directly; folders left in place');
            return;
        }
        global $wp_filesystem;
        foreach ($todo as $old => $new) {
            if (!$wp_filesystem->move($base . '/' . $old, $base . '/' . $new, false)) {
                self::log('uploads', "{$old} -> {$new}: move failed, old folder kept and read in place");
            }
        }
    }

    /* ------------------------------------------------------------------
     * Network-wide data (once per network)
     * ---------------------------------------------------------------- */

    private static function networkPending(): bool
    {
        return (string) get_site_option(self::NETWORK_MARKER, '') !== self::VERSION;
    }

    private static function runNetwork(): int
    {
        global $wpdb;

        if (!self::acquire(self::NETWORK_LOCK, true)) {
            return 0;
        }

        $changed = 0;
        try {
            // User meta is shared by every site. User options carry a blog
            // prefix ({base_prefix}[N_]wpcursor_*), plain user meta none.
            $blogPrefix = '(?:' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?)?';
            $changed += self::renameMetaKeys($wpdb->usermeta, 'user_id', 'umeta_id', $blogPrefix);

            if (is_multisite() && !empty($wpdb->sitemeta)) {
                $changed += self::renameSitemeta();
            }
            if ($changed > 0 && function_exists('wp_cache_flush_group')) {
                wp_cache_flush_group('user_meta');
            }
            update_site_option(self::NETWORK_MARKER, self::VERSION);
        } finally {
            delete_site_option(self::NETWORK_LOCK);
        }

        return $changed;
    }

    /** Multisite network options and site transients. */
    private static function renameSitemeta(): int
    {
        global $wpdb;

        $rows = self::db('get_results',
            'SELECT meta_id, site_id, meta_key FROM %i WHERE meta_key LIKE %s',
            $wpdb->sitemeta,
            '%' . $wpdb->esc_like('wpcursor') . '%'
        );

        $moved = 0;
        foreach ((array) $rows as $row) {
            $new = self::mapName((string) $row->meta_key);
            if ($new === null) {
                continue;
            }
            $done = self::db('query',
                'UPDATE %i m LEFT JOIN %i n ON n.site_id = m.site_id AND n.meta_key = %s SET m.meta_key = %s WHERE m.meta_id = %d AND n.meta_id IS NULL',
                $wpdb->sitemeta,
                $wpdb->sitemeta,
                $new,
                $new,
                (int) $row->meta_id
            );
            if ($done) {
                $moved++;
            } else {
                self::log('sitemeta', $row->meta_key . ' -> ' . $new . ': new name exists, old kept');
            }
        }

        return $moved;
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------- */

    /**
     * Lock with a TTL; a stale lock is taken over once.
     *
     * The site lock is one atomic statement: add_option() is not a lock (it
     * checks, then INSERTs ... ON DUPLICATE KEY UPDATE, so two racing requests
     * can both get true and both run the move). INSERT IGNORE on the unique
     * option_name is, and the takeover is a compare-and-set on the expiry.
     */
    private static function acquire(string $lock, bool $network): bool
    {
        if (!$network) {
            global $wpdb;
            $expires = (string) (time() + self::LOCK_TTL);
            if (self::db('query', 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $lock, $expires, 'no') === 1) {
                return true;
            }
            // Stale (a run that died): take it over, atomically.
            return self::db('query', 'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $expires, $lock, time()) === 1;
        }

        $add = $network ? 'add_site_option' : 'add_option';
        $get = $network ? 'get_site_option' : 'get_option';
        $del = $network ? 'delete_site_option' : 'delete_option';
        $expires = time() + self::LOCK_TTL;

        $ok = $network ? $add($lock, $expires) : $add($lock, $expires, '', false);
        if ($ok) {
            return true;
        }
        $held = (int) $get($lock, 0);
        if ($held > 0 && $held >= time()) {
            return false;
        }
        // Stale (a run that died): take it over.
        $del($lock);

        return $network ? (bool) $add($lock, $expires) : (bool) $add($lock, $expires, '', false);
    }

    /**
     * Runs one prepared statement: $method is the wpdb reader or writer
     * (get_col, get_var, get_results, query), $query a literal SQL template
     * with `%i` / `%s` / `%d` placeholders, prepared by self::prepare().
     *
     * Every statement of this migration goes through here, so the WordPress
     * < 6.2 identifier fallback (the full build supports WP 5.8+) lives in
     * one place. The SQL handed to wpdb is always the output of prepare().
     *
     * @return mixed What the wpdb method returns.
     */
    private static function db(string $method, string $query, ...$args)
    {
        global $wpdb;

        if (!in_array($method, ['get_col', 'get_var', 'get_results', 'query'], true)) {
            throw new \InvalidArgumentException('Unsupported wpdb method');
        }
        $sql = self::prepare($query, ...$args);

        return $wpdb->{$method}($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is the output of self::prepare() ($wpdb->prepare() with %i/%s/%d placeholders).
    }

    /**
     * $wpdb->prepare() with `%i` identifiers. WordPress 6.2+ prepares `%i`
     * itself; older versions get each identifier validated and backticked
     * here, in order, before the rest is prepared.
     */
    public static function prepare(string $query, ...$args): string
    {
        global $wpdb;

        if (self::supportsIdentifierPlaceholder()) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is a literal template from this class (see db()); every value is a placeholder.
            return (string) $wpdb->prepare($query, ...$args);
        }
        $out = '';
        $rest = [];
        $parts = preg_split('/(%[isdf])/', $query, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ((array) $parts as $part) {
            if ($part === '%i') {
                $ident = (string) array_shift($args);
                if (!preg_match('/^[A-Za-z0-9_$]+$/', $ident)) {
                    throw new \InvalidArgumentException('Unsafe identifier');
                }
                $out .= '`' . $ident . '`';
            } elseif (in_array($part, ['%s', '%d', '%f'], true)) {
                $out .= $part;
                $rest[] = array_shift($args);
            } else {
                $out .= $part;
            }
        }

        // WP < 6.2 fallback: $out is the literal template with each %i replaced
        // by a validated, backticked identifier; the values are still placeholders.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see above.
        return $rest === [] ? $out : (string) $wpdb->prepare($out, ...$rest);
    }

    private static function supportsIdentifierPlaceholder(): bool
    {
        global $wp_version;

        return isset($wp_version) && version_compare((string) $wp_version, '6.2', '>=');
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return (string) self::db('get_var', 'SHOW TABLES LIKE %s', $wpdb->esc_like($table)) === $table;
    }

    /**
     * The plugin's own cache (CacheManager: widget definitions and rendered
     * CSS, in Redis, Memcached or transients) holds serialized objects of the
     * pre-rename classes (WPCursor\EWB\...), which now unserialize as
     * __PHP_Incomplete_Class and break every widget render. Its epoch option
     * was moved with the others, so those entries would stay reachable: retire
     * them all.
     */
    private static function retirePluginCache(): void
    {
        if (class_exists(\WPOS\Cache\CacheManager::class)) {
            \WPOS\Cache\CacheManager::retireAllEntries();
        }
    }

    /** Raw SQL moved rows behind every cache's back: drop them all, once. */
    private static function flushCaches(): void
    {
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    private static function log(string $kind, string $message): void
    {
        error_log('[wpos rename] ' . $kind . ': ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

        $log = get_option(self::LOG_OPTION, []);
        $log = is_array($log) ? $log : [];
        $log[] = ['t' => time(), 'kind' => $kind, 'msg' => $message];
        if (count($log) > self::LOG_MAX) {
            $log = array_slice($log, -self::LOG_MAX);
        }
        update_option(self::LOG_OPTION, $log, false);
    }
}
