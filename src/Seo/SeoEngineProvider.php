<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WposSeo\Container;
use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\Capability;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Journal\Migrations;
use WposSeo\Tools\Framework\ToolDispatcher;
use WposSeo\Transaction\TransactionEngine;

/**
 * Embeds the WPOS SEO engine inside the WPOS plugin as an in-process library
 * (packaging decision: embed-as-library, keep WposSeo\ + wp_wpos_seo_* names).
 *
 * We use ONLY the engine's Container + TransactionEngine. We deliberately do NOT
 * call WposSeo\Plugin::boot(), so none of the engine's own WordPress surface is
 * registered: no wp_head rendering, no WP Abilities, no /agentseo/v1 REST routes,
 * no WP-CLI. The engine is reached solely through the existing /wpcursor/v1/seo/*
 * endpoints, inheriting the plugin's X-MCP-API-Key auth — no new attack surface.
 *
 * Behind the `wpos_seo_engine` option (default 'legacy'). While disabled this
 * class only creates the four wp_wpos_seo_* tables on activation and changes nothing
 * about request behavior — a safe P0 seam.
 */
final class SeoEngineProvider
{
    public const FLAG_OPTION = 'wpos_seo_engine';
    private const SECRET_OPTION = 'wpos_seo_engine_secret';

    /**
     * Per-site migration lifecycle (the `wpos_seo_engine` option):
     *   legacy   — engine off; legacy src/Seo owns everything (default).
     *   shadow   — engine dual-writes + import allowed, but LEGACY still renders
     *              the <head>. Lets us prove render parity live with zero
     *              customer impact before the flip.
     *   wpos_seo — engine renders the <head> (the flip). Legacy frontend off.
     * Rollback = step back to shadow or legacy (instant kill switch).
     */
    public const STATE_LEGACY = 'legacy';
    public const STATE_SHADOW = 'shadow';
    public const STATE_WPOS_SEO = 'wpos_seo';
    public const STATES = [self::STATE_LEGACY, self::STATE_SHADOW, self::STATE_WPOS_SEO];

    private ?Container $container = null;

    /** The current migration state; always one of self::STATES. */
    public function state(): string
    {
        $state = \get_option(self::FLAG_OPTION, self::STATE_LEGACY);
        // Read-side alias: a site whose flag still holds the pre-rename value
        // 'agentseo' (updated but not yet migrated by the admin_init migrate())
        // reads as the current wpos_seo state, so the front-end renders correctly
        // immediately instead of falling back to legacy until an admin page load.
        if ($state === 'agentseo') {
            return self::STATE_WPOS_SEO;
        }

        return in_array($state, self::STATES, true) ? $state : self::STATE_LEGACY;
    }

    /**
     * Transition the migration state. Returns false on an invalid target.
     * Guards belong to the caller (the control endpoint), which gates advancing
     * to `wpos_seo` on a passing parity check.
     */
    public function setState(string $state): bool
    {
        // Backward-compat: the pre-rename flag value 'agentseo' is still accepted
        // as an alias for the current 'wpos_seo' engine state, so an older backend
        // (or a saved link) that sends 'agentseo' keeps working during the rename
        // rollout instead of failing validation.
        if ($state === 'agentseo') {
            $state = self::STATE_WPOS_SEO;
        }
        if (!in_array($state, self::STATES, true)) {
            return false;
        }
        // D1 retirement is a COMMITMENT: once legacy is retired the engine is the sole
        // metadata author, and the writes accumulated since never reached the legacy
        // renderer. Rolling back below wpos_seo would hand rendering back to legacy with
        // stale/missing SEO, so refuse it. Un-retire explicitly (setLegacyRetired(false),
        // which re-arms dual-write) before stepping down.
        if ($state !== self::STATE_WPOS_SEO && $this->isLegacyRetiredIntent()) {
            return false;
        }
        \update_option(self::FLAG_OPTION, $state);
        $this->container = null; // drop any cached container built under the old state

        return true;
    }

