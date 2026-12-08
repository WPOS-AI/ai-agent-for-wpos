<?php
namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * LEGACY — the entity-level transfer's job runner.
 *
 * Superseded by Chat\Migration\CloneJob, which runs the direct database and
 * filesystem clone. Nothing queues this any more; it is reachable only by an
 * older destination talking to this install's legacy export routes. See the
 * header of Chat\TransferApi for why the whole path was replaced rather than
 * extended.
 *
 * The dispatch design below — three racing starters, because exactly one of
 * them is unavailable on any given host — was kept and carried into CloneJob
 * unchanged. It was right; what it was starting was not.
 *
 * ------------------------------------------------------------------------
 *
 * The migration, taken off the browser's request.
 *
 * A transfer is minutes of work: a dozen plugin directories and a theme pulled
 * over the network, a media library unpacked, thousands of posts written. All
 * of it used to happen inside the one POST the licence screen made, which meant
 * the browser held a connection open for the whole run — and every host in
 * front of PHP has an opinion about how long that may be. Nginx gives 60
 * seconds, Cloudflare 100, most managed hosts less. Past it the proxy answers
 * the BROWSER with its own HTML error page and hangs up.
 *
 * PHP never sees that. The import sets `ignore_user_abort` and no time limit,
 * so it carries on and finishes — but the screen has already been handed an
 * HTML 504 where it expected JSON, and said:
 *
 *     "Site returned HTTP 504, not JSON — a security plugin or server error is
 *      blocking the REST API."
 *
 * Nothing was blocking anything. The migration was running underneath that
 * sentence and usually completed, and the user's obvious next move — paste the
 * key again — starts a SECOND run over a half-cleared site.
 *
 * So the request no longer waits. It queues the job, answers in a few hundred
 * milliseconds, and the work happens in a request of its own with no browser
 * attached to time out. The screen watches /transfer/status, which it was
 * already polling for the progress bar, and reads the ending from there.
 *
 * HOW THE JOB GETS STARTED, three ways, because exactly one of them is
 * unavailable on any given host and there is no way to know which:
 *
 *   1. a non-blocking loopback POST to /transfer/run — instant, and what
 *      happens on a normal install.
 *   2. WP-Cron, scheduled for now and spawned. Covers hosts that firewall
 *      loopback requests to themselves.
 *   3. the browser, which kicks /transfer/run itself if the job is still
 *      queued after half a minute — and then IGNORES the response. That
 *      request may well be cut off at 504 like the old one was; it does not
 *      matter any more, because the answer is not in it. The work continues in
 *      PHP and the ending is read from the status poll.
 *
 * Whichever arrives first claims the job under a lock; the others find it
 * claimed and return.
 *
 * @package WPOS
 */

use WPOS\Chat\Security;
use WPOS\Chat\SettingsApi;
use WPOS\Chat\TransferApi;

if (!defined('ABSPATH')) {
    exit;
}

class Job {

    /** The job itself: what to migrate, how far it got, how it ended. */
    const OPTION = 'wpos_transfer_job';

    /** Claimed by exactly one runner. add_option() is the atomic part — the
     *  option name is a unique key, so two simultaneous runners cannot both
     *  insert it and the loser is told so by the return value. */
    const LOCK = 'wpos_transfer_job_lock';

    const CRON_HOOK = 'wpos_transfer_run_job';

    /** A claimed job whose heartbeat has been silent this long is treated as
     *  dead and may be re-claimed. Generous, because the quietest legitimate
     *  moment in a transfer is a single 200 MB plugin coming down a slow link,
     *  and killing a run that is merely slow is worse than waiting. */
    const STALE_SECONDS = 900;

    /** How long a finished job stays readable. The screen needs it only until
     *  it has shown the summary; kept far longer so a user who wandered off
     *  still finds out how it went. */
    const KEEP_SECONDS = 86400;

    /* --------------------------------------------------------------- queue */

