<?php
/**
 * What this site actually IS — asked of the database and the disk, never of a list.
 *
 * The migration this replaces knew the site by name. It carried the post types
 * it could enumerate, the five WPOS tables it was written against, the options
 * that survived a denylist, and the plugin directories it had a slug for.
 * Everything a customer installed after that code was written did not exist as
 * far as a transfer was concerned: WooCommerce's forty tables, Action
 * Scheduler's queue, ACF's field store, an agency's own `wp_client_portal`.
 * They were not excluded — they were never asked about.
 *
 * So nothing here is a list. Both halves of a site are DISCOVERED:
 *
 *   the database   `information_schema` names every table in the schema this
 *                  WordPress connects to, with its row estimate and its byte
 *                  size. That is the migration set. A plugin installed tomorrow
 *                  that creates three tables is carried tomorrow, with no
 *                  change here.
 *   the disk       `wp-content` is walked. Every file under it is in the
 *                  manifest unless it is named as unsafe below, and "unsafe" is
 *                  a property of the file (a lock, a socket, this migration's
 *                  own scratch directory) rather than a judgement about which
 *                  plugin wrote it.
 *
 * THE ONE THING DISCOVERY MUST NOT DO IS OVER-REACH, and it is a real risk
 * rather than a theoretical one. Cheap shared hosting routinely puts several
 * WordPress installs in ONE database, told apart only by their table prefix —
 * `wp_` for the shop, `wp2_` for the blog. "Every table in the schema" would
 * carry the neighbour's posts, its users and its password hashes onto a site
 * its owner has never heard of, and the destination would then serve them.
 *
 * The test for that is itself data-driven: a prefix that owns BOTH an
 * `<prefix>options` and a `<prefix>users` table is a WordPress installation. If
 * the schema holds a second one that is not ours, its tables are foreign and
 * stay where they are — reported, so a migration never silently leaves
 * something behind. Tables belonging to no WordPress at all (an application's
 * own `analytics_events`, a table with no prefix) ARE ours: nobody else claims
 * them, they are in this site's database, and a site's own data is the point.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

use WPOS\Core\Edition;

if (!defined('ABSPATH')) {
    exit;
}

class Discovery {

    /** Scratch space for archives being built and received. Never migrated. */
    const WORK_DIR = 'wpos-migration';

    /* -------------------------------------------------------- the workspace */

    /**
     * The migration's scratch directory, created and shut to the web.
     *
     * IT HOLDS SECRETS AND IT LIVES UNDER `uploads`, which is a served
     * directory on every host. Two files in it are not scratch at all: the job
     * record, which carries the pasted migration key and the run token, and the
     * identity capture, which carries an administrator's password hash. Both
     * have to be on disk rather than in an option, because the options table is
     * one of the things being replaced.
     *
     * `.htaccess` alone was not enough. It is read by Apache and by nobody
     * else: nginx and LiteSpeed ignore it outright, and so does Apache with
     * `AllowOverride None`. An empty `index.html` stops a directory listing,
     * which was never how anyone would have found these — the names were fixed
     * and guessable, so the job file under the migration upload folder was a migration
     * key and a run token to anyone who asked for it.
     *
     * So three things now, and the third is the one that holds on a server that
     * honours neither of the first two:
     *
     *   .htaccess    Apache.
     *   web.config   IIS.
     *   secretName() an install-derived suffix on the filename itself, so
     *                there is no fixed URL to ask for.
     */
    public static function workDir(): string {
        $dir = \WPOS\Core\UploadDirs::resolve(self::workBase(), self::WORK_DIR);

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/web.config')) {
            @file_put_contents(
                $dir . '/web.config',
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration><system.webServer><security><requestFiltering>\n"
                . "<hiddenSegments><add segment=\".\" /></hiddenSegments>\n"
                . "</requestFiltering></security>\n"
                . "<authorization><deny users=\"*\" /></authorization>\n"
                . "</system.webServer></configuration>\n"
            );
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $dir;
    }

    /**
     * The directory the workspace hangs off, and it must not move mid-run.
     *
     * `wp_upload_dir()` READS AN OPTION. `upload_path` is a row in wp_options,
     * and wp_options is one of the first tables `db_data` replaces — so on a
     * destination whose SOURCE happens to set a custom upload path, the answer
     * changes partway through the clone and every one of these files moves with
     * it: the job record the next tick reads to find out where it got to, the
     * identity capture that puts this install back together, the manifest of
     * what has already landed. The job would be looked for somewhere it was
     * never written and the run would read as one that had never started.
     *
     * `WP_CONTENT_DIR` is a constant out of wp-config, which is the one thing
     * about a WordPress that a database cannot change, and on a default install
     * it names exactly the directory `wp_upload_dir()` was returning anyway.
     *
     * The option is not ignored so much as demoted: a site that genuinely
     * cannot write inside wp-content — which is the usual reason for setting
     * `upload_path` at all — still falls back to it, because a stable path this
     * install cannot write to is worse than a movable one it can. That fallback
     * is read once per request and only when the stable choice fails.
     */
    private static function workBase(): string {
        static $base = null;

        if ($base !== null) {
            return $base;
        }

        $stable = rtrim(str_replace('\\', '/', (string) WP_CONTENT_DIR), '/') . '/uploads';

        if (is_dir($stable) || wp_mkdir_p($stable)) {
            $base = $stable;
            return $base;
        }

        $uploads = wp_upload_dir();
        $base    = rtrim(str_replace('\\', '/', (string) $uploads['basedir']), '/');
        return $base;
    }

    /**
     * A filename nobody can guess from outside, and this install can always
     * work out again.
     *
     * The seed is wp-config's own keys. They are the one thing about this
     * install that is BOTH secret and outside the database — which matters,
     * because the whole reason these files exist is that the database is being
     * dropped underneath them. A seed read from an option would be gone by the
     * second tick and the job would lose track of its own record.
     *
     * `ABSPATH` is in the mix so two installs sharing a wp-config, which is a
     * real thing on staging setups, do not derive the same name.
     *
     * Not a security boundary on its own — it is a name, not a permission — but
     * combined with no directory listing it removes the fixed public URL, which
     * is what the two files above actually needed.
     */
    public static function secretName(string $stem, string $extension): string {
        static $suffix = null;

        if ($suffix === null) {
            $seed = (defined('AUTH_KEY') ? (string) AUTH_KEY : '')
                . (defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : '')
                . (defined('NONCE_SALT') ? (string) NONCE_SALT : '')
                . (defined('ABSPATH') ? (string) ABSPATH : '');
            $suffix = substr(hash('sha256', \WPOS\Core\LegacyProtocol::MIGRATION_DIR_LABEL . $seed), 0, 20);
        }

        return $stem . '-' . $suffix . '.' . $extension;
    }

    /* ------------------------------------------------------------ database */

    /**
     * Every table this WordPress owns, with what it will cost to carry.
     *
     * `information_schema.TABLES` rather than `SHOW TABLES`, because the sizes
     * and the row estimates come from the same query — and the job needs them
     * before it starts to have a denominator that means anything. TABLE_ROWS is
     * an estimate on InnoDB and is used ONLY for progress; every exact count
     * this migration relies on is a real COUNT(*) taken at verification time.
     *
     * VIEWS ARE EXCLUDED, and it is not an oversight. A view is a stored query
     * over other tables; recreating it needs its definition and its dependency
     * order, and restoring one as a TABLE full of rows produces a thing that
     * looks right and stops updating. They are reported as skipped instead.
     *
     * A FAILED QUERY IS NOT AN EMPTY DATABASE, and this used to say it was.
     * `get_results` answers null when the query errors — a dropped connection,
     * a lock wait on `information_schema` under load — and that null became
     * `[]`, which the manifest sent as "no tables", which the destination read
     * as "this source is SQLite" and handed a MySQL site to the entity-level
     * engine, which leaves users, comments and plugin tables behind. So:
     *
     *   1. `information_schema` is asked twice.
     *   2. Then `SHOW FULL TABLES`, which lists every table without sizes —
     *      enough to migrate by, and the sizes only drive the progress bar.
     *   3. Only if both fail is the answer empty, and then it SAYS it failed:
     *      `ok` false, `error` the database's reason.
     *
     * `engine` is the database this install runs on, reported so a
     * destination never has to infer SQLite from an empty list again. On the
     * SQLite drop-in nothing is queried at all — the list is empty ON PURPOSE
     * there, with `ok` true, because the clone cannot read that stack and the
     * entity-level engine is the right one.
     *
     * @return array{
     *   tables:array<int,array{name:string,rows:int,bytes:int,engine:string,collation:string}>,
     *   foreign:array<int,string>, views:array<int,string>,
     *   prefix:string, base_prefix:string, total_bytes:int, total_rows:int,
     *   ok:bool, engine:string, listed_by:string, error:string
     * }
     */
    public static function tables(): array {
        global $wpdb;

        $engine = Guard::isSqliteDropIn() ? 'sqlite' : 'mysql';
        $error  = '';
        $by     = 'information_schema';
        $rows   = null;

        if ($engine === 'sqlite') {
            $rows = [];
            $by   = 'none';
        }

        for ($try = 0; $rows === null && $try < 2; $try++) {
            if ($try > 0) {
                usleep(250000);
            }
            $schema = $wpdb->get_var('SELECT DATABASE()');
            $found  = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, ENGINE, TABLE_COLLATION
                       FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA = %s
                      ORDER BY TABLE_NAME ASC',
                    $schema
                ),
                ARRAY_A
            );
            /* An EMPTY answer from a schema WordPress is running out of is a
               failure too — its own options table is in there. */
            if (is_array($found) && $found !== []) {
                $rows = $found;
            } else {
                $error = (string) $wpdb->last_error;
            }
        }

        if ($rows === null) {
            $listed = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
            if (is_array($listed) && $listed !== []) {
                $rows = self::rowsFromShowTables($listed);
                $by   = 'show_tables';
            } else {
                $error = (string) $wpdb->last_error ?: ($error ?: 'the database did not list its tables');
            }
        }

        $ok = $rows !== null;
        if (!$ok) {
            $rows = [];
            $by   = 'none';
        }

        $names = [];
        foreach ($rows as $row) {
            $names[] = (string) $row['TABLE_NAME'];
        }

        $foreignPrefixes = self::foreignInstallPrefixes($names);

        $tables  = [];
        $foreign = [];
        $views   = [];
        $bytes   = 0;
        $count   = 0;

        foreach ($rows as $row) {
            $name = (string) $row['TABLE_NAME'];

            if (strtoupper((string) $row['TABLE_TYPE']) !== 'BASE TABLE') {
                $views[] = $name;
                continue;
            }
            /* THIS MIGRATION'S OWN SCRATCH, which is not part of any site, and
               checked before anything else classifies it.

               A copy in progress builds every table under a shadow name beside
               the live one (see DbWriter), and a run that was abandoned leaves
               them behind. Counted, they would be a source exporting half a
               second site to a destination that then has to make room for it —
               and on the destination side they would read to Guard as content
               worth confirming the replacement of.

               First, rather than after the foreign-install test, because a
               shadow set contains a `…wposmig_options` and a `…wposmig_users`,
               which is the exact shape that test looks for. It happens to
               resolve correctly today — the name still starts with this
               install's own base prefix, so it reads as a sub-site rather than
               a stranger — but that is a coincidence of two rules meeting, and
               this does not want to depend on it. */
            if (DbWriter::isScratchName($name)) {
                continue;
            }

            if (self::belongsToForeignInstall($name, $foreignPrefixes)) {
                $foreign[] = $name;
                continue;
            }

            $size = (int) $row['DATA_LENGTH'] + (int) $row['INDEX_LENGTH'];
            $est  = max(0, (int) $row['TABLE_ROWS']);

            $tables[] = [
                'name'      => $name,
                'rows'      => $est,
                'bytes'     => $size,
                'engine'    => (string) $row['ENGINE'],
                'collation' => (string) $row['TABLE_COLLATION'],
            ];
            $bytes += $size;
            $count += $est;
        }

        return [
            'tables'      => $tables,
            'foreign'     => $foreign,
            'views'       => $views,
            'prefix'      => $wpdb->prefix,
            'base_prefix' => $wpdb->base_prefix,
            'total_bytes' => $bytes,
            'total_rows'  => $count,
            'ok'          => $ok,
            'engine'      => $engine,
            'listed_by'   => $by,
            'error'       => $ok ? '' : $error,
        ];
    }

    /**
     * `SHOW FULL TABLES` rows in the shape the `information_schema` query
     * answers with, sizes unknown.
     *
     * @param  array<int,array<int,string>> $listed [name, type] pairs.
     * @return array<int,array<string,mixed>>
     */
    public static function rowsFromShowTables(array $listed): array {
        $rows = [];
        foreach ($listed as $pair) {
            $pair = array_values((array) $pair);
            $name = (string) ($pair[0] ?? '');
            if ($name === '') {
                continue;
            }
            $rows[] = [
                'TABLE_NAME'      => $name,
                'TABLE_TYPE'      => (string) ($pair[1] ?? 'BASE TABLE'),
                'TABLE_ROWS'      => 0,
                'DATA_LENGTH'     => 0,
                'INDEX_LENGTH'    => 0,
                'ENGINE'          => '',
                'TABLE_COLLATION' => '',
            ];
        }
        usort($rows, static function ($a, $b) {
            return strcmp($a['TABLE_NAME'], $b['TABLE_NAME']);
        });
        return $rows;
    }

    /**
     * Prefixes in this schema that belong to a DIFFERENT WordPress install.
     *
     * A prefix owns a WordPress when both `<prefix>options` and `<prefix>users`
     * exist under it — that pair is what a WordPress cannot run without and
     * what no ordinary plugin table set produces by accident. Ours is excluded
     * from the answer by name, and so is every prefix that is merely a longer
     * form of ours: on multisite `wp_2_posts` is OUR install's table, not a
     * stranger's, and `wp_2_` never owns an options/users pair anyway.
     *
     * @param  array<int,string> $names every table in the schema.
     * @return array<int,string> prefixes to leave alone, longest first.
     */
    private static function foreignInstallPrefixes(array $names): array {
        global $wpdb;

        $lookup = array_flip($names);
        $mine   = (string) $wpdb->base_prefix;

        $prefixes = [];
        foreach ($names as $name) {
            if (substr($name, -7) !== 'options') {
                continue;
            }
            /* The prefix is whatever precedes `options`. Both spellings are in
               the wild: `wp_options`, and rarely `wpoptions`. */
            $prefix = substr($name, 0, strlen($name) - strlen('options'));
            if ($prefix === '' || $prefix === $mine) {
                continue;
            }
            /* A longer form of our own prefix is a sub-site of THIS install. */
            if ($mine !== '' && strpos($prefix, $mine) === 0) {
                continue;
            }
            if (!isset($lookup[$prefix . 'users'])) {
                continue;
            }
            $prefixes[] = $prefix;
        }

        /* Longest first, so `wpblog2_` is tested before `wp` and a table is
           attributed to the most specific install that claims it. */
        usort($prefixes, static function ($a, $b) {
            return strlen($b) - strlen($a);
        });

        return array_values(array_unique($prefixes));
    }

    /** True when this table is another WordPress installation's. */
    private static function belongsToForeignInstall(string $name, array $foreignPrefixes): bool {
        global $wpdb;

        /* Ours wins outright. A table that starts with our base prefix is this
           site's however much it also looks like somebody else's. */
        if ($wpdb->base_prefix !== '' && strpos($name, (string) $wpdb->base_prefix) === 0) {
            return false;
        }
        foreach ($foreignPrefixes as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /* ---------------------------------------------------------- filesystem */

    /**
     * Files that are not site data, whatever wrote them.
     *
     * Every entry is a property of the FILE — it is scratch, it is a lock, it
     * is a socket, it is this migration's own workspace, it is a version
     * control database, it is another backup plugin's archive of the very site
     * being copied. None of it is "plugin X is not supported": a directory this
     * code has never heard of is site data and travels.
     *
     * `cache` is deliberately NOT excluded wholesale. A cache directory is
     * regenerable, but it is also where several plugins keep generated CSS the
     * site renders without (Elementor's per-page CSS, an optimiser's combined
     * assets) — and a site that arrives without them looks broken until
     * something happens to rebuild them. Carrying a few megabytes of
     * regenerable files is the cheaper mistake. What IS excluded is the subset
     * that is per-machine by construction: object-cache drop-in state and
     * opcache artefacts.
     *
     * THE CACHE DROP-INS THEMSELVES ARE EXCLUDED, and they are the one kind of
     * file here that breaks the destination rather than merely arriving stale.
     * `object-cache.php` and `advanced-cache.php` are written by a caching
     * plugin against THIS machine: LiteSpeed's names the absolute path of its
     * own plugin directory, W3TC's and WP Rocket's name theirs, and a Redis
     * drop-in expects a socket that exists only on the host it was set up on.
     * Copied verbatim, LiteSpeed's printed "Can NOT find LSCWP path for object
     * cache initialization in /home/<the source's account>/.../object-cache.php"
     * on every request of the migrated site — the source's own home directory,
     * quoted on a server that has never had one. Neither drop-in is needed to
     * boot WordPress, and the plugin that owns one rewrites it when it runs.
     *
     * `db.php` is excluded for a larger version of the same reason: it IS the
     * database layer. A WPOS trial sandbox runs the SQLite integration drop-in,
     * and landing that on a MySQL destination points the site at a database
     * file that is not there.
     *
     * Excluding them is only half of it — a drop-in ALREADY on the destination
     * names a plugin directory the migration is about to replace. See
     * FileReceiver::clearStaleDropins for the other half.
     *
     * @return array{names:array<int,string>, suffixes:array<int,string>, relatives:array<int,string>}
     */
    public static function fileDenylist(): array {
        return [
            /* Basename matches, at any depth. */
            'names' => [
                '.DS_Store', 'Thumbs.db', 'desktop.ini',
                '.git', '.svn', '.hg', '.gitignore', '.gitattributes',
                'node_modules', '.idea', '.vscode',
                'error_log', 'php_errorlog', 'debug.log',
                '.htpasswd',
            ],
            /* Extension / suffix matches. Scratch, locks and sockets: a file
               that is meaningless the moment the process holding it ends. */
            'suffixes' => [
                '.lock', '.sock', '.pid', '.tmp', '.temp', '.swp', '.swo',
                '.log', '.bak', '.orig', '.rej',
                '.sql', '.sql.gz', '.zip.part', '.crdownload',
            ],
            /* Paths relative to wp-content. Machine state, our own scratch, and
               other backup plugins' archives — which are copies of this same
               site and would double or triple what crosses. */
            'relatives' => [
                self::WORK_DIR,
                'wpos-transfer',
                // Pre-rename names of the same two folders (a site that has not moved them).
                \WPOS\Core\UploadDirs::legacyName(self::WORK_DIR),
                \WPOS\Core\UploadDirs::legacyName('wpos-transfer'),
                'upgrade',
                'upgrade-temp-backup',
                'uploads/' . self::WORK_DIR,
                'uploads/' . \WPOS\Core\UploadDirs::legacyName(self::WORK_DIR),
                'cache/object-cache',
                'cache/opcache',
                /* The drop-ins — see the note above. Top-level files, matched
                   by the `$relative === $prefix` arm of pathIsCarried. */
                'object-cache.php',
                'advanced-cache.php',
                'db.php',
                /* Twig compiled from THIS install's widget templates, keyed on
                   ids the migration reassigns. Finalise clears the destination's
                   copy — but the file stage runs after it, so without this the
                   source's compiled classes land on top of the cleared
                   directory and the clearing is undone by the copy. Per-install
                   by construction, exactly like the two caches above. */
                'cache/ewb-twig',
                /* Elementor's compiled stylesheets. Generated, per install, and
                   written with the SOURCE's URLs baked in — and the finalise
                   stage deletes the destination's copy so every page recompiles
                   against this site. Copied, they were deleted by that very
                   step moments after arriving, and verification then counted
                   them as files the migration had lost. */
                'uploads/elementor/css',
                'wflogs',
                'ai1wm-backups',
                'updraft',
                'backup',
                'backups',
                'backupwordpress',
                'w3tc-config',
            ],
        ];
    }

    /**
     * Should this path cross?
     *
     * @param string $relative path relative to wp-content, forward slashes.
     */
    public static function pathIsCarried(string $relative): bool {
        $relative = trim(str_replace('\\', '/', $relative), '/');
        if ($relative === '') {
            return false;
        }

        $deny = self::fileDenylist();

        /* THIS PLUGIN'S OWN DIRECTORY never crosses, in either direction. It is
           the code running the migration: the source's copy landing on top of
           it swaps the runner for another version part way through a job
           (older code finishing a job newer code started), and when the two
           installs name the folder differently the sweep would delete the
           running plugin as "not on the source" and strand the job with no
           code left to finish it. Each side keeps the copy it has — the one
           doing the work is by definition present and current. */
        $own = self::ownPluginRelative();
        if ($own !== '' && ($relative === $own || strpos($relative, $own . '/') === 0)) {
            return false;
        }

        foreach ($deny['relatives'] as $prefix) {
            if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) {
                return false;
            }
        }

        $segments = explode('/', $relative);
        foreach ($segments as $segment) {
            if (in_array($segment, $deny['names'], true)) {
                return false;
            }
        }

        $base = (string) end($segments);
        foreach ($deny['suffixes'] as $suffix) {
            if (strlen($base) > strlen($suffix) && substr($base, -strlen($suffix)) === $suffix) {
                return false;
            }
        }

        /** Filter one path's inclusion in a full-site migration. */
        return (bool) apply_filters('wpos_migration_path_carried', true, $relative);
    }

    /**
     * The top-level wp-content entries THIS install writes during a clone, or
     * null for "every entry pathIsCarried allows".
     *
     * The full build carries everything (null). The WordPress.org edition does
     * not copy code (feature `clone_code_files`, decision D5): it writes only
     * `uploads` and `fonts` (the font library's default directory), never
     * plugins, themes, mu-plugins or the drop-ins at the top of wp-content.
     *
     * Destination-side only. The SOURCE still lists everything it has, so a
     * full destination can clone a free source whole; each destination decides
     * what it accepts (see FileReceiver and CloneJob::stageFiles).
     *
     * @return array<int,string>|null
     */
    public static function carriedRoots(): ?array {
        $roots = Edition::allows('clone_code_files') ? null : ['uploads', 'fonts'];

        /**
         * Filter which top-level wp-content entries a clone writes here.
         * Null means every entry; an array limits the clone to those entries.
         */
        $roots = apply_filters('wpos_clone_carried_roots', $roots);

        return is_array($roots) ? array_values(array_map('strval', $roots)) : null;
    }

    /** Is this path inside a root this install writes? Always true in the full build. */
    public static function rootIsCarried(string $relative): bool {
        $roots = self::carriedRoots();
        if ($roots === null) {
            return true;
        }
        $relative = trim(str_replace('\\', '/', $relative), '/');
        $root     = (string) strtok($relative, '/');
        return $root !== '' && in_array($root, $roots, true);
    }

    /** pathIsCarried, narrowed to what this install writes. For the receiving side. */
    public static function pathIsReceived(string $relative): bool {
        if (!self::rootIsCarried($relative) || !self::pathIsCarried($relative)) {
            return false;
        }
        // An install that does not carry code receives media and fonts only:
        // nothing a web server would execute or take configuration from.
        return self::carriesCode() || !self::isExecutableName($relative);
    }

    /**
     * File names a web server may run or read as configuration: PHP in all its
     * extensions, CGI/server-side scripts, and per-directory config files.
     * Checked on every dot-separated part, so `shell.php.jpg` (run as PHP by
     * some Apache setups) is refused too. Pure.
     */
    public static function isExecutableName(string $relative): bool {
        $base = strtolower((string) basename(str_replace('\\', '/', $relative)));
        if ($base === '' || in_array($base, ['.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config'], true)) {
            return true;
        }
        $parts = explode('.', $base);
        array_shift($parts);
        $blocked = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
                    'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp', 'shtml', 'htaccess'];
        return (bool) array_intersect($parts, $blocked);
    }

    /** Does this install copy plugin/theme code during a clone? */
    public static function carriesCode(): bool {
        return self::carriedRoots() === null;
    }

    /**
     * This plugin's directory relative to wp-content, or '' when it does not
     * live under wp-content (or is not loaded, as in unit tests).
     */
    public static function ownPluginRelative(): string {
        if (!defined('WPOS_PATH') || !defined('WP_CONTENT_DIR')) {
            return '';
        }
        return self::relativeTo(self::contentDir(), (string) WPOS_PATH);
    }

    /** `$path` relative to `$base`, or '' when it is not inside it. Pure. */
    public static function relativeTo(string $base, string $path): string {
        $base = rtrim(str_replace('\\', '/', $base), '/');
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if ($base === '' || strpos($path, $base . '/') !== 0) {
            return '';
        }
        return substr($path, strlen($base) + 1);
    }

    /** Where wp-content is, normalised to forward slashes and no trailing one. */
    public static function contentDir(): string {
        return rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
    }

    /**
     * The entries directly under wp-content that exist.
     *
     * Used for the job's opening estimate and for the summary the user reads,
     * never to decide what crosses — the walk in FileScanner decides that, and
     * it starts at wp-content itself rather than at any of these.
     *
     * @return array<int,array{name:string,dir:bool,bytes:int}>
     */
    public static function contentRoots(): array {
        $base = self::contentDir();
        $out  = [];

        $handle = @opendir($base);
        if (!$handle) {
            return $out;
        }
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!self::pathIsCarried($entry)) {
                continue;
            }
            $path = $base . '/' . $entry;
            $out[] = [
                'name'  => $entry,
                'dir'   => is_dir($path),
                'bytes' => is_dir($path) ? 0 : (int) @filesize($path),
            ];
        }
        closedir($handle);

        usort($out, static function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $out;
    }
}
