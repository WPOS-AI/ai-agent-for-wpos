<?php
namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The migration itself: a state machine that can be killed at any point and
 * picked up where it stopped.
 *
 * THE JOB RECORD IS ON DISK, NOT IN THE DATABASE, and that is not a preference.
 * This job DROPS `wp_options` and replaces it with the source's. A job stored
 * there would be destroyed by its own second stage — and what came back in its
 * place would be the SOURCE's idea of what was happening, which is nothing. So
 * the record is a file under uploads, in the one directory the file stage is
 * told never to touch.
 *
 * THE SAME PROBLEM APPLIES TO EVERYTHING ELSE THIS CODE NEEDS. The backend URL,
 * the migration key, the lock, WP-Cron's schedule: all of them normally live in
 * options, and all of them evaporate the moment the options table is swapped.
 * Each one is therefore either held in the job file or re-established
 * immediately after the swap by `db_reclaim` — a stage that exists solely
 * because the instant `wp_options` becomes the source's, THIS PLUGIN IS NO
 * LONGER IN `active_plugins`, and the next request to this site would not load
 * the code that is running the migration. A run that got that far and stopped
 * would be unrecoverable through the product: no job, no status, no runner.
 *
 * STAGES, AND WHY THEY ARE IN THIS ORDER.
 *
 *   preparing     measure the destination, capture its identity, ask the source
 *                 what it is. Nothing destructive has happened yet, and this is
 *                 the last point at which the run can be refused.
 *   db_schema     create every table from the source's own DDL.
 *   db_data       fill them, one chunk at a time, cursor saved after each.
 *   db_swap       put the copied tables live in one RENAME — with the source's
 *                 code switched OFF in them first (see below).
 *   db_reclaim    put this install back in `active_plugins` and give it its own
 *                 credentials back — see above. Runs before anything else can
 *                 need another request.
 *   files         wp-content, manifest-paged, resumed by comparing sizes on
 *                 disk rather than by trusting a ledger.
 *   files_sweep   delete what is here that the source does not have. LAST of
 *                 the file work, so an interrupted run never leaves a site
 *                 stripped of plugins it has not yet been given replacements
 *                 for. And then, only once every file is here and audited,
 *                 the source's plugins and theme are switched back ON.
 *
 * THE SOURCE'S CODE IS NOT LIVE UNTIL ITS FILES ARE. The database lands before
 * the files do, and the database is what says which plugins and which theme
 * run. Swapped in as it came, `active_plugins` named Elementor and a header/
 * footer plugin whose files were still arriving one batch at a time — so every
 * request in the file stage, the runner's own included, loaded half a plugin.
 * At best that is a fatal on the next include; at worst WordPress's own
 * `validate_active_plugins()` / `validate_current_theme()` notices the missing
 * main file and deactivates it FOR GOOD, and the site comes up with no header
 * and no footer and nothing saying why. So `db_swap` records the source's
 * `active_plugins`, theme and widget layout from the shadow tables — before
 * anything can execute them — and puts neutral values in their place: this
 * plugin alone, and a theme that does not exist, so no half-copied
 * `functions.php` is ever included. The recorded values go back in one step
 * after the file audit. See activateSourceCode().
 *
 * Why not copy the files first instead? They are written straight into the
 * LIVE wp-content, so doing that before the swap would overwrite the
 * destination's own active plugins with the source's, file by file, while the
 * destination's database still has them running — the same half-loaded
 * plugins, on the other side of the swap, plus a sweep deleting plugins the
 * live site still has switched on.
 *   url_rewrite   the source's address becomes this one, serialization-safe,
 *                 over every text column of every table.
 *   finalising    roles, prefix-bound keys, the operator's way back in.
 *   verification  prove it, or fail. `done` is a conclusion, not a line number.
 *
 * ONE RUNNER. A second migration starting while the first is halfway through
 * would drop the tables the first has already filled. The lock is a kernel
 * `flock()` held for the whole of a runner's request (see RunLock) — released
 * by the operating system when the process ends, however it ends — and a
 * duplicate request ATTACHES to the running job and is answered with its
 * status, rather than being refused or, worse, started.
 *
 * @package WPOS
 */

use WPOS\Chat\Security;
use WPOS\Chat\Settings;

if (!defined('ABSPATH')) {
    exit;
}

class CloneJob {

    const CRON_HOOK = 'wpos_migration_run_job';

    /** How long one request spends working before handing on to the next.
     *  Deliberately under the shortest proxy timeout worth designing for, so a
     *  runner that IS being watched by a browser returns before anything in
     *  front of PHP gives up on it. */
    const TICK_SECONDS = 110;

    /** A job record silent for this long is treated as abandoned — and, on a
     *  filesystem without `flock()`, so is its lock. Generous, because the
     *  quietest legitimate moment in a migration is one step, and one step can
     *  be Relay::ATTEMPTS downloads of Relay::TIMEOUT seconds each (540 s)
     *  before its heartbeat is even consulted. It was 600: sixty seconds of
     *  margin over that, which a slow unpack after a slow download used up,
     *  and a runner that was alive and working had its lock broken under it.
     *  Kept well above the worst case by a unit test rather than by hope. On
     *  an ordinary host the kernel lock makes this number irrelevant to the
     *  runner — a live one is never judged stale — and it only governs how
     *  long a dead job blocks a new one. */
    const STALE_SECONDS = 900;

    /** Failed steps IN A ROW before the run stops. Any step that makes progress
     *  resets the count: what this guards against is a source that has gone
     *  away, not a large site that has had forty unrelated blips over three
     *  hours. */
    const MAX_CONSECUTIVE_FAILURES = 12;

    /** And a ceiling on the whole run regardless, as the backstop for a source
     *  that alternates one success with one failure for ever. */
    const MAX_TOTAL_FAILURES = 400;

    /** Steps in a row spent waiting out the backend's rate limit before that
     *  is counted as a failure. Each one has already waited for as long as
     *  Relay::RATE_LIMIT_BUDGET allows. */
    const MAX_THROTTLED_STEPS = 24;

    /** How many error lines the job record keeps. `error_total` counts them
     *  all; the record only needs the recent ones to say what went wrong. */
    const KEEP_ERRORS = 60;

    /** Failed fetches of one file before it stops being asked for. */
    const FILE_MISSES = 3;

    /** Attempts at one chunk of the URL rewrite before the stage fails. */
    const REWRITE_ATTEMPTS = 3;

    /** Attempts at re-keying the source's PHP snippets before the run is
     *  failed for it. */
    const REKEY_ATTEMPTS = 3;

    /** The theme the site is pointed at while the source's files are still
     *  arriving: one that cannot exist, so WordPress includes no theme code at
     *  all rather than half of the real one. See the class note. */
    const NO_THEME = 'wpos-migration-in-progress';

    /** The options that decide what CODE runs, held back from the swap until
     *  the files they name are on disk. `sidebars_widgets` and `theme_switched`
     *  are not code, but a theme switch WordPress makes on its own while the
     *  theme is missing rewrites the first and sets the second, and both have
     *  to come back as the source had them. */
    const CODE_OPTIONS = ['active_plugins', 'template', 'stylesheet', 'current_theme', 'sidebars_widgets', 'theme_switched'];

    /** How long a finished job stays readable. */
    const KEEP_SECONDS = 604800; // 7 days

    /** Stages, in order. The index of the current one is what the progress
     *  weighting below is computed from. */
    const STAGES = [
        'queued', 'preparing', 'db_schema', 'db_data', 'db_swap', 'db_reclaim',
        'files', 'files_sweep', 'url_rewrite', 'finalising', 'verification', 'done',
    ];

    /** What share of the bar each stage owns, from measuring real runs: the
     *  files are most of the wall clock, the database is most of the rest, and
     *  everything after them is seconds. A bar that gave each stage an equal
     *  slice would spend 80% of its travel on the fast half and then sit still. */
    const WEIGHTS = [
        'preparing'    => 2,
        'db_schema'    => 3,
        'db_data'      => 30,
        'db_swap'      => 1,
        'db_reclaim'   => 1,
        'files'        => 48,
        'files_sweep'  => 2,
        'url_rewrite'  => 9,
        'finalising'   => 2,
        'verification' => 3,
    ];

    /* --------------------------------------------------------------- state */

    /** The directory that survives the database being replaced. */
    private static function dir(): string {
        return Discovery::workDir();
    }

    /**
     * The job record.
     *
     * NOT A FIXED NAME, because of what is inside it: the pasted migration key,
     * which reads the source's whole database through the relay, and the run
     * token, which satisfies `/migrate/run` and `/migrate/status` without a
     * login. This file lives under `uploads` and it is kept for a week after
     * the run ends, so a fixed name is a fixed public URL on any host that does
     * not read `.htaccess`. See Discovery::secretName.
     */
    private static function jobPath(): string {
        return self::dir() . '/' . Discovery::secretName('job', 'json');
    }

    private static function lockPath(): string {
        return self::dir() . '/job.lock';
    }

    /** Read the job, or null. */
    public static function read(): ?array {
        $path = self::jobPath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $job = json_decode($raw, true);
        return is_array($job) && !empty($job['id']) ? $job : null;
    }

    /**
     * Whether this is the run token of the job on disk.
     *
     * The token satisfies `/migrate/run`, which DOES the migration; letting it
     * also satisfy a read of the progress is not a widening of what it can do.
     * It is the only credential that survives the swap, because a login cookie
     * does not: see Finalise::restoreSessions.
     */
    public static function tokenMatches(string $token): bool {
        if ($token === '') {
            return false;
        }
        $job = self::read();
        return $job !== null && hash_equals((string) ($job['token'] ?? ''), $token);
    }

    /**
     * Whether a migration is happening on this install right now.
     *
     * Read from the job FILE, not from an option: between `db_swap` and
     * `db_reclaim` the options table belongs to the site being copied, and this
     * is asked on every heartbeat — including the ones landing inside that
     * window, which are exactly the ones that matter.
     */
    public static function inFlight(): bool {
        $job = self::read();
        if ($job === null || !in_array((string) $job['state'], ['queued', 'running'], true)) {
            return false;
        }
        /* A job nothing has touched for an hour is not in flight, it is
           abandoned — and a stale record must not go on speaking for it. */
        return (time() - (int) $job['updated']) < HOUR_IN_SECONDS;
    }

    /**
     * Write the job.
     *
     * Temp file then rename, because `rename` is atomic on every filesystem
     * this runs on and a plain write is not: a status poll landing in the middle
     * of a direct write reads half a JSON document and concludes there is no
     * job — which the screen shows as the migration having vanished.
     */
    public static function write(array $job): void {
        $job['updated'] = time();

        $path = self::jobPath();
        $temp = $path . '.' . getmypid() . '.tmp';

        if (@file_put_contents($temp, wp_json_encode($job), LOCK_EX) === false) {
            return;
        }
        if (!@rename($temp, $path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic rename of a temp file over the target; WP_Filesystem::move() is not atomic
            wp_delete_file($temp);
        }
    }

    /* --------------------------------------------------------------- queue */

    /**
     * Put a migration in the queue and start it.
     *
     * @param array $opts {
     *   @type string $mode      migrate|copy|move|reconnect — the LICENCE mode,
     *                           recorded so the summary can say what happened.
     *                           It does not decide what content crosses; a full
     *                           migration carries the whole site in every mode
     *                           that carries anything at all.
     *   @type bool   $confirm   the user accepted replacing an occupied site.
     *   @type int    $operator  the user id running this, restored afterwards.
     * }
     * @return array{ok:bool, job:?array, reason:string, message:string, inspect:array}
     */
    public static function queue(string $migrationKey, array $opts = []): array {
        if ($migrationKey === '') {
            return ['ok' => false, 'job' => null, 'reason' => 'no_key', 'message' => __('No migration key was given.', 'ai-agent-for-wpos'), 'inspect' => []];
        }

        /* A run already going is not restarted — it is JOINED. Two clones over
           one destination is the single most destructive thing here: the second
           drops the tables the first has already filled, and neither finishes.
           A user who pastes twice, or a browser that retries, gets the status of
           the run in progress. */
        $existing = self::read();
        /* A record that has gone quiet is not proof the runner has gone: one
           long download can outlast it. The lock is asked as well — a runner
           the kernel says is alive is joined, never replaced. */
        if ($existing !== null && in_array($existing['state'], ['queued', 'running'], true)
            && (!self::isStale($existing) || RunLock::isHeld(self::lockPath(), self::STALE_SECONDS))) {
            return ['ok' => true, 'job' => self::publicView($existing), 'reason' => 'already_running', 'message' => '', 'inspect' => []];
        }

        $guard = Guard::allow(!empty($opts['confirm']));
        if (!$guard['ok']) {
            return ['ok' => false, 'job' => null, 'reason' => $guard['reason'], 'message' => $guard['message'], 'inspect' => $guard['inspect']];
        }

        /* A build that copies plugin and theme files does not start on a site
           that forbids WordPress to change code (DISALLOW_FILE_MODS, or a
           `file_mod_allowed` filter refusing 'wpos_clone'). Refused here,
           before a single table is dropped, rather than half way through. */
        if (Discovery::carriesCode() && function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('wpos_clone')) {
            return [
                'ok'      => false,
                'job'     => null,
                'reason'  => 'file_mods_disallowed',
                'message' => __('This site does not allow WordPress to install or change plugin and theme files (DISALLOW_FILE_MODS or a file_mod_allowed filter), and a full clone has to copy them. Allow file changes and run the migration again.', 'ai-agent-for-wpos'),
                'inspect' => $guard['inspect'],
            ];
        }

        $job = [
            'id'       => wp_generate_password(20, false, false),
            'token'    => wp_generate_password(48, false, false),
            'state'    => 'queued',
            'stage'    => 'queued',
            'mode'     => (string) ($opts['mode'] ?? 'migrate'),
            'key'      => $migrationKey,
            /* Held here because `Settings::getApiUrl()` reads an option, and the
               options table stops being ours in stage three. */
            'api_url'  => rtrim(Settings::getApiUrl(), '/'),
            /* And this install's own address, for exactly the same window:
               `home` and `siteurl` are options too, so from the moment
               `db_data` writes the source's options table until
               `stageDbReclaim` puts them back, `home_url()` answers with the
               SOURCE's address. The relay sends this on every call and the
               backend binds a migration key to the first destination that uses
               it, so an address that changes mid-run reads as a second
               destination and every remaining call is refused. Captured before
               anything is dropped. See Relay::withDestination. */
            'dest_url' => rtrim((string) home_url(), '/'),
            /* And the address of the runner itself, third of the same family.
               `rest_url()` is built from `home_url()`, so once the options are
               the source's, the loopback that hands one tick on to the next
               posts to the SOURCE — see dispatch(). */
            'run_url'  => rest_url(\WPOS\Core\LegacyProtocol::NS_V1 . '/migrate/run'),
            'operator' => (int) ($opts['operator'] ?? get_current_user_id()),
            'created'  => time(),
            'started'  => 0,
            'updated'  => time(),
            'finished' => 0,
            'attempts' => 0,
            'source'   => [],
            /* A description of the source read BEFORE the licence moved, for
               the one mode where reading it afterwards would resolve the key to
               this install and clone the destination onto itself. Null for
               every other mode, where `preparing` reads it for itself. See
               Migration\Bridge. */
            'manifest' => isset($opts['manifest']) && is_array($opts['manifest']) ? $opts['manifest'] : null,
            'progress' => self::blankProgress(),
            'result'   => [],
            'errors'   => [],
            'warnings' => [],
            /* Failed steps in a row, and failures ever — see tooManyFailures. */
            'fail_streak'     => 0,
            'throttle_streak' => 0,
            'error_total'     => 0,
            /* Files the source listed and then no longer had by the time they
               were asked for. Dropped from what is expected, and named here so
               the verifier does not count them as lost — see stageFiles. */
            'vanished_files'  => [],
            'destination_before' => $guard['inspect'],
        ];

        self::write($job);
        self::dispatch($job);

        return ['ok' => true, 'job' => self::publicView($job), 'reason' => '', 'message' => '', 'inspect' => $guard['inspect']];
    }

    private static function blankProgress(): array {
        return [
            'db'      => ['index' => 0, 'cursor' => null, 'offset' => 0, 'rows' => 0, 'tables_done' => 0, 'big' => [], 'big_done' => 0, 'big_bytes' => 0, 'table_rows' => 0, 'check_keyless' => true],
            'files'   => ['manifest_offset' => 0, 'files_done' => 0, 'bytes_done' => 0, 'pending' => [], 'expected' => [], 'roots' => [], 'manifest_done' => false, 'manifest_rebuilds' => 0],
            'rewrite' => ['index' => 0, 'cursor' => null, 'changed' => 0, 'examined' => 0, 'attempts' => 0],
            'sweep'   => ['done' => false, 'removed' => 0],
        ];
    }

    /* ------------------------------------------------------------ dispatch */

    /**
     * Start the worker, three ways, because exactly one of them is unavailable
     * on any given host and there is no way to know which in advance.
     *
     *   1. a non-blocking loopback POST — instant, and what happens on a normal
     *      install.
     *   2. WP-Cron — covers hosts that firewall loopback requests to themselves.
     *      Unavailable once `wp_options` has been replaced, which is precisely
     *      why it is not the only path.
     *   3. the browser, which kicks the run endpoint itself if the job is still
     *      queued after half a minute and then IGNORES the response. That
     *      request may well be cut off at 60 seconds; it does not matter,
     *      because the answer is not in it.
     *
     * Whichever arrives first claims the lock; the others find it held and
     * return.
     *
     * THE FIRST ONE HAD THE SAME BUG THE SECOND ONE IS EXCUSED FOR. `rest_url()`
     * is built from `home_url()`, which is a row in the options table — so from
     * the moment `db_data` writes the source's options until `stageDbReclaim`
     * puts them back, this addressed the SOURCE. The loopback POST went to the
     * source site carrying THIS job's run token, where it found no job and did
     * nothing, and the destination's own successor request was never started.
     * Cron is gone in the same window and says so above; the note was only ever
     * half true, because both of the first two starters stop together and the
     * browser was left holding the whole thing up alone.
     *
     * So the URL is captured at queue time, exactly as `api_url` and `dest_url`
     * are, and used here in preference to asking WordPress again. A job record
     * written before this existed falls back to `rest_url()`, which is what it
     * did anyway.
     */
    public static function dispatch(array $job): void {
        $url = !empty($job['run_url'])
            ? (string) $job['run_url']
            : rest_url(\WPOS\Core\LegacyProtocol::NS_V1 . '/migrate/run');

        wp_remote_post($url, [
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => false,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => wp_json_encode(['token' => (string) $job['token']]),
        ]);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
            if (function_exists('spawn_cron')) {
                @spawn_cron();
            }
        }
    }