    /**
     * Put a migration in the queue and start it.
     *
     * @param string     $migrationKey the key that was pasted.
     * @param array|null $payload      page one of the source, when the caller
     *                                 had to read it BEFORE the licence moved
     *                                 (a 'move' relocates the source row, so a
     *                                 later read would export this site to
     *                                 itself). Null means the job fetches it,
     *                                 which is safe for every other mode.
     * @param array      $opts         mode, and whether the licence state is
     *                                 cleared when the work lands.
     * @return array{queued:bool, message:string}
     */
    public static function queue(string $migrationKey, ?array $payload, array $opts = []): array {
        if ($migrationKey === '') {
            return ['queued' => false, 'message' => __('No migration key was given.', 'ai-agent-for-wpos')];
        }

        /* A run already going is not restarted. Two imports over one site is
           the single most destructive thing this feature can do — the second
           clears the destination while the first is half way through writing
           it — so a second paste joins the run in progress instead. */
        $existing = self::state();
        if ($existing !== null && in_array($existing['state'], ['queued', 'running'], true)) {
            return ['queued' => true, 'message' => ''];
        }

        $spool = '';
        if (is_array($payload)) {
            $spooled = self::spool($payload);
            if (is_wp_error($spooled)) {
                /* Nowhere to put it. Better to say so now than to queue a job
                   that will discover it has no payload in five minutes. */
                return ['queued' => false, 'message' => $spooled->get_error_message()];
            }
            $spool = $spooled;
        }

        $job = [
            'state'    => 'queued',
            'key'      => $migrationKey,
            'mode'     => (string) ($opts['mode'] ?? 'migrate'),
            'clear'    => !empty($opts['clear_license']),
            'spool'    => $spool,
            'token'    => wp_generate_password(48, false, false),
            'queued'   => time(),
            'started'  => 0,
            'updated'  => time(),
            'ran'      => null,
            'message'  => '',
            'summary'  => [],
        ];
        update_option(self::OPTION, $job, false);
        delete_option(self::LOCK);

        /* The bar exists from the moment the button is pressed, not from the
           moment a worker picks the job up. Between those two is a loopback
           request's round trip, and an empty bar in that window reads as a
           screen that did nothing. */
        TransferApi::progressReset();
        TransferApi::progress('preparing', 0, 0);

        Security::logEvent('site_transfer_queued', ['mode' => $job['mode']]);

        self::dispatch($job);

        return ['queued' => true, 'message' => ''];
    }