    /**
     * A genuinely fresh SEO install: no active incumbent SEO plugin
     * (Yoast/RankMath/AIOSEO) and no existing ewb-seo metadata. Such a site can
     * default straight to the engine (nothing to migrate); anything else keeps
     * 'legacy' and takes the per-site opt-in migration path. Shared by the
     * activation auto-enable and the admin "Enable" control.
     */
    public static function isFreshInstall(): bool
    {
        $incumbents = [
            'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php',
            'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php',
            'all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php',
        ];
        $active = (array) \get_option('active_plugins', []);
        if (\is_multisite()) {
            $active = array_merge($active, array_keys((array) \get_site_option('active_sitewide_plugins', [])));
        }
        foreach ($incumbents as $inc) {
            if (in_array($inc, $active, true)) {
                return false;
            }
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_metadata';
        $tableExists = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s',
            DB_NAME,
            $table
        ));
        if ($tableExists && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}") > 0) {
            return false;
        }

        return true;
    }

    /**
     * True when the engine should DUAL-WRITE + accept imports — i.e. shadow or
     * wpos_seo. The /seo/* mirrors gate on this so shadow builds the journal
     * without changing what renders.
     */
    public function isEnabled(): bool
    {
        return $this->state() !== self::STATE_LEGACY;
    }

    /**
     * True when live /seo/* writes should be journaled. Always true once the engine
     * is enabled (shadow/wpos_seo). In `legacy` it is ALSO true by default so every
     * agent write has an append-only history and a `seo-rollback` target; set the
     * option `wpos_seo_journal_legacy` to false (or filter
     * `wpos_seo_journal_legacy_writes`) to restore the old no-journal behaviour.
     * In `legacy` the engine only records + writes through to an incumbent adapter;
     * it never renders (rendersHead() is still false).
     */
    public function journalsWrites(): bool
    {
        if ($this->isEnabled()) {
            return true;
        }

        return (bool) \apply_filters(
            'wpos_seo_journal_legacy_writes',
            (bool) \get_option('wpos_seo_journal_legacy', true)
        );
    }

    /**
     * The REAL actor behind a live write, for journal provenance and the approval
     * record: the agent turn (X-WPCursor-Session header when present), the WordPress
     * user the backend acts for (X-WPCursor-Acting-User-Id) and the route. Replaces
     * the old fixed "approved via WPOS" string.
     *
     * @return array{actor: ActorContext, reason: string, session: string, acting_user: string}
     */
    public function writeAttribution(?\WP_REST_Request $request = null, string $route = ''): array
    {
        $session = '';
        $user = '';
        if ($request !== null) {
            $session = (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_SESSION);
            $user = (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        }
        if ($session === '' && isset($_SERVER[\WPOS\Core\LegacyProtocol::SERVER_SESSION])) {
            $session = (string) $_SERVER[\WPOS\Core\LegacyProtocol::SERVER_SESSION];
        }
        $session = substr((string) \preg_replace('/[^A-Za-z0-9_\-:.]/', '', $session), 0, 64);
        $user = substr((string) \preg_replace('/[^0-9]/', '', $user), 0, 20);
        $turn = $session !== '' ? $session : 'unattributed';
        $actor = new ActorContext(
            actorKind: 'agent',
            actorId: 'agent-turn:' . $turn,
            capabilities: Capability::cases(),
            tool: $route !== '' ? $route : null,
            attributes: ['session' => $session, 'acting_user_id' => $user],
        );
        $reason = sprintf(
            'auto-approved by site policy (no human gate on this path): agent turn %s, acting user %s%s',
            $turn,
            $user !== '' ? $user : 'unknown',
            $route !== '' ? ', route ' . $route : ''
        );

        return ['actor' => $actor, 'reason' => $reason, 'session' => $session, 'acting_user' => $user];
    }

    /**
     * Undo a journaled run: append the engine's compensating facts (reverse order,
     * from prev_json), fan the reverted fields out to the incumbent adapter, then
     * bring the authoritative LEGACY row back in line with the journal for the
     * touched post subjects (unless legacy is retired). Live callers: REST
     * `POST /seo/rollback` and the `wpos/seo-rollback` ability.
     *
     * Not undone (not journaled as engine facts): side-store fields (schema_graph,
     * scores, entities) and redirects.
     *
     * @return array{ok: bool, error: ?string, data: array<string, mixed>}
     */
    public function rollbackRun(string $runId, ?string $reason = null, ?ActorContext $actor = null): array
    {
        if (!\WposSeo\Contracts\RunId::isValid($runId)) {
            return ['ok' => false, 'error' => 'run_id is not a valid run id', 'data' => []];
        }
        try {
            $run = \WposSeo\Contracts\RunId::fromString($runId);
            $touched = []; // subject urn => list<FieldId::value>
            foreach ($this->container()->facts()->byRun($run) as $fact) {
                $touched[$fact->subject->toString()][$fact->fieldId->value] = true;
            }
            $env = $this->dispatch('agentseo-v1/rollback', array_filter([
                'run_id' => $runId,
                'reason' => $reason,
            ], static fn($v) => $v !== null), $actor);
            if (!$env->ok) {
                return ['ok' => false, 'error' => $env->error?->message ?? 'rollback failed', 'data' => []];
            }
            $legacySynced = $this->syncLegacyAfterRollback($touched);

            return [
                'ok' => true,
                'error' => null,
                'data' => (is_array($env->data) ? $env->data : []) + [
                    'subjects' => array_keys($touched),
                    'rollback_run_id' => $env->runId?->toString(),
                    'legacy_rows_synced' => $legacySynced,
                ],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * After a rollback, rewrite the touched legacy columns from the journal (a column
     * the run added and the rollback cleared becomes ''). No-op when legacy is retired
     * or the legacy table is gone.
     *
     * @param array<string, array<string, bool>> $touched subject urn => field wire => true
     */
    private function syncLegacyAfterRollback(array $touched): int
    {
        if ($this->isLegacyRetired()) {
            return 0;
        }
        $wireToCol = array_flip(\WPOS\Seo\LegacySeoMapper::fieldMap());
        $repo = new \WPOS\Database\SeoRepository();
        $n = 0;
        foreach ($touched as $urn => $fields) {
            try {
                $subject = \WposSeo\Contracts\SubjectUrn::parse($urn);
            } catch (\Throwable $e) {
                continue;
            }
            if ($subject->kind !== \WposSeo\Contracts\SubjectUrn::KIND_POST) {
                continue;
            }
            $postId = (int) ($subject->parts[0] ?? 0);
            if ($postId <= 0) {
                continue;
            }
            $get = $this->dispatch('agentseo-v1/seo-get', ['subject_urn' => $urn]);
            $current = ($get->ok && is_array($get->data['fields'] ?? null)) ? $get->data['fields'] : [];
            $row = \WPOS\Seo\LegacySeoMapper::toLegacyRow($current, $postId, 'post');
            $update = [];
            foreach (array_keys($fields) as $wire) {
                $col = $wireToCol[$wire] ?? null;
                if ($col === null) {
                    continue;
                }
                $update[$col] = (string) ($row[$col] ?? '');
            }
            if ($update !== [] && $repo->saveMetadata($postId, 'post', $update)) {
                $n++;
            }
        }

        return $n;
    }

    /** True only when the engine OWNS <head> rendering (the flip): wpos_seo. */
    public function rendersHead(): bool
    {
        return $this->state() === self::STATE_WPOS_SEO;
    }

    /**
     * LEGACY RETIREMENT gate (C2.4 / D1). When true, the engine is the SOLE authority
     * for SEO METADATA and REDIRECTS — the legacy metadata table
     * (wp_wpos_seo_metadata) and the legacy redirect table are no longer read or
     * written (redirects run engine-only via the wp_wpos_seo_redirects store; D2), so the
     * SeoRepository metadata+redirect paths / SeoFrontend / importer / parity / canary can
     * be deleted. The dashboard/audit/list reads are engine-backed when retired
     * (EngineSeoStats), sitemap no-index reads the journal, and robots rules are
     * option-backed — none depend on the retired tables. STILL legacy (deferred; their
     * tables are NOT retired by this flag, so no degradation): internal LINKS and
     * entities. Porting links (to drop wp_wpos_seo_links) requires gating the two
     * getLinks scoring reads in analyzePost/updateMetadata — do that with the links port.
     *
     * Requires the site to be on wpos_seo (engine renders) — a site cannot retire
     * legacy while legacy is still its renderer. Retirement is a COMMITMENT: once set,
     * setState() blocks rolling back below wpos_seo (see setState) because the engine-
     * only writes accumulated while retired never reached the legacy renderer, so a
     * rollback would render stale/missing SEO. Un-retire explicitly via
     * setLegacyRetired(false) first. Default false = today's behavior (legacy-first
     * dual-write) is unchanged; the flip is the one-release overlap that precedes
     * physically deleting the legacy code (D4).
     */
    public function isLegacyRetired(): bool
    {
        return (bool) \get_option('wpos_seo_legacy_retired', false)
            && $this->rendersHead();
    }

    /** The raw persisted retirement intent (independent of current render state). */
    public function isLegacyRetiredIntent(): bool
    {
        return (bool) \get_option('wpos_seo_legacy_retired', false);
    }

    /**
     * Set the retirement flag. Guarded: only allowed to turn ON when the engine
     * already owns rendering (wpos_seo) — you cannot retire the legacy renderer out
     * from under a site that still renders from it.
     */
    public function setLegacyRetired(bool $retired): bool
    {
        if ($retired && !$this->rendersHead()) {
            return false;
        }
        // Re-arming legacy (retired → not): replay the engine journal back into the
        // legacy metadata table FIRST, while reads are still engine-only, so a
        // subsequent rollback renders the CURRENT SEO instead of the stale snapshot
        // frozen at retirement time. This is what makes the retirement gate reversible.
        // ALL-OR-NOTHING: if any subject fails to replay, DON'T clear the flag — the
        // site stays safely retired (engine still authoritative) and the admin can retry
        // (the replay is idempotent). Clearing the flag on a partial replay would strand
        // the failed subjects with stale legacy rows the moment someone rolls back.
        if (!$retired && $this->isLegacyRetiredIntent()) {
            if (!$this->backfillLegacyFromEngine()) {
                return false;
            }
        }
        \update_option('wpos_seo_legacy_retired', $retired);

        return true;
    }

    /**
     * Replay the engine side (journal + SeoSideStore) back into the legacy metadata
     * table for every post subject, reconstructing the legacy row via readLegacyShape.
     * Idempotent (saveMetadata upserts) and therefore safely re-runnable. Used by
     * un-retire so re-arming legacy hands a FRESH table to the renderer.
     *
     * Returns true when the replay is COMPLETE (every enumerated post subject written,
     * or nothing to do — legacy table already gone post-D4). Returns false if ANY
     * subject's write failed, so the caller can abort the un-retire and stay retired.
     *
     * SCALE NOTE: this walks all engine subjects synchronously (~4 DB round-trips each).
     * Fine for typical sites; on a very large fleet member the un-retire (an admin
     * rollback op) should be driven in chunks/background — wire that alongside the
     * production un-retire caller in D2/D3. A mid-run PHP timeout leaves the flag set
     * (still retired = safe); a retry resumes idempotently.
     */
    /**
     * The legacy [object_type, object_id] of an archive subject (PG-030), or null.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function legacyArchiveKey(\WposSeo\Contracts\SubjectUrn $subject): ?array
    {
        return match ($subject->kind) {
            \WposSeo\Contracts\SubjectUrn::KIND_TERM => ['term', (int) $subject->parts[0]],
            \WposSeo\Contracts\SubjectUrn::KIND_USER => ['user', (int) $subject->parts[0]],
            \WposSeo\Contracts\SubjectUrn::KIND_ARCHIVE_POST_TYPE => ['archive', ArchiveSeo::postTypeArchiveId((string) $subject->parts[0])],
            default => null,
        };
    }

    public function backfillLegacyFromEngine(): bool
    {
        global $wpdb;
        $has = static function (string $table) use ($wpdb): bool {
            return (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s',
                DB_NAME,
                $table
            )) > 0;
        };

        $legacyTable = $wpdb->prefix . 'wpos_seo_metadata';
        if (!$has($legacyTable)) {
            return true; // nothing to backfill into (legacy already deleted) — not a failure
        }

        // Enumerate every subject the engine knows: journal state heads ∪ side-store rows.
        $urns = [];
        $stateTable = $wpdb->prefix . \WposSeo\Contracts\Schema::TABLE_STATE;
        if ($has($stateTable)) {
            $stateUrns = $wpdb->get_col("SELECT DISTINCT subject_urn FROM {$stateTable}");
            if (is_array($stateUrns)) {
                $urns = array_map('strval', $stateUrns);
            }
        }
        $urns = array_values(array_unique(array_merge($urns, (new SeoSideStore())->subjectUrns())));

        $repo = new \WPOS\Database\SeoRepository();
        $count = 0;
        $failed = 0;
        foreach ($urns as $urn) {
            try {
                $parsed = \WposSeo\Contracts\SubjectUrn::parse($urn);
            } catch (\Throwable $e) {
                continue;
            }
            // PG-030: term / author / post-type archive rows live whole in the
            // side store; restore them to their legacy (object_type, id) row.
            $archive = self::legacyArchiveKey($parsed);
            if ($archive !== null) {
                $row = (new SeoSideStore())->getArchive($urn);
                if ($row === []) {
                    continue;
                }
                if ($repo->saveMetadata($archive[1], $archive[0], $row)) {
                    $count++;
                } else {
                    $failed++;
                }
                continue;
            }
            // Legacy metadata is keyed by post/page objects (the render + parity
            // authority); other subjects have no legacy row to restore.
            if ($parsed->kind !== \WposSeo\Contracts\SubjectUrn::KIND_POST) {
                continue;
            }
            $objectId = (int) ($parsed->parts[0] ?? 0);
            if ($objectId <= 0) {
                continue;
            }
            // Engine-side full legacy row — reads engine-only (still retired at this point).
            $row = $this->readLegacyShape($objectId, 'post', []);
            if (!is_array($row) || $row === []) {
                continue;
            }
            // Strip identity/timestamp columns saveMetadata manages itself.
            unset($row['object_id'], $row['object_type'], $row['id'], $row['created_at'], $row['updated_at']);
            if ($repo->saveMetadata($objectId, 'post', $row)) {
                $count++;
            } else {
                $failed++;
            }
        }

        if ($failed > 0) {
            \error_log("[wpos-seo] legacy backfill incomplete: {$count} written, {$failed} failed; staying retired");

            return false;
        }

        return true;
    }

    /**
     * Create the four wp_wpos_seo_* tables (journal/state/render/redirects). Idempotent
     * (dbDelta-based); safe to run on every activation regardless of the flag.
     */
    public function migrate(): void
    {
        global $wpdb;
        self::migrateLegacyAseoNames($wpdb); // rename-in-place BEFORE install() creates empty new tables
        (new Migrations($wpdb))->install();
        SeoSideStore::install(); // C2.2 — journal the SIDE_FIELDS the engine doesn't model

        // dbDelta reports nothing when a CREATE fails, so check the result. A missing
        // table is logged here and retried on the next admin_init (migrate() runs from
        // Plugin::checkMigrations on every wp-admin load).
        $missing = self::missingTables();
        if ($missing !== []) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            \error_log('WPOS: WPOS SEO tables missing after migrate: ' . implode(', ', $missing) . ' — ' . $wpdb->last_error);
        }
    }

    /**
     * The wp_wpos_seo_* tables the engine needs that do not exist, by full name.
     * Empty when the engine's storage is complete — the precondition for turning
     * the engine on (see the activation auto-enable in the main plugin file).
     *
     * @return string[]
     */
    public static function missingTables(): array
    {
        global $wpdb;

        $missing = [];
        foreach (array_keys(\WposSeo\Contracts\Schema::all()) as $base) {
            $table = $wpdb->prefix . $base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                $missing[] = $table;
            }
        }
        if (!SeoSideStore::tableExists()) {
            $missing[] = $wpdb->prefix . 'wpos_seo_side';
        }

        return $missing;
    }

    /**
     * Why the engine can't be switched on, or '' when its storage is complete.
     * Every forward flip (legacy → shadow → wpos_seo) checks this: shadow
     * dual-writes and the importer journals into these tables, and wpos_seo reads
     * them, so an engine without them silently drops SEO data (#1885). A missing
     * table gets one more create attempt here first, since REST and agent calls
     * don't pass through the admin_init migrate().
     */
    public function storageRefusal(): string
    {
        SeoSideStore::resetTableCheck(); // ask the database, not the recorded answer
        if (self::missingTables() === []) {
            return '';
        }
        $this->migrate();
        $missing = self::missingTables();
        if ($missing === []) {
            return '';
        }

        return 'WPOS SEO can\'t be enabled: its database tables could not be created ('
            . implode(', ', $missing) . '). The database error is in the PHP error log. Your SEO is unchanged.';
    }

    /**
     * One-time, idempotent migration of the pre-2.3 STORAGE identifiers to the
     * "wpos_seo" product names, run on every migrate() (activation + upgrade) so a
     * site's existing data carries over losslessly instead of stranding under names
     * the renamed code no longer queries. STORAGE ONLY:
     *
     *  - tables   wp_aseo_{facts,state,render,side,redirects} -> wp_wpos_seo_*
     *  - options  agentseo_* AND aseo_* (GSC creds, IndexNow key, plan state) -> wpos_seo_*
     *  - flag     option wpos_seo_engine value 'agentseo' -> 'wpos_seo'
     *  - plan transients (ephemeral) are dropped (see below)
     *
     * The engine's WIRE/MACHINE-CONTRACT identifiers are deliberately NOT touched
     * (they stay 'aseo:'/'agentseo-v1', matching the upstream engine): the subject-URN
     * scheme 'aseo:subject:' stored in subject_urn/source_urn, the render sentinels
     * '<!-- aseo:begin -->', and the 'agentseo-v1' provenance tool ids. Because those
     * VALUES are unchanged, a bare table+option rename is sufficient and there is
     * nothing to rewrite inside any row — which is why this is simple and safe.
     */
    private static function migrateLegacyAseoNames(\wpdb $wpdb): void
    {
        $suffixes = ['facts', 'state', 'render', 'side', 'redirects'];

        // Presence gate (NOT a run-once flag): do work only while a legacy STORAGE
        // artifact exists, so nothing is stranded if pre-2.3 data appears LATER (a DB
        // restore / partial copy). Every step below is idempotent, so re-running on
        // each admin_init is safe; once nothing legacy remains this returns early.
        $hasLegacyTable = false;
        foreach ($suffixes as $s) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'aseo_' . $s)))) {
                $hasLegacyTable = true;
                break;
            }
        }
        $hasLegacyOption = (bool) $wpdb->get_var(
            "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE 'agentseo\\_%' OR option_name LIKE 'aseo\\_%' "
            . "OR (option_name = 'wpos_seo_engine' AND option_value = 'agentseo') "
            . "OR option_name LIKE '\\_transient\\_aseo\\_plan\\_%' "
            . "OR option_name LIKE '\\_transient\\_timeout\\_aseo\\_plan\\_%' LIMIT 1"
        );
        if (!$hasLegacyTable && !$hasLegacyOption) {
            return;
        }

        // (1) Rename the storage tables. Fast path when the target doesn't exist yet
        // (the normal upgrade: install() creates wp_wpos_seo_* AFTER this runs). If a
        // target already exists (exotic: a pre-2.3 backup restored ONTO a migrated
        // site), do NOT merge — preserve the legacy table under a uniquified backup
        // name (zero data loss, drops it out of detection so the gate converges) and
        // log for manual review. The stored subject_urn/source_urn values stay
        // 'aseo:subject:' — the code reads that scheme, so no row rewrite is needed.
        foreach ($suffixes as $s) {
            $old = $wpdb->prefix . 'aseo_' . $s;
            $new = $wpdb->prefix . 'wpos_seo_' . $s;
            if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old)))) {
                continue;
            }
            if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new)))) {
                $wpdb->query("RENAME TABLE `{$old}` TO `{$new}`");
            } else {
                $bak = $wpdb->prefix . 'wpos_seo_legacybak_' . $s;
                $n = 1;
                while ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($bak)))) {
                    $bak = $wpdb->prefix . 'wpos_seo_legacybak_' . $s . '_' . (++$n);
                }
                $wpdb->query("RENAME TABLE `{$old}` TO `{$bak}`");
                \error_log("[wpos-seo] {$old} coexisted with the already-migrated {$new}; preserved as {$bak} for manual review (not auto-merged).");
            }
        }

        // (2) Carry over BOTH pre-rename option namespaces to wpos_seo_*: 'agentseo_*'
        // (config/filters) AND 'aseo_*' — the runtime STORES (GSC OAuth tokens in
        // aseo_gsc_credentials, the IndexNow key + rate-limit, plan state). Value- and
        // autoload-preserving; existence checked by ROW; the legacy row is deleted ONLY
        // once the new one is confirmed persisted, so a value can never be dropped
        // uncopied (even if a write silently fails, e.g. an over-length option name).
        $optId = function (string $name) use ($wpdb): ?string {
            return $wpdb->get_var($wpdb->prepare(
                "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $name
            ));
        };
        $oldOpts = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'agentseo\\_%' OR option_name LIKE 'aseo\\_%'"
        );
        foreach ((array) $oldOpts as $old) {
            $old = (string) $old;
            // Per-subject GSC metrics cache (aseo_gsc_m_<sha256(urn)>) is re-fetchable;
            // just drop the orphan (it re-populates on the next GSC pull).
            if (str_starts_with($old, 'aseo_gsc_m_')) {
                delete_option($old);
                continue;
            }
            $prefix = str_starts_with($old, 'agentseo_') ? 'agentseo_' : 'aseo_';
            $new = 'wpos_seo_' . substr($old, strlen($prefix));
            $oldVal = get_option($old);
            if ($optId($new) === null) {
                $autoload = $wpdb->get_var($wpdb->prepare(
                    "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                    $old
                ));
                add_option($new, $oldVal, '', in_array($autoload, ['no', 'off', 'auto-off'], true) ? 'no' : 'yes');
            } else {
                // The wpos_seo_* option already exists. If it is an empty placeholder
                // (e.g. a default written before migration), the real legacy value wins;
                // otherwise keep the live value but preserve the legacy one for review.
                $newVal = get_option($new);
                $newEmpty = ($newVal === false || $newVal === '' || $newVal === []);
                $oldEmpty = ($oldVal === false || $oldVal === '' || $oldVal === []);
                if ($newEmpty && !$oldEmpty) {
                    update_option($new, $oldVal);
                } elseif (!$oldEmpty && $newVal !== $oldVal) {
                    update_option($new . '_legacybak', $oldVal, false);
                    \error_log("[wpos-seo] option {$old} conflicted with an existing {$new}; preserved legacy value as {$new}_legacybak.");
                }
            }
            // Delete the legacy row ONLY once the new one is confirmed present.
            if ($optId($new) !== null) {
                delete_option($old);
            }
        }

        // (3) Flag value: the option KEY 'wpos_seo_engine' is unchanged; only its
        // pre-rename VALUE 'agentseo' migrates to 'wpos_seo'. Read the DB value with the
        // SAME raw SQL the presence gate uses (line ~189), NOT get_option(): under a
        // persistent object cache a stale cached value would hide a DB 'agentseo' (e.g.
        // an out-of-band restore), so get_option()==='agentseo' could be false while the
        // gate keeps firing on the raw DB value → the flip would never run and the scan
        // would loop forever. update_option() then writes DB + refreshes the cache.
        $rawFlag = $wpdb->get_var(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wpos_seo_engine' LIMIT 1"
        );
        if ($rawFlag === 'agentseo') {
            update_option('wpos_seo_engine', self::STATE_WPOS_SEO);
        }

        // (4) Drop pending plan transients (prefix aseo_plan_). They are short-TTL,
        // re-mintable, and fail-safe when absent (TransactionEngine treats a vanished
        // plan as expired), so dropping is simplest and lossless in practice. Enumerate
        // + delete_transient() clears whichever backend holds them (also covers an
        // object cache for the rows we can see); the raw DELETE is the wp_options
        // backstop. Under a persistent object cache the rows aren't in wp_options and
        // simply self-expire — harmless.
        $planTransients = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_aseo\\_plan\\_%'"
        );
        foreach ((array) $planTransients as $opt) {
            \delete_transient(substr((string) $opt, strlen('_transient_')));
        }
        $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_aseo\\_plan\\_%' "
            . "OR option_name LIKE '\\_transient\\_timeout\\_aseo\\_plan\\_%'"
        );
    }

    public function container(): Container
    {
        if ($this->container === null) {
            global $wpdb;
            $this->container = new Container($wpdb, $this->secret());
        }

        return $this->container;
    }

    public function dispatcher(): ToolDispatcher
    {
        return $this->container()->dispatcher();
    }

    public function engine(): TransactionEngine
    {
        return $this->container()->engine();
    }

    /**
     * Dispatch an engine tool in-process and return its envelope. The REST
     * endpoint has already authenticated the caller (X-MCP-API-Key / WP cap),
     * so this actor carries the SEO write capabilities; the engine's own gate
     * is a second, in-depth layer. Attribution defaults to an agent actor so
     * journal provenance reflects backend-driven writes.
     *
     * @param array<string, mixed> $input
     */
    public function dispatch(string $ability, array $input, ?ActorContext $actor = null): ResultEnvelope
    {
        return $this->dispatcher()->dispatch($ability, $input, $actor ?? $this->actor());
    }

    // ── Engine redirect store access (D2 redirect port) ─────────────────────────
    // The engine's redirect table (wp_wpos_seo_redirects) is standalone and already
    // populated by mirrorRedirectToEngine + served by RobotsManager::matchRedirectJournal.
    // These helpers let the REST layer READ/DELETE it so redirects can become
    // engine-authoritative when legacy is retired, mirroring the metadata gate.

    private function redirectStore(): \WposSeo\Domain\Redirect\WpdbRedirectStore
    {
        return $this->container()->redirectStore();
    }

    /**
     * Engine-journaled redirects, reshaped to the legacy list row. NB: the engine
     * table has no hit_count/last_hit analytics columns, so those are omitted (the
     * engine-authoritative list drops redirect hit analytics).
     *
     * Active rows only by default: a re-created source leaves its replaced rows in
     * the table (soft-deactivated history), and listing those made one source show
     * up several times although only the active row is ever served (PG-089).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listEngineRedirects(bool $includeInactive = false): array
    {
        $store = $this->redirectStore();
        $out = [];
        foreach ($includeInactive ? $store->all() : $store->allActive() as $r) {
            $out[] = $this->engineRedirectRow($r);
        }

        return $out;
    }

    /** One engine redirect (active or not) by its engine redirect_id, reshaped; or null. */
    public function findEngineRedirectById(int $redirectId): ?array
    {
        foreach ($this->redirectStore()->all() as $r) {
            if ($r->redirectId === $redirectId) {
                return $this->engineRedirectRow($r);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function engineRedirectRow(\WposSeo\Contracts\Redirect $r): array
    {
        // source_urn is aseo:subject:url:<abs>; present the path, like the legacy list.
        $abs = $r->source->parts[0] ?? $r->source->toString();
        $path = self::homeRelativePath(\wp_parse_url($abs, PHP_URL_PATH) ?: $abs);

        return [
            'id' => $r->redirectId,
            'source_url' => $path,
            'target_url' => $r->target,
            'status_code' => $r->statusCode,
            'is_active' => $r->isActive ? 1 : 0,
            'is_regex' => $r->isRegex ? 1 : 0,
        ];
    }

    /**
     * The mirror stores home_url($sourcePath), so on a subdirectory install
     * (home `https://ex.com/blog`) the engine URL's path is `/blog/x` while the
     * caller and the legacy table use `/x`. Strip the home path so a listed
     * source_url round-trips into create/delete and matches its legacy twin.
     */
    public static function homeRelativePath(string $path): string
    {
        $home = rtrim((string) (\wp_parse_url(\home_url(), PHP_URL_PATH) ?? ''), '/');
        if ($home === '' || $path === '') {
            return $path;
        }
        if ($path === $home) {
            return '/';
        }
        if (strpos($path, $home . '/') === 0) {
            return substr($path, strlen($home));
        }

        return $path;
    }

    /** The active engine redirect for a source PATH (reshaped), or null. */
    public function findEngineRedirect(string $sourcePath): ?array
    {
        try {
            $source = \WposSeo\Contracts\SubjectUrn::forUrl(\home_url($sourcePath));
        } catch (\Throwable $e) {
            return null;
        }
        $r = $this->redirectStore()->findBySource($source);
        if ($r === null) {
            return null;
        }

        return [
            'id' => $r->redirectId,
            'source_url' => $sourcePath,
            'target_url' => $r->target,
            'status_code' => $r->statusCode,
            'is_active' => $r->isActive ? 1 : 0,
        ];
    }

    /**
     * Delete the engine redirect for a source PATH (reconstructs the same
     * aseo:subject:url: URN the mirror wrote). Used to mirror a legacy delete into
     * the journal. Returns true when one existed and was removed.
     */
    public function deleteEngineRedirect(string $sourcePath): bool
    {
        try {
            $source = \WposSeo\Contracts\SubjectUrn::forUrl(\home_url($sourcePath));
        } catch (\Throwable $e) {
            return false;
        }
        $store = $this->redirectStore();
        $r = $store->findBySource($source);
        if ($r === null || $r->redirectId === null) {
            return false;
        }

        return $store->delete($r->redirectId);
    }

    /** Delete an engine redirect directly by its engine redirect_id. */
    public function deleteEngineRedirectById(int $redirectId): bool
    {
        return $this->redirectStore()->delete($redirectId);
    }

    /**
     * Match a request URI against the engine redirect store, SLASH-INSENSITIVELY — like
     * the legacy SeoRepository::matchRedirect, which served both `/x` and `/x/`. The
     * engine stores the source as `aseo:subject:url:<home_url(path)>` byte-exact, so a
     * naive lookup would only serve the exact slash-variant that was stored; we probe
     * both the trailing-slash and no-slash URN forms. Returns {target_url, status_code}
     * or null. This is the SOLE redirect serve path once legacy is retired.
     *
     * @return array{target_url: string, status_code: int}|null
     */
    public function matchEngineRedirect(string $requestUri): ?array
    {
        $path = \wp_parse_url($requestUri, PHP_URL_PATH);
        if ($path === null || $path === false || $path === '') {
            return null;
        }
        $base = \rtrim($path, '/');
        $noSlash = 'aseo:subject:url:' . \home_url($base === '' ? '/' : $base);
        $slash = 'aseo:subject:url:' . \home_url(($base === '' ? '' : $base) . '/');

        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_redirects';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT target, status_code FROM {$table}
                 WHERE source_urn IN (%s, %s) AND is_active = 1
                 ORDER BY (source_urn = %s) DESC, redirect_id DESC LIMIT 1",
                $noSlash,
                $slash,
                $noSlash
            ),
            ARRAY_A
        );
        if (!$row) {
            return null;
        }

        return ['target_url' => (string) $row['target'], 'status_code' => (int) $row['status_code']];
    }

    /**
     * Run a set of engine changes through the plan → approve → apply lifecycle.
     * Shared by the ewb → journal importer (Phase 2, {@see EwbSeoImporter}).
     * Best-effort and self-contained: never throws; returns a small result.
     *
     * @param array<int, array<string, mixed>> $changes from LegacySeoMapper::toChanges()
     * @return array{ok: bool, planned: bool, applied: bool, reason: ?string}
     */
    public function importChanges(string $subjectUrn, array $changes, bool $apply, string $reason = 'imported from ewb-seo'): array
    {
        try {
            $plan = $this->dispatch('agentseo-v1/seo-update', [
                'subject_urn' => $subjectUrn,
                'changes' => $changes,
                'mode' => 'plan',
            ]);
            $planId = is_array($plan->data ?? null) ? ($plan->data['plan_id'] ?? null) : null;
            if (!$plan->ok || $planId === null) {
                return ['ok' => false, 'planned' => false, 'applied' => false, 'reason' => $plan->error?->message ?? 'no plan_id'];
            }
            if (!$apply) {
                return ['ok' => true, 'planned' => true, 'applied' => false, 'reason' => null];
            }
            if (!empty($plan->data['requires_approval'])) {
                $approve = $this->dispatch('agentseo-v1/approve', ['plan_id' => $planId, 'reason' => $reason]);
                if (!$approve->ok) {
                    return ['ok' => false, 'planned' => true, 'applied' => false, 'reason' => $approve->error?->message ?? 'approve failed'];
                }
            }
            $applyRes = $this->dispatch('agentseo-v1/apply', ['plan_id' => $planId]);
            return [
                'ok' => $applyRes->ok,
                'planned' => true,
                'applied' => $applyRes->ok,
                'reason' => $applyRes->ok ? null : ($applyRes->error?->message ?? 'apply failed'),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'planned' => false, 'applied' => false, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Read a subject's SEO back OUT of the journal, shaped exactly like the legacy
     * SeoRepository::getMetadata row (via LegacySeoMapper::toLegacyRow). This is
     * the read-side counterpart to the P1 dual-write: once WPOS SEO is
     * authoritative, reads should come from the journal, not the legacy table —
     * the step that lets the legacy `wp_wpos_seo_*` tables be retired.
     *
     * The engine models the core SEO fields; SIDE_FIELDS the engine does not model
     * (schema_graph, scores, entities) are passed in by the caller from wherever
     * they still live (the legacy row, until they too are journaled — C2 follow-up).
     *
     * @param array<string, mixed> $fallbackSideFields legacy side columns used only
     *   for fields not yet in the journaled SeoSideStore (transition fallback)
     * @return array<string, mixed>|null null when nothing is journaled for the subject
     */
    public function readLegacyShape(int $objectId, string $objectType, array $fallbackSideFields = []): ?array
    {
        try {
            $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();
            $get = $this->dispatch('agentseo-v1/seo-get', ['subject_urn' => $subject]);
        } catch (\Throwable $e) {
            return null;
        }
        // A subject with no journaled CORE facts returns ok=false / empty fields — that
        // is NOT an error: the subject may still carry SIDE-store data (scores, schema,
        // focus_entities written with no accompanying core field). So treat "no facts"
        // as empty core and still consult the side store below, rather than bailing here.
        $fields = ($get->ok && is_array($get->data['fields'] ?? null)) ? $get->data['fields'] : [];

        // SIDE_FIELDS from the journaled side store (C2.2), with the legacy row as
        // a fallback for anything not yet re-imported into the store.
        $sideFields = array_merge($fallbackSideFields, (new SeoSideStore())->get($subject));

        // Nothing on the engine side at all (no core fields AND no side-store data) →
        // return null so the caller shows an empty record / falls back to legacy.
        if ($fields === [] && $sideFields === []) {
            return null;
        }
        // No engine-journaled CORE fields but the side store DOES hold data
        // (scores/schema_type/focus_entities from analyze/schema/metabox writes).
        // Pre-retirement we still prefer the full legacy row, so signal a fallback with
        // null. Once retired there is NO legacy fallback, so surface the side-store-only
        // record instead of silently dropping it. (Audit: side-field-only reads vanished
        // when retired because this returned null before the side store was consulted.)
        if ($fields === [] && !$this->isLegacyRetired()) {
            return null;
        }

        // Match SeoRepository::getMetadata's DECODED shape exactly: the store /
        // legacy column hold schema_graph + focus_entities as JSON strings, but
        // getMetadata json_decodes them to arrays and consumers (SchemaGenerator)
        // expect arrays — otherwise the engine path renders a stringified,
        // malformed "@graph". (Battalion CRITICAL: schema_graph double-encode.)
        if (array_key_exists('schema_graph', $sideFields) && is_string($sideFields['schema_graph'])) {
            $sideFields['schema_graph'] = $sideFields['schema_graph'] !== ''
                ? json_decode($sideFields['schema_graph'], true)
                : null;
        }
        if (array_key_exists('focus_entities', $sideFields) && is_string($sideFields['focus_entities']) && $sideFields['focus_entities'] !== '') {
            $decoded = json_decode($sideFields['focus_entities'], true);
            $sideFields['focus_entities'] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $sideFields['focus_entities'];
        }

        return LegacySeoMapper::toLegacyRow($fields, $objectId, $objectType, $sideFields);
    }

    /** A full-SEO-capability actor for in-process, already-authenticated calls. */
    public function actor(string $actorId = 'wpos-backend'): ActorContext
    {
        return new ActorContext(
            actorKind: 'agent',
            actorId: $actorId,
            capabilities: Capability::cases(),
        );
    }

    /**
     * HMAC plan-signing secret for the engine. Persisted once per site; derived
     * from WordPress salts so it is stable and site-unique without storing a
     * hand-managed key.
     */
    private function secret(): string
    {
        $secret = \get_option(self::SECRET_OPTION);
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }
        // Internal static entropy for the first-run HMAC secret derivation. It is
        // NOT wire-visible (never transmitted) and NOT a storage key, so it is treated
        // as internal (wpos_seo), not part of the agentseo machine contract. The value
        // is arbitrary as long as it is stable: the derived secret is persisted to
        // SECRET_OPTION on first use (below), so changing this literal is a no-op for
        // every existing site. (Matches upstream to minimize vendor-sync divergence; value is arbitrary.)
        $secret = \hash_hmac('sha256', 'wpos-seo-plan-signing', \wp_salt('secure_auth'));
        \add_option(self::SECRET_OPTION, $secret, '', false);

        return $secret;
    }
}
