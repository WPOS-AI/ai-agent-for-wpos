<?php
namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Putting the destination's own identity back after its database was replaced.
 *
 * A clone is the source's database, and the source's database says where the
 * source lives, what its prefix is, who its administrators are and which
 * WordPress it is licensed as. Restored verbatim, the destination stops being
 * itself: it serves the old domain's URLs, no user has a role, the operator
 * cannot log in, and the WPOS plugin authenticates as the site it just copied.
 *
 * So a short, explicit list of things is CAPTURED before the replace and put
 * back after it. Everything not on that list is site data and stays as the
 * source wrote it — the list is the seam between "content, which is cloned" and
 * "identity, which is this machine's", and it is deliberately as small as it
 * can be while leaving a site that works.
 *
 * THE FOUR THINGS THAT GO WRONG, EACH OF WHICH LOOKS LIKE SOMETHING ELSE.
 *
 * 1. THE PREFIX IS INSIDE THE DATA. Roles are not stored as a role — they are
 *    a usermeta key literally named `<prefix>capabilities`, and the list of
 *    what each role may do is an option named `<prefix>user_roles`. Clone
 *    `wp_` onto an install whose prefix is `wpab12_` and every user, the
 *    administrator included, has a capabilities key nothing reads. The site
 *    comes up with every account present and nobody able to do anything, which
 *    reads to the user as "the migration deleted my permissions".
 *
 * 2. THE OPERATOR IS NOT IN THE NEW DATABASE. The person running the migration
 *    had an account on the DESTINATION. The destination's users table is gone;
 *    the source's is in its place. Their password no longer exists, their
 *    session points at a user id that now belongs to a stranger, and the site
 *    they were watching migrate has locked them out of itself. Handled by
 *    `restoreOperator()` below, which is the single most important thing in
 *    this file.
 *
 * 3. THE PLUGIN WOULD AUTHENTICATE AS THE SOURCE. Every `wpos_*` option —
 *    the licence key, the MCP API key, the backend site id — is the
 *    DESTINATION's credential set. Cloned, this install starts calling the
 *    backend as the site it copied, and the backend believes it, because the
 *    credential is genuine and says so.
 *
 * 4. THE PLUGIN WOULD SWITCH ITSELF OFF. `active_plugins` comes from the
 *    source, where this plugin may sit at a different path or not be installed
 *    at all. The migration is being run BY this plugin; a clone that
 *    deactivates it mid-run ends with no job, no status endpoint and no way to
 *    find out what happened.
 *
 * @package WPOS
 */

use WPOS\Chat\Security;
use WPOS\Database\Schema;
use WPOS\Elementor\PostMigrationRepair;

if (!defined('ABSPATH')) {
    exit;
}

class Finalise {

    /** Where the pre-clone capture is kept. Written to disk rather than to an
     *  option, because the options table is one of the things about to be
     *  dropped — a capture stored in it would be destroyed by the very
     *  operation it exists to survive. */
    private static function capturePath(): string {
        /* AND NOT A FIXED NAME. This file holds the operator's `user_login`,
           `user_email` and raw `user_pass` hash — it has to, because the users
           table is about to be replaced and the hash is the only way to hand
           the same credentials back afterwards. It lives under `uploads` for
           the same reason everything else here does. A fixed name made that an
           administrator's password hash at a guessable URL on any host that
           does not read `.htaccess`, and unlike the job record this one is NOT
           removed when a run fails, because a failed run is exactly when it is
           still needed. See Discovery::secretName. */
        return Discovery::workDir() . '/' . Discovery::secretName('identity', 'json');
    }

    /* ------------------------------------------------------------- capture */

    /**
     * Everything about THIS install that must outlive its database.
     *
     * Taken before a single table is dropped. `$operatorId` is whoever asked
     * for the migration — their account is restored by name and password hash
     * so the same credentials still work afterwards.
     *
     * @return array the capture, also written to disk.
     */
    public static function capture(int $operatorId = 0): array {
        global $wpdb;

        $operator = null;
        if ($operatorId > 0) {
            $user = get_userdata($operatorId);
            if ($user instanceof \WP_User) {
                /* THE SESSION, NOT ONLY THE CREDENTIALS.
                   A login cookie is checked against three things: the login
                   name, four characters of the password hash, and a token
                   kept in usermeta `session_tokens`. The first two were
                   already carried across; the third was not — so the operator's
                   browser was signed out the instant `db_swap` replaced
                   usermeta, half way through a migration they were watching.
                   That is what put WordPress's own "Session expired" box over
                   a run that was working perfectly, and what made the progress
                   poll start being refused. Carried here and written back by
                   restoreOperator, so the same cookie goes on validating. */
                $sessions = get_user_meta($operatorId, 'session_tokens', true);

                $operator = [
                    'id'           => (int) $user->ID,
                    'login'        => (string) $user->user_login,
                    'pass'         => (string) $user->user_pass,
                    'email'        => (string) $user->user_email,
                    'display_name' => (string) $user->display_name,
                    'nicename'     => (string) $user->user_nicename,
                    'sessions'     => is_array($sessions) ? $sessions : [],
                ];
            }
        }

        /* Every option this plugin owns. Read as raw rows rather than through
           get_option, because a serialized value must go back exactly as it
           came out and get_option would hand back the unserialized form. */
        $ownOptions = array_values(array_filter((array) $wpdb->get_results(
            "SELECT option_name, option_value, autoload FROM {$wpdb->options}
              WHERE option_name LIKE 'wpcursor%' OR option_name LIKE 'wpos\\_%'", // wpcursor%: pre-rename names a source on an older build still carries (old-name alias)
            ARRAY_A
        ), static function ($row): bool {
            $name = is_array($row) ? (string) ($row['option_name'] ?? '') : '';
            // The plugin's own namespace (RenameMigration::ownsOption); the
            // rename marker stays out, see restoreOwnOptions().
            return \WPOS\Core\RenameMigration::ownsOption($name);
        }));

        $capture = [
            'version'      => 1,
            'captured'     => time(),
            'home'         => rtrim((string) get_option('home'), '/'),
            'siteurl'      => rtrim((string) get_option('siteurl'), '/'),
            'abspath'      => rtrim(str_replace('\\', '/', (string) ABSPATH), '/'),
            'base_prefix'  => (string) $wpdb->base_prefix,
            'prefix'       => (string) $wpdb->prefix,
            'blog_id'      => (int) get_current_blog_id(),
            'admin_email'  => (string) get_option('admin_email'),
            'upload_path'  => (string) get_option('upload_path'),
            'upload_url'   => (string) get_option('upload_url_path'),
            /* "Discourage search engines". A sandbox source is set to 0 by the
               provisioner; a clone must not carry that onto a real site. */
            'blog_public'  => (string) get_option('blog_public', '1'),
            'active_plugin_self' => self::selfPluginFile(),
            /* This install's own theme, for an install that does not copy
               code: when the source's theme is not installed here, the clone
               falls back to this one (CloneJob::reconcileMissingCode). */
            'theme'        => [
                'template'   => (string) get_option('template'),
                'stylesheet' => (string) get_option('stylesheet'),
            ],
            'operator'     => $operator,
            'own_options'  => is_array($ownOptions) ? $ownOptions : [],
        ];

        @file_put_contents(self::capturePath(), wp_json_encode($capture), LOCK_EX);

        return $capture;
    }