    /**
     * Ask a worker to pick the job up — by loopback, and by cron as well.
     *
     * Both, always, rather than one and then the other on failure: a
     * non-blocking loopback cannot report failure (that is what non-blocking
     * means), so there is nothing to fall back FROM. The cron event is
     * unscheduled by the winner, and the loser finds the lock taken.
     */
    public static function dispatch(array $job): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() - 1, self::CRON_HOOK);
        }

        $url = rest_url(TransferApi::REST_NAMESPACE . '/transfer/run');
        wp_remote_post($url, [
            /* Fire and forget. The response is the job's whole output and it is
               read from the status route instead; waiting here would put this
               request back under the timeout it exists to escape. */
            'blocking'  => false,
            'timeout'   => 0.01,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => wp_json_encode(['token' => (string) $job['token']]),
            /* A site with a self-signed or mismatched certificate cannot reach
               its own https url, and that is common enough on staging that
               refusing to try would take the fast path away from exactly the
               installs that migrate most. Cron still covers it either way. */
            'sslverify' => false,
        ]);

        /* Cron does not run on its own; something has to poke it. Harmless when
           the loopback above already landed — the worker will have taken the
           lock by then. */
        if (!defined('DOING_CRON') && function_exists('spawn_cron')) {
            spawn_cron();
        }
    }

    /* ----------------------------------------------------------------- run */

    /** WP-Cron's way in. No token: being inside a cron run is the credential. */
    public static function runFromCron(): void {
        self::run('', true);
    }

    /**
     * Do the migration.
     *
     * Claims the job first and returns quietly if somebody else already has it,
     * because all three dispatch paths can arrive and only one may run.
     *
     * @param string $token   the job's own token, for the REST callers.
     * @param bool   $trusted cron, which arrives without one.
     * @return array{ran:bool, message:string}
     */
    public static function run(string $token, bool $trusted = false): array {
        $job = get_option(self::OPTION);
        if (!is_array($job) || empty($job['state'])) {
            return ['ran' => false, 'message' => 'no job'];
        }

        if (!$trusted && !hash_equals((string) ($job['token'] ?? ''), $token)) {
            return ['ran' => false, 'message' => 'bad token'];
        }

        if (!in_array($job['state'], ['queued', 'running'], true)) {
            return ['ran' => false, 'message' => 'already finished'];
        }

        if (!self::claim()) {
            return ['ran' => false, 'message' => 'already running'];
        }

        /* Nothing downstream may be cut short by the clock or by a client that
           hung up — the browser kick in particular is EXPECTED to be dropped by
           the proxy at 60 seconds while the work carries on here. */
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);

        wp_unschedule_hook(self::CRON_HOOK);

        $job['state']   = 'running';
        $job['started'] = time();
        $job['updated'] = time();
        update_option(self::OPTION, $job, false);

        $key = (string) $job['key'];

        try {
            $payload = $job['spool'] !== '' ? self::readSpool((string) $job['spool']) : null;

            if ($payload === null) {
                /* No spool, or a spool that did not survive. Reading the source
                   here is the ordinary path — every mode but a licence 'move'
                   leaves the source row where it is, so it exports the site it
                   is meant to. */
                $fetched = TransferApi::fetchFromSource($key);
                if (empty($fetched['ok'])) {
                    return self::finish($job, false, (string) $fetched['message'], []);
                }
                $payload = (array) $fetched['payload'];
            }

            $outcome = TransferApi::applyPayload($key, $payload);

            /* AND THE FIRST PAGE LOAD, SPENT HERE INSTEAD OF ON THE USER.
             *
             * A migration lands six plugins' files and a database they have
             * never seen. None of them has run yet — so the very next request
             * to this site, whichever one it happens to be, is the one that
             * pays for all of it at once: WooCommerce creating its tables and
             * booting Action Scheduler, Elementor regenerating every page's
             * CSS, each plugin's upgrade routine noticing the version it just
             * arrived at. Measured on a freshly migrated sandbox that bill was
             * SEVENTY-FOUR SECONDS for one page load, and one second for every
             * load after it.
             *
             * The user's next click is the licence key they were just told to
             * paste, so that is the request that used to pay — a "Connecting…"
             * that sat there for over a minute, on the one screen where a stall
             * reads as the key having been rejected.
             *
             * Nothing is waiting on this job, so it pays instead. Two ordinary
             * loopback GETs, front page and admin, which is all it takes to run
             * the installers on somebody else's time.
             *
             * Best-effort to the point of being ignored: a site that cannot
             * reach itself is not a failed migration, it is a warm-up that did
             * not happen and a first click that is slow again. */
            self::warm();

            /* The licence this install held goes with the content it no longer
               matches — see Api::validateLicense. Deferred to here rather than
               done at queue time because the import authenticates with the
               pasted key and deregisters MCP using the site id this clears. */
            if (!empty($job['clear'])) {
                SettingsApi::clearLicenseStateForMigration();
            }

            return self::finish(
                $job,
                !empty($outcome['ran']),
                (string) ($outcome['message'] ?? ''),
                (array) ($outcome['summary'] ?? [])
            );
        } catch (\Throwable $e) {
            /* A fatal inside somebody else's plugin activation hook is a real
               possibility here, and it must end as a job that FAILED with a
               reason rather than as a job stuck at "running" forever. */
            Security::logEvent('site_transfer_failed', ['error' => $e->getMessage()]);
            return self::finish($job, false, sprintf(
                /* translators: %s: the error PHP reported. */
                __('The migration stopped with an error: %s', 'ai-agent-for-wpos'),
                $e->getMessage()
            ), []);
        }
    }

    /**
     * Take the job, or find out somebody else has it.
     *
     * TWO RUNNERS MUST NEVER BOTH PROCEED. An import clears the destination
     * before it writes, so a second one starting while the first is half way
     * through takes away the part of the site that had already arrived — the
     * single most destructive thing this feature can do, and the reason there
     * are three dispatch paths racing to be first.
     *
     * add_option() alone is not enough of a lock to promise that. It reads the
     * option, finds nothing, and writes — so two processes a millisecond apart
     * can both find nothing. Hence the second step: everyone who thinks they
     * won writes their OWN id, pauses, and reads it back. Whatever is in the
     * row after the dust settles is the one runner, and everybody else backs
     * off. A quarter of a second is nothing against a migration and is far
     * longer than the window it closes.
     */
    private static function claim(): bool {
        $me = wp_generate_password(16, false, false);

        if (!add_option(self::LOCK, $me, '', 'no')) {
            /* Held. By a live run, or by one that died — a PHP fatal, a host
               that killed the worker mid-request — and a dead lock nobody ever
               breaks means this site can never migrate again without somebody
               going into the database. */
            $held  = get_option(self::LOCK);
            $stamp = is_array($held) ? (int) ($held['at'] ?? 0) : 0;

            $progress = TransferApi::progressState();
            $beat     = max($stamp, is_array($progress) ? (int) $progress['updated'] : 0);

            if ($beat > 0 && (time() - $beat) < self::STALE_SECONDS) {
                return false;
            }

            update_option(self::LOCK, ['id' => $me, 'at' => time()], false);
        } else {
            update_option(self::LOCK, ['id' => $me, 'at' => time()], false);
        }

        /* Long enough for a runner that started in the same millisecond to have
           written its own id too, so the read below sees a settled row rather
           than a race in progress. */
        usleep(250000);

        wp_cache_delete(self::LOCK, 'options');
        $now = get_option(self::LOCK);

        return is_array($now) && (string) ($now['id'] ?? '') === $me;
    }

    /**
     * Load the site once, so the arriving plugins' one-time setup runs here.
     *
     * Blocking on purpose — the whole point is to be the request that waits.
     * The bar is parked on "Finishing up" while it happens, which is what this
     * is: the site is complete and this is the part that makes it quick.
     *
     * The admin URL answers 302 to a login screen for an unauthenticated
     * caller, and that is fine — everything hooked to `init` and
     * `plugins_loaded` has already run by the time WordPress decides to
     * redirect, and those are where the installers live.
     */
    private static function warm(): void {
        TransferApi::progress('finishing', 0, 2);

        foreach ([home_url('/'), admin_url()] as $i => $url) {
            wp_remote_get($url, [
                /* Longer than the worst first load measured, because being cut
                   off half way through an installer is the one outcome worse
                   than not warming at all — it leaves the next request to
                   finish what this one started. */
                'timeout'     => 180,
                'redirection' => 2,
                'sslverify'   => false,
                'headers'     => ['Cache-Control' => 'no-cache'],
            ]);
            TransferApi::progress('finishing', $i + 1, 2);
        }
    }

    /**
     * Record how it ended, and stop holding anything.
     *
     * THREE ENDINGS, not two. A run that reached the end but left part of the
     * site behind — a page of posts the source would not send after retrying,
     * media files that never arrived, plugins that ran out of time, settings
     * that did not fit — used to be recorded as `done`, identical to a clean
     * run. The gaps were lines in `errors` under a green "Copied across", and
     * the user found out which pages were missing by clicking on them.
     *
     * `partial` is that ending. Everything that did arrive is kept (it is
     * real, and the site is usable), and the reason is the job's message.
     */
    private static function finish(array $job, bool $ran, string $message, array $summary): array {
        if (!empty($job['spool'])) {
            wp_delete_file((string) $job['spool']);
        }

        $incomplete = $ran ? array_values(array_filter((array) ($summary['incomplete'] ?? []), 'is_array')) : [];
        if ($incomplete) {
            $gap = self::describeIncomplete($incomplete);
            if ($message === '') {
                $message = $gap;
            }
            /* First in the list, too. A screen built before `partial` existed
               reads `state: done` (see state()) and shows the summary's errors
               under its headline — this puts the gap at the top of them. */
            $summary['errors'] = array_values(array_merge([$gap], (array) ($summary['errors'] ?? [])));
        }

        $job['state']      = $ran ? ($incomplete ? 'partial' : 'done') : 'failed';
        $job['ran']        = $ran;
        $job['message']    = $message;
        $job['summary']    = $summary;
        $job['incomplete'] = $incomplete;
        $job['updated'] = time();
        $job['ended']   = time();
        /* The token has done its work. Left behind it is a standing credential
           for re-running a migration on this site. */
        $job['token']   = '';
        $job['key']     = '';
        $job['spool']   = '';
        update_option(self::OPTION, $job, false);

        delete_option(self::LOCK);

        if ($ran) {
            TransferApi::progressFinish();
        }

        return ['ran' => $ran, 'message' => $message];
    }

    /**
     * One sentence naming what a partial run left behind.
     *
     * @param array<int,array{what:string, missing?:int, names?:array}> $incomplete
     */
    public static function describeIncomplete(array $incomplete): string {
        $labels = [
            'posts'           => __('pages and posts', 'ai-agent-for-wpos'),
            'media'           => __('media files', 'ai-agent-for-wpos'),
            'media_too_large' => __('media files too large to transfer', 'ai-agent-for-wpos'),
            'plugins'         => __('plugins', 'ai-agent-for-wpos'),
            'options'         => __('settings', 'ai-agent-for-wpos'),
        ];

        $parts = [];
        foreach ($incomplete as $gap) {
            $what    = (string) ($gap['what'] ?? '');
            $label   = $labels[$what] ?? $what;
            $missing = (int) ($gap['missing'] ?? 0);
            $names   = array_slice(array_map('strval', (array) ($gap['names'] ?? [])), 0, 3);
            $part    = $missing > 0 ? sprintf('%d %s', $missing, $label) : $label;
            if ($names && $what !== 'media') {
                $part .= ' (' . implode(', ', $names) . ')';
            }
            $parts[] = $part;
        }

        return sprintf(
            /* translators: %s: a list like "40 pages and posts, 2 plugins (Elementor Pro)". */
            __('The migration finished, but part of the site did not come across: %s. Everything else is here. Run the migration again to fetch what is missing.', 'ai-agent-for-wpos'),
            implode('; ', array_unique($parts))
        );
    }

    /**
     * Is this the run token of the job on this install?
     *
     * The mirror of Migration\CloneJob::tokenMatches, and it exists because
     * `/transfer/status` asked only that one. Both engines mint a run token and
     * hand it to the screen; only the clone's was ever recognised, so for the
     * whole length of an ENTITY migration the poll's token was refused, the
     * route fell through to the MCP key the browser does not have, and every
     * tick answered 401 "Invalid MCP API key." over a migration running
     * perfectly — on the engine every trial sandbox uses.
     *
     * The screen recovers on its own (two refusals and it drops back to the
     * nonce), which is why this ended in a finished migration rather than a
     * broken one. It still meant a wall of refused requests against a site in
     * the middle of the most expensive thing it ever does.
     *
     * An empty token never matches: `finish()` blanks the field when the run
     * ends, and a blank matching a blank would leave a standing credential.
     */
    public static function tokenMatches(string $token): bool {
        if ($token === '') {
            return false;
        }
        $job = get_option(self::OPTION);
        if (!is_array($job)) {
            return false;
        }
        $held = (string) ($job['token'] ?? '');
        return $held !== '' && hash_equals($held, $token);
    }

    /* -------------------------------------------------------------- status */

    /**
     * What the waiting screen reads.
     *
     * Never the key and never the token — this is served to a browser.
     */
    public static function state(): ?array {
        $job = get_option(self::OPTION);
        if (!is_array($job) || empty($job['state'])) {
            return null;
        }

        $state   = (string) $job['state'];
        $updated = (int) ($job['updated'] ?? 0);

        if (in_array($state, ['done', 'partial', 'failed'], true)
            && (time() - $updated) > self::KEEP_SECONDS) {
            return null;
        }

        /* PARTIAL IS SENT AS `done` PLUS A FLAG, and the reason is the screen
           already in the field. The licence screen is a built bundle that
           waits for exactly `done` or `failed` and keeps polling on anything
           else — a new state name would leave every install still running
           that bundle watching a spinner for ever over a finished run. So the
           state it understands is kept, and `partial` / `outcome` /
           `incomplete` say what it was. A bundle that reads them shows the
           run as unfinished; one that does not still shows the gap, because
           finish() put it at the top of the summary's errors. */
        $partial = $state === 'partial';
        if ($partial) {
            $state = 'done';
        }

        /* A run nothing has touched for a quarter of an hour is not running.
           Reported as stalled rather than as running, because a bar that never
           moves is the thing this whole file exists to stop showing. */
        if ($state === 'running') {
            $progress = TransferApi::progressState();
            $beat     = max($updated, is_array($progress) ? (int) $progress['updated'] : 0);
            if ((time() - $beat) > self::STALE_SECONDS) {
                $state = 'stalled';
            }
        }

        return [
            'state'      => $state,
            'outcome'    => $partial ? 'partial' : $state,
            'partial'    => $partial,
            'incomplete' => $partial ? (array) ($job['incomplete'] ?? []) : [],
            'mode'    => (string) ($job['mode'] ?? ''),
            'ran'     => $job['ran'],
            'message' => (string) ($job['message'] ?? ''),
            'summary' => (array) ($job['summary'] ?? []),
            'queued'  => (int) ($job['queued'] ?? 0),
            'started' => (int) ($job['started'] ?? 0),
            'updated' => $updated,
            /* So the screen can kick the job itself when neither loopback nor
               cron got there. Only while it is still waiting to start — once a
               worker has it, handing the token out again would invite a second
               one (the lock would refuse it, but there is no reason to ask). */
            'token'   => $state === 'queued' ? (string) ($job['token'] ?? '') : '',
            /* HAS THIS INSTALL BEEN EMPTIED YET — answered here, because the
               screen cannot work it out and got it backwards when it tried.
               `importPayload` writes `wpos_transfer_in_progress` the moment
               before it force-deletes this site's posts and terms, and clears
               it only on success. So its presence means exactly "past the
               delete, not yet finished", which is the one state the user must
               not have to infer from an empty site.
               The screen was inferring it from the summary's row and file
               counts instead. Those are the CLONE's shape; the entity engine's
               summary has `tables` as an array and no rows or files at all, so
               every count read as 0 and a failed entity run — which has already
               cleared this install — was reported as "Nothing on this install
               was changed". Exactly wrong, on the engine every trial sandbox
               uses. A boolean the destination knows for certain beats three
               numbers whose meaning changes per engine. */
            'destructive_started' => TransferApi::transferInterrupted() !== null,
        ];
    }

    /** True while a migration is queued or running on this site. */
    public static function isActive(): bool {
        $state = self::state();
        return $state !== null && in_array($state['state'], ['queued', 'running'], true);
    }

    /* --------------------------------------------------------------- spool */

    /**
     * Park page one of the source on disk.
     *
     * On disk rather than in the option, because a payload from a site with a
     * page builder is tens of megabytes of post meta and an option that size is
     * a single query up against `max_allowed_packet` — which fails as a
     * mysteriously empty migration rather than as an error anybody can read.
     *
     * @return string|\WP_Error absolute path.
     */
    private static function spool(array $payload) {
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $path = $dir . '/payload-' . wp_generate_password(12, false, false) . '.json';
        $json = wp_json_encode($payload);
        if (!is_string($json) || @file_put_contents($path, $json) === false) {
            return new \WP_Error(
                'wpos_transfer_no_spool',
                __('The source site’s content could not be written to this site’s uploads directory.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }
        return $path;
    }

    /** Read a spooled payload back, or null if it is not there. */
    private static function readSpool(string $path): ?array {
        if ($path === '' || !is_readable($path)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($path), true);
        return is_array($decoded) ? $decoded : null;
    }
}
