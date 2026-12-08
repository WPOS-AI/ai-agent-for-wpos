<?php
/**
 * Whether this destination may be replaced.
 *
 * A full clone drops every table on this install and deletes the files under
 * wp-content that the source does not have. On a fresh WordPress that is
 * exactly what was asked for. On a site somebody has been running for three
 * years it is the worst thing this software can do, and it is one pasted key
 * away from happening by accident — a key pasted on the wrong tab, a
 * "reconnect" that was really a migration, an agency operator who thought they
 * were on staging.
 *
 * So the destructive operation is gated on an ANSWER, not on a guess. This
 * class measures what is here; it never decides on the user's behalf. A
 * destination it judges to be occupied cannot be cloned onto without
 * `confirm_replace`, which the screen only sends after showing what will be
 * lost.
 *
 * WHAT COUNTS AS OCCUPIED is deliberately generous, because the cost of the two
 * mistakes is not symmetrical. Wrongly calling a fresh install occupied costs
 * one extra click. Wrongly calling a real site fresh destroys it. So a site is
 * fresh only when every one of these is true, and anything else is occupied.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class Guard {

    /** Posts a stock WordPress ships with: "Hello world!", the sample page, the
     *  privacy policy draft. A site holding only these has had nothing done to
     *  it. Counted rather than matched by title — a title is translated, and an
     *  install in German would read as occupied for ever. */
    const STOCK_POSTS = 3;

    /**
     * Can this install receive a direct database clone at all?
     *
     * The engine reads and writes real MySQL: `information_schema` for
     * discovery, `SHOW CREATE TABLE` for structure, `SUBSTRING` for large
     * values. A WordPress running on the SQLite integration drop-in answers
     * none of those — `information_schema` does not exist there — so a clone
     * onto one cannot work and must not be started.
     *
     * IT HAS TO BE REFUSED AT THE DOOR RATHER THAN DISCOVERED IN THE MIDDLE.
     * Found later, the failure lands after `db_schema` has already begun
     * dropping tables, which is the worst possible moment: a destination
     * emptied for a migration that was never going to run. Found here, nothing
     * has been touched and the user gets a sentence they can act on instead of
     * a progress bar that never leaves zero.
     *
     * NOT EVERY "NO" MEANS THE SAME THING, and the callers need to know which
     * one they got. `legacy` says the entity-level engine is the right answer
     * — this really is SQLite, or a database that has no `information_schema`
     * at all — and Bridge hands the run to it. `transient` says the database
     * failed to answer THIS time: a MySQL server that dropped a connection or
     * timed out on `information_schema` under load. That used to read exactly
     * like SQLite (a null from the count) and quietly routed a MySQL site to
     * the weaker engine, which leaves users, comments and every plugin table
     * behind. It is now asked twice, and a MySQL server that still will not
     * answer is reported as "try again", never as "use the other engine".
     *
     * @return array{ok:bool, message:string, engine:string, legacy:bool, transient:bool}
     */
    public static function databaseIsSupported(): array {
        global $wpdb;

        /* The SQLite drop-in announces itself. Checked first because on that
           stack the query below may not merely return nothing — it can raise. */
        if (self::isSqliteDropIn()) {
            return self::classifyEngine(true, null, null);
        }

        $count = null;
        for ($try = 0; $try < 2 && $count === null; $try++) {
            if ($try > 0) {
                usleep(250000);
            }
            $answer = $wpdb->get_var('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
            $count  = $answer === null ? null : (int) $answer;
        }

        /* Only asked when the count did not come: what the server says it is
           decides between "not MySQL" and "MySQL that did not answer". */
        $version = null;
        if ($count === null) {
            $v       = $wpdb->get_var('SELECT VERSION()');
            $version = $v === null ? null : (string) $v;
        }

        $verdict = self::classifyEngine(false, $count, $version);
        if (!$verdict['ok']) {
            self::logEngine($verdict, (string) $wpdb->last_error);
        }
        return $verdict;
    }

    /**
     * The decision, from what was measured. Pure, so every branch is testable.
     *
     * @param bool        $sqlite  the SQLite drop-in is loaded.
     * @param int|null    $count   tables `information_schema` lists, null when
     *                             the query itself failed (twice).
     * @param string|null $version `SELECT VERSION()`, null when that failed too
     *                             or was not asked.
     * @return array{ok:bool, message:string, engine:string, legacy:bool, transient:bool}
     */
    public static function classifyEngine(bool $sqlite, ?int $count, ?string $version): array {
        if ($sqlite) {
            return [
                'ok'        => false,
                'engine'    => 'sqlite',
                'legacy'    => true,
                'transient' => false,
                'message'   => __('This site runs on SQLite. A full site migration copies a MySQL database directly, so it cannot run here. A WordPress install backed by MySQL or MariaDB is needed on both sides.', 'ai-agent-for-wpos'),
            ];
        }

        if ($count !== null && $count > 0) {
            return ['ok' => true, 'engine' => 'mysql', 'legacy' => false, 'transient' => false, 'message' => ''];
        }

        if ($count === 0) {
            /* `information_schema` answered and lists nothing for a schema
               WordPress is demonstrably running from. That is not a blip — it
               is a database that does not keep one, or keeps one this user
               cannot see — and the clone reads it for everything. */
            return [
                'ok'        => false,
                'engine'    => 'unknown',
                'legacy'    => true,
                'transient' => false,
                'message'   => __('This site database did not answer the questions a full migration needs (it has no information_schema). That usually means it is not MySQL or MariaDB, and a direct database clone cannot run against it.', 'ai-agent-for-wpos'),
            ];
        }

        /* The query FAILED. If the server still says what it is, it is MySQL
           or MariaDB having a bad moment; if it will not even say that, the
           database is not answering at all. Neither is a reason to change
           engines — both are a reason to try again. */
        $mysql = $version !== null && $version !== '' && stripos($version, 'sqlite') === false;

        return [
            'ok'        => false,
            'engine'    => $mysql ? 'mysql' : 'unavailable',
            'legacy'    => false,
            'transient' => true,
            'message'   => __('This site database did not answer when the migration asked it to list its tables. Nothing has been changed. Wait a minute and start the migration again.', 'ai-agent-for-wpos'),
        ];
    }

    /**
     * Is WordPress running on the SQLite integration drop-in?
     *
     * It announces itself in more than one way depending on its version:
     * `DB_ENGINE` (the current one), `DATABASE_TYPE` (the older one), its own
     * version constant, and a `$wpdb` of its own class. Any one is enough.
     */
    public static function isSqliteDropIn(): bool {
        global $wpdb;

        foreach (['DB_ENGINE', 'DATABASE_TYPE'] as $constant) {
            if (defined($constant) && strtolower((string) constant($constant)) === 'sqlite') {
                return true;
            }
        }
        if (defined('SQLITE_DB_DROPIN_VERSION')) {
            return true;
        }
        return is_object($wpdb) && stripos(get_class($wpdb), 'sqlite') !== false;
    }

    /** Say which engine was refused and why, where somebody debugging it will look. */
    private static function logEngine(array $verdict, string $error): void {
        try {
            \WPOS\Chat\Security::logEvent('site_clone_engine_check', [
                'engine'    => (string) $verdict['engine'],
                'legacy'    => !empty($verdict['legacy']),
                'transient' => !empty($verdict['transient']),
                'error'     => substr($error, 0, 300),
            ]);
        } catch (\Throwable $e) {
            // The verdict matters; its log line does not.
        }
    }

    /**
     * Measure this install.
     *
     * @return array{
     *   fresh:bool, reasons:array<int,string>,
     *   posts:int, users:int, comments:int, uploads:int, plugins:int,
     *   tables:int, age_days:int
     * }
     */
    public static function inspect(): array {
        global $wpdb;

        $posts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
              WHERE post_status NOT IN ('auto-draft','trash')
                AND post_type NOT IN ('revision','nav_menu_item','customize_changeset','oembed_cache')"
        );
        $users    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
        $comments = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved != 'spam'");

        $uploads = self::countUploads();
        $plugins = self::countPlugins();
        $tables  = count(Discovery::tables()['tables']);

        /* How long this WordPress has been here. A `siteurl` written weeks ago
           on an install with content is a site somebody uses. */
        $installed = (int) $wpdb->get_var(
            "SELECT UNIX_TIMESTAMP(MIN(user_registered)) FROM {$wpdb->users}"
        );
        $ageDays = $installed > 0 ? (int) floor((time() - $installed) / DAY_IN_SECONDS) : 0;

        $reasons = [];
        if ($posts > self::STOCK_POSTS) {
            $reasons[] = sprintf(
                /* translators: %d: number of posts and pages. */
                _n('%d post or page', '%d posts and pages', $posts, 'ai-agent-for-wpos'),
                $posts
            );
        }
        if ($users > 1) {
            $reasons[] = sprintf(
                /* translators: %d: number of user accounts. */
                _n('%d user account', '%d user accounts', $users, 'ai-agent-for-wpos'),
                $users
            );
        }
        if ($comments > 1) {
            $reasons[] = sprintf(
                /* translators: %d: number of comments. */
                _n('%d comment', '%d comments', $comments, 'ai-agent-for-wpos'),
                $comments
            );
        }
        if ($uploads > 0) {
            $reasons[] = sprintf(
                /* translators: %d: number of files in the media library. */
                _n('%d file in the media library', '%d files in the media library', $uploads, 'ai-agent-for-wpos'),
                $uploads
            );
        }
        if ($plugins > 1) {
            $reasons[] = sprintf(
                /* translators: %d: number of installed plugins. */
                _n('%d installed plugin', '%d installed plugins', $plugins, 'ai-agent-for-wpos'),
                $plugins
            );
        }

        return [
            'fresh'    => empty($reasons),
            'reasons'  => $reasons,
            'posts'    => $posts,
            'users'    => $users,
            'comments' => $comments,
            'uploads'  => $uploads,
            'plugins'  => $plugins,
            'tables'   => $tables,
            'age_days' => $ageDays,
        ];
    }

    /**
     * May a clone proceed?
     *
     * @param  bool $confirmed the user explicitly asked to replace this site.
     * @return array{ok:bool, reason:string, message:string, inspect:array}
     */
    public static function allow(bool $confirmed): array {
        /* Before anything else, including before measuring what is here: a
           destination this engine cannot write to is refused outright, and
           confirming does not override it. There is nothing to confirm — the
           run cannot succeed. */
        $engine = self::databaseIsSupported();
        if (!$engine['ok']) {
            return [
                'ok'      => false,
                'reason'  => 'database_unsupported',
                'message' => (string) $engine['message'],
                'inspect' => [],
            ];
        }

        $inspect = self::inspect();

        if ($inspect['fresh'] || $confirmed) {
            return ['ok' => true, 'reason' => '', 'message' => '', 'inspect' => $inspect];
        }

        return [
            'ok'      => false,
            'reason'  => 'destination_not_empty',
            'inspect' => $inspect,
            'message' => sprintf(
                /* translators: %s: a list like "42 posts and pages, 3 user accounts". */
                __('This site already has content of its own (%s). A full migration replaces all of it, and that cannot be undone. Confirm the replacement to go ahead.', 'ai-agent-for-wpos'),
                implode(', ', $inspect['reasons'])
            ),
        ];
    }

    /** Files in the uploads directory, counted cheaply and capped. */
    private static function countUploads(): int {
        $uploads = wp_upload_dir();
        $base    = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
        if ($base === '' || !is_dir($base)) {
            return 0;
        }

        /* Bounded: the question is "is there anything here", not "how much".
           A full walk of a large library to answer a yes/no would be the
           slowest part of a screen that has to respond immediately. */
        $count = 0;
        $stack = [$base];
        $seen  = 0;

        while ($stack && $count < 50 && $seen < 500) {
            $dir    = array_pop($stack);
            $handle = @opendir($dir);
            if (!$handle) {
                continue;
            }
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..' || $entry === Discovery::WORK_DIR || $entry === \WPOS\Core\UploadDirs::legacyName(Discovery::WORK_DIR)) {
                    continue;
                }
                $seen++;
                $path = $dir . '/' . $entry;
                if (is_dir($path)) {
                    $stack[] = $path;
                    continue;
                }
                if (in_array($entry, ['index.html', 'index.php', '.htaccess'], true)) {
                    continue;
                }
                $count++;
                if ($count >= 50) {
                    break;
                }
            }
            closedir($handle);
        }

        return $count;
    }

    /**
     * Installed plugins, not counting this one.
     *
     * WPOS is installed on every destination by definition — it is what the key
     * was pasted into — so counting it would make every install look occupied.
     */
    private static function countPlugins(): int {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        $self    = basename(dirname(dirname(dirname(__DIR__))));

        $count = 0;
        foreach (array_keys($plugins) as $file) {
            if (strpos((string) $file, $self . '/') === 0) {
                continue;
            }
            /* Hello Dolly ships with WordPress and means nothing. */
            if (strpos((string) $file, 'hello.php') === 0 || strpos((string) $file, 'akismet/') === 0) {
                continue;
            }
            $count++;
        }
        return $count;
    }
}