    /** WP-Cron's entry point. */
    public static function runFromCron(): void {
        $job = self::read();
        if ($job === null) {
            return;
        }
        self::run((string) $job['token'], true);
    }

    /* ----------------------------------------------------------------- run */

    /**
     * Do as much of the migration as fits in one request, then hand on.
     *
     * The loop is what makes this work without depending on cron: rather than
     * one stage per request, a runner keeps going until its budget is spent and
     * only THEN dispatches its successor. On a host where loopback works this
     * is a handful of requests for a whole site.
     *
     * @return array{ran:bool, message:string, state:string}
     */
    public static function run(string $token, bool $trusted = false): array {
        $job = self::read();
        if ($job === null) {
            return ['ran' => false, 'message' => 'no job', 'state' => 'none'];
        }
        if (!$trusted && !hash_equals((string) ($job['token'] ?? ''), $token)) {
            return ['ran' => false, 'message' => 'bad token', 'state' => (string) $job['state']];
        }
        if (!in_array($job['state'], ['queued', 'running'], true)) {
            return ['ran' => false, 'message' => 'already finished', 'state' => (string) $job['state']];
        }
        if (!self::claim()) {
            return ['ran' => false, 'message' => 'already running', 'state' => (string) $job['state']];
        }

        /* READ AGAIN, NOW THAT IT IS OURS. The copy above was read before the
           lock: a runner that finished its tick and let go a moment ago may
           have moved the job on since — past the swap, even — and working
           from the older copy would redo stages that must happen once. */
        $job = self::read();
        if ($job === null || !in_array($job['state'], ['queued', 'running'], true)
            || (!$trusted && !hash_equals((string) ($job['token'] ?? ''), $token))) {
            self::release();
            return ['ran' => false, 'message' => 'already finished', 'state' => $job === null ? 'none' : (string) $job['state']];
        }

        /* Nothing downstream may be cut short by the clock or by a client that
           hung up — the browser kick in particular is EXPECTED to be dropped by
           the proxy while the work carries on here. */
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);

        /* The backend URL from the job, so this keeps working after the options
           table stops being ours. */
        if (!empty($job['api_url'])) {
            Relay::useEndpoint((string) $job['api_url']);
        }
        /* And the address this install answers at, captured at the same moment
           and for the same window — without it every relay call made after
           `db_data` replaces the options table names the SOURCE as this
           migration's destination, and the backend refuses it. */
        if (!empty($job['dest_url'])) {
            Relay::useDestination((string) $job['dest_url']);
        }
        /* INSIDE a step, not only between them. One relay call can run for
           minutes (three long downloads, a rate limit waited out), and a
           runner that only said it was alive between steps looked dead for
           all of it. */
        Relay::onHeartbeat(static function (): void {
            self::heartbeat();
        });

        $job['state']    = 'running';
        $job['started']  = $job['started'] ?: time();
        $job['attempts'] = (int) $job['attempts'] + 1;
        if ($job['stage'] === 'queued') {
            $job['stage'] = 'preparing';
        }
        /* Every request is a possible resume, and a resume is where a keyless
           table can have been written twice. See stageDbData. */
        if (isset($job['progress']['db']) && is_array($job['progress']['db'])) {
            $job['progress']['db']['check_keyless'] = true;
        }
        self::write($job);

        $deadline = microtime(true) + self::TICK_SECONDS;

        try {
            DbWriter::prepareSession();

            while (microtime(true) < $deadline) {
                $job = self::step($job);
                $job = self::settleStep($job);
                self::write($job);
                self::heartbeat();

                if (in_array($job['state'], ['done', 'failed'], true)) {
                    break;
                }
                /* A step that changed what code this site loads asks for a
                   fresh request: this one booted with the old plugin set, and
                   the stages after it should run with the one the site will
                   actually have. See activateSourceCode(). */
                if (!empty($job['yield'])) {
                    unset($job['yield']);
                    self::write($job);
                    break;
                }
            }
        } catch (\Throwable $e) {
            /* A fatal inside somebody else's code is a real possibility here —
               an activation hook, a plugin's own autoloader reacting to a table
               it does not recognise. It must end as a job that FAILED with a
               reason rather than one stuck at "running" for ever. */
            $job['errors'][] = sprintf(
                /* translators: %s: the error PHP reported. */
                __('The migration stopped with an error: %s', 'ai-agent-for-wpos'),
                $e->getMessage()
            );
            self::logSafely('site_clone_failed', ['error' => $e->getMessage(), 'stage' => (string) $job['stage']]);
            $job = self::markFailed($job);
            self::write($job);
        } finally {
            /* IN A FINALLY, because the throw is the case that needed it most.
               It sat after the loop inside the try, so a fatal anywhere in a
               tick — an activation hook, a plugin reacting to a table it does
               not recognise, the very things the catch above exists for — left
               this connection with FOREIGN_KEY_CHECKS off and a loosened
               sql_mode for the whole rest of the request. Everything that runs
               after a failure runs on that connection: the job record, the
               failure log, and on the next request Finalise trying to put the
               install back together. */
            DbWriter::restoreSession();
            Relay::onHeartbeat(null);
        }

        self::release();

        /* Not finished and out of budget: hand on to the next request. */
        if (in_array($job['state'], ['queued', 'running'], true)) {
            self::dispatch($job);
        } else {
            self::finish($job);
        }

