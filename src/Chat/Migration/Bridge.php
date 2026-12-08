<?php
/**
 * The seam between pasting a licence key and cloning a site.
 *
 * The two used to be one act, and separating them is most of why this file
 * exists. `Chat\Api::validateLicense` and `Chat\SettingsApi::setLicenseSecret`
 * both end with "and now bring the site's work across"; what they call is this,
 * and what this calls is the direct database-and-filesystem clone rather than
 * the entity-level transfer it replaced.
 *
 * IT RETURNS THE SHAPE THE OLD TRANSFER RETURNED — `{queued, message}` —
 * deliberately. Both callers, and the licence screen behind them, already know
 * how to say "the work is on its way, watch the status endpoint"; re-teaching
 * them a new vocabulary in the same change that replaces the migration engine
 * would mean a screen and an engine that are both new and neither proven.
 *
 * THE ONE THING THAT MUST HAPPEN BEFORE THE LICENCE MOVES, and the reason
 * `prefetch()` is separate from `queue()`. A licence 'move' RELOCATES the
 * source's row onto this URL. After it, the pasted key resolves to a site
 * sitting HERE — so a worker that then asks the backend to read "the source"
 * gets handed this install's own address and clones the destination onto
 * itself, arriving at a site that is empty and reporting success. For that mode
 * the source is described while its row is still at its own address, and the
 * description is handed to the job.
 *
 * 'migrate' and 'copy' move no row, so the worker reads the source itself and
 * this stays a few hundred milliseconds — which matters, because the caller is
 * a browser waiting on a licence to be accepted.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class Bridge {

    /**
     * Describe the source while it is still reachable as the source.
     *
     * Only 'move' needs this — see the class note — and it is deliberately the
     * caller's decision rather than one made here, because only the caller
     * knows whether the licence has moved yet.
     *
     * NULL IS THE ONLY WAY THIS SAYS NO, and both callers test for exactly
     * that. It matters most on the path that looks least like it needs saying:
     * the legacy engine below returns `['ok' => false, ...]` when it fails and
     * never returns null at all, so handing its answer straight back made a
     * failure indistinguishable from a success to `$pending === null`. A 'move'
     * whose source could not be described then went on to queue anyway — and by
     * then the licence has relocated onto THIS install, so the worker asking
     * the backend to read "the source" is handed this install's own address and
     * clones the destination onto itself, arriving empty and reporting success.
     * That is the precise failure the class note above says this method exists
     * to prevent, so the legacy answer is normalised rather than forwarded.
     *
     * @return array|null the manifest, or null when it could not be read.
     */
    public static function prefetch(string $migrationKey) {
        /* A destination the direct clone cannot write to reads its source the
           LEGACY way, because that is the engine that will run — see queue().
           Its payload shape is kept intact for queue() to unwrap; only the
           failure is translated. */
        $engine = Guard::databaseIsSupported();
        if (!$engine['ok']) {
            /* ONLY A STACK THAT REALLY IS ANOTHER ENGINE'S. A MySQL database
               that failed to answer once is not SQLite, and prefetching the
               legacy way for it would commit a 'move' to the weaker engine
               for a blip. Null here is the "could not describe the source"
               answer both callers already handle. */
            if (empty($engine['legacy'])) {
                return null;
            }
            $legacy = \WPOS\Chat\TransferApi::fetchFromSource($migrationKey);
            return empty($legacy['ok']) ? null : $legacy;
        }

        $answer = self::readWholeManifest($migrationKey);

        if (empty($answer['ok'])) {
            return null;
        }
        /* THE SOURCE'S STACK DECIDES TOO. A source whose database the clone
           cannot read — a trial sandbox on SQLite — is read the legacy way
           here, because for a 'move' this is the only moment it can still be
           read at its own address, and queue() routes a legacy payload to the
           legacy engine.

           "Lists no tables" used to be the whole test, and a MySQL source
           whose `information_schema` query failed ALSO lists no tables. The
           manifest now says which engine it runs (`db_engine`), and
           CloneJob::sourceRoute is the one place that reads it. */
        $route = CloneJob::sourceRoute((array) $answer['data']);
        if ($route === 'handoff') {
            $legacy = \WPOS\Chat\TransferApi::fetchFromSource($migrationKey);
            return empty($legacy['ok']) ? null : $legacy;
        }
        if ($route !== 'clone') {
            return null;
        }
        return (array) $answer['data'];
    }

    /**
     * Queue the clone.
     *
     * @param array $opts {
     *   @type string     $mode     the LICENCE mode this paste performed. Recorded
     *                              on the job so the summary can say what happened;
     *                              it does not decide what content crosses. A full
     *                              migration carries the whole site.
     *   @type array|null $manifest a source description read before the licence
     *                              moved, for 'move'.
     *   @type bool       $confirm  the user accepted replacing an occupied site.
     * }
     * @return array{queued:bool, message:string, reason:string, job:?array}
     */
    public static function queue(string $migrationKey, array $opts = []): array {
        /* THE STACK DECIDES WHICH ENGINE RUNS, and this is the whole reason the
         * legacy transfer was kept rather than deleted.
         *
         * The direct clone copies MySQL to MySQL: `information_schema`,
         * `SHOW CREATE TABLE`, `SUBSTRING` over large values. WPOS's own trial
         * sandboxes run the SQLite drop-in, where none of those exist — so on
         * the single most common destination in the product, the clone cannot
         * run at all.
         *
         * Refusing there was wrong. It left a user in front of a screen that
         * said a migration was impossible, when the entity-level transfer had
         * been carrying that exact case perfectly well the week before. So an
         * unsupported stack FALLS BACK to it instead of failing: fewer things
         * cross (see Chat\TransferApi for exactly what), and the site arrives.
         *
         * The distinction reported to the caller is `engine`, so the screen can
         * say which one ran rather than implying every migration is a full
         * clone. */
        $engine = Guard::databaseIsSupported();

        /* AND THE SOURCE'S. A manifest prefetch() read the legacy way (see
           there) carries `payload` and no `tables`: the source cannot be
           cloned, whatever this install runs. Queueing the clone with it
           would have the worker ask the source again — from an address the
           licence has since moved onto for a 'move' — and stop at
           `preparing`. The clone's own worker covers the other two modes by
           handing off when the manifest it reads has no tables. */
        $sourceIsLegacy = isset($opts['manifest']['payload']) && is_array($opts['manifest']['payload'])
            && empty($opts['manifest']['tables']);

        /* A DATABASE THAT DID NOT ANSWER IS NOT A DATABASE OF ANOTHER KIND.
           Guard separates the two now (`legacy` against `transient`), and only
           the first may send a run to the entity-level engine. A MySQL
           destination whose `information_schema` timed out once used to fall
           through to it — a quietly lesser migration, chosen by a blip. */
        if (!$engine['ok'] && empty($engine['legacy']) && !$sourceIsLegacy) {
            self::logEngine('none', (string) $engine['engine'], 'destination database did not answer');
            return [
                'queued'  => false,
                'reason'  => 'database_unavailable',
                'message' => (string) $engine['message'],
                'job'     => null,
            ];
        }

        if (!$engine['ok'] || $sourceIsLegacy) {
            self::logEngine('entity', (string) $engine['engine'], $sourceIsLegacy ? 'source cannot be cloned' : 'destination cannot be cloned onto');
            $legacy = \WPOS\Chat\Transfer\Job::queue(
                $migrationKey,
                /* The legacy prefetch, when prefetch() took the legacy path. Its
                   payload is under `payload`; a new-format manifest has
                   `tables` and is no use to this engine. */
                (isset($opts['manifest']['payload']) && is_array($opts['manifest']['payload']))
                    ? (array) $opts['manifest']['payload']
                    : null,
                ['mode' => (string) ($opts['mode'] ?? 'migrate')]
            );

            return [
                'queued'  => !empty($legacy['queued']),
                'reason'  => 'legacy_engine',
                'engine'  => 'entity',
                'message' => (string) ($legacy['message'] ?? ''),
                'note'    => $engine['ok']
                    ? __('The site being copied runs a database the full clone cannot read, so the standard transfer is running instead.', 'ai-agent-for-wpos')
                    : (string) $engine['message'],
                /* WHAT WILL NOT CROSS, handed up with the answer rather than
                   left for the caller to know. Every caller of this method ends
                   at a screen, and a fallback nobody is told about is how a
                   sandbox migration came to report the same unqualified success
                   a full clone reports while quietly leaving the users, the
                   comments and every plugin-owned table behind. */
                'limits'  => \WPOS\Chat\TransferApi::engineLimits(),
                'job'     => null,
            ];
        }

        $queued = CloneJob::queue($migrationKey, [
            'mode'     => (string) ($opts['mode'] ?? 'migrate'),
            'confirm'  => !empty($opts['confirm']),
            'manifest' => isset($opts['manifest']) && is_array($opts['manifest']) ? $opts['manifest'] : null,
            'operator' => (int) ($opts['operator'] ?? get_current_user_id()),
        ]);

        if (empty($queued['ok'])) {
            return [
                'queued'  => false,
                'reason'  => (string) $queued['reason'],
                'message' => (string) $queued['message'],
                'job'     => null,
            ];
        }

        self::logEngine('clone', (string) $engine['engine'], '');

        return [
            'queued'  => true,
            'reason'  => (string) $queued['reason'],
            'engine'  => 'clone',
            /* Empty rather than absent: the clone carries every table and every
               file by construction, and "no limits" is a fact the screen should
               be able to state, not one it has to infer from a missing key. */
            'limits'  => [],
            'message' => '',
            'job'     => $queued['job'],
        ];
    }

    /**
     * Is a migration currently under way, or recently finished?
     *
     * What the licence screen asks so it can show the progress bar instead of
     * the key field on a page load in the middle of a run.
     */
    public static function state(): ?array {
        $job = CloneJob::read();
        return $job === null ? null : CloneJob::publicView($job);
    }

    /**
     * The source's manifest, all of it, read page by page.
     *
     * The source walks its wp-content in time-boxed steps now (see
     * CloneJob::stagePreparing), because one walk of a large site outlasted
     * the relay's sixty seconds. The worker can take as many steps as it
     * needs; THIS read cannot hand any over to it, because it exists for the
     * one mode where, once it returns, the key stops naming the source — so a
     * cursor left for later would be continued against this install. The pages
     * are read here, to the end, inside a budget; a source too large to list
     * inside it is reported as unreadable rather than half-described.
     *
     * A source that predates paging ignores `paged` and answers with the whole
     * list and no `next_cursor`, which ends the loop on the first page.
     *
     * @return array{ok:bool, data:array, message:string}
     */
    private static function readWholeManifest(string $migrationKey): array {
        $until    = microtime(true) + 110;
        $cursor   = '';
        $restarts = 0;

        do {
            $params = $cursor === '' ? ['paged' => true] : ['paged' => true, 'cursor' => $cursor];
            $answer = Relay::call($migrationKey, 'manifest', $params);

            if (empty($answer['ok'])) {
                /* The half-built list is gone on the source (expired, or a
                   cursor it no longer recognises): once, start again. */
                $reason = (string) ($answer['reason'] ?? '');
                $status = (int) ($answer['status'] ?? 0);
                if ($cursor !== '' && $restarts < 1 && ($status === 410 || in_array($reason, ['manifest_expired', 'bad_cursor'], true))) {
                    $cursor = '';
                    $restarts++;
                    continue;
                }
                return ['ok' => false, 'data' => [], 'message' => (string) ($answer['message'] ?? '')];
            }

            $next = (string) ($answer['data']['next_cursor'] ?? '');
            if ($next === '') {
                return ['ok' => true, 'data' => (array) $answer['data'], 'message' => ''];
            }
            if ($next === $cursor) {
                return ['ok' => false, 'data' => [], 'message' => 'the source stopped making progress while listing its files'];
            }
            $cursor = $next;
        } while (microtime(true) < $until);

        return ['ok' => false, 'data' => [], 'message' => 'the source took too long to list its files'];
    }

    /**
     * Which engine is about to run, and why — said once, in the log.
     *
     * The two engines carry very different amounts of a site, and "which one
     * ran" was previously knowable only by reading the job files afterwards.
     */
    private static function logEngine(string $engine, string $database, string $why): void {
        try {
            \WPOS\Chat\Security::logEvent('site_migration_engine', [
                'engine'   => $engine,
                'database' => $database,
                'why'      => $why,
            ]);
        } catch (\Throwable $e) {
            // Logging never decides a migration.
        }
    }
}