    /** Read back a capture, or null when there is none. */
    public static function readCapture(): ?array {
        $path = self::capturePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** Forget a capture, once the run has finished with it. */
    public static function clearCapture(): void {
        wp_delete_file(self::capturePath());
    }

    /* ------------------------------------------------------------- restore */

    /**
     * Put this install back in charge of itself.
     *
     * Order matters and is not alphabetical: the prefix has to be fixed before
     * roles are read, roles have to exist before an administrator can be given
     * one, and the plugin has to be in `active_plugins` before anything reads
     * its options.
     *
     * WHY IT COUNTS THE OPTIONS TABLE ON THE WAY IN AND OUT.
     *
     * This method legitimately DELETES rows the clone had just written —
     * `restoreOwnOptions()` drops every `wpcursor%` option the source owned and
     * puts back only this install's own, which on a busy source is several rows
     * fewer than arrived. Verification runs after it and compares a live
     * COUNT(*) against the source's count, so those deletions read as a clone
     * that lost rows: `wp_options (221 of 229 rows)`, severity critical, and a
     * finished migration reported as "did not finish… run it again" — which
     * fails identically every time, because the second run deletes the same
     * rows for the same reason. The site was complete on the first pass.
     *
     * So the net change is measured rather than reasoned about: COUNT(*) before
     * anything is touched, COUNT(*) after everything is, and the difference
     * handed to the verifier as an allowance for that one table. Measured, not
     * derived from the delete's own return value, because the restore also
     * INSERTS (this install's credentials, the carried site-owned entries) and
     * re-points prefix-bound keys — the only number that is true about all of
     * it is the count at each end.
     *
     * @return array{steps:array<int,string>, errors:array<int,string>,
     *               operator:array, options_delta:int}
     */
    public static function restore(array $capture, string $sourcePrefix): array {
        global $wpdb;

        $out = ['steps' => [], 'errors' => [], 'operator' => [], 'options_delta' => 0];

        $optionsBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");

        /* THE OBJECT CACHE STILL DESCRIBES THE DATABASE THAT WAS REPLACED.
           The swap is raw SQL, so nothing told the cache: `alloptions` holds
           the options this request loaded before it, and every read below that
           goes through `get_option` answers from that. Worse, `update_option`
           compares against the CACHED value and returns early when they match
           — so `siteurl` put back to this install's address was "already" this
           install's address as far as the cache knew, nothing was written, and
           the site came up on the source's. Forgotten first, and every write
           below goes to the table and is read back from it. */
        self::forgetOptionCache();

        $prefixResult = self::retargetPrefixKeys($sourcePrefix, (string) $capture['prefix'], (string) $capture['base_prefix']);
        if ($prefixResult['changed'] > 0) {
            $out['steps'][] = sprintf('re-pointed %d prefix-bound keys', $prefixResult['changed']);
        }
        foreach ($prefixResult['errors'] as $error) {
            $out['errors'][] = $error;
        }

        $identityErrors = self::restoreIdentityOptions($capture);
        foreach ($identityErrors as $error) {
            $out['errors'][] = $error;
        }
        if (!$identityErrors) {
            $out['steps'][] = 'restored this site address and upload paths';
        }

        self::restoreOwnOptions($capture);
        /* Raw rows, so the cache is told — by name as well, because a
           persistent object cache keeps a non-autoloaded option under its own
           key, outside `alloptions`. */
        self::forgetOptionCache(array_merge(
            self::SITE_OWNED_OPTIONS,
            array_map(static function ($row) {
                return is_array($row) ? (string) ($row['option_name'] ?? '') : '';
            }, (array) ($capture['own_options'] ?? []))
        ));

        /* Before anything on the destination runs one of them. */
        self::resetSnippetStrikes();
        $out['steps'][] = 'restored this install WPOS credentials';

        if (self::ensureSelfActive($capture)) {
            $out['steps'][] = 'kept the WPOS plugin active';
        } else {
            $out['errors'][] = 'the WPOS plugin could not be kept in the active plugin list';
        }

        $operator = self::restoreOperator($capture);
        $out['operator'] = $operator;
        if (!empty($operator['message'])) {
            $out['steps'][] = (string) $operator['message'];
        }

        foreach (self::rebuild() as $error) {
            $out['errors'][] = $error;
        }
        $out['steps'][] = 'flushed rewrite rules and caches';

        /* Elementor is derived state on top of the rows just written and none
           of it survived the replace. Last, because it wants the rewrite rules
           and the object cache already rebuilt above. */
        $builders = PostMigrationRepair::run();
        foreach ($builders['steps'] as $step) {
            $out['steps'][] = $step;
        }
        foreach ($builders['errors'] as $error) {
            $out['errors'][] = $error;
        }

        /* Negative when this method removed more option rows than it added,
           which is the ordinary case. Taken last, after PostMigrationRepair,
           so nothing that runs as part of the restore is left out of it. */
        $optionsAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");
        $out['options_delta'] = $optionsAfter - $optionsBefore;

        return $out;
    }

    /**
     * The keys whose NAME contains a table prefix.
     *
     * There are exactly three in WordPress core, and every one of them is
     * load-bearing for whether anybody can log in and do anything:
     *
     *   usermeta `<prefix>capabilities`  a user's roles
     *   usermeta `<prefix>user_level`    the pre-2.0 numeric level, still read
     *   option   `<prefix>user_roles`    what each role is allowed to do
     *
     * A plugin may add its own with the same convention, so the rename is done
     * by PATTERN — every usermeta key and option name beginning with the
     * source's prefix is re-pointed at ours — rather than by naming those
     * three. That is the same rule WordPress itself applies when reading them.
     *
     * @return array{changed:int, errors:array<int,string>}
     */
    public static function retargetPrefixKeys(string $sourcePrefix, string $localPrefix, string $localBasePrefix): array {
        global $wpdb;

        $out = ['changed' => 0, 'errors' => []];

        if ($sourcePrefix === '' || $sourcePrefix === $localPrefix) {
            return $out;
        }

        $like = $wpdb->esc_like($sourcePrefix) . '%';

        /* Usermeta. `REPLACE` on the left of the LIKE would rewrite a key that
           merely CONTAINS the prefix; anchored with a leading-position test so
           only keys that START with it move. */
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->usermeta}
                SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d))
              WHERE meta_key LIKE %s",
            $localPrefix,
            strlen($sourcePrefix) + 1,
            $like
        ));
        if ($updated === false) {
            $out['errors'][] = 'user roles could not be re-pointed at this install prefix';
        } else {
            $out['changed'] += (int) $updated;
        }

        /* Options. Same rule, and one collision to avoid: if a row already
           exists under the local name (this install wrote one before the
           clone), the rename would violate the unique index and the whole
           statement would fail. The local one is dropped first — it describes
           the database that no longer exists. */
        $wpdb->query($wpdb->prepare(
            "DELETE local FROM {$wpdb->options} local
               JOIN {$wpdb->options} incoming
                 ON incoming.option_name = CONCAT(%s, SUBSTRING(local.option_name, %d))
              WHERE incoming.option_name LIKE %s
                AND local.option_name = CONCAT(%s, SUBSTRING(incoming.option_name, %d))",
            $localPrefix,
            strlen($localPrefix) + 1,
            $like,
            $localPrefix,
            strlen($sourcePrefix) + 1
        ));

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options}
                SET option_name = CONCAT(%s, SUBSTRING(option_name, %d))
              WHERE option_name LIKE %s",
            $localPrefix,
            strlen($sourcePrefix) + 1,
            $like
        ));
        if ($updated === false) {
            $out['errors'][] = 'role definitions could not be re-pointed at this install prefix';
        } else {
            $out['changed'] += (int) $updated;
        }

        return $out;
    }

    /**
     * Where this site is, said again in its own words.
     *
     * The search/replace pass has already rewritten every occurrence of the
     * source URL, `siteurl` and `home` among them — so this is belt and braces
     * rather than the mechanism. It matters when the source's recorded home
     * differed from the address it was actually reachable at (a site behind a
     * proxy, one mid-way through a domain change), in which case the pass
     * replaced an address that was not in the data and these two came across
     * unchanged, pointing the destination at the source.
     *
     * Written to the table and READ BACK from it — see the cache note in
     * `restore()`. A write that did not take is returned as an error rather
     * than assumed, because this is the one that decides which site the
     * destination believes it is.
     *
     * @return array<int,string> errors.
     */
    private static function restoreIdentityOptions(array $capture): array {
        $errors = [];

        $identity = [
            'siteurl'         => (string) $capture['siteurl'],
            'home'            => (string) $capture['home'],
            /* Uploads. A source with a custom `upload_path` writes an absolute
               directory that does not exist here; the destination's own value
               is correct for its disk, including the ordinary empty one. */
            'upload_path'     => (string) $capture['upload_path'],
            'upload_url_path' => (string) $capture['upload_url'],
            /* Search visibility is the destination's own, never the source's: a
               sandbox is noindex (blog_public=0), and a cloned-in 0 would keep a
               production site out of search. Older captures lack the key; a
               destination that predates it was indexable. */
            'blog_public'     => (string) ($capture['blog_public'] ?? '1'),
        ];
        foreach ($identity as $name => $value) {
            if (!self::writeOption($name, $value)) {
                $errors[] = sprintf('this site %s could not be written back after the copy', $name);
            }
        }

        /* THE SOURCE'S SCHEDULE IS KEPT, AND RE-BASED.
         *
         * It used to be deleted, on the grounds that the entries are overdue by
         * the time a clone lands and would all fire at once. That reasoning was
         * right about the symptom and wrong about the cure: a site's scheduled
         * work IS site data. A shop's subscription renewals, a newsletter's send
         * queue, a backup plugin's nightly run, an importer's hourly poll — all
         * of them live in this array and nowhere else, and a plugin only
         * reschedules on ACTIVATION, which does not happen again on a
         * destination where it is already active. Deleting it left a site that
         * looked complete and quietly stopped doing anything on a timer.
         *
         * So the entries cross and their clocks are moved forward instead. */
        if (!self::rebaseCron()) {
            $errors[] = 'the scheduled tasks that came with the copy could not be re-timed';
        }

        /* Rules describing the source's permalink structure ON ITS SERVER —
           the one piece of this that genuinely is machine state, since it is
           computed from the permalink SETTING (which does cross) plus what is
           registered on this install. Regenerated by `rebuild()` rather than
           copied, which is the difference between the destination deriving its
           own rules and inheriting rules for another server's plugin set. */
        delete_option('rewrite_rules');

        return $errors;
    }

    /* -------------------------------------------------------- raw options */

    /**
     * Forget every cached reading of the options table.
     *
     * `alloptions` and `notoptions` are the two WordPress consults before it
     * ever queries; the named ones are those this file reads or writes one at
     * a time, which a persistent object cache stores individually when they
     * are not autoloaded.
     */
    private static function forgetOptionCache(array $names = []): void {
        if (!function_exists('wp_cache_delete')) {
            return;
        }
        $names = array_merge($names, ['siteurl', 'home', 'upload_path', 'upload_url_path', 'cron', 'active_plugins', 'rewrite_rules']);
        foreach (array_unique(array_filter($names)) as $name) {
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /** One option as the TABLE has it, never the cache. Null when absent. */
    private static function readOption(string $name) {
        global $wpdb;

        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $name
        ));
        return $raw === null ? null : maybe_unserialize($raw);
    }

    /**
     * Write one option straight to the table, then prove it is there.
     *
     * Not `update_option`, which decides whether to write by comparing with a
     * cache that — at this point in a clone — describes another database. An
     * existing row keeps its autoload; a new one autoloads, as WordPress's
     * defaults for these do.
     */
    private static function writeOption(string $name, $value): bool {
        global $wpdb;

        $stored = maybe_serialize($value);

        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            $name,
            $stored
        ));
        self::forgetOptionCache([$name]);

        $back = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $name
        ));
        return $back !== null && (string) $back === (string) $stored;
    }

    /**
     * Keep the source's scheduled jobs; move their clocks to now.
     *
     * The cron option is `[timestamp => [hook => [signature => args]]]`. Every
     * timestamp in a cloned one is in the source's past, so WordPress would run
     * the entire backlog on the destination's next request — a shop firing
     * every renewal it has ever scheduled, all at once, is worse than the
     * schedule being empty.
     *
     * Overdue entries are therefore spread over the coming few minutes in the
     * order they were due, which preserves both the jobs and their sequence.
     * Entries genuinely in the future keep their time.
     *
     * WPOS's own hooks are dropped: they belong to the source's install and are
     * re-registered by this one when it needs them. The migration's own runner
     * hook in particular must not arrive pre-scheduled from another site.
     *
     * Read from and written to the table, not the cache — see `restore()`.
     *
     * @return bool whether the schedule is now what it should be.
     */
    private static function rebaseCron(): bool {
        $cron = self::readOption('cron');
        if (!is_array($cron)) {
            return true;
        }

        return self::writeOption('cron', self::rebaseSchedule($cron, time()));
    }

    /**
     * Housekeeping hooks that DELETE rows, held back until the run is proven.
     *
     * Each of these, fired on a destination still being migrated, deletes rows
     * the copy has just counted: expired transients out of the options table,
     * trashed posts past their date, expired shop sessions. Verification then
     * compares the tables against the source's counts and finds rows gone — a
     * migration that copied everything, failed for the housekeeping it
     * triggered. They are cleanup; a day's delay costs nothing, and the next
     * run of each reschedules itself as it always does.
     */
    private const DEFERRED_CLEANUP_HOOKS = [
        'delete_expired_transients',
        'wp_scheduled_delete',
        'wp_scheduled_auto_draft_delete',
        'wp_delete_temp_updater_backups',
        'wp_privacy_delete_old_export_files',
        'woocommerce_cleanup_sessions',
        'woocommerce_cleanup_logs',
        'woocommerce_cleanup_personal_data',
        'woocommerce_cleanup_draft_orders',
    ];

    /** How far the cleanup hooks are held off — past the end of any run. */
    const CLEANUP_DEFER_SECONDS = 86400;

    /**
     * The rebase itself, on a schedule array and a clock.
     *
     * Pure, so it can be proven without a database. Runs twice per migration
     * (`db_reclaim` and `finalising`) and must be stable across both: an
     * entry the first pass moved into the future is kept there by the second,
     * and a deferred cleanup hook is pushed a day past NOW each time, so a
     * file stage that takes hours cannot bring it due before verification.
     *
     * @param  array $cron the `cron` option.
     * @return array the rebased option, `version` kept.
     */
    public static function rebaseSchedule(array $cron, int $now): array {
        $version = isset($cron['version']) ? $cron['version'] : 2;
        unset($cron['version']);

        $timestamps = array_filter(array_keys($cron), 'is_numeric');
        sort($timestamps, SORT_NUMERIC);

        $rebased  = [];
        $spread   = 0;

        foreach ($timestamps as $when) {
            $entries = $cron[$when];
            if (!is_array($entries)) {
                continue;
            }

            foreach ($entries as $hook => $events) {
                if (strpos((string) $hook, 'wpcursor') === 0 // pre-rename cron hooks from an older source (old-name alias)
                    || in_array((string) $hook, \WPOS\Core\Uninstaller::CRON_HOOKS, true)
                    // Any other name in the plugin's own wpos_ namespace, as the
                    // 'wpcursor' prefix check above covered before the rename.
                    || \WPOS\Core\RenameMigration::ownsOption((string) $hook)) {
                    continue;
                }
                if (in_array((string) $hook, self::DEFERRED_CLEANUP_HOOKS, true)) {
                    $target = max((int) $when, $now + self::CLEANUP_DEFER_SECONDS);
                } elseif ((int) $when > $now) {
                    /* Due in the future: keep it exactly. */
                    $target = (int) $when;
                } else {
                    /* Overdue: queue it a few seconds from now, each one after
                       the last, so the order the source had is the order this
                       site runs them in. */
                    $target = $now + 60 + ($spread * 15);
                    $spread++;
                }
                if (!isset($rebased[$target])) {
                    $rebased[$target] = [];
                }
                /* Merged by hook, not replaced: two timestamps can land on the
                   same second, and the same hook can be due at both with
                   different arguments. */
                $rebased[$target][$hook] = isset($rebased[$target][$hook]) && is_array($rebased[$target][$hook]) && is_array($events)
                    ? $rebased[$target][$hook] + $events
                    : $events;
            }
        }

        ksort($rebased, SORT_NUMERIC);
        $rebased['version'] = $version;

        return $rebased;
    }

    /**
     * Options under this namespace that describe the SITE, not this install.
     *
     * The namespace is shared by two unrelated things. Most of it is this
     * install's identity — a licence, a site id, an API key — and must be the
     * destination's. A few entries are SITE CONTENT that merely happens to be
     * stored by this plugin, and those belong to whoever's content this now is,
     * which after a clone is the source's.
     *
     * Wiped with the rest, each one silently un-builds part of a site that
     * migrated perfectly:
     *
     *   site_header_footer   which page is the site's header and footer, and
     *                        whether they are switched on. Gone, the pages
     *                        themselves still arrive and nothing renders them:
     *                        a migrated site that comes up with no header, its
     *                        content intact underneath.
     *   cpt_templates        which page templates a custom post type uses.
     *   ewb_preview_page_id  the page widgets are previewed on.
     *   seo_settings         the site's SEO configuration.
     *   preferred_editor     which builder this site is edited with.
     *   404_page             the page shown on missing URLs (PG-036).
     *
     * NOT on this list, deliberately: everything under `wpos_handoff_`.
     * It reads like branding — an agency name, a logo, a colour — but the same
     * group holds `wpos_handoff_password`, and a list that carried the
     * group across would carry a credential with it.
     */
    private const SITE_OWNED_OPTIONS = [
        'wpos_site_header_footer',
        'wpos_cpt_templates',
        'wpos_preview_page_id',
        'wpos_seo_settings',
        'wpos_preferred_editor',
        'wpos_404_page',
    ];

    /** This install's own WPOS credentials, back exactly as they were. */
    private static function restoreOwnOptions(array $capture): void {
        global $wpdb;

        /* Read the site-owned entries BEFORE the delete below removes them.
           They are the SOURCE's values — the clone put them there — and this is
           the only moment they exist on this install. */
        $carried = self::readSiteOwnedOptions();

        /* Everything else the clone brought under this namespace is the
           SOURCE's credential set. It is deleted rather than overwritten,
           because the source may hold options this install never had — a stale
           site id, a licence key belonging to somebody else — and leaving them
           would mean this install carrying a second identity it never uses
           until something reads the wrong one. */
        foreach ((array) $wpdb->get_col(
            // wpcursor%: pre-rename names a source on an older build still carries (old-name alias).
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'wpcursor%' OR option_name LIKE 'wpos\\_%'"
        ) as $name) {
            if (\WPOS\Core\RenameMigration::ownsOption((string) $name)) {
                $wpdb->delete($wpdb->options, ['option_name' => (string) $name], ['%s']);
            }
        }

        foreach ((array) ($capture['own_options'] ?? []) as $row) {
            if (!is_array($row) || empty($row['option_name'])) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
                (string) $row['option_name'],
                (string) $row['option_value'],
                (string) ($row['autoload'] ?? 'yes')
            ));
        }

        /* Last, so it wins over the destination's own value for the same key.
           The destination had a header of its own and no longer has the pages
           that header was built from; the content here is the source's now, and
           so is the configuration that describes it. */
        self::writeSiteOwnedOptions($carried);

        /* The tables, meta and cron events came from the source, which may run
           a build from before the wpcursor* -> wpos* rename. Forget that this
           site was migrated, so RenameMigration moves the source's names on
           the next request (every step is idempotent). */
        delete_option(\WPOS\Core\RenameMigration::MARKER);
    }

    /**
     * Forget how many times the SOURCE's snippets had failed.
     *
     * `SnippetRepository::recordError()` is a three-strikes rule: it increments
     * `error_count`, and at three it sets `is_active = 0`. The counter is
     * cumulative and nothing clears it on its own — so a snippet that errored
     * twice on the source arrives here sitting at two, and the FIRST hiccup on
     * the destination switches it off. The requests immediately after a clone
     * are a generous supply of hiccups: a function not yet loaded at the hook
     * it fires on, a table read while another is still being replaced.
     *
     * A snippet that then goes off takes its post types and REST routes with
     * it, and the admin menus built on them disappear — which reads as content
     * the migration failed to bring, rather than as a strike count earned on
     * another machine.
     *
     * The errors themselves are kept. `last_error` is the only record of what
     * went wrong on the source, and it costs nothing to leave.
     */
    private static function resetSnippetStrikes(): void {
        global $wpdb;

        $table = Schema::snippetsTable();

        $wpdb->query("UPDATE {$table} SET error_count = 0 WHERE error_count > 0");
    }

    /**
     * The source's site-owned options, as raw rows.
     *
     * Raw rather than through `get_option`, for the same reason the capture is:
     * a serialized value has to go back exactly as it came out, and `get_option`
     * would hand back the unserialized form.
     *
     * @return array<int,array{option_name:string,option_value:string,autoload:string}>
     */
    private static function readSiteOwnedOptions(): array {
        global $wpdb;

        /* A source on a build from before the rename holds these under their
           wpcursor* names: read those too, returned under the new name, and
           let a row under the new name win. */
        $legacy = [];
        foreach (self::SITE_OWNED_OPTIONS as $name) {
            foreach (['wpcursor_', 'wpcursor_ewb_'] as $oldPrefix) {
                $old = $oldPrefix . substr($name, strlen('wpos_'));
                if (\WPOS\Core\RenameMigration::mapCore($old) === $name) {
                    $legacy[$old] = $name;
                }
            }
        }
        $names        = array_merge(self::SITE_OWNED_OPTIONS, array_keys($legacy));
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value, autoload FROM {$wpdb->options}
                  WHERE option_name IN ({$placeholders})",
                ...$names
            ),
            ARRAY_A
        );

        $byName = [];
        foreach ((array) $rows as $row) {
            $name = (string) ($row['option_name'] ?? '');
            if (isset($legacy[$name])) {
                $row['option_name'] = $legacy[$name];
                $byName[$legacy[$name]] = $byName[$legacy[$name]] ?? $row;
            } else {
                $byName[$name] = $row;
            }
        }

        return array_values($byName);
    }

    /**
     * Put them back, after the namespace has been emptied and refilled.
     *
     * @param array<int,array<string,mixed>> $rows from `readSiteOwnedOptions`.
     */
    private static function writeSiteOwnedOptions(array $rows): void {
        global $wpdb;

        /* THE LIST IS AUTHORITATIVE IN BOTH DIRECTIONS, and the second one is
           the easy half to miss. `readSiteOwnedOptions` returns only rows that
           EXIST, so a key the source has no row for is simply absent from
           `$rows` — and the capture loop above has just put the DESTINATION's
           row back for it. On a trial where somebody set a header before
           migrating their real site in, `wpos_site_header_footer` then
           survives holding a `header_page_id` that now names whichever of the
           SOURCE's posts happens to hold that id, and the site renders an
           arbitrary page as its header. `wpos_cpt_templates` and
           `wpos_preview_page_id` carry post ids the same way.
           The site's content is the source's now, and so is the ABSENCE of a
           setting describing it. */
        $carried = [];
        foreach ($rows as $row) {
            if (is_array($row) && !empty($row['option_name'])) {
                $carried[(string) $row['option_name']] = true;
            }
        }

        foreach (self::SITE_OWNED_OPTIONS as $name) {
            if (!isset($carried[$name])) {
                delete_option($name);
            }
        }

        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['option_name'])) {
                continue;
            }

            /* Belt and braces: only ever write a name that is on the list, so a
               row that arrived from anywhere else cannot ride through here. */
            if (!in_array((string) $row['option_name'], self::SITE_OWNED_OPTIONS, true)) {
                continue;
            }

            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
                (string) $row['option_name'],
                (string) $row['option_value'],
                (string) ($row['autoload'] ?? 'yes')
            ));
        }
    }

    /**
     * Make sure this plugin is still switched on.
     *
     * `active_plugins` arrived from the source. If this plugin was not
     * installed there, or sat at a different path, the destination has just
     * deactivated the code that is running the migration — and the next request
     * has no status endpoint, no job runner and no way to report what happened.
     */
    private static function ensureSelfActive(array $capture): bool {
        $self = (string) ($capture['active_plugin_self'] ?? '');
        if ($self === '') {
            return true;
        }

        /* The TABLE's list, not the cache's: the cache holds the list this
           request booted with — this install's, which has the plugin in it —
           so asking it always answered "already active" while the table said
           otherwise. */
        $active = self::readOption('active_plugins');
        $active = is_array($active) ? array_values($active) : [];

        if (in_array($self, $active, true)) {
            return true;
        }
        $active[] = $self;
        return self::writeOption('active_plugins', $active);
    }

    /**
     * Give the person who ran this migration a way back in.
     *
     * THE PROBLEM. Their account lived in the destination's `users` table,
     * which no longer exists. The source's users are all here — every customer,
     * every author, every administrator — and their passwords work, because the
     * hashes came with them. But the operator is not among them unless they
     * happened to have an account on both sites, and their session cookie names
     * a user id that now belongs to somebody else entirely.
     *
     * THE ANSWER, in three cases:
     *
     *   the same person   a source user with the same login AND the same
     *                     password hash is the same account on both sides.
     *                     Adopted: given administrator, nothing created.
     *   the login exists  a DIFFERENT user of the source holds that login.
     *                     Their account is left completely alone — it is site
     *                     data — and the operator is recreated under a free
     *                     name, with their original password.
     *   nobody            recreated as they were.
     *
     * The account is created with the CAPTURED PASSWORD HASH, written straight
     * into the column rather than through `wp_insert_user`, which would hash
     * the hash and leave a password nobody knows. So the operator signs in
     * afterwards with exactly the credentials they had before.
     *
     * The current session is then re-issued against whichever id they ended up
     * with, so a migration run from the browser does not end by logging the
     * operator out of the site they are watching.
     *
     * @return array{id:int,login:string,created:bool,adopted:bool,message:string}
     */
    public static function restoreOperator(array $capture): array {
        global $wpdb;

        $operator = $capture['operator'] ?? null;
        if (!is_array($operator) || empty($operator['login'])) {
            return ['id' => 0, 'login' => '', 'created' => false, 'adopted' => false, 'message' => ''];
        }

        $login = (string) $operator['login'];
        $hash  = (string) $operator['pass'];

        /* THE ACCOUNT A PREVIOUS PASS ALREADY MADE.
           `restore` runs twice on every migration — once at `db_reclaim`, the
           instant the options table stops belonging to the source, and again at
           `finalising` — and on the collision branch below the second pass
           found the operator's original login still held by a migrated user,
           found the name it had settled on last time taken as well, and created
           the operator a SECOND account: `admin-wpos`, then `admin-wpos-2`,
           with the ticket pointing at whichever ran last. So the name it
           settled on is recorded, and looked for first. */
        $resolved = (string) ($operator['resolved_login'] ?? '');
        if ($resolved !== '' && $resolved !== $login) {
            $already = get_user_by('login', $resolved);
            if ($already instanceof \WP_User && hash_equals((string) $already->user_pass, $hash)) {
                self::makeAdministrator((int) $already->ID);
                self::restoreSessions((int) $already->ID, $operator);
                self::issueReloginTicket((int) $already->ID);
                self::reissueSession((int) $already->ID);
                return [
                    'id' => (int) $already->ID, 'login' => $resolved,
                    'created' => false, 'adopted' => false,
                    'message' => sprintf('the migrated site already had a user called %1$s, so your account was recreated as %2$s with your original password', $login, $resolved),
                ];
            }
        }

        $existing = get_user_by('login', $login);

        if ($existing instanceof \WP_User) {
            if (hash_equals((string) $existing->user_pass, $hash)) {
                self::makeAdministrator($existing->ID);
                self::restoreSessions((int) $existing->ID, $operator);
                self::issueReloginTicket((int) $existing->ID);
                self::reissueSession($existing->ID);
                return [
                    'id' => (int) $existing->ID, 'login' => $login,
                    'created' => false, 'adopted' => true,
                    'message' => 'your account was found in the migrated site and kept as an administrator',
                ];
            }
            /* Somebody else's account, holding the name. Theirs stays. */
            $login = self::freeLogin($login);
        }

        $email = (string) ($operator['email'] ?? '');
        if ($email === '' || email_exists($email)) {
            /* The address belongs to a migrated user. A placeholder on this
               site's own domain keeps the row valid without touching theirs;
               the operator changes it from their profile afterwards. */
            $host  = wp_parse_url((string) $capture['home'], PHP_URL_HOST);
            $email = $login . '@' . ($host ?: 'localhost');
        }

        $id = wp_insert_user([
            'user_login'   => $login,
            'user_pass'    => wp_generate_password(32, true, true),
            'user_email'   => $email,
            'display_name' => (string) ($operator['display_name'] ?? $login),
            'role'         => 'administrator',
        ]);

        if (is_wp_error($id)) {
            return [
                'id' => 0, 'login' => $login, 'created' => false, 'adopted' => false,
                'message' => 'your administrator account could not be recreated: ' . $id->get_error_message(),
            ];
        }

        /* The captured hash, written directly. `wp_insert_user` above set a
           random password so the row was never valid with an empty one; this
           puts the operator's real password back without ever knowing it. */
        $wpdb->update($wpdb->users, ['user_pass' => $hash], ['ID' => (int) $id]);
        clean_user_cache((int) $id);

        /* AND THE ID THEY HAD, when the migrated site left it free.
           A REST nonce is hashed over the user id and the session token, so an
           operator who came back as user 7 having been user 1 kept a valid
           login cookie and a nonce that every request refused — the progress
           poll included. Nothing points at this row yet: it was created a line
           ago and owns no posts, no comments and no meta but its own, so the
           id can simply be moved. Best effort — a taken id is left alone and
           the ticket below is what carries that case. */
        $id = self::adoptCapturedId((int) $id, (int) ($operator['id'] ?? 0));

        self::makeAdministrator((int) $id);
        self::restoreSessions((int) $id, $operator);
        self::issueReloginTicket((int) $id);
        self::reissueSession((int) $id);

        /* So the second pass finds this account instead of making another. */
        self::rememberResolvedLogin($login);

        return [
            'id' => (int) $id, 'login' => $login, 'created' => true, 'adopted' => false,
            'message' => $login === (string) $operator['login']
                ? 'your administrator account was recreated with the same login and password'
                : sprintf('the migrated site already had a user called %1$s, so your account was recreated as %2$s with your original password', (string) $operator['login'], $login),
        ];
    }

    /**
     * Write the login the operator actually ended up with back into the
     * capture, so the second pass over `restore` recognises its own work.
     *
     * The capture is the right place for it: it is the one record that outlives
     * the database being replaced, and it is already read fresh at the start of
     * every stage that needs it.
     */
    private static function rememberResolvedLogin(string $login): void {
        $capture = self::readCapture();
        if ($capture === null || !is_array($capture['operator'] ?? null)) {
            return;
        }
        if ((string) ($capture['operator']['resolved_login'] ?? '') === $login) {
            return;
        }

        $capture['operator']['resolved_login'] = $login;
        @file_put_contents(self::capturePath(), wp_json_encode($capture), LOCK_EX);
    }

    /**
     * Move a freshly created operator row onto the id it had before the swap.
     *
     * Only when that id is free on the migrated site. `wp_usermeta` is updated
     * with it because `wp_insert_user` has just written a handful of rows there
     * (nickname, the capabilities key, the editor preferences) and they are
     * keyed on the id being changed. Nothing in WordPress's own schema points
     * at this user: it was created a line ago and owns no post, no comment and
     * no link.
     *
     * THE ONE THING THIS CANNOT SEE is a third-party table written by a
     * `user_register` listener during the `wp_insert_user` above. That is why
     * it is best effort and why it is bounded to a row that is seconds old: the
     * alternative is an operator whose every request is refused for the rest of
     * the run, and a stray row in a plugin's own table is the cheaper of the
     * two. A taken id is left alone and the relogin ticket carries that case.
     *
     * @return int the id the operator ended up with — the captured one when it
     *             was free, otherwise the one they were created with.
     */
    private static function adoptCapturedId(int $currentId, int $wantedId): int {
        global $wpdb;

        if ($currentId <= 0 || $wantedId <= 0 || $currentId === $wantedId) {
            return $currentId;
        }

        $taken = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $wantedId));
        if ($taken !== null) {
            return $currentId;
        }

        $moved = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->users} SET ID = %d WHERE ID = %d", $wantedId, $currentId));
        if (!$moved) {
            return $currentId;
        }
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->usermeta} SET user_id = %d WHERE user_id = %d", $wantedId, $currentId));

        clean_user_cache($currentId);
        clean_user_cache($wantedId);

        return $wantedId;
    }

    /**
     * Put the operator's login sessions back.
     *
     * This is the row that decides whether the browser watching the migration
     * is still signed in when the migration ends. `wp_validate_auth_cookie`
     * looks the token up in `session_tokens`, and the swap replaced usermeta
     * wholesale — so without this the cookie in the operator's browser names a
     * session that no longer exists anywhere, and WordPress does the only thing
     * it can with that: signs them out and shows "Session expired".
     *
     * MERGED, not written over. On the adopted branch this user is a real user
     * of the migrated site who may be signed in somewhere else; their sessions
     * are theirs and are kept alongside the operator's.
     */
    private static function restoreSessions(int $userId, array $operator): void {
        if ($userId <= 0) {
            return;
        }

        $carried = $operator['sessions'] ?? [];
        if (!is_array($carried) || $carried === []) {
            return;
        }

        /* Anything that had already expired before the migration started is not
           put back: a token is only ever a liability once it is dead. */
        $now  = time();
        $live = [];
        foreach ($carried as $verifier => $session) {
            if (!is_array($session)) {
                continue;
            }
            if (!empty($session['expiration']) && (int) $session['expiration'] < $now) {
                continue;
            }
            $live[(string) $verifier] = $session;
        }
        if ($live === []) {
            return;
        }

        $existing = get_user_meta($userId, 'session_tokens', true);
        $existing = is_array($existing) ? $existing : [];

        update_user_meta($userId, 'session_tokens', array_merge($existing, $live));
    }

    /* ------------------------------------------------------------- relogin */

    /** Where the one-time sign-in ticket lives. On disk, for the same reason
     *  the capture is: it is written while the options table belongs to the
     *  site being copied. */
    private static function reloginPath(): string {
        return Discovery::workDir() . '/' . Discovery::secretName('relogin', 'json');
    }

    /**
     * A way back in for the one case the restore above cannot cover.
     *
     * When the migrated site already had a user with the operator's login,
     * their account has to be recreated under a different name — and a login
     * cookie names its user by login, so that cookie can never validate again
     * however much of the session is put back. The operator was signed out by
     * a migration they asked for and were watching, which is precisely the
     * thing this whole path exists to stop.
     *
     * So the restore leaves a ticket naming the id they ended up with. The
     * screen redeems it on `/transfer/relogin`, holding the job's run token —
     * the credential it already holds and already uses to drive the worker, and
     * one that only ever reached a browser that had `manage_options` here
     * before the migration began. Single use, and it dies with the hour.
     */
    private static function issueReloginTicket(int $userId): void {
        if ($userId <= 0) {
            return;
        }

        $job = CloneJob::read();

        @file_put_contents(
            self::reloginPath(),
            wp_json_encode([
                'user'    => $userId,
                /* WHICH RUN THIS TICKET BELONGS TO. Without it a ticket left
                   behind by one migration could be redeemed against the token
                   of the next, which is a different question being answered by
                   an old answer — the same class of mistake as a status poll
                   reading a finished job from yesterday. */
                'job'     => $job === null ? '' : (string) $job['id'],
                'expires' => time() + HOUR_IN_SECONDS,
            ]),
            LOCK_EX
        );
    }

    /**
     * Redeem the ticket, once, for the migration that is asking.
     *
     * @return int the user id to sign in as, or 0 when there is nothing valid
     *             to redeem.
     */
    public static function claimReloginTicket(): int {
        $path = self::reloginPath();
        if (!is_file($path)) {
            return 0;
        }

        $raw    = @file_get_contents($path);
        $ticket = is_string($raw) ? json_decode($raw, true) : null;

        /* Gone whatever happens next: a ticket that has been read is spent,
           and one that could not be read is never going to be. */
        wp_delete_file($path);

        if (!is_array($ticket) || (int) ($ticket['expires'] ?? 0) < time()) {
            return 0;
        }

        $job = CloneJob::read();
        if ((string) ($ticket['job'] ?? '') !== ($job === null ? '' : (string) $job['id'])) {
            return 0;
        }

        $userId = (int) ($ticket['user'] ?? 0);
        return get_userdata($userId) instanceof \WP_User ? $userId : 0;
    }

    /** A login nobody on the migrated site is using. */
    private static function freeLogin(string $login): string {
        $candidate = $login . '-wpos';
        $n = 2;
        while (get_user_by('login', $candidate) instanceof \WP_User && $n < 100) {
            $candidate = $login . '-wpos-' . $n;
            $n++;
        }
        return $candidate;
    }

    /**
     * Give a user the administrator role, whatever the clone left behind.
     *
     * `WP_User::set_role` is used rather than a direct usermeta write because
     * the capabilities key is prefix-bound (see retargetPrefixKeys) and this
     * runs after that rename, so WordPress computes the right key itself.
     *
     * If the migrated site has no `administrator` role at all — a source whose
     * roles option was damaged, or a security plugin that renamed it —
     * WordPress's defaults are re-added first, because a site with no
     * administrator role is one nobody can ever administer.
     */
    private static function makeAdministrator(int $userId): void {
        if (!get_role('administrator')) {
            require_once ABSPATH . 'wp-admin/includes/schema.php';
            populate_roles();
        }

        $user = new \WP_User($userId);
        $user->set_role('administrator');
    }

    /**
     * Keep the operator signed in.
     *
     * Their cookie was issued against the destination's old user id and a
     * session token stored in the destination's old usermeta — both gone. A new
     * cookie against the id they now have is what turns "the migration finished"
     * into a page they can still use, rather than a login screen where their
     * old password no longer applies.
     *
     * Best-effort by design: this runs in a background job on most hosts, where
     * there is no browser to send a cookie to and headers have long since been
     * sent. It succeeds in the one case that matters — the browser-kicked
     * runner — and is silently a no-op otherwise, with the operator's password
     * restored above as the path that always works.
     */
    private static function reissueSession(int $userId): void {
        if (headers_sent() || $userId <= 0) {
            return;
        }
        if (get_current_user_id() !== $userId) {
            wp_set_current_user($userId);
        }
        wp_set_auth_cookie($userId, true);
    }

    /**
     * Make WordPress believe the database it is now sitting on.
     *
     * Everything above wrote rows. This is the part that clears what was
     * computed from the rows that used to be there — caches keyed on ids that
     * now mean something else, rewrite rules describing another site's
     * permalinks, a transient holding the old theme's compiled CSS.
     */
    private static function rebuild(): array {
        $errors = [];

        /* EVERY CALL HERE RUNS SOMEBODY ELSE'S CODE, AND ONE OF THEM THROWING
           MUST NOT UNDO A MIGRATION THAT HAS ALREADY LANDED.
           This is the last stage but one. The database has been replaced, the
           files are on disk, the operator has an account again — the migration
           HAPPENED. What is left is telling WordPress and its plugins to look
           again, and every one of these calls fires hooks that other people
           wrote: `flush_rewrite_rules` runs every `init` and
           `registered_post_type` handler on the site, against a database whose
           post ids all changed a moment ago.
           Elementor, for one, throws a plain `\Exception('Invalid post.')` from
           its page-settings manager when it is asked about a post that is no
           longer there — and uncaught, that reached CloneJob's catch-all and
           marked the whole run FAILED. A complete migration then announced
           itself as a failure, over a message naming a WordPress concept the
           user never asked about, and the finalise steps after the throw never
           ran at all.
           So each one is taken separately and a throw becomes a line in the
           report. The site is already migrated; a plugin that cannot cope with
           its own cache being cleared is a complaint, not a rollback. */
        $steps = [
            'clearing the object cache' => static function (): void {
                wp_cache_flush();
            },
            /* The theme that arrived has to be registered as existing before
               its templates are asked for; on a clone the files landed in the
               file stage, so this is the first request in which they are
               visible. */
            'rescanning the installed themes' => static function (): void {
                if (function_exists('wp_clean_themes_cache')) {
                    wp_clean_themes_cache(true);
                }
            },
            'rescanning the installed plugins' => static function (): void {
                if (function_exists('wp_clean_plugins_cache')) {
                    wp_clean_plugins_cache(true);
                }
            },
            'rebuilding the permalink rules' => static function (): void {
                delete_option('rewrite_rules');
                if (function_exists('flush_rewrite_rules')) {
                    flush_rewrite_rules(true);
                }
            },
            /* Roles are read once per request into a static. The clone replaced
               them underneath a process that had already read the old ones. */
            'rereading the user roles' => static function (): void {
                if (function_exists('wp_roles')) {
                    $roles = wp_roles();
                    if (method_exists($roles, 'for_site')) {
                        $roles->for_site();
                    }
                }
            },
        ];

        foreach ($steps as $what => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $errors[] = sprintf(
                    /* translators: 1: what was being done, 2: the error reported. */
                    __('A plugin raised an error while %1$s: %2$s. The migration itself completed.', 'ai-agent-for-wpos'),
                    $what,
                    // Elementor's reads "Invalid post." — its full stop plus
                    // this sentence's would print "Invalid post..".
                    rtrim($e->getMessage(), '.')
                );
            }
        }

        Security::logEvent('site_clone_finalised', ['errors' => count($errors)]);

        return $errors;
    }

    /** This plugin's `active_plugins` entry — `dir/file.php`. */
    private static function selfPluginFile(): string {
        $root = dirname(dirname(dirname(__DIR__)));
        $base = basename($root);

        foreach ((array) glob($root . '/*.php') as $file) {
            $contents = @file_get_contents($file, false, null, 0, 8192);
            if (is_string($contents) && stripos($contents, 'Plugin Name:') !== false) {
                return $base . '/' . basename($file);
            }
        }
        return '';
    }
}