        return ['ran' => true, 'message' => '', 'state' => (string) $job['state']];
    }

    /**
     * One unit of work, chosen by what stage the job is in.
     *
     * Every branch is idempotent and every one records where it got to before
     * returning, which together are what make the whole thing resumable: a
     * process killed anywhere re-enters here and asks the same question — what
     * stage, how far in — and the answer is on disk.
     */
    private static function step(array $job): array {
        switch ((string) $job['stage']) {
            case 'preparing':
                return self::stagePreparing($job);
            case 'db_schema':
                return self::stageDbSchema($job);
            case 'db_data':
                return self::stageDbData($job);
            case 'db_swap':
                return self::stageDbSwap($job);
            case 'db_reclaim':
                return self::stageDbReclaim($job);
            case 'files':
                return self::stageFiles($job);
            case 'files_sweep':
                return self::stageFilesSweep($job);
            case 'url_rewrite':
                return self::stageUrlRewrite($job);
            case 'finalising':
                return self::stageFinalising($job);
            case 'verification':
                return self::stageVerification($job);
        }

        $job['state'] = 'failed';
        $job['errors'][] = sprintf('unknown stage "%s"', (string) $job['stage']);
        return $job;
    }

    /* ------------------------------------------------------------ prepared */

    /**
     * Ask the source what it is, and take this install's identity down before
     * anything is dropped.
     */
    private static function stagePreparing(array $job): array {
        /* Checked again here, not only at queue time. A job can be queued by a
           build that did not have this test, or sit in the queue while the site
           is moved onto a stack that cannot receive it — and `preparing` is the
           last stage before `db_schema` starts DROPPING tables. Failing here
           costs a message; failing one stage later costs the destination. */
        $engine = Guard::databaseIsSupported();
        if (!$engine['ok']) {
            return self::fail($job, (string) $engine['message']);
        }

        FileReceiver::cleanWorkspace();

        /* A manifest read before the licence moved is used as it stands: asking
           again now would resolve the key to THIS install and describe the
           destination as its own source. */
        if (is_array($job['manifest'] ?? null) && !empty($job['manifest']['tables'])) {
            $source = (array) $job['manifest'];
            /* Dropped once used — it is the largest thing in the job record
               that every status poll would otherwise have to read past. */
            $job['manifest'] = null;
        } else {
            /* ONE PAGE OF THE SOURCE'S FILE WALK PER STEP. Asked for in one
               request, a large wp-content on a cold disk outlasted the relay's
               sixty seconds, and each retry started the walk again from the
               top — so the first migration off a big site failed here before
               a byte had moved. The source stops after a time budget and hands
               back a cursor; it is kept in the job, so the step loop in run()
               — or the next tick — carries on from it. A source that predates
               paging ignores `paged` and answers with no `next_cursor`, which
               is a complete list, as it always was. */
            $cursor = (string) ($job['progress']['manifest_cursor'] ?? '');
            $params = $cursor === '' ? ['paged' => true] : ['paged' => true, 'cursor' => $cursor];
            $answer = Relay::call((string) $job['key'], 'manifest', $params);
            if (!$answer['ok']) {
                /* The half-built list is gone on the source — swept, or its
                   disk was cleaned. Start the walk again rather than stop. */
                if ($cursor !== '' && self::manifestExpired($answer)) {
                    $job['progress']['manifest_cursor'] = '';
                    $job['errors'][] = sprintf(
                        /* translators: %s: the reason. */
                        __('The source lost its file list part way through building it (%s). It is being built again.', 'ai-agent-for-wpos'),
                        $answer['message']
                    );
                    if (self::tooManyFailures($job)) {
                        return self::fail($job, self::sourceReadError((string) $answer['message']));
                    }
                    return $job;
                }
                return self::fail($job, self::sourceReadError((string) $answer['message']));
            }
            $next = (string) ($answer['data']['next_cursor'] ?? '');
            if ($next !== '') {
                if ($next === $cursor) {
                    return self::fail($job, __('The site being copied stopped making progress while listing its files.', 'ai-agent-for-wpos'));
                }
                $job['progress']['manifest_cursor'] = $next;
                return $job;
            }
            $job['progress']['manifest_cursor'] = '';
            $source = $answer['data'];
        }
        /* A SOURCE THE CLONE CANNOT READ IS NOT A SOURCE THAT FAILED.
           Bridge::queue picks the engine by looking at THIS install's database
           only. A WPOS trial sandbox runs the SQLite drop-in, and its manifest
           answers with no `tables` at all — `information_schema` does not
           exist there — so migrating FROM a sandbox onto a MySQL host queued
           the clone and then stopped here, telling the user the source "did
           not describe itself properly" and may be "an older version", when
           it was the newest build on the most common source in the product.
           The entity engine copies that case fine; it is the one every
           sandbox destination already uses. So this hands the job to it (see
           finish()) rather than failing. Nothing has been dropped yet — this
           check sits before Finalise::capture and before db_schema.

           BUT ONLY FOR A SOURCE THAT REALLY IS SQLITE. "No tables" was the
           whole test, and a MySQL source whose `information_schema` query
           failed ALSO answered with no tables — so a blip on the source sent a
           full MySQL site to the weaker engine, which leaves its users,
           comments and plugin tables behind and reports success. The manifest
           now says which database it runs (`db_engine`); sourceRoute() reads
           it, and only an older source that cannot say keeps the old guess. */
        $route = self::sourceRoute((array) $source);
        self::logSafely('site_clone_engine', [
            'route'  => $route,
            'source' => (string) ($source['db_engine'] ?? 'unstated'),
        ]);
        if ($route === 'handoff') {
            $job['handoff']  = true;
            $job['errors'][] = __('The site being copied cannot be read by the full clone, so the standard transfer is running instead.', 'ai-agent-for-wpos');
            return self::markFailed($job);
        }
        if ($route === 'unreadable') {
            $why = trim((string) ($source['db_error'] ?? ''));
            return self::fail($job, $why !== ''
                ? sprintf(
                    /* translators: %s: the database error the source reported. */
                    __('The site being copied could not list its database tables (%s). Nothing here has been changed. Try the migration again in a minute.', 'ai-agent-for-wpos'),
                    $why
                )
                : __('The site being copied could not list its database tables. Nothing here has been changed. Try the migration again in a minute.', 'ai-agent-for-wpos'));
        }
        if ($route !== 'clone') {
            return self::fail($job, __('The site being copied did not describe itself properly. It may be running an older version of WPOS.', 'ai-agent-for-wpos'));
        }

        /* Ordered largest last. The small tables — options, users, terms —
           land first, so a run interrupted early still leaves a database that
           mostly works, and the two that dominate the clock (`postmeta` and
           whatever a plugin has filled) are the ones being worked on when the
           progress bar is being watched. */
        $tables = (array) $source['tables'];
        usort($tables, static function ($a, $b) {
            return (int) $a['bytes'] <=> (int) $b['bytes'];
        });

        $job['source'] = [
            'site_url'    => rtrim((string) $source['site_url'], '/'),
            'abspath'     => (string) ($source['abspath'] ?? ''),
            'prefix'      => (string) ($source['base_prefix'] ?? ''),
            'tables'      => $tables,
            'foreign'     => (array) ($source['foreign'] ?? []),
            'views'       => (array) ($source['views'] ?? []),
            'manifest_id' => (string) ($source['manifest_id'] ?? ''),
            'files'       => (int) ($source['files'] ?? 0),
            'bytes'       => (int) ($source['bytes'] ?? 0),
            'total_rows'  => (int) ($source['total_rows'] ?? 0),
            'wp_version'  => (string) ($source['wp_version'] ?? ''),
        ];

        if (!empty($source['views'])) {
            $job['warnings'][] = sprintf(
                /* translators: %s: a comma-separated list of database view names. */
                __('The source database has views (%s). Views are not copied — the tables behind them are.', 'ai-agent-for-wpos'),
                implode(', ', array_slice((array) $source['views'], 0, 5))
            );
        }
        if (!empty($source['foreign'])) {
            $job['warnings'][] = sprintf(
                /* translators: %d: number of tables. */
                __('%d tables in the source database belong to a different WordPress installation sharing it, and were left alone.', 'ai-agent-for-wpos'),
                count((array) $source['foreign'])
            );
        }

        /* Whatever an abandoned run left lying about. Scratch tables only —
           `isScratchName` decides, and it can only ever match this migration's
           own shadow and retired names — but a previous copy's half-filled
           tables would otherwise sit on the disk for ever, and on a large site
           that is a second database nobody asked to keep. */
        $cleared = DbWriter::dropScratchTables();
        if ($cleared > 0) {
            $job['result']['scratch_cleared'] = $cleared;
        }

        /* THE LAST MOMENT BEFORE ANYTHING IS DESTROYED — which is now the swap
           stage rather than the next tick. Everything this install is that its
           database does not describe — its address, its credentials, its
           operator's login — is written to a file that the swap cannot reach. */
        Finalise::capture((int) $job['operator']);

        $job['stage'] = 'db_schema';
        return $job;
    }

    /* ----------------------------------------------------------- db_schema */

    private static function stageDbSchema(array $job): array {
        $tables = (array) $job['source']['tables'];
        $index  = (int) $job['progress']['db']['index'];

        if ($index >= count($tables)) {
            $job['progress']['db'] = ['index' => 0, 'cursor' => null, 'offset' => 0, 'rows' => 0, 'tables_done' => 0, 'big' => [], 'big_done' => 0, 'big_bytes' => 0, 'table_rows' => 0, 'check_keyless' => true];
            $job['stage'] = 'db_data';
            return $job;
        }

        $entry  = $tables[$index];
        $name   = (string) $entry['name'];

        $answer = Relay::call((string) $job['key'], 'db.schema', ['table' => $name]);
        if (!$answer['ok'] || empty($answer['data']['ddl'])) {
            $job['errors'][] = sprintf(
                /* translators: 1: table name, 2: the reason. */
                __('The structure of %1$s could not be read from the source (%2$s).', 'ai-agent-for-wpos'),
                $name,
                $answer['message'] ?: 'no structure returned'
            );
            return self::markFailed($job);
        }

        $created = DbWriter::createTable($name, (string) $answer['data']['ddl'], (string) $job['source']['prefix']);
        if (!$created['ok']) {
            $job['errors'][] = sprintf(
                /* translators: 1: table name, 2: the database error. */
                __('%1$s could not be created here (%2$s).', 'ai-agent-for-wpos'),
                $name,
                $created['message']
            );
            return self::markFailed($job);
        }
        if ($created['message'] !== '') {
            $job['warnings'][] = sprintf('%s: %s', $name, $created['message']);
        }

        /* The exact source count, recorded now, is what verification compares
           against at the end — and what the data stage uses as its denominator. */
        /* TWO NAMES, and which one `local` holds is what every later stage
           reads. Until the swap it is the SHADOW — so `db_data` fills the copy
           and not the live site — and `stageDbSwap` rewrites it to `final` the
           moment the copy is in place. `final` is recorded here because the
           swap must not have to re-derive it: a shadow name that had to be
           hashed to fit MySQL's 64 characters cannot be reversed. */
        $job['source']['tables'][$index]['final'] = $created['local'];
        $job['source']['tables'][$index]['local'] = $created['shadow'];
        $job['source']['tables'][$index]['exact'] = (int) ($answer['data']['rows'] ?? $entry['rows']);
        $job['source']['tables'][$index]['keyed'] = !empty($answer['data']['key']);
        $job['source']['tables'][$index]['columns'] = count((array) ($answer['data']['columns'] ?? []));

        $job['progress']['db']['index'] = $index + 1;
        return $job;
    }

    /* ------------------------------------------------------------- db_data */

    private static function stageDbData(array $job): array {
        /* A value too large to have travelled inside its chunk. Its row is
           already here with an empty placeholder in that column; this fills it
           a slice at a time. Done BEFORE the next chunk is asked for, so the
           list never grows faster than it drains and a job interrupted halfway
           through a four-gigabyte blob resumes inside it rather than at the
           top of the table. */
        if (!empty($job['progress']['db']['big'])) {
            return self::stageDbBigValue($job);
        }

        $tables = (array) $job['source']['tables'];
        $index  = (int) $job['progress']['db']['index'];

        if ($index >= count($tables)) {
            $job['stage'] = 'db_swap';
            return $job;
        }

        $entry = $tables[$index];
        $name  = (string) $entry['name'];
        /* The SHADOW table, until the swap stage renames it. `local` holds
           whichever of the two is the current write target — see
           stageDbSchema, which sets it to the shadow, and stageDbSwap, which
           sets it to the final name once the copy is live. */
        $local = (string) ($entry['local'] ?? $name);

        /* A KEYLESS TABLE CANNOT ABSORB A REPLAYED CHUNK. The cursor is saved
           after the rows are written, so a runner that dies between the two
           writes the same chunk again on resume — harmless where REPLACE has a
           key to match on, and a duplicate of every row in that chunk where it
           has not. So, once per request (a resume is always a new request),
           the rows actually in the shadow table are compared with the rows
           this job has recorded writing to it. Equal: carry on. Different:
           something was written that the cursor does not know about, and the
           only safe answer is to empty this one table and copy it again from
           the top — it is a shadow, nothing reads it yet. */
        if (empty($entry['keyed']) && !empty($job['progress']['db']['check_keyless'])) {
            $job['progress']['db']['check_keyless'] = false;
            $recorded = (int) ($job['progress']['db']['table_rows'] ?? 0);
            $actual   = DbWriter::countRows($local);
            if (self::keylessNeedsRestart($recorded, $actual)) {
                $restart = DbWriter::truncate($local);
                if (!$restart['ok']) {
                    return self::fail($job, sprintf(
                        /* translators: 1: table name, 2: the database error. */
                        __('%1$s could not be reset for a clean copy after an interrupted write (%2$s).', 'ai-agent-for-wpos'),
                        $local,
                        $restart['message']
                    ));
                }
                $job['progress']['db']['rows']       = max(0, (int) $job['progress']['db']['rows'] - $recorded);
                $job['progress']['db']['cursor']     = null;
                $job['progress']['db']['offset']     = 0;
                $job['progress']['db']['table_rows'] = 0;
                /* And any large value queued against a row that no longer
                   exists: it will be announced again with its row. */
                $job['progress']['db']['big'] = array_values(array_filter(
                    (array) ($job['progress']['db']['big'] ?? []),
                    static function ($big) use ($local) {
                        return (string) ($big['local'] ?? '') !== $local;
                    }
                ));
                $job['warnings'][] = sprintf(
                    /* translators: %s: table name. */
                    __('%s has no key to de-duplicate on and a write to it was interrupted, so it was copied again from the start.', 'ai-agent-for-wpos'),
                    $name
                );
                return $job;
            }
        }

        $answer = Relay::call((string) $job['key'], 'db.rows', [
            'table'  => $name,
            'after'  => $job['progress']['db']['cursor'],
            'offset' => (int) $job['progress']['db']['offset'],
        ]);

        if (!$answer['ok']) {
            /* A chunk that would not come is a stage that did not advance. The
               cursor is untouched, so the next tick asks for the same chunk
               again — which is the correct behaviour for a transient failure
               and, after enough of them, the thing that makes the job give up
               with a reason rather than silently skipping rows. */
            return self::stepFailed(
                $job,
                $answer,
                sprintf(
                    /* translators: 1: table name, 2: the reason. */
                    __('A block of %1$s could not be read (%2$s). It will be retried.', 'ai-agent-for-wpos'),
                    $name,
                    $answer['message']
                ),
                sprintf(
                    /* translators: %s: table name. */
                    __('The migration gave up while copying %s — the site being copied kept refusing to answer.', 'ai-agent-for-wpos'),
                    $name
                )
            );
        }

        $data = $answer['data'];
        $rows = (array) ($data['rows'] ?? []);

        if ($rows) {
            $written = DbWriter::insertRows(
                $local,
                (array) ($data['columns'] ?? []),
                $rows,
                !empty($entry['keyed'])
            );
            if (!$written['ok']) {
                return self::fail($job, sprintf(
                    /* translators: 1: table name, 2: the database error. */
                    __('Rows of %1$s could not be written here (%2$s).', 'ai-agent-for-wpos'),
                    $local,
                    $written['message']
                ));
            }
            $job['progress']['db']['rows'] += (int) $written['written'];
            $job['progress']['db']['table_rows'] = (int) ($job['progress']['db']['table_rows'] ?? 0) + (int) $written['written'];

            /* Anything the source announced rather than sent is queued here,
               with everything needed to find its row again on THIS side. */
            foreach ((array) ($data['big'] ?? []) as $marker) {
                $rowIndex = (int) ($marker['row'] ?? -1);
                if ($rowIndex < 0 || !isset($rows[$rowIndex])) {
                    continue;
                }
                $job['progress']['db']['big'][] = [
                    'table'  => $name,
                    'local'  => $local,
                    'column' => (string) $marker['column'],
                    'length' => (int) $marker['length'],
                    'locator' => (array) ($data['locators'][$rowIndex] ?? []),
                    'where'  => self::rowIdentity(
                        (array) ($data['columns'] ?? []),
                        (array) $rows[$rowIndex],
                        (array) ($data['locators'][$rowIndex] ?? []),
                        !empty($entry['keyed'])
                    ),
                    'done'   => 0,
                ];
            }
        }

        /* THE CURSOR IS SAVED AFTER THE WRITE, never before. A crash between
           the two replays the last chunk — which is harmless, because the
           insert is a REPLACE on any table with a key. Saved first, a crash
           would skip a chunk and the rows would simply not exist, which
           verification would catch but could not repair. */
        if (!empty($data['done'])) {
            /* WHAT THE COPY ACTUALLY READ, which the verifier compares the
               table against instead of the count taken at `db_schema` — a
               source that is live gains and loses rows while it is being
               copied, and a log table that grew by three during the copy is
               not a missing three rows. Exact rather than approximate because
               it is saved in the same write as the cursor: a chunk replayed
               after a crash was never added here the first time. */
            $job['source']['tables'][$index]['copied'] = (int) ($job['progress']['db']['table_rows'] ?? 0);
            $job['progress']['db']['index']  = $index + 1;
            $job['progress']['db']['cursor'] = null;
            $job['progress']['db']['offset'] = 0;
            $job['progress']['db']['tables_done'] = (int) $job['progress']['db']['tables_done'] + 1;
            /* The next table starts from nothing, and is checked before its
               first chunk like any resumed one. */
            $job['progress']['db']['table_rows']    = 0;
            $job['progress']['db']['check_keyless'] = true;
        } else {
            $job['progress']['db']['cursor'] = $data['cursor'] ?? null;
            $job['progress']['db']['offset'] = (int) ($data['offset'] ?? 0);
        }

        return $job;
    }

    /**
     * How to find one row again on THIS side, to append into it.
     *
     * A keyed table is addressed by its key, which is what the locator already
     * holds. A KEYLESS one is addressed by every other column of the row — the
     * values are in hand, they came in the same chunk, and matching on all of
     * them identifies the row exactly unless two rows are identical in every
     * column but the large one, in which case either will do and `LIMIT 1`
     * takes one. This is the case the previous design declared unmigratable.
     *
     * Columns whose own value was too large to travel are excluded: their
     * placeholder is an empty string right now and matching on it would find
     * nothing.
     *
     * @return array<string,?string>
     */
    private static function rowIdentity(array $columns, array $values, array $locator, bool $keyed): array {
        if ($keyed && $locator && !isset($locator['__offset'])) {
            return $locator;
        }

        $where = [];
        foreach ($columns as $i => $column) {
            $cell = $values[$i] ?? null;
            if (is_array($cell) && isset($cell['big'])) {
                continue;
            }
            $where[(string) $column] = $cell === null ? null : DbReader::decodeValue($cell);
        }
        return $where;
    }

    /**
     * Pull one slice of one large value.
     *
     * One slice per step, so the run's ordinary budget and heartbeat apply to a
     * four-gigabyte column exactly as they do to everything else — and so a
     * migration interrupted in the middle of one resumes in the middle of it.
     */
    private static function stageDbBigValue(array $job): array {
        $queue = (array) $job['progress']['db']['big'];
        $entry = $queue[0];

        $answer = Relay::call((string) $job['key'], 'db.value', [
            'table'   => (string) $entry['table'],
            'column'  => (string) $entry['column'],
            'locator' => (array) $entry['locator'],
            'offset'  => (int) $entry['done'],
        ]);

        if (!$answer['ok']) {
            return self::stepFailed(
                $job,
                $answer,
                sprintf(
                    /* translators: 1: column name, 2: table name, 3: the reason. */
                    __('A large value in %1$s of %2$s could not be read (%3$s). It will be retried.', 'ai-agent-for-wpos'),
                    (string) $entry['column'],
                    (string) $entry['table'],
                    $answer['message']
                ),
                __('The migration gave up while copying a large database value.', 'ai-agent-for-wpos')
            );
        }

        $slice = base64_decode((string) ($answer['data']['bytes'] ?? ''), true);
        if ($slice === false) {
            return self::fail($job, sprintf(
                /* translators: 1: column name, 2: table name. */
                __('A large value in %1$s of %2$s arrived damaged, so the migration stopped rather than write a corrupt row.', 'ai-agent-for-wpos'),
                (string) $entry['column'],
                (string) $entry['table']
            ));
        }

        $written = DbWriter::appendValue(
            (string) $entry['local'],
            (string) $entry['column'],
            (array) $entry['where'],
            $slice,
            (int) $entry['done'] === 0
        );
        if (!$written['ok']) {
            return self::fail($job, sprintf(
                /* translators: 1: column name, 2: table name, 3: the database error. */
                __('A large value in %1$s of %2$s could not be written (%3$s).', 'ai-agent-for-wpos'),
                (string) $entry['column'],
                (string) $entry['local'],
                $written['message']
            ));
        }

        $entry['done'] = (int) $entry['done'] + strlen($slice);
        $job['progress']['db']['big_bytes'] = (int) ($job['progress']['db']['big_bytes'] ?? 0) + strlen($slice);

        $finished = !empty($answer['data']['done']) || $entry['done'] >= (int) $entry['length'];

        /* A slice that came back empty on an unfinished value is a source that
           has stopped giving — treated as finished rather than looping for
           ever, and caught immediately afterwards by the length check. */
        if ($slice === '' ) {
            $finished = true;
        }

        if (!$finished) {
            $queue[0] = $entry;
            $job['progress']['db']['big'] = $queue;
            return $job;
        }

        /* PROVEN, not assumed. The one thing that must never happen here is a
           value that arrived short being left in place looking complete, so its
           length on this side is compared against the length the source
           declared before the entry is retired. */
        $have = DbWriter::valueLength((string) $entry['local'], (string) $entry['column'], (array) $entry['where']);
        if ($have !== (int) $entry['length']) {
            return self::fail($job, sprintf(
                /* translators: 1: column, 2: table, 3: bytes received, 4: bytes expected. */
                __('A large value in %1$s of %2$s arrived incomplete (%3$d bytes of %4$d), so the migration stopped rather than report a copy that is missing data.', 'ai-agent-for-wpos'),
                (string) $entry['column'],
                (string) $entry['local'],
                $have,
                (int) $entry['length']
            ));
        }

        array_shift($queue);
        $job['progress']['db']['big'] = $queue;
        $job['progress']['db']['big_done'] = (int) ($job['progress']['db']['big_done'] ?? 0) + 1;

        return $job;
    }

    /* ------------------------------------------------------------- db_swap */

    /**
     * Put the finished copy live.
     *
     * EVERYTHING BEFORE THIS STAGE IS NON-DESTRUCTIVE. The whole database has
     * been copied into shadow tables sitting beside the live ones, and the site
     * has been up and serving the entire time. This is the one tick that
     * changes what a visitor sees, and it is a single atomic `RENAME TABLE` —
     * so the window in which this install is neither the old site nor the new
     * one is measured in milliseconds instead of in the hours a large copy
     * takes.
     *
     * That window used to BE the copy. `db_schema` dropped each live table
     * before creating it, one table per tick, so an interrupted run left a
     * WordPress with core tables missing and every request answered by
     * "One or more database tables are unavailable. The database may need to be
     * repaired." — the whole site, admin included, with no way back through the
     * product because nothing could load the plugin that would resume the run.
     *
     * A FAILURE HERE IS SAFE, which is the other half of the point. The rename
     * either happens completely or not at all, so a refusal leaves the live
     * site exactly as it was and the copy still sitting in its shadow tables,
     * and the job can be run again.
     */
    private static function stageDbSwap(array $job): array {
        $tables = (array) $job['source']['tables'];

        /* THE SOURCE'S CODE IS SWITCHED OFF IN THE COPY BEFORE THE COPY GOES
           LIVE — see the class note. Done on the shadow tables, which nothing
           has ever loaded a plugin or run a snippet from, so what is recorded
           here is the source's own intent and nothing else's. */
        $held = self::holdSourceCode($job);
        if (!$held['ok']) {
            $job['errors'][] = sprintf(
                /* translators: %s: the database error. */
                __('The copied database could not be prepared to go live (%s). Nothing on this site was changed — running the migration again will finish it.', 'ai-agent-for-wpos'),
                (string) $held['message']
            );
            return self::markFailed($held['job']);
        }
        $job = $held['job'];

        $pairs = [];
        foreach ($tables as $entry) {
            $shadow = (string) ($entry['local'] ?? '');
            $final  = (string) ($entry['final'] ?? '');
            if ($shadow === '' || $final === '') {
                continue;
            }
            $pairs[] = ['shadow' => $shadow, 'final' => $final];
        }

        $swap = DbWriter::swapIntoPlace($pairs);

        if (!$swap['ok']) {
            /* Nothing moved. Reported as a failure with the destination still
               standing, which is a sentence worth being able to say. */
            $job['errors'][] = sprintf(
                /* translators: %s: the database error. */
                __('The copied database could not be put live (%s). Nothing on this site was changed — the copy is complete and waiting, so running the migration again will finish it.', 'ai-agent-for-wpos'),
                (string) $swap['message']
            );
            return self::markFailed($job);
        }

        /* THE OBJECT CACHE STILL DESCRIBES THE DATABASE THAT WAS JUST RENAMED
           AWAY. The swap is raw SQL, so nothing told it: `alloptions` holds the
           destination's options as this request loaded them, `home_url()`
           answers from it, and `update_option()` compares against it and skips
           any write whose value it thinks is already there. That is how the
           reclaim below "restored" `siteurl` to the value the cache already
           held — writing nothing — and how the URL rewrite derived its target
           from the SOURCE's address and rewrote nothing at all. */
        self::forgetCachedOptions();

        /* From here `local` is the real table, because from here it IS the real
           table. `url_rewrite` and `verification` both read it. */
        foreach ($tables as $index => $entry) {
            if (!empty($entry['final'])) {
                $job['source']['tables'][$index]['local'] = (string) $entry['final'];
            }
        }

        /* The old site's tables, moved aside by the rename and no longer read
           by anything: the destination's identity was captured in `preparing`
           and is restored from disk, not from these. Dropped now rather than
           left to accumulate — a second migration would otherwise find a full
           copy of the previous one still occupying the disk. */
        $job['result']['db_swap'] = [
            'swapped' => (int) $swap['swapped'],
            'dropped' => DbWriter::dropScratchTables(),
        ];

        $job['stage'] = 'db_reclaim';
        return $job;
    }

    /* ---------------------------------------------------------- db_reclaim */

    /**
     * Take this install back, the instant its options table stopped being its
     * own.
     *
     * Between the end of `db_data` and this, the site is in the only genuinely
     * dangerous state of the whole migration: `active_plugins` is the source's,
     * so the next request would not load THIS PLUGIN, and there would be no
     * runner, no status endpoint and no job. Everything here is the minimum
     * needed for the site to keep being able to finish its own migration.
     */
    private static function stageDbReclaim(array $job): array {
        $capture = Finalise::readCapture();
        if ($capture === null) {
            /* No capture means `preparing` never ran to completion, which
               cannot happen on a job that reached this stage — but if it
               somehow has, carrying on would strand the site. */
            return self::fail($job, __('This site own settings could not be restored after the copy, so the migration stopped rather than leave it disconnected.', 'ai-agent-for-wpos'));
        }

        /* A NEW REQUEST CAN START HERE, and one with a persistent object cache
           (Redis, Memcached) begins with the DESTINATION's pre-swap options
           still cached — nothing flushed them when the tables were renamed in
           the previous request. Forgotten before anything below reads one. */
        self::forgetCachedOptions();

        /* THE SOURCE'S SNIPPET SWITCHES WERE READ AT THE SWAP, from the shadow
           table, before any request could run one — see holdSourceCode(). This
           used to be read HERE, from the live table, which was already too
           late: between the rename and this stage any front-end request could
           execute a snippet holding the source's ciphertext, fail its integrity
           check and earn the strike that switches it off, and what was
           "captured" was the damage. The live read survives only for a job
           that swapped before this code existed. */
        if (!isset($job['progress']['snippet_active']) || !is_array($job['progress']['snippet_active'])) {
            $job['progress']['snippet_active'] = Snippets::captureActiveState();
        }

        Finalise::retargetPrefixKeys(
            (string) $job['source']['prefix'],
            (string) $capture['prefix'],
            (string) $capture['base_prefix']
        );
        /* THE RESTORE THAT ACTUALLY DELETES THE SOURCE'S OPTIONS is this one,
           not the one in `finalising`: by the time that second call runs, the
           `wpcursor%` rows the clone brought are already gone and its own net
           change is close to nothing. So the count is accumulated across both
           rather than read from the last — the verification stage needs the
           total of what this migration removed on purpose, whenever it
           happened. See stageVerification, and Finalise::restore's own note. */
        $restoredEarly = Finalise::restore($capture, (string) $job['source']['prefix']);
        $job['progress']['options_delta'] = (int) ($job['progress']['options_delta'] ?? 0)
            + (int) ($restoredEarly['options_delta'] ?? 0);
        self::forgetCachedOptions();

        $job['stage'] = 'files';
        return $job;
    }

    /* --------------------------------------------------------------- files */

    /**
     * wp-content, a manifest page and a few batches at a time.
     *
     * Two cursors, and they do different jobs. `manifest_offset` is how far
     * through the source's file LIST this run has read; `pending` is what that
     * reading turned up as still missing here. A tick fills batches out of
     * `pending` until it is empty, then reads the next page of the list.
     */
    private static function stageFiles(array $job): array {
        $files = $job['progress']['files'];

        /* Nothing pending: read more of the list. */
        if (empty($files['pending'])) {
            if (!empty($files['manifest_done'])) {
                $job['stage'] = 'files_sweep';
                return $job;
            }

            $answer = Relay::call((string) $job['key'], 'files.page', [
                'manifest' => (string) $job['source']['manifest_id'],
                'offset'   => (int) $files['manifest_offset'],
            ]);

            if (!$answer['ok']) {
                /* THE LIST IS GONE, SO ASK FOR ANOTHER ONE — which is what the
                   source's own sentence has always promised ("that file list
                   has expired — the migration will rebuild it") and what
                   nothing here ever did. The id was fixed at 'preparing' and
                   re-sent every tick, so once the source stopped recognising
                   it every page read failed identically until tooManyFailures
                   ended the run as "gave up while listing the source files" —
                   on a source that was up, reachable, and holding every file.

                   It is a TRANSIENT on the far side. A site with a persistent
                   object cache keeps transients in Redis or Memcached, so an
                   eviction, a restart, or any plugin calling wp_cache_flush()
                   loses it — minutes into a copy, through no fault of either
                   end. Rebuilding costs one walk of wp-content and resumes:
                   every file already here is recognised by size and counted
                   done without being fetched again. */
                if (self::manifestExpired($answer)) {
                    $rebuilt = self::rebuildManifest($job);
                    if ($rebuilt['ok']) {
                        $job = $rebuilt['job'];
                        return $job;
                    }
                    if (!empty($rebuilt['fatal'])) {
                        return self::fail($job, (string) $rebuilt['message']);
                    }
                }

                return self::stepFailed(
                    $job,
                    $answer,
                    sprintf(
                        /* translators: %s: the reason. */
                        __('The list of files could not be read from the source (%s). It will be retried.', 'ai-agent-for-wpos'),
                        $answer['message']
                    ),
                    sprintf(
                        /* THE REASON TRAVELS WITH THE VERDICT. Twenty-five
                           lines in the log said what went wrong and the
                           sentence the user actually read said only that it
                           had stopped, which is the one thing they could
                           already see.
                           translators: %s: the last reason the source gave. */
                        /* translators: %s: error message. */
                        __('The migration gave up while listing the source files: %s', 'ai-agent-for-wpos'),
                        $answer['message']
                    )
                );
            }

            $entries = (array) ($answer['data']['entries'] ?? []);

            /* WHAT THIS INSTALL DOES NOT WRITE is dropped before anything
               counts it. The WordPress.org edition copies uploads and fonts
               only (Discovery::carriedRoots): the source's plugins, themes,
               mu-plugins and drop-ins are left out of the expected list, the
               sweep's roots and the totals, so verification and the bar
               describe the copy this install actually makes. A no-op in the
               full build. */
            if (!Discovery::carriesCode()) {
                $kept = [];
                foreach ($entries as $entry) {
                    if (!empty($entry['path']) && Discovery::rootIsCarried((string) $entry['path'])) {
                        $kept[] = $entry;
                        continue;
                    }
                    $job['source']['files'] = max(0, (int) ($job['source']['files'] ?? 0) - 1);
                    $job['source']['bytes'] = max(0, (int) ($job['source']['bytes'] ?? 0) - (int) ($entry['bytes'] ?? 0));
                }
                $entries = $kept;
            }

            $state   = FileReceiver::outstanding($entries);

            /* Files already here at the right size count as done immediately —
               which is what makes a resumed run skip six gigabytes in a couple
               of seconds instead of fetching it again. */
            $files['files_done'] += (int) $state['present'];
            $files['bytes_done'] += (int) $state['presentBytes'];
            $files['pending']     = array_merge((array) $files['pending'], $state['wanted']);

            /* The definitive list of what should end up here, appended to a file
               rather than accumulated in the job — see FileReceiver. The first
               page truncates it, so a re-run does not audit against the last
               run's list as well as its own. */
            FileReceiver::recordExpected($entries, (int) $files['manifest_offset'] === 0);

            foreach ($entries as $entry) {
                if (!empty($entry['path'])) {
                    $root = strtok((string) $entry['path'], '/');
                    if ($root !== false) {
                        $files['roots'][$root] = true;
                    }
                }
            }

            $next = (int) ($answer['data']['next'] ?? 0);

            /* The list is finished when the source says so, or when a page did
               not advance the offset — which is the same thing said by a source
               whose manifest expired and was rebuilt empty. Without the second
               test a stuck offset would re-read page zero for ever. */
            $files['manifest_done'] = !empty($answer['data']['done'])
                || $next <= (int) $files['manifest_offset']
                || empty($answer['data']['entries']);

            $files['manifest_offset'] = max($next, (int) $files['manifest_offset']);

            $job['progress']['files'] = $files;
            return $job;
        }

        /* Something pending: fetch a batch of it. */
        $plan = self::planBatch(
            (array) $files['pending'],
            FileScanner::SOLO_FILE_BYTES,
            FileScanner::BATCH_MAX_BYTES,
            FileScanner::BATCH_MAX_FILES
        );

        if ($plan['large'] !== null) {
            /* Too big to share a batch. Fetched alone, or in ranges if it is
               larger still — never skipped, which is what the old migration
               did to anything over 256 MB. */
            $job['progress']['files'] = $files;
            return self::fetchLargeFile($job, $plan['large']);
        }

        $batch = $plan['batch'];
        $rest  = $plan['rest'];

        if (!$batch) {
            $files['pending'] = $rest;
            $job['progress']['files'] = $files;
            return $job;
        }

        $paths = array_map(static function ($entry) {
            return (string) $entry['path'];
        }, $batch);

        $target = self::dir() . '/incoming-' . wp_generate_password(12, false, false) . '.zip';
        $got    = Relay::fetchBytes((string) $job['key'], 'files.batch', ['paths' => $paths], $target);

        if (!$got['ok']) {
            if (!empty($got['rate_limited'])) {
                return self::stepFailed($job, $got, '', __('The migration gave up while copying files from the source.', 'ai-agent-for-wpos'));
            }

            /* A REFUSED BATCH IS A MISS FOR EVERY FILE IN IT. It used to count
               for none of them: the misses below were only tallied for a batch
               that ARRIVED short, so a batch the source refused outright — the
               case where every file in it had been deleted since the list was
               made, and the source's zip builder 500s on an empty archive —
               was asked for again, identically, until the failure cap ended
               the whole migration. Now each refusal counts, a file that has
               missed is fetched on its own after that (so one bad file stops
               poisoning thirty good ones), and one that keeps missing is asked
               about directly — see probeExhausted(). */
            $settled = self::settleMisses($batch, [], (array) ($got['missing'] ?? []), self::FILE_MISSES);

            $files['pending'] = array_merge($settled['retry'], $rest);
            $job['progress']['files'] = $files;
            $job = self::recordVanished($job, $settled['vanished']);

            $probe = self::probeExhausted($job, $settled['exhausted']);
            $job   = $probe['job'];

            /* The source naming what it no longer has, or answering the probe,
               is the source working — not a failure to count. */
            if ($settled['vanished'] || ($settled['exhausted'] && $probe['answered'])) {
                return $job;
            }
            return self::stepFailed(
                $job,
                $got,
                sprintf(
                    /* translators: %s: the reason. */
                    __('A batch of files could not be fetched (%s). It will be retried.', 'ai-agent-for-wpos'),
                    $got['message']
                ),
                __('The migration gave up while copying files from the source.', 'ai-agent-for-wpos')
            );
        }

        $expectedSizes = [];
        foreach ($batch as $entry) {
            $expectedSizes[(string) $entry['path']] = (int) ($entry['bytes'] ?? 0);
        }
        $unpacked = FileReceiver::unpack($got['path'], $expectedSizes);
        wp_delete_file($got['path']);

        $files['files_done'] += (int) $unpacked['files'];
        $files['bytes_done'] += (int) $unpacked['bytes'];

        foreach (array_slice((array) $unpacked['errors'], 0, 5) as $error) {
            $job['warnings'][] = (string) $error;
        }

        /* Whatever was asked for and did not arrive stays pending. The
           destination re-asks rather than assuming a batch it requested was
           delivered whole — which is also how a partially built zip repairs
           itself on the next pass. */
        $arrived = [];
        $base    = Discovery::contentDir();
        $landed  = (array) ($unpacked['sizes'] ?? []);
        foreach ($batch as $entry) {
            $path = (string) $entry['path'];
            /* What the archive actually wrote is the answer, where the
               receiver says: a file that changed size on the source since the
               list was made arrives at its NEW size, and comparing that with
               the list's number called it missing for ever. The size test is
               the fallback for a receiver that does not report. */
            if (isset($landed[$path])) {
                $arrived[$path] = true;
                continue;
            }
            $local = $base . '/' . $path;
            if (is_file($local) && (int) @filesize($local) === (int) $entry['bytes']) {
                $arrived[$path] = true;
            }
        }

        /* Files the source will not hand over at all — outside what it
           carries, unreadable to it. Asking again gets the same answer, so
           they are named and dropped rather than retried. */
        $refused = array_values(array_map('strval', (array) ($unpacked['refused'] ?? [])));
        foreach ($refused as $path) {
            $arrived[$path] = true;
            $job['warnings'][] = sprintf(
                /* translators: %s: a file path. */
                __('%s could not be copied from the source.', 'ai-agent-for-wpos'),
                $path
            );
        }

        /* A partial zip from a source new enough to build one names what it
           left out — in a header (Relay) or inside the archive (FileReceiver),
           whichever that source's build does. Either way those are gone on
           the source and are not asked for again. */
        $missing = array_merge(
            (array) ($got['missing'] ?? []),
            (array) ($unpacked['missing'] ?? [])
        );

        /* Three failed attempts at ONE file is a file that is not coming.
           Rather than blocking the remaining forty thousand behind it for
           ever, it is asked about directly and dropped either way — as
           vanished if the source no longer has it, with a warning if it does
           and would not send it. */
        $settled = self::settleMisses($batch, $arrived, $missing, self::FILE_MISSES);

        $files['pending'] = array_merge($settled['retry'], $rest);
        $job['progress']['files'] = $files;
        $job = self::recordVanished($job, $settled['vanished']);
        $job = self::probeExhausted($job, $settled['exhausted'])['job'];

        return $job;
    }

    /**
     * Choose the next batch out of what is pending.
     *
     * Pure, so the rules are testable. Three of them:
     *
     *   - a file over `$soloBytes` goes alone through fetchLargeFile, and only
     *     when it is first in line (otherwise it waits for the next batch);
     *   - a file that has already MISSED goes alone too. A batch fails as a
     *     whole, so one file the source cannot produce would otherwise take
     *     every file batched with it down on every retry;
     *   - everything else fills the batch up to the byte and count limits.
     *
     * @return array{batch:array<int,array>, rest:array<int,array>, large:?array}
     */
    public static function planBatch(array $pending, int $soloBytes, int $maxBytes, int $maxFiles): array {
        $batch = [];
        $bytes = 0;
        $rest  = [];

        foreach ($pending as $entry) {
            $size   = (int) ($entry['bytes'] ?? 0);
            $missed = (int) ($entry['misses'] ?? 0) > 0;

            if ($size > $soloBytes) {
                if (!$batch) {
                    return ['batch' => [], 'rest' => [], 'large' => $entry];
                }
                $rest[] = $entry;
                continue;
            }

            if ($missed) {
                if (!$batch) {
                    /* Alone, and the batch is closed behind it. */
                    $batch[] = $entry;
                    $bytes   = PHP_INT_MAX;
                    continue;
                }
                $rest[] = $entry;
                continue;
            }

            if ($batch && ($bytes >= PHP_INT_MAX || $bytes + $size > $maxBytes || count($batch) >= $maxFiles)) {
                $rest[] = $entry;
                continue;
            }
            $batch[] = $entry;
            $bytes  += $size;
        }

        return ['batch' => $batch, 'rest' => $rest, 'large' => null];
    }

    /**
     * What happens to each file of a batch that has just been attempted.
     *
     * Pure. `$arrived` is the set of paths that landed at the right size;
     * `$missing` the paths the source said it no longer has.
     *
     * @param  array<string,bool> $arrived
     * @param  array<int,string>  $missing
     * @return array{retry:array<int,array>, vanished:array<int,string>, exhausted:array<int,array>}
     */
    public static function settleMisses(array $batch, array $arrived, array $missing, int $limit): array {
        $gone = array_flip(array_map('strval', $missing));
        $out  = ['retry' => [], 'vanished' => [], 'exhausted' => []];

        foreach ($batch as $entry) {
            $path = (string) ($entry['path'] ?? '');
            if ($path === '' || isset($arrived[$path])) {
                continue;
            }
            if (isset($gone[$path])) {
                $out['vanished'][] = $path;
                continue;
            }
            $entry['misses'] = (int) ($entry['misses'] ?? 0) + 1;
            if ($entry['misses'] < $limit) {
                $out['retry'][] = $entry;
            } else {
                $out['exhausted'][] = $entry;
            }
        }
        return $out;
    }

    /**
     * Ask the source directly about files that keep failing to arrive.
     *
     * A source too old to NAME what it no longer has still answers
     * `files.hash`, and answers null for a path it cannot open — which is the
     * question: a file that is gone is dropped as vanished (and the verifier
     * told, via `vanished_files`), one that is there but will not come is
     * dropped with a warning, as before, and the verifier will say so. A
     * probe that itself fails leaves them pending: the source is not
     * answering, and that is what the failure count is for.
     *
     * @return array{job:array, answered:bool}
     */
    private static function probeExhausted(array $job, array $entries): array {
        if (!$entries) {
            return ['job' => $job, 'answered' => false];
        }

        $paths  = array_map(static function ($entry) {
            return (string) $entry['path'];
        }, $entries);
        $answer = Relay::call((string) $job['key'], 'files.hash', ['paths' => array_slice($paths, 0, 200)]);

        if (empty($answer['ok']) || !isset($answer['data']['hashes']) || !is_array($answer['data']['hashes'])) {
            $job['progress']['files']['pending'] = array_merge($entries, (array) $job['progress']['files']['pending']);
            return ['job' => $job, 'answered' => false];
        }

        $hashes   = (array) $answer['data']['hashes'];
        $vanished = [];
        foreach ($entries as $entry) {
            $path = (string) $entry['path'];
            if (!array_key_exists($path, $hashes)) {
                /* Past the probe's cap of 200; asked about next time. */
                $job['progress']['files']['pending'][] = $entry;
                continue;
            }
            if ($hashes[$path] === null) {
                $vanished[] = $path;
                continue;
            }
            $job['warnings'][] = sprintf(
                /* translators: %s: a file path. */
                __('%s could not be copied from the source.', 'ai-agent-for-wpos'),
                $path
            );
        }

        return ['job' => self::recordVanished($job, $vanished), 'answered' => true];
    }

    /**
     * Note files the source no longer has.
     *
     * `vanished_files` is read by the verification stage and handed to the
     * Verifier, which does not count these as missing: they were in the
     * source's list when it was made and deleted there before they were
     * fetched — a cache directory emptied, an upload removed mid-copy. The
     * copy is faithful to the source as it now is.
     */
    private static function recordVanished(array $job, array $paths): array {
        if (!$paths) {
            return $job;
        }
        $known = array_flip(array_map('strval', (array) ($job['vanished_files'] ?? [])));
        $new   = [];
        foreach ($paths as $path) {
            $path = (string) $path;
            if ($path !== '' && !isset($known[$path])) {
                $known[$path] = true;
                $new[] = $path;
            }
        }
        if (!$new) {
            return $job;
        }

        /* Bounded, like every list in the job record. Past the cap the count
           still says how many; the verifier treats an overflowing list as
           "some vanished files were not named" rather than guessing. */
        $list = array_merge((array) ($job['vanished_files'] ?? []), $new);
        $job['vanished_files']       = array_slice($list, 0, 20000);
        $job['vanished_files_total'] = (int) ($job['vanished_files_total'] ?? 0) + count($new);

        $gone = array_flip($new);
        $job['progress']['files']['pending'] = array_values(array_filter(
            (array) ($job['progress']['files']['pending'] ?? []),
            static function ($entry) use ($gone) {
                return !isset($gone[(string) ($entry['path'] ?? '')]);
            }
        ));

        $job['warnings'][] = sprintf(
            /* translators: 1: number of files, 2: a list of file paths. */
            _n(
                '%1$d file was deleted on the site being copied while the copy was running, and was skipped: %2$s',
                '%1$d files were deleted on the site being copied while the copy was running, and were skipped: %2$s',
                count($new),
                'ai-agent-for-wpos'
            ),
            count($new),
            implode(', ', array_slice($new, 0, 5))
        );

        return $job;
    }

    /**
     * A file too large for a batch, fetched on its own or in slices.
     *
     * The old migration dropped anything over 256 MB and listed it in the
     * summary. A site whose four-hundred-megabyte course video does not arrive
     * has not been migrated, so there is no ceiling here — only a slice size.
     */
    private static function fetchLargeFile(array $job, array $entry): array {
        $path  = (string) $entry['path'];
        $total = (int) $entry['bytes'];
        $base  = Discovery::contentDir();
        $part  = $base . '/' . $path . '.wpos-part';

        $have = is_file($part) ? (int) @filesize($part) : 0;

        $answer = Relay::call((string) $job['key'], 'files.range', [
            'path'   => $path,
            'offset' => $have,
            'length' => FileScanner::RANGE_BYTES,
        ]);

        if (!$answer['ok']) {
            /* Gone from the source since the list was made — said outright by
               a newer source, or a refusal to open it that the probe then
               confirms. Same rules as a batch; see stageFiles. */
            if (in_array($path, (array) ($answer['missing'] ?? []), true)) {
                return self::recordVanished($job, [$path]);
            }
            $status = (int) ($answer['status'] ?? 0);
            if (empty($answer['rate_limited']) && in_array($status, [403, 404, 410], true)) {
                $settled = self::settleMisses([$entry], [], [], self::FILE_MISSES);
                $pending = self::withoutPath((array) $job['progress']['files']['pending'], $path);
                $job['progress']['files']['pending'] = array_merge($settled['retry'], $pending);
                if ($settled['exhausted']) {
                    $probe = self::probeExhausted($job, $settled['exhausted']);
                    if ($probe['answered']) {
                        return $probe['job'];
                    }
                    $job = $probe['job'];
                }
            }
            return self::stepFailed(
                $job,
                $answer,
                sprintf(
                    /* translators: 1: file path, 2: the reason. */
                    __('%1$s could not be fetched (%2$s). It will be retried.', 'ai-agent-for-wpos'),
                    $path,
                    $answer['message']
                ),
                __('The migration gave up while copying a large file.', 'ai-agent-for-wpos')
            );
        }

        $chunk = base64_decode((string) ($answer['data']['bytes'] ?? ''), true);
        if ($chunk === false) {
            $job['warnings'][] = sprintf(
                /* translators: %s: a file path. */
                __('%s arrived damaged and was skipped.', 'ai-agent-for-wpos'),
                $path
            );
            $job['progress']['files']['pending'] = self::withoutPath((array) $job['progress']['files']['pending'], $path);
            return $job;
        }

        /* THE SIZE THE SOURCE HAS NOW, not the one its list recorded. A file
           that grew or shrank since the manifest was built — a log, a cache
           file rewritten — is sent at its present size, and finishing against
           the old number either stops short or never finishes. */
        if (isset($answer['data']['total']) && is_numeric($answer['data']['total']) && (int) $answer['data']['total'] >= 0) {
            $total = (int) $answer['data']['total'];
        }

        $written = FileReceiver::appendRange($path, $chunk, $have, $total);
        if (!$written['ok']) {
            /* NOT DROPPED ON THE FIRST REFUSAL. A slice that arrived ahead of
               the part file (a reply lost and the next one asked for) is
               refused with the bytes already here kept and `next_offset`
               naming where to resume — which is where the next step asks
               from, since it measures the part file again. Only a file that
               keeps refusing is given up, with a warning, as before. */
            $settled = self::settleMisses([$entry], [], [], self::FILE_MISSES);
            $pending = self::withoutPath((array) $job['progress']['files']['pending'], $path);
            if ($settled['retry']) {
                $job['progress']['files']['pending'] = array_merge($settled['retry'], $pending);
                return $job;
            }
            $job['warnings'][] = sprintf('%s: %s', $path, $written['message']);
            $job['progress']['files']['pending'] = $pending;
            return $job;
        }

        $job['progress']['files']['bytes_done'] += (int) $written['written'];

        $now = !empty($written['next_offset']) ? (int) $written['next_offset'] : $have + (int) $written['written'];
        if ($now >= $total || !empty($answer['data']['done'])) {
            $job['progress']['files']['files_done']++;
            $job['progress']['files']['pending'] = self::withoutPath((array) $job['progress']['files']['pending'], $path);
            return $job;
        }

        /* A slice landed, so earlier refusals were passing: the count of them
           starts again, and a long file is not given up for three blips spread
           over an hour. */
        if (!empty($entry['misses'])) {
            foreach ((array) $job['progress']['files']['pending'] as $i => $waiting) {
                if ((string) ($waiting['path'] ?? '') === $path) {
                    $job['progress']['files']['pending'][$i]['misses'] = 0;
                }
            }
        }

        return $job;
    }

    private static function withoutPath(array $pending, string $path): array {
        $out = [];
        foreach ($pending as $entry) {
            if ((string) ($entry['path'] ?? '') !== $path) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** Did the source say this list no longer exists, rather than that it could not be read? */
    private static function manifestExpired(array $answer): bool {
        if ((string) ($answer['reason'] ?? '') === 'manifest_expired') {
            return true;
        }
        /* A SOURCE OR A BACKEND FROM BEFORE THE REASON EXISTED. Both ends of
           this are deployed separately from each other and from the install
           doing the copying, so the sentence is the fallback — it is the one
           the source has sent for this case all along, and matching it is
           strictly better than the alternative, which is the dead end this
           whole branch replaces. */
        return stripos((string) ($answer['message'] ?? ''), 'file list has expired') !== false;
    }

    /**
     * Ask the source for a new file list and start the listing again.
     *
     * The FETCHING does not start again: FileReceiver::outstanding answers
     * every entry already on disk at the right size as present, so a rebuild
     * two thirds of the way through a large library re-reads the list and
     * re-fetches almost nothing. What is reset is the reading of the list —
     * the offset, and the counters that were accumulated from it, which would
     * otherwise be added to a second time and carry the bar past 100%.
     *
     * @return array{ok:bool,job:array,fatal:bool,message:string}
     */
    private static function rebuildManifest(array $job): array {
        $files = $job['progress']['files'];
        $tries = (int) ($files['manifest_rebuilds'] ?? 0);

        /* Bounded. A source whose object cache drops the key every minute must
           not have this site walking its wp-content for ever — after three the
           problem is the source, and the retry path below says so with the
           source's own words. */
        $cursor = (string) ($files['manifest_rebuild_cursor'] ?? '');
        if ($cursor === '' && $tries >= 3) {
            return ['ok' => false, 'job' => $job, 'fatal' => false, 'message' => ''];
        }

        /* PAGED, like the first list (see stagePreparing): pages are asked for
           until the source says the list is complete or this call has spent
           its share of the tick. An unfinished rebuild keeps its cursor in the
           job and is continued the next time the old list is found gone —
           which it will be, since that is what started the rebuild. A rebuild
           is counted once, when it starts, however many pages it takes. */
        $until = microtime(true) + 45;
        do {
            $params = $cursor === '' ? ['paged' => true] : ['paged' => true, 'cursor' => $cursor];
            $answer = Relay::call((string) $job['key'], 'manifest', $params);
            if (!$answer['ok']) {
                $job['progress']['files']['manifest_rebuild_cursor'] = '';
                return ['ok' => false, 'job' => $job, 'fatal' => false, 'message' => ''];
            }
            if ($cursor === '') {
                $job['progress']['files']['manifest_rebuilds'] = $tries + 1;
            }

            $fresh = (array) $answer['data'];
            $next  = (string) ($fresh['next_cursor'] ?? '');
            if ($next !== '' && $next === $cursor) {
                $job['progress']['files']['manifest_rebuild_cursor'] = '';
                return ['ok' => false, 'job' => $job, 'fatal' => false, 'message' => ''];
            }
            $cursor = $next;
        } while ($next !== '' && microtime(true) < $until && self::sameSource($job, $fresh));

        $job['progress']['files']['manifest_rebuild_cursor'] = $cursor;
        if ($next !== '' && self::sameSource($job, $fresh)) {
            return ['ok' => true, 'job' => $job, 'fatal' => false, 'message' => ''];
        }

        $id = (string) ($fresh['manifest_id'] ?? '');
        if ($id === '') {
            return ['ok' => false, 'job' => $job, 'fatal' => false, 'message' => ''];
        }

        /* AND IT MUST STILL BE THE SAME SITE. The key names a site rather than
           a URL, and a 'move' relocates the row it names — so a manifest asked
           for after that lands would describe THIS install and the copy would
           proceed against itself, deleting everything the source had sent as
           "files the source does not have". Checked rather than reasoned about,
           because what the first request resolved to is recorded right here. */
        $was = rtrim((string) ($job['source']['site_url'] ?? ''), '/');
        $now = rtrim((string) ($fresh['site_url'] ?? ''), '/');
        if ($was !== '' && $now !== '' && $was !== $now) {
            return [
                'ok'      => false,
                'job'     => $job,
                'fatal'   => true,
                'message' => __('The migration key stopped naming the site being copied part way through, so the copy was stopped rather than continued against the wrong site.', 'ai-agent-for-wpos'),
            ];
        }

        $job['source']['manifest_id'] = $id;
        $job['source']['files'] = (int) ($fresh['files'] ?? $job['source']['files']);
        $job['source']['bytes'] = (int) ($fresh['bytes'] ?? $job['source']['bytes']);

        $job['progress']['files']['manifest_offset']  = 0;
        $job['progress']['files']['manifest_done']    = false;
        $job['progress']['files']['files_done']       = 0;
        $job['progress']['files']['bytes_done']       = 0;

        $job['warnings'][] = __('The source rebuilt its file list part way through the copy. Files already here were not fetched again.', 'ai-agent-for-wpos');

        return ['ok' => true, 'job' => $job, 'fatal' => false, 'message' => ''];
    }

    /** Does this manifest answer still describe the site the job started copying? */
    private static function sameSource(array $job, array $fresh): bool {
        $was = rtrim((string) ($job['source']['site_url'] ?? ''), '/');
        $now = rtrim((string) ($fresh['site_url'] ?? ''), '/');
        return $was === '' || $now === '' || $was === $now;
    }

    /* --------------------------------------------------------- files_sweep */

    /**
     * Delete what this site has that the source does not.
     *
     * LAST of the file work, and never before it: a clone that deleted first
     * and was then interrupted would have removed the destination's plugins
     * without yet having installed the source's, which is a site that does not
     * boot and cannot be repaired from the dashboard it no longer serves.
     */
    private static function stageFilesSweep(array $job): array {
        $files = $job['progress']['files'];

        if (empty($files['sweep_done'])) {
            $swept = FileReceiver::sweepExtras(
                (array) $files['expected'],
                (array) $files['roots']
            );
            $job['progress']['sweep'] = ['done' => true, 'removed' => (int) $swept['removed']];
            $job['progress']['files']['sweep_done'] = true;

            /* THE CACHE DROP-INS, which the sweep above cannot reach and
               would be wrong to keep if it could. They sit at the top of
               wp-content rather than inside one of the source's roots, so the
               walk never visits them — and both the copy that was already here
               and the one the source would have sent name an absolute plugin
               path on a machine this is not. See
               FileReceiver::clearStaleDropins. */
            $dropins = FileReceiver::clearStaleDropins();
            if (!empty($dropins['removed'])) {
                $job['warnings'][] = sprintf(
                    /* translators: %s: a comma-separated list of file names. */
                    __('The cache drop-ins (%s) were removed — they name a plugin path from another server. Re-enable caching in the plugin that owns it.', 'ai-agent-for-wpos'),
                    implode(', ', $dropins['removed'])
                );
            }

            /* The manifest of expected paths is the largest thing in the job
               record — a quarter of a million keys on a big site — and it has
               done its one job. Dropped here so the status file stops being
               megabytes that every poll has to read. */
            $job['progress']['files']['expected'] = [];

            /* Its own step, so a sweep that took the whole budget is written
               down before the code switch below is attempted. */
            return $job;
        }

        /* EVERY FILE IS HERE, SO THE SOURCE'S CODE CAN BE. See the class note
           and activateSourceCode(). */
        if (empty($job['progress']['code_active'])) {
            return self::activateSourceCode($job);
        }

        $job['stage'] = 'url_rewrite';
        return $job;
    }

    /* --------------------------------------------------------- url_rewrite */

    private static function stageUrlRewrite(array $job): array {
        /* WHERE THIS SITE IS, FROM WHAT WAS WRITTEN DOWN BEFORE THE SWAP —
           never from `home_url()`. That reads the options table through the
           object cache, and in the request that did the swap the cache still
           held whatever it held; on a site whose persistent cache survived the
           rename it can hold the source's `home`. The rewrite then mapped the
           source's address onto the source's address, changed nothing, and
           reported success over a site that still linked to the old domain
           everywhere. The capture was taken in `preparing`, before anything was
           touched; the job's own `dest_url` was taken at queue time. */
        $destUrl = self::destinationHome($job, Finalise::readCapture());
        if ($destUrl === '') {
            return self::fail($job, __('This site own address was not recorded before the copy, so the web addresses in the copied content could not be updated.', 'ai-agent-for-wpos'));
        }

        $pairs = self::rewritePairs($job, $destUrl);

        if (!$pairs) {
            $job['stage'] = 'finalising';
            return $job;
        }

        $tables = (array) $job['source']['tables'];
        $index  = (int) $job['progress']['rewrite']['index'];

        if ($index >= count($tables)) {
            $job['stage'] = 'finalising';
            return $job;
        }

        $local = (string) ($tables[$index]['local'] ?? $tables[$index]['name']);

        $pass = SearchReplace::pass($local, $pairs, $job['progress']['rewrite']['cursor']);

        switch (self::rewriteOutcome($pass, (int) ($job['progress']['rewrite']['attempts'] ?? 0), self::REWRITE_ATTEMPTS)) {
            case 'retry':
                /* The chunk could not be READ — nothing in it was written, the
                   cursor has not moved, and asking again is safe. It used to
                   skip the rest of the table with a warning, so every row after
                   a single failed SELECT kept the source's address and the run
                   still finished "done". */
                $job['progress']['rewrite']['attempts'] = (int) ($job['progress']['rewrite']['attempts'] ?? 0) + 1;
                $job['warnings'][] = sprintf(
                    /* translators: 1: table name, 2: the reason. */
                    __('Addresses in %1$s could not be read for updating (%2$s). Trying again.', 'ai-agent-for-wpos'),
                    $local,
                    $pass['message']
                );
                usleep(500000);
                return $job;

            case 'fail':
                return self::fail($job, sprintf(
                    /* translators: 1: table name, 2: the reason. */
                    __('The web addresses in %1$s could not be updated (%2$s), so the copy still points at the old site. The migration stopped rather than finish with those links left behind.', 'ai-agent-for-wpos'),
                    $local,
                    $pass['message'] !== '' ? $pass['message'] : __('the database refused the change', 'ai-agent-for-wpos')
                ));

            case 'rows_failed':
                /* Rows the database REFUSED to rewrite. Not retried: the
                   rows around them in this chunk HAVE been rewritten, and a
                   replacement whose new address contains the old one
                   (old.com → old.com.staging) is not safe to apply twice. */
                return self::fail($job, sprintf(
                    /* translators: 1: number of rows, 2: table name, 3: the reason. */
                    _n(
                        '%1$d row in %2$s could not have its web addresses updated (%3$s), so it still points at the old site.',
                        '%1$d rows in %2$s could not have their web addresses updated (%3$s), so they still point at the old site.',
                        (int) ($pass['failed'] ?? 0),
                        'ai-agent-for-wpos'
                    ),
                    (int) ($pass['failed'] ?? 0),
                    $local,
                    $pass['message'] !== '' ? $pass['message'] : __('the database refused the change', 'ai-agent-for-wpos')
                ));
        }

        $job['progress']['rewrite']['attempts'] = 0;
        $job['progress']['rewrite']['examined'] += (int) $pass['examined'];
        $job['progress']['rewrite']['changed']  += (int) $pass['changed'];

        if ($pass['done']) {
            $job['progress']['rewrite']['index']  = $index + 1;
            $job['progress']['rewrite']['cursor'] = null;
        } else {
            $job['progress']['rewrite']['cursor'] = $pass['cursor'];
        }

        return $job;
    }

    /**
     * What one rewrite pass's answer means for the stage. Pure.
     *
     *   ok       carry on;
     *   retry    the chunk could not be read, and has attempts left;
     *   fail     it still could not be read after them;
     *   rows_failed  rows were read and the database refused to rewrite some.
     */
    public static function rewriteOutcome(array $pass, int $attempts, int $limit): string {
        if (!empty($pass['ok'])) {
            return (int) ($pass['failed'] ?? 0) > 0 ? 'rows_failed' : 'ok';
        }
        return $attempts + 1 < $limit ? 'retry' : 'fail';
    }

    /**
     * This install's own address, as recorded before the copy. Pure.
     *
     * The identity capture first — it is what Finalise writes back as `home`,
     * so the rewrite and the restore agree by construction — then the address
     * the job took at queue time. Never `home_url()`: see stageUrlRewrite.
     */
    public static function destinationHome(array $job, ?array $capture): string {
        $home = rtrim((string) ($capture['home'] ?? ''), '/');
        if ($home !== '') {
            return $home;
        }
        return rtrim((string) ($job['dest_url'] ?? ''), '/');
    }

    /** The replacement pairs, built the one way both the rewrite and the snippet re-key use. */
    private static function rewritePairs(array $job, string $destUrl): array {
        if (method_exists(SearchReplace::class, 'forJob')) {
            $job['dest_url'] = $destUrl;
            return (array) SearchReplace::forJob($job);
        }
        return (array) SearchReplace::forClone(
            (string) $job['source']['site_url'],
            $destUrl,
            (string) $job['source']['abspath']
        );
    }

    /* ---------------------------------------------------------- finalising */

    private static function stageFinalising(array $job): array {
        $capture = Finalise::readCapture();
        if ($capture === null) {
            return self::fail($job, __('This site own settings could not be restored after the copy.', 'ai-agent-for-wpos'));
        }

        /* TWO STEPS, so the snippet re-key below can be retried without
           putting the whole identity back again each time. */
        if (empty($job['progress']['finalise_restored'])) {
            return self::finaliseRestore($job, $capture);
        }

        /* THE ROWS THAT ARRIVED UNREADABLE, put back under this install's key.
         *
         * A clone copies the source's database byte for byte, which is exactly
         * right for every table except one column: `snippets.code` is encrypted
         * under the SOURCE's `AUTH_KEY`, and `wp-config.php` is the one file a
         * migration must never carry. So the rows land, decrypt to nothing, and
         * every custom post type and every header/footer hook the site keeps in
         * a snippet stops existing — a site that copied "everything" and came
         * up with no admin menus and no page chrome.
         *
         * Here and not earlier because it must run AFTER the restore: until the
         * options namespace is back this install's own key material is not
         * necessarily the one `Security::encrypt` would read.
         *
         * IT IS NO LONGER A WARNING. It was "non-fatal by construction", on the
         * grounds that the site is complete without it — and the run then
         * ended `done` with every PHP snippet dead, which on a WPOS-built site
         * is its post types, its admin menus and its header and footer. The
         * one word the user reads said it had worked. Now a failure is retried
         * a few times (it is usually the source or the relay having a moment)
         * and, if it persists, the migration finishes everything else and
         * then reports FAILED with the snippets named. */
        $job = self::rekeySnippets($job);
        if ((string) ($job['progress']['rekey']['state'] ?? '') === 'retry') {
            return $job;
        }

        /* AND THE SWITCH BACK ON, last of all.
           importPlain() already restores the flag for every row it re-keyed,
           which is the ordinary path. This catches the rest: a snippet struck
           out during the run whose code stayed readable is never re-keyed, so
           nothing else would ever turn it back on, and the site comes up
           missing an admin menu with no warning anywhere. It also turns back
           on every PHP snippet the swap switched off to keep it from running
           the source's ciphertext (see holdSourceCode). Narrow by
           construction — it only moves a row whose state differs from what the
           source had, and only back to that. */
        $reactivated = Snippets::restoreActiveState((array) ($job['progress']['snippet_active'] ?? []));
        if ($reactivated) {
            $job['result']['snippets_reactivated'] = $reactivated;
        }

        /* THE PERMALINK RULES ARE LEFT FOR THE SITE TO BUILD. They were just
           flushed by the restore — in THIS request, which booted before the
           snippets above were switched back on, so every custom post type a
           snippet registers was missing from them and its pages would 404.
           WordPress rebuilds the rules on the first request that finds none,
           and that request loads everything. */
        self::forgetCachedOptions();
        delete_option('rewrite_rules');

        $job['stage'] = 'verification';
        return $job;
    }

    /** The first half of finalising: this install's identity, back. */
    private static function finaliseRestore(array $job, array $capture): array {
        self::forgetCachedOptions();

        $restored = Finalise::restore($capture, (string) $job['source']['prefix']);
        self::forgetCachedOptions();

        $job['progress']['finalise_restored'] = true;

        $job['result']['finalise'] = $restored['steps'];
        $job['result']['operator'] = $restored['operator'];
        foreach ($restored['errors'] as $error) {
            $job['warnings'][] = (string) $error;
        }

        /* WHAT THE RESTORE ITSELF REMOVED, carried to the verification stage.
           Finalise deletes the source's `wpcursor%` options on purpose and puts
           this install's own back, which normally leaves the options table a
           few rows shorter than the source it was copied from. Verification
           counts rows and cannot see the difference between that and a clone
           that dropped something, so it is told. Kept on the job rather than
           recomputed later because the two stages can be separate requests and
           the only moment this number is knowable is the one it is taken in.
           ADDED to what the earlier restore recorded (see the note on the swap
           stage's call): that one is where the source's options are actually
           deleted, and this call's own delta is usually nothing — but it is not
           guaranteed to be, so both are counted. */
        $job['progress']['options_delta'] = (int) ($job['progress']['options_delta'] ?? 0)
            + (int) ($restored['options_delta'] ?? 0);

        return $job;
    }

    /**
     * Re-encrypt the source's PHP snippets under this install's key.
     *
     * @see Migration\Snippets for why this is necessary at all.
     */
    private static function rekeySnippets(array $job): array {
        /* Nothing to do on a site with no unreadable rows — which is every
           destination whose source never encrypted a snippet, and a job being
           retried after this step already ran. Checked before the network call
           so the common case costs one query and no round trip. */
        $dead = Snippets::unreadable();
        if (!$dead) {
            $job['progress']['rekey']['state'] = 'done';
            return $job;
        }

        $attempt = (int) ($job['progress']['rekey']['attempts'] ?? 0) + 1;
        $job['progress']['rekey']['attempts'] = $attempt;

        $answer = Relay::call((string) $job['key'], 'snippets.plain', []);

        if (empty($answer['ok'])) {
            /* THE SOURCE'S REASON, OR NONE — never the RELAY's.
             *
             * A 400 from the backend is a decision about the request, not an
             * answer from the source, and its wording is written for a
             * developer. The one that actually happens is the deploy window
             * this change creates: plugin updated, backend not, so
             * `snippets.plain` is not on the relay allowlist yet and
             * relayMigrationOp answers `invalid_op` — which reached the site
             * owner as "3 code snippets could not be re-keyed for this install
             * (That is not a migration operation)". True, and unusable.
             *
             * 4xx is the relay refusing; anything else (a timeout, a 5xx, no
             * response at all) is the source not answering, which is a state
             * worth naming. */
            $status  = (int) ($answer['status'] ?? 0);
            $relayed = $status >= 400 && $status < 500;
            $reason  = ($relayed || $answer['message'] === '')
                ? __('the source could not be reached', 'ai-agent-for-wpos')
                : (string) $answer['message'];

            $message = sprintf(
                /* translators: 1: number of snippets, 2: the reason. */
                _n(
                    '%1$d code snippet could not be re-keyed for this install (%2$s), so it will not run here. Re-save it from the snippets screen to fix it.',
                    '%1$d code snippets could not be re-keyed for this install (%2$s), so they will not run here. Re-save them from the snippets screen to fix it.',
                    count($dead),
                    'ai-agent-for-wpos'
                ),
                count($dead),
                $reason
            );
            return self::rekeyNotDone($job, $attempt, $message);
        }

        $items  = (array) ($answer['data']['items'] ?? []);
        $result = Snippets::importPlain($items);
        /* `ok` is absent from a Snippets that predates it, which only ever
           answered after writing everything it could. */
        $importOk = !array_key_exists('ok', (array) $result) || !empty($result['ok']);

        $oversize = array_values((array) ($answer['data']['oversize'] ?? []));

        $job['result']['snippets'] = [
            'rekeyed'  => (int) $result['rekeyed'],
            /* Named on the SOURCE as already unreadable there — those were
               broken before this migration started, and saying so is what stops
               the user looking for the fault on the wrong site. */
            'broken'   => array_values((array) ($answer['data']['broken'] ?? [])),
            /* And the ones that are fine over there and too large to carry.
               A different fault needing different advice — see the warning
               below. */
            'oversize' => $oversize,
            'missing'  => $result['missing'],
        ];

        /* TOO BIG TO CARRY IS NOT THE SAME FAULT AS TOO OLD TO READ, and it
           gets said first so the generic sentence below does not claim it.
           These snippets decrypt perfectly on the source; "re-save them there"
           fixes nothing, and a second migration stops at the same rows. The
           only thing that helps is knowing they were never sent. */
        if ($oversize) {
            $job['warnings'][] = sprintf(
                /* translators: %s: a list of snippet names. */
                __('These code snippets were too large to carry and were not copied: %s. They are unchanged on the site you copied from. Copy their code across by hand.', 'ai-agent-for-wpos'),
                implode(', ', array_slice($oversize, 0, 6))
            );
        }

        /* What is STILL unreadable after the re-key. Asked again rather than
           inferred from the counts: the answer that matters is the state of
           this install, not the arithmetic of what was attempted.
           Minus the oversize rows, which are already named above and would
           otherwise be reported twice under two different explanations. */
        $stillDead = array_values(array_diff(Snippets::unreadable(), $oversize));

        /* Split by whose fault it is. `broken` rows were already dead on the
           source — no re-key and no second migration can bring them back, so
           they stay a warning. Anything else still unreadable here is this
           migration's failure, and so is an import that could not write. */
        $broken = array_values((array) ($answer['data']['broken'] ?? []));
        $lost   = self::rekeyLost($stillDead, $oversize, $broken);

        if ($stillDead && !$lost) {
            $job['warnings'][] = self::snippetsLostMessage($stillDead);
        }

        if ($lost || !$importOk) {
            $names = $lost ?: array_values(array_merge(
                (array) ($result['failed'] ?? []),
                (array) ($result['missing'] ?? [])
            ));
            $detail = implode('; ', array_slice((array) ($result['errors'] ?? []), 0, 3));
            $message = self::snippetsLostMessage($names ?: $dead)
                . ($detail !== '' ? ' (' . $detail . ')' : '');
            return self::rekeyNotDone($job, $attempt, $message);
        }

        $job['progress']['rekey']['state'] = 'done';
        return $job;
    }

    /**
     * A re-key that did not complete: again, or — out of attempts — recorded
     * so the run finishes everything else and then reports failed.
     */
    private static function rekeyNotDone(array $job, int $attempt, string $message): array {
        if ($attempt < self::REKEY_ATTEMPTS) {
            $job['progress']['rekey']['state'] = 'retry';
            $job['progress']['rekey']['last']  = $message;
            /* A short breath before the next attempt; the relay has already
               retried inside this one. */
            sleep(2);
            return $job;
        }
        $job['progress']['rekey']['state'] = 'failed';
        $job['rekey_failed'] = $message;
        $job['warnings'][]   = $message;
        return $job;
    }

    /**
     * The snippets that are still unreadable through this migration's fault.
     * Pure.
     *
     * @return array<int,string>
     */
    public static function rekeyLost(array $stillDead, array $oversize, array $broken): array {
        return array_values(array_diff($stillDead, $oversize, $broken));
    }

    /**
     * The sentence for snippets whose code did not survive the copy.
     *
     * ONE STRING, and it lives here because the legacy engine says the same
     * thing (see Chat\TransferApi::importPayload). It used to be written twice
     * with different endings — "then migrate again" against "then run the
     * migration again" — which is two entries for a translator to keep in step
     * for one condition, and two chances for them to drift apart.
     *
     * @param array<int,string> $names
     */
    public static function snippetsLostMessage(array $names): string {
        return sprintf(
            /* translators: %s: a comma-separated list of snippet names. */
            __('These code snippets did not survive the copy and will not run here: %s. Their code is on the site you copied from. Re-save each one there, then run the migration again.', 'ai-agent-for-wpos'),
            implode(', ', array_slice($names, 0, 6))
        );
    }

    /* --------------------------------------------------------- verification */

    private static function stageVerification(array $job): array {
        /* Every file the source named, compared against this disk one by one.
           Not two counters — the names of what is missing, so a failure says
           WHICH files rather than how many. */
        $audit = FileReceiver::auditExpected(25, array_values((array) ($job['vanished_files'] ?? [])));

        /* And a sample compared by checksum, which is the only thing that
           catches bytes corrupted in transit without the length changing. */
        $checksums = self::verifyChecksums($job);

        $expected = [
            'tables'        => [],
            'files'         => (int) $job['source']['files'],
            'bytes'         => (int) $job['source']['bytes'],
            'files_present' => (int) $audit['present'],
            'bytes_present' => (int) $audit['present_bytes'],
            'audit'         => $audit,
            'checksums'     => $checksums,
            'sourceUrl'     => (string) $job['source']['site_url'],
            'prefix'        => (string) $job['source']['prefix'],
            /* The rows the finalise stage deleted on purpose — see the note
               where this is recorded. Negative, and it applies to the options
               table alone, which is why the table is named alongside it rather
               than left for the verifier to guess. */
            'options_table' => $GLOBALS['wpdb']->options,
            'options_delta' => (int) ($job['progress']['options_delta'] ?? 0),
            /* Files the source listed and then deleted before they were
               fetched — see recordVanished(). Not missing from the copy: gone
               from the source. The total says whether the list is complete. */
            'vanished_files'       => array_values((array) ($job['vanished_files'] ?? [])),
            'vanished_files_total' => (int) ($job['vanished_files_total'] ?? count((array) ($job['vanished_files'] ?? []))),
        ];

        foreach ((array) $job['source']['tables'] as $entry) {
            $expected['tables'][(string) $entry['name']] = [
                'local'   => (string) ($entry['local'] ?? $entry['name']),
                'rows'    => (int) ($entry['exact'] ?? $entry['rows']),
                'columns' => (int) ($entry['columns'] ?? 0),
            ];
            if (isset($entry['copied'])) {
                $expected['tables'][(string) $entry['name']]['copied'] = (int) $entry['copied'];
            }
        }

        $verified = Verifier::run($expected);
        $job['result']['verification'] = $verified;

        if (!$verified['ok']) {
            $failed = [];
            foreach ($verified['checks'] as $check) {
                if (!$check['ok'] && $check['severity'] === 'critical') {
                    $failed[] = (string) $check['detail'];
                }
            }
            /* NOT reported as done. A migration that cannot prove itself has
               not finished, whatever stage the code reached — this is the whole
               reason the stage exists. */
            return self::fail($job, sprintf(
                /* translators: %s: a list of failed checks. */
                __('The migration finished copying but did not pass its checks: %s', 'ai-agent-for-wpos'),
                implode('; ', array_slice($failed, 0, 4))
            ));
        }

        /* THE SNIPPETS THAT COULD NOT BE RE-KEYED, said as the outcome rather
           than as one warning among many — see stageFinalising. Everything
           else has landed and been verified, which the sentence says too. */
        if (!empty($job['rekey_failed'])) {
            return self::fail($job, sprintf(
                /* translators: %s: which snippets and why. */
                __('Everything else was copied and checked, but the site will not work as it should: %s', 'ai-agent-for-wpos'),
                (string) $job['rekey_failed']
            ));
        }

        $job['state']    = 'done';
        $job['stage']    = 'done';
        $job['finished'] = time();

        return $job;
    }

    /**
     * Compare a sample of arrived files against the source's checksums.
     *
     * @return array{checked:int,matched:int,mismatched:array<int,string>,available:bool}
     */
    private static function verifyChecksums(array $job): array {
        $local = FileReceiver::sampleChecksums(40, array_values((array) ($job['vanished_files'] ?? [])));
        if (!$local) {
            return ['checked' => 0, 'matched' => 0, 'mismatched' => [], 'available' => false];
        }

        $answer = Relay::call((string) $job['key'], 'files.hash', ['paths' => array_keys($local)]);
        if (!$answer['ok'] || empty($answer['data']['hashes'])) {
            /* A source that cannot hash is not a failed migration — it is one
               fewer proof. Reported as unavailable so the summary does not
               claim a check that never ran. */
            return ['checked' => 0, 'matched' => 0, 'mismatched' => [], 'available' => false];
        }

        $remote     = (array) $answer['data']['hashes'];
        $checked    = 0;
        $matched    = 0;
        $mismatched = [];

        foreach ($local as $path => $hash) {
            if (!isset($remote[$path]) || $remote[$path] === null) {
                continue;
            }
            $checked++;
            if (hash_equals((string) $remote[$path], (string) $hash)) {
                $matched++;
                continue;
            }
            if (count($mismatched) < 10) {
                $mismatched[] = (string) $path;
            }
        }

        return ['checked' => $checked, 'matched' => $matched, 'mismatched' => $mismatched, 'available' => true];
    }

    /* ----------------------------------------------------- the source's code */

    /**
     * Record what the source runs, then switch it off in the copy — before
     * the copy goes live.
     *
     * Read from the SHADOW tables, which is the whole point: nothing has ever
     * loaded a plugin or executed a snippet out of them, so what they say is
     * exactly what the source had. Recorded to disk before a single value is
     * changed, so a runner that dies in between resumes with the source's
     * values and not with the neutral ones it had begun writing.
     *
     * @return array{ok:bool, job:array, message:string}
     */
    private static function holdSourceCode(array $job): array {
        global $wpdb;

        $capture = Finalise::readCapture();
        $self    = (string) ($capture['active_plugin_self'] ?? '');

        $present  = DbWriter::existingTables();
        $options  = self::shadowFor($job, (string) $wpdb->options);
        $snippets = self::shadowFor($job, self::snippetsTableName());

        /* Already swapped — a retried tick whose rename landed before the job
           was written. The live tables already hold the neutral values. */
        if ($options === '' || empty($present[$options])) {
            return ['ok' => true, 'job' => $job, 'message' => ''];
        }

        if (!isset($job['progress']['held_code']) || !is_array($job['progress']['held_code'])) {
            $names = self::CODE_OPTIONS;
            $rows  = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT option_name, option_value, autoload FROM %i'
                    . ' WHERE option_name IN (' . implode(', ', array_fill(0, count($names), '%s')) . ')',
                    $options,
                    ...$names
                ),
                ARRAY_A
            );
            if (!is_array($rows)) {
                return ['ok' => false, 'job' => $job, 'message' => (string) $wpdb->last_error ?: 'the copied settings could not be read'];
            }

            $held = [];
            foreach ($rows as $row) {
                $held[(string) $row['option_name']] = [
                    'value'    => (string) $row['option_value'],
                    'autoload' => (string) ($row['autoload'] ?? 'yes'),
                ];
            }
            $job['progress']['held_code'] = ['rows' => $held, 'self' => $self];

            /* THE SOURCE'S SNIPPET SWITCHES, from the same untouched copy — the
               truth the re-key and restoreActiveState put back at the end. */
            if ($snippets !== '' && !empty($present[$snippets])) {
                $state = $wpdb->get_results(
                    $wpdb->prepare("SELECT name, is_active FROM %i WHERE language = 'php'", $snippets),
                    ARRAY_A
                );
                $active = [];
                foreach ((array) $state as $row) {
                    $name = (string) ($row['name'] ?? '');
                    if ($name !== '') {
                        $active[$name] = (int) !empty($row['is_active']);
                    }
                }
                $job['progress']['snippet_active'] = $active;
            }

            self::write($job);
        }

        foreach (self::neutralCodeOptions($self) as $name => $value) {
            if ($value === null) {
                $ok = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s', $options, $name));
            } else {
                $ok = $wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes')
                     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                    $options,
                    $name,
                    $value
                ));
            }
            if ($ok === false) {
                return ['ok' => false, 'job' => $job, 'message' => (string) $wpdb->last_error ?: 'the copied settings could not be prepared'];
            }
        }

        /* And the source's PHP snippets, which hold the source's ciphertext
           until the re-key: every request that ran one would fail its
           integrity check and earn a strike towards being switched off for
           good. Off until the end, then back exactly as the source had them. */
        if ($snippets !== '' && !empty($present[$snippets])) {
            $ok = $wpdb->query($wpdb->prepare("UPDATE %i SET is_active = 0 WHERE language = 'php' AND is_active = 1", $snippets));
            if ($ok === false) {
                return ['ok' => false, 'job' => $job, 'message' => (string) $wpdb->last_error ?: 'the copied snippets could not be paused'];
            }
        }

        return ['ok' => true, 'job' => $job, 'message' => ''];
    }

    /**
     * What stands in for the source's code options between the swap and the
     * end of the file stage. Pure. Null means "no row at all".
     *
     * @return array<string,?string> raw (serialized) option values.
     */
    public static function neutralCodeOptions(string $self): array {
        return [
            'active_plugins' => serialize($self !== '' ? [$self] : []),
            'template'       => self::NO_THEME,
            'stylesheet'     => self::NO_THEME,
            'current_theme'  => self::NO_THEME,
            /* A switch the source had pending would fire its theme's
               activation hooks against the neutral theme. */
            'theme_switched' => null,
        ];
    }

    /**
     * Put the source's code options back, once every file is here.
     *
     * The audit comes first. A plugin or theme whose files did not all
     * arrive is exactly what this whole hold exists to keep from loading, so
     * rather than switch it on half-present, the run stops and says which —
     * with nothing switched on, which is the state a second run can finish
     * from.
     */
    private static function activateSourceCode(array $job): array {
        global $wpdb;

        $held = $job['progress']['held_code'] ?? null;
        if (!is_array($held)) {
            /* A job that swapped before the hold existed: its code options
               went live at the swap, as they always did, and there is nothing
               to put back. */
            $job['progress']['code_active'] = true;
            return $job;
        }

        $rows = (array) ($held['rows'] ?? []);
        $self = (string) ($held['self'] ?? '');

        $vanished = array_values((array) ($job['vanished_files'] ?? []));
        $audit    = FileReceiver::auditExpected(200000, $vanished);
        /* Excused here as well as by the audit: a file the source deleted
           mid-copy is not one a plugin is missing. */
        $short = array_values(array_diff(self::auditedPaths($audit), $vanished));

        $plan = self::activationPlan($rows, $self, $short);

        /* AN INSTALL THAT DID NOT COPY CODE (the WordPress.org edition) gets
           the source's plugin list and theme pointing at folders that may not
           be here. Every one that is missing is left switched off, the theme
           falls back to one that is installed, and both are named in the
           result so the user can install them by hand. See reconcileMissingCode(). */
        if (!Discovery::carriesCode()) {
            $plan = self::reconcileMissingCode($plan);
            $job['result']['install_manually'] = $plan['missing'];
            $names = array_merge((array) $plan['missing']['plugins'], (array) $plan['missing']['themes']);
            if ($names) {
                $job['warnings'][] = sprintf(
                    /* translators: %s: a comma-separated list of plugin files and theme folders. */
                    __('Plugins and themes are not copied by this edition. These were active on the source and are not installed here, so they were left off. Install and activate them by hand: %s', 'ai-agent-for-wpos'),
                    implode(', ', array_slice($names, 0, 20))
                );
            }
        }

        if ($plan['incomplete']) {
            return self::fail($job, sprintf(
                /* translators: %s: a list of plugin and theme folders. */
                __('Not every file of %s arrived, so they were not switched on — a plugin or theme loaded with files missing can take the whole site down, or be switched off by WordPress for good. Nothing else was changed. Run the migration again to finish copying them.', 'ai-agent-for-wpos'),
                implode(', ', array_slice($plan['incomplete'], 0, 6))
            ));
        }

        foreach ($plan['write'] as $name => $row) {
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
                $name,
                (string) $row['value'],
                (string) $row['autoload']
            ));
            if ($ok === false) {
                return self::fail($job, sprintf(
                    /* translators: 1: an option name, 2: the database error. */
                    __('The copied site could not be switched on (%1$s: %2$s).', 'ai-agent-for-wpos'),
                    $name,
                    (string) $wpdb->last_error
                ));
            }
        }
        foreach ($plan['delete'] as $name) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $name));
        }

        /* Raw rows, so the cache is told — and so is WordPress's own list of
           which plugins and themes are installed, which this request read
           before any of them were. */
        self::forgetCachedOptions();
        if (function_exists('wp_clean_plugins_cache')) {
            wp_clean_plugins_cache(false);
        }
        if (function_exists('wp_clean_themes_cache')) {
            wp_clean_themes_cache(false);
        }

        $job['progress']['code_active'] = true;
        $job['result']['code_activated'] = [
            'plugins' => count((array) $plan['plugins']),
            'theme'   => (string) $plan['theme'],
        ];

        /* The rest runs in a fresh request, which loads the plugin set the
           site will actually have. */
        $job['yield'] = true;
        return $job;
    }

    /**
     * What to write back, and what is not ready to be. Pure.
     *
     * @param  array<string,array{value:string,autoload:string}> $rows  held source options.
     * @param  array<int,string> $short paths (relative to wp-content) the audit found
     *                                  missing or the wrong size.
     * @return array{write:array<string,array{value:string,autoload:string}>,
     *               delete:array<int,string>, incomplete:array<int,string>,
     *               plugins:array<int,string>, theme:string}
     */
    public static function activationPlan(array $rows, string $self, array $short): array {
        $plugins = [];
        if (isset($rows['active_plugins'])) {
            $decoded = @unserialize((string) $rows['active_plugins']['value'], ['allowed_classes' => false]);
            if (is_array($decoded)) {
                foreach ($decoded as $plugin) {
                    if (!is_string($plugin) || $plugin === '') {
                        continue;
                    }
                    /* The SOURCE's copy of this plugin, under its folder name.
                       Its directory never crosses (Discovery::pathIsCarried),
                       so when the two installs name the folder differently the
                       entry points at nothing — this install's own `$self`
                       below is the plugin that stands in for it. */
                    if ($self !== '' && $plugin !== $self && basename($plugin) === basename($self)) {
                        continue;
                    }
                    $plugins[] = $plugin;
                }
            }
        }
        if ($self !== '' && !in_array($self, $plugins, true)) {
            $plugins[] = $self;
        }
        $plugins = array_values(array_unique($plugins));

        $write = [
            'active_plugins' => [
                'value'    => serialize($plugins),
                'autoload' => (string) ($rows['active_plugins']['autoload'] ?? 'yes'),
            ],
        ];
        $delete = ['theme_switched', 'theme_switched_via_customizer'];

        foreach (['template', 'stylesheet', 'current_theme', 'sidebars_widgets'] as $name) {
            if (isset($rows[$name])) {
                $write[$name] = [
                    'value'    => (string) $rows[$name]['value'],
                    'autoload' => (string) ($rows[$name]['autoload'] ?? 'yes'),
                ];
            } elseif ($name !== 'sidebars_widgets') {
                /* The source had no such row — so neither may the copy, rather
                   than keep the stand-in. */
                $delete[] = $name;
            }
        }

        /* Which folders under wp-content each of those needs whole. This
           plugin's own is left out: it is already running, whatever the audit
           says about it. */
        $roots = [];
        $selfRoot = $self !== '' ? self::pluginRoot($self) : '';
        foreach ($plugins as $plugin) {
            $root = self::pluginRoot($plugin);
            if ($root !== '' && $root !== $selfRoot) {
                $roots[$root] = true;
            }
        }
        $theme = '';
        foreach (['template', 'stylesheet'] as $name) {
            $slug = isset($rows[$name]) ? trim((string) $rows[$name]['value']) : '';
            if ($slug !== '' && strpos($slug, '..') === false) {
                $roots['themes/' . $slug] = true;
                $theme = $name === 'stylesheet' ? $slug : ($theme ?: $slug);
            }
        }

        $incomplete = [];
        foreach (array_keys($roots) as $root) {
            foreach ($short as $path) {
                $path = ltrim((string) $path, '/');
                if ($path === $root || strpos($path, $root . '/') === 0) {
                    $incomplete[] = $root;
                    break;
                }
            }
        }

        return [
            'write'      => $write,
            'delete'     => array_values(array_unique($delete)),
            'incomplete' => $incomplete,
            'plugins'    => $plugins,
            'theme'      => $theme,
        ];
    }

    /**
     * The activation plan, minus what is not on this disk. For an install that
     * does not copy code (Discovery::carriesCode() false).
     *
     * Plugins whose main file is not installed here are dropped from
     * `active_plugins`. A template or stylesheet with no folder here falls back
     * to this install's own theme from before the clone (Finalise::capture),
     * then WP_DEFAULT_THEME, then any installed theme, so the site is never
     * left pointing at a stylesheet that is not there.
     *
     * @return array the plan, plus missing{plugins:string[], themes:string[], theme_fallback:string}
     */
    public static function reconcileMissingCode(array $plan): array {
        $missing = ['plugins' => [], 'themes' => [], 'theme_fallback' => ''];

        $kept = [];
        foreach ((array) $plan['plugins'] as $plugin) {
            $plugin = (string) $plugin;
            if (strpos($plugin, '..') === false && is_file(WP_PLUGIN_DIR . '/' . $plugin)) {
                $kept[] = $plugin;
            } else {
                $missing['plugins'][] = $plugin;
            }
        }
        $plan['plugins'] = $kept;
        $plan['write']['active_plugins']['value'] = serialize($kept);

        $themeHere = static function (string $slug): bool {
            return $slug !== '' && strpos($slug, '..') === false && strpos($slug, '/') === false
                && is_file(get_theme_root($slug) . '/' . $slug . '/style.css');
        };
        /* Raw option values: a theme slug is stored as a plain string, but
           read it defensively in case something serialized it. */
        $readHeld = static function (string $name) use ($plan): string {
            $value = (string) ($plan['write'][$name]['value'] ?? '');
            $plain = @unserialize($value, ['allowed_classes' => false]);
            return is_string($plain) ? $plain : $value;
        };

        $template   = $readHeld('template');
        $stylesheet = $readHeld('stylesheet');
        $broken     = [];
        foreach (array_unique(array_filter([$template, $stylesheet])) as $slug) {
            if (!$themeHere($slug)) {
                $broken[] = $slug;
            }
        }

        if ($broken || $template === '' || $stylesheet === '') {
            $missing['themes'] = $broken;

            $capture   = Finalise::readCapture();
            $fallbacks = [
                (string) ($capture['theme']['stylesheet'] ?? ''),
                defined('WP_DEFAULT_THEME') ? (string) WP_DEFAULT_THEME : '',
            ];
            foreach ((array) @scandir(get_theme_root()) as $dir) {
                $fallbacks[] = (string) $dir;
            }

            $chosen = '';
            $parent = '';
            foreach ($fallbacks as $slug) {
                if ($slug === '' || $slug[0] === '.' || !$themeHere($slug)) {
                    continue;
                }
                $parent = (string) wp_get_theme($slug)->get_template();
                if ($parent !== '' && $parent !== $slug && !$themeHere($parent)) {
                    continue;
                }
                $chosen = $slug;
                break;
            }

            if ($chosen !== '') {
                $autoload = (string) ($plan['write']['stylesheet']['autoload'] ?? 'yes');
                $plan['write']['template']      = ['value' => $parent !== '' ? $parent : $chosen, 'autoload' => $autoload];
                $plan['write']['stylesheet']    = ['value' => $chosen, 'autoload' => $autoload];
                $plan['write']['current_theme'] = ['value' => (string) wp_get_theme($chosen)->get('Name'), 'autoload' => $autoload];
                $plan['delete'] = array_values(array_diff((array) $plan['delete'], ['template', 'stylesheet', 'current_theme']));
                $plan['theme']  = $chosen;
                $missing['theme_fallback'] = $chosen;
            }
        }

        /* Nothing outside uploads and fonts was copied, so nothing there can
           be half-present: only roots this install writes can be incomplete. */
        $plan['incomplete'] = array_values(array_filter((array) $plan['incomplete'], static function ($root) {
            return Discovery::rootIsCarried((string) $root);
        }));
        $plan['missing'] = $missing;

        return $plan;
    }


    /** `plugins/<dir>` for `dir/file.php`, `plugins/file.php` for a single-file plugin. */
    private static function pluginRoot(string $plugin): string {
        $plugin = ltrim(str_replace('\\', '/', $plugin), '/');
        if ($plugin === '' || strpos($plugin, '..') !== false) {
            return '';
        }
        $dir = dirname($plugin);
        return 'plugins/' . ($dir === '.' || $dir === '' ? $plugin : $dir);
    }

    /**
     * The paths an audit found missing or short, whatever shape the audit
     * reports them in. Pure.
     *
     * @return array<int,string>
     */
    public static function auditedPaths(array $audit): array {
        $out = [];
        foreach ((array) ($audit['missing'] ?? []) as $path) {
            $out[] = (string) $path;
        }
        foreach ((array) ($audit['wrong_size'] ?? []) as $entry) {
            $path = is_array($entry) ? (string) ($entry['path'] ?? '') : (string) $entry;
            /* "path (12 bytes, expected 34)" */
            $cut  = strrpos($path, ' (');
            $out[] = $cut === false ? $path : substr($path, 0, $cut);
        }
        return array_values(array_filter($out, 'strlen'));
    }

    /** The shadow table a live table is being rebuilt in, or '' once it is live. */
    private static function shadowFor(array $job, string $final): string {
        foreach ((array) ($job['source']['tables'] ?? []) as $entry) {
            if ((string) ($entry['final'] ?? '') === $final) {
                $local = (string) ($entry['local'] ?? '');
                return ($local !== '' && $local !== $final) ? $local : '';
            }
        }
        return '';
    }

    private static function snippetsTableName(): string {
        return class_exists(\WPOS\Database\Schema::class)
            ? (string) \WPOS\Database\Schema::snippetsTable()
            : '';
    }

    /**
     * Make WordPress forget every option it has read.
     *
     * The swap and everything after it write options as raw SQL, which the
     * object cache cannot see. `wp_cache_flush()` empties it — the in-memory
     * one this request holds and a persistent one (Redis, Memcached) other
     * requests share — and the named deletes cover a drop-in whose flush is a
     * no-op or scoped to another group.
     */
    private static function forgetCachedOptions(): void {
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        if (function_exists('wp_cache_delete')) {
            foreach (array_merge(['alloptions', 'notoptions', 'siteurl', 'home', 'cron'], self::CODE_OPTIONS) as $name) {
                wp_cache_delete($name, 'options');
            }
        }
    }

    /* ------------------------------------------------------------- helpers */

    /**
     * Why a source could not be read, as a sentence rather than a bracket
     * around one.
     *
     * The relay hands back the backend's own words where it has them — "This
     * migration key is already being used to copy that site somewhere else",
     * "This site is not connected to WPOS" — and each of those is a whole
     * sentence written for the person who will read it. Wrapping one in "The
     * site being copied could not be read (…)" put a capital letter and a full
     * stop inside a parenthesis, and described a key problem as a read
     * problem, which is the wrong thing to go and check.
     *
     * A FRAGMENT STILL NEEDS THE FRAME. "the migration relay answered 502"
     * says nothing on its own about what was being attempted, so it keeps the
     * sentence around it. The shape of the message decides which it gets.
     */
    private static function sourceReadError(string $reason): string {
        $reason = trim($reason);
        if ($reason === '') {
            return __('The site being copied could not be read.', 'ai-agent-for-wpos');
        }

        /* A sentence: opens with a capital and closes with terminal
           punctuation. The letter test is skipped for scripts that have no
           case at all, where upper and lower are the same character. */
        $first  = mb_substr($reason, 0, 1);
        $cased  = mb_strtoupper($first) !== mb_strtolower($first);
        $opens  = !$cased || $first === mb_strtoupper($first);
        $closes = preg_match('/[.!?]$/u', $reason) === 1;
        if ($opens && $closes) {
            return $reason;
        }

        return sprintf(
            /* translators: %s: the reason the source could not be read. */
            __('The site being copied could not be read (%s).', 'ai-agent-for-wpos'),
            $reason
        );
    }

    private static function fail(array $job, string $message): array {
        $job['errors'][] = $message;
        self::logSafely('site_clone_failed', ['message' => $message, 'stage' => (string) $job['stage']]);
        return self::markFailed($job);
    }

    /**
     * End a run, remembering WHERE it ended.
     *
     * `stage` is overwritten with the word 'failed', which is the right answer
     * for every reader asking what state the job is in and the wrong one for
     * the only reader asking how far it got. Losing it left the progress bar
     * with nothing to report — and a bar with nothing to report used to draw
     * itself full. Captured once: a second failure inside the teardown of the
     * first must not move the mark.
     */
    private static function markFailed(array $job): array {
        if (empty($job['failed_at']) && (string) $job['stage'] !== 'failed') {
            $job['failed_at'] = (string) $job['stage'];
        }
        $job['state']    = 'failed';
        $job['stage']    = 'failed';
        $job['finished'] = time();
        return $job;
    }

    /**
     * Has this run failed often enough to stop?
     *
     * Called from a step that has just failed, so this step is counted.
     *
     * IN A ROW, NOT EVER. It used to be every error the job had ever
     * recorded, against a limit of twenty-five, never reset — so a large site
     * that had a blip every few minutes over a three-hour copy died at a
     * random point with the source perfectly healthy, and the bigger the site
     * the more certainly it died. The failure being guarded against is a
     * source that has GONE AWAY, which fails every step one after another; a
     * step that succeeds in between proves it has not. A much larger ceiling
     * on the lifetime total stays as the backstop for a source that
     * alternates for ever.
     */
    private static function tooManyFailures(array $job): bool {
        return self::failureVerdict(
            (int) ($job['fail_streak'] ?? 0) + 1,
            (int) ($job['error_total'] ?? 0) + 1
        );
    }

    /** The rule itself, pure. `$streak` and `$total` include the step being judged. */
    public static function failureVerdict(int $streak, int $total): bool {
        return $streak >= self::MAX_CONSECUTIVE_FAILURES || $total >= self::MAX_TOTAL_FAILURES;
    }

    /**
     * A step that could not do its work: record it, and stop the run if that
     * was one too many.
     *
     * A RATE LIMIT IS NOT A FAILURE. Relay has already waited it out for as
     * long as it allows and hands back `rate_limited`; the step is simply
     * tried again, and only a limiter that keeps saying no for
     * MAX_THROTTLED_STEPS steps in a row is counted against the run.
     */
    private static function stepFailed(array $job, array $answer, string $retryMessage, string $giveUpMessage): array {
        if (!empty($answer['rate_limited'])) {
            $job['step_outcome']    = 'throttled';
            $job['throttle_streak'] = (int) ($job['throttle_streak'] ?? 0) + 1;
            if ($job['throttle_streak'] < self::MAX_THROTTLED_STEPS) {
                return $job;
            }
            $job['throttle_streak'] = 0;
            $retryMessage = $retryMessage !== '' ? $retryMessage : (string) ($answer['message'] ?? '');
        }

        $job['step_outcome'] = 'failed';
        if ($retryMessage !== '') {
            $job['errors'][] = $retryMessage;
        }
        if (self::tooManyFailures($job)) {
            return self::fail($job, $giveUpMessage);
        }
        return $job;
    }

    /**
     * Bookkeeping after every step, in run(): which counters it moved.
     *
     * A step that added no error and was not throttled made progress, and
     * resets the in-a-row counts. The errors list is kept to its most recent
     * lines — `error_total` is the count — so a long run's job record, which
     * every status poll reads, does not grow a line per blip for ever.
     */
    private static function settleStep(array $job): array {
        $outcome = (string) ($job['step_outcome'] ?? '');
        unset($job['step_outcome']);

        $errors = (array) ($job['errors'] ?? []);
        $seen   = (int) ($job['errors_seen'] ?? 0);
        $added  = max(0, count($errors) - $seen);

        if ($added > 0) {
            $job['error_total'] = (int) ($job['error_total'] ?? 0) + $added;
        }

        if ($outcome === 'throttled' && $added === 0) {
            // Neither progress nor failure: the backend asked for patience.
        } elseif ($outcome === 'failed' || $added > 0) {
            /* Any step that recorded an error failed, whether or not it went
               through stepFailed() to say so. */
            $job['fail_streak'] = (int) ($job['fail_streak'] ?? 0) + 1;
        } else {
            $job['fail_streak']     = 0;
            $job['throttle_streak'] = 0;
        }

        if (count($errors) > self::KEEP_ERRORS) {
            $errors = array_slice($errors, -self::KEEP_ERRORS);
        }
        $job['errors']      = $errors;
        $job['errors_seen'] = count($errors);

        return $job;
    }

    /**
     * Where a source's manifest sends this run. Pure.
     *
     *   clone       a MySQL source that listed its tables;
     *   handoff     a source this engine cannot read — SQLite, said outright
     *               by `db_engine`, or (from a source too old to say) no
     *               tables at all — handed to the entity-level engine;
     *   unreadable  a source that says it is MySQL and could not list its
     *               tables: a failure on the far side, to try again, NEVER a
     *               reason to switch engines;
     *   malformed   not a manifest.
     */
    public static function sourceRoute(array $manifest): string {
        if (empty($manifest['site_url'])) {
            return 'malformed';
        }

        $engine = strtolower((string) ($manifest['db_engine'] ?? ''));
        if ($engine === 'sqlite') {
            return 'handoff';
        }
        if (!empty($manifest['tables']) && is_array($manifest['tables'])) {
            return 'clone';
        }
        if ($engine !== '' || (array_key_exists('db_ok', $manifest) && empty($manifest['db_ok']))) {
            return 'unreadable';
        }
        return 'handoff';
    }

    /** Was a keyless shadow table written to beyond what the cursor knows? Pure. */
    public static function keylessNeedsRestart(int $recorded, int $actual): bool {
        return $actual !== $recorded;
    }

    /** Housekeeping once a run has ended, either way. */
    private static function finish(array $job): void {
        FileReceiver::cleanWorkspace();

        /* HANDED TO THE ENTITY ENGINE — see stagePreparing. Done here, after
           run() has written the record for the last time, in this order:

           1. The clone record goes. While it exists, /transfer/status
              answers about the clone (a failed one, which the screen would
              announce as "did not start") and /transfer/run sends every kick
              to CloneJob::run, which refuses it as "already finished" — so
              the legacy job could only ever have been started by cron.
           2. THEN the legacy job is queued, so its own loopback dispatch
              reaches Job::run and its status is the only one on this site.

           The legacy engine reads the source itself by key — no payload is
           spooled — which is right for 'migrate' and 'copy', the two modes
           whose licence has not moved. A 'move' never reaches here: Bridge
           prefetches it the legacy way when the source has no tables. */
        if (!empty($job['handoff'])) {
            wp_delete_file(self::jobPath());
            $legacy = \WPOS\Chat\Transfer\Job::queue(
                (string) $job['key'],
                null,
                ['mode' => (string) $job['mode']]
            );
            self::logSafely('site_clone_handoff', [
                'queued' => !empty($legacy['queued']),
                'message' => (string) ($legacy['message'] ?? ''),
            ]);
            return;
        }

        if ((string) $job['state'] === 'done') {
            Finalise::clearCapture();
        }

        self::logSafely('site_clone_' . (string) $job['state'], [
            'tables' => count((array) ($job['source']['tables'] ?? [])),
            'rows'   => (int) ($job['progress']['db']['rows'] ?? 0),
            'files'  => (int) ($job['progress']['files']['files_done'] ?? 0),
        ]);
    }

    /**
     * `Security::logEvent` writes to the database, which for most of this run
     * is either being replaced or has just been. A logging call is never worth
     * failing a migration for.
     */
    private static function logSafely(string $event, array $data): void {
        try {
            Security::logEvent($event, $data);
        } catch (\Throwable $e) {
            // Nothing to do: the run matters, its log line does not.
        }
    }

    /* -------------------------------------------------------------- lock */

    /**
     * Claim the run, atomically, for the whole of this request.
     *
     * A kernel lock now — see RunLock for the three ways the old file lock
     * let two runners through, all of them a moment when it read as empty or
     * old. A runner that is alive holds it however long its step takes; one
     * that dies — a PHP fatal, a host that killed the worker mid-request —
     * releases it when the process goes, so a dead lock no longer needs
     * somebody deleting a file over FTP.
     */
    private static function claim(): bool {
        return RunLock::claim(self::lockPath(), self::STALE_SECONDS);
    }

    /** Say the runner is still alive — which only the no-flock fallback needs. */
    private static function heartbeat(): void {
        RunLock::heartbeat(self::lockPath());
    }

    private static function release(): void {
        RunLock::release(self::lockPath());
    }

    private static function isStale(array $job): bool {
        return (time() - (int) $job['updated']) > self::STALE_SECONDS;
    }

    /* ------------------------------------------------------------- status */

    /**
     * What the screen reads.
     *
     * Never the whole job record: it holds the migration key, the run token and
     * (until the sweep) a quarter of a million file paths. This is the subset
     * that is safe to hand to a browser and small enough to poll.
     */
    public static function publicView(array $job): array {
        $stage = (string) $job['stage'];

        return [
            'id'        => (string) $job['id'],
            'state'     => (string) $job['state'],
            'stage'     => $stage,
            'label'     => self::stageLabel($stage),
            'detail'    => self::stageDetail($job),
            'percent'   => self::percent($job),
            'mode'      => (string) $job['mode'],
            'started'   => (int) $job['started'],
            'updated'   => (int) $job['updated'],
            'finished'  => (int) $job['finished'],
            'attempts'  => (int) $job['attempts'],
            'source'    => [
                'site_url' => (string) ($job['source']['site_url'] ?? ''),
                'tables'   => count((array) ($job['source']['tables'] ?? [])),
                'files'    => (int) ($job['source']['files'] ?? 0),
                'bytes'    => (int) ($job['source']['bytes'] ?? 0),
            ],
            'database'  => [
                'tables_done'  => (int) ($job['progress']['db']['tables_done'] ?? 0),
                'tables_total' => count((array) ($job['source']['tables'] ?? [])),
                'rows'         => (int) ($job['progress']['db']['rows'] ?? 0),
                'rows_total'   => (int) ($job['source']['total_rows'] ?? 0),
                'current'      => self::currentTable($job),
            ],
            'files'     => [
                'done'        => (int) ($job['progress']['files']['files_done'] ?? 0),
                'total'       => (int) ($job['source']['files'] ?? 0),
                'bytes'       => (int) ($job['progress']['files']['bytes_done'] ?? 0),
                'bytes_total' => (int) ($job['source']['bytes'] ?? 0),
                'pending'     => count((array) ($job['progress']['files']['pending'] ?? [])),
                /* Deleted on the source while the copy ran — see recordVanished. */
                'vanished'    => (int) ($job['vanished_files_total'] ?? count((array) ($job['vanished_files'] ?? []))),
            ],
            'rewrite'   => [
                'examined' => (int) ($job['progress']['rewrite']['examined'] ?? 0),
                'changed'  => (int) ($job['progress']['rewrite']['changed'] ?? 0),
            ],
            'removed'   => (int) ($job['progress']['sweep']['removed'] ?? 0),
            /* Bounded. An errors array that has been collecting one entry per
               failed tick for an hour is not something to put in a response. */
            'errors'    => array_slice((array) $job['errors'], -10),
            'warnings'  => array_slice((array) $job['warnings'], -15),
            'result'    => (array) $job['result'],
        ];
    }

    /** Which table the database stages are working on, for the status line. */
    private static function currentTable(array $job): string {
        $tables = (array) ($job['source']['tables'] ?? []);
        $index  = (int) ($job['progress']['db']['index'] ?? 0);

        return isset($tables[$index]['name']) ? (string) $tables[$index]['name'] : '';
    }

    /**
     * How far along, weighted by how long each stage really takes.
     *
     * Every number in here is measured work — tables created, rows written,
     * files landed, rows examined — never a timer and never a guess. A bar that
     * advances because time passed is a bar that reaches 90% on a stalled
     * migration.
     */
    public static function percent(array $job): int {
        $stage = (string) $job['stage'];

        if ($stage === 'done') {
            return 100;
        }
        /* A STOPPED RUN IS NOT A FINISHED ONE, and this used to report it as
           one: `failed` returned 100, so a migration that died on its first
           table drew a completely full bar with an error underneath it. The two
           read as opposites and the bar is the louder of them — people saw a
           full bar, took the sentence for a warning about something else, and
           went looking for a site that had never arrived. It now stops where
           the work stopped. */
        if ($stage === 'failed') {
            $stopped = (string) ($job['failed_at'] ?? '');
            return isset(self::WEIGHTS[$stopped])
                ? self::percent(['stage' => $stopped] + $job)
                : 0;
        }
        if (!isset(self::WEIGHTS[$stage])) {
            return 0;
        }

        $before = 0;
        foreach (self::WEIGHTS as $name => $weight) {
            if ($name === $stage) {
                break;
            }
            $before += $weight;
        }

        $within = 0.0;
        $tables = max(1, count((array) ($job['source']['tables'] ?? [])));

        switch ($stage) {
            case 'db_schema':
                $within = (int) $job['progress']['db']['index'] / $tables;
                break;
            case 'db_data':
                $rowsTotal = max(1, (int) ($job['source']['total_rows'] ?? 0));
                $byRows    = (int) $job['progress']['db']['rows'] / $rowsTotal;
                $byTables  = (int) $job['progress']['db']['index'] / $tables;
                /* Whichever is further along. Row estimates are exactly that —
                   `information_schema` is routinely out by tens of percent — so
                   a bar driven by rows alone can stick at 80% while the last
                   table finishes, or reach 100% with three tables left. */
                $within = max($byRows, $byTables);
                break;
            case 'files':
                $filesTotal = max(1, (int) ($job['source']['files'] ?? 0));
                $within = (int) $job['progress']['files']['files_done'] / $filesTotal;
                break;
            case 'url_rewrite':
                $within = (int) $job['progress']['rewrite']['index'] / $tables;
                break;
        }

        $within = max(0.0, min(1.0, $within));
        $total  = array_sum(self::WEIGHTS);

        $percent = (int) round(($before + (self::WEIGHTS[$stage] * $within)) / $total * 100);

        /* 100 MEANS DONE, AND ONLY THE `done` STAGE ABOVE MAY SAY IT.
           Every number feeding the sum is measured, but two of them are
           measured against an ESTIMATE: `total_rows` and the source file count
           both come from the source's own summary, and both are routinely low.
           When the real work overruns the estimate the fraction saturates, the
           last weighted stage fills, and the bar arrives at 100 with tables
           still being written — which turns "still working" into "finished, and
           something is broken". Held one short instead: a bar that sits at 99
           for a while is honest about not knowing, and the detail line
           underneath says what is actually happening. */
        return min(99, max(0, $percent));
    }

    /**
     * WHAT IS BEING COPIED RIGHT NOW, under the bar and under the stage name.
     *
     * A stage label is the same few words for the twenty minutes `db_data`
     * takes, and a bar that has to hold at a number it is not sure of (see
     * percent()) leaves nothing on screen that changes. That reads as a frozen
     * migration, and what people do about a frozen migration is start a second
     * one over the first.
     *
     * So this is the line that moves: the table being written, the count of
     * files landed, the rows examined. Every figure is work already done, never
     * an estimate — the same rule the bar itself is held to — and it is empty
     * rather than invented on the stages that genuinely have no detail.
     */
    public static function stageDetail(array $job): string {
        $stage = (string) $job['stage'];
        $count = count((array) ($job['source']['tables'] ?? []));

        switch ($stage) {
            case 'db_schema':
            case 'db_data':
                $current = self::currentTable($job);
                if ($current === '') {
                    return '';
                }
                if ($count <= 0) {
                    return $current;
                }
                return sprintf(
                    /* translators: 1: table name, 2: table number, 3: total tables. */
                    __('%1$s — table %2$d of %3$d', 'ai-agent-for-wpos'),
                    $current,
                    min((int) ($job['progress']['db']['index'] ?? 0) + 1, $count),
                    $count
                );

            case 'files':
            case 'files_sweep':
                $done  = (int) ($job['progress']['files']['files_done'] ?? 0);
                $total = (int) ($job['source']['files'] ?? 0);
                /* PAST THE ESTIMATE IS NOT AN ERROR, and it must not print as
                   "5,102 of 4,800". The source's file count is a summary taken
                   before the walk; the walk is the truth. Once it overruns, the
                   honest line is the count on its own. */
                if ($total > 0 && $done <= $total) {
                    return sprintf(
                        /* translators: 1: files copied, 2: total files. */
                        __('%1$s of %2$s files', 'ai-agent-for-wpos'),
                        number_format_i18n($done),
                        number_format_i18n($total)
                    );
                }
                return $done > 0
                    ? sprintf(
                        /* translators: %s: number of files. */
                        __('%s files copied', 'ai-agent-for-wpos'),
                        number_format_i18n($done)
                    )
                    : '';

            case 'url_rewrite':
                $examined = (int) ($job['progress']['rewrite']['examined'] ?? 0);
                return $examined > 0
                    ? sprintf(
                        /* translators: 1: rows examined, 2: rows changed. */
                        __('%1$s rows checked, %2$s updated', 'ai-agent-for-wpos'),
                        number_format_i18n($examined),
                        number_format_i18n((int) ($job['progress']['rewrite']['changed'] ?? 0))
                    )
                    : '';
        }

        return '';
    }

    /** What the stage is called on screen. */
    private static function stageLabel(string $stage): string {
        $labels = [
            'queued'       => __('Waiting to start', 'ai-agent-for-wpos'),
            'preparing'    => __('Reading the site being copied', 'ai-agent-for-wpos'),
            'db_schema'    => __('Creating the database tables', 'ai-agent-for-wpos'),
            'db_data'      => __('Copying the database', 'ai-agent-for-wpos'),
            'db_swap'      => __('Putting the copied database live', 'ai-agent-for-wpos'),
            'db_reclaim'   => __('Restoring this site settings', 'ai-agent-for-wpos'),
            'files'        => __('Copying files', 'ai-agent-for-wpos'),
            'files_sweep'  => __('Tidying up files', 'ai-agent-for-wpos'),
            'url_rewrite'  => __('Updating web addresses', 'ai-agent-for-wpos'),
            'finalising'   => __('Finishing up', 'ai-agent-for-wpos'),
            'verification' => __('Checking everything arrived', 'ai-agent-for-wpos'),
            'done'         => __('Done', 'ai-agent-for-wpos'),
            'failed'       => __('Stopped', 'ai-agent-for-wpos'),
        ];
        return $labels[$stage] ?? $stage;
    }

    /** Is a migration going on right now? */
    public static function isActive(): bool {
        $job = self::read();
        return $job !== null && in_array($job['state'], ['queued', 'running'], true) && !self::isStale($job);
    }

    /** Throw away a finished job that nobody is going to read again. */
    public static function sweep(): void {
        $job = self::read();
        if ($job === null) {
            return;
        }
        if (in_array($job['state'], ['done', 'failed'], true) && (time() - (int) $job['finished']) > self::KEEP_SECONDS) {
            wp_delete_file(self::jobPath());
        }
    }
}
