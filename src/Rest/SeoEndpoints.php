<?php
/**
 * SEO Engine REST Endpoints
 *
 * Provides REST API for all SEO operations: metadata CRUD, schema generation,
 * link analysis, entity management, redirects, robots.txt, llms.txt, and sitemap.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Database\SeoRepository;
use WPOS\Seo\ContentFacts;
use WPOS\Seo\LegacySeoMapper;
use WPOS\Seo\RedirectQuery;
use WPOS\Seo\SeoEngineProvider;

class SeoEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    private SeoRepository $repository;
    private ?SeoEngineProvider $seoEngine = null;

    public function __construct()
    {
        $this->repository = new SeoRepository();
    }

    private function seoEngine(): SeoEngineProvider
    {
        return $this->seoEngine ??= new SeoEngineProvider();
    }

    /**
     * Retirement-safe SEO read (D1): returns the current stored SEO for a subject
     * WITHOUT ever hard-depending on the legacy table. When the engine is authoritative
     * (shadow/wpos_seo) it reconstructs from the journal + SeoSideStore (proven
     * self-sufficient); otherwise it reads the legacy row — UNLESS legacy is retired,
     * in which case the legacy table is never touched (it no longer exists). Always
     * returns an array so no caller fatals once the legacy table is deleted (C2.4).
     *
     * @return array<string, mixed>
     */
    private function readMetaSafe(int $objectId, string $objectType, ?string $archiveSubject = null): array
    {
        // Retirement-only engine read: while NOT retired, behavior is byte-identical to
        // pre-D1 (legacy row) so the default path is unchanged. Only once legacy is
        // retired (table gone) do we source from the engine journal + SeoSideStore
        // (proven self-sufficient), degrading to [] if that subject isn't journaled.
        if ($this->seoEngine()->isLegacyRetired()) {
            if (in_array($objectType, ['post', 'page'], true)) {
                $engineRow = $this->seoEngine()->readLegacyShape($objectId, $objectType, []);
                if (is_array($engineRow)) {
                    return $engineRow;
                }
            }
            // Term / author / post-type archive rows live in the SeoSideStore (PG-030).
            if ($archiveSubject !== null) {
                return (new \WPOS\Seo\SeoSideStore())->getArchive($archiveSubject);
            }
            return [];
        }

        return $this->repository->getMetadata($objectId, $objectType) ?: [];
    }

    /**
     * P1 dual-write: after the (authoritative) legacy save, mirror the engine-
     * managed fields into the WPOS SEO journal via seo.update so the write gains
     * plan→apply→verify, an append-only history, rollback, and incumbent write-
     * through — WITHOUT changing the response the caller sees (the legacy path
     * already ran and is the source of truth in P1). Best-effort: any engine
     * failure is logged and swallowed so the endpoint can never regress. Authority
     * flips to the engine in P3 (rendering + reads). post/page subjects only;
     * term/user/archive stay legacy-only.
     *
     * @param array<string, mixed> $data legacy columns just saved
     */
    /**
     * Journal a legacy SEO write into the engine (dual-write + side fields) — the
     * SHARED path for both REST updateMetadata and the classic metabox save, so a
     * metabox edit under wpos_seo produces a frozen render (else it is invisible
     * in the rendered head). No-op unless the engine is enabled.
     * (Battalion CRITICAL: metabox save never journaled.)
     *
     * @param array<string, mixed> $data legacy columns just saved
     */
    public function mirrorWrite(int $objectId, string $objectType, array $data): void
    {
        $this->mirrorToEngine($objectId, $objectType, $data);
        $this->mirrorSideFields($objectId, $objectType, $data);
    }

    /**
     * C2.2b: journal the SIDE_FIELDS the engine doesn't model (schema_graph,
     * schema_type, scores, entities) into the plugin-side SeoSideStore on a live
     * edit — the write-side counterpart to the importer's side-field journaling,
     * so post-flip edits stay journaled and the legacy table can be retired.
     * Additive + best-effort; the legacy save is authoritative.
     *
     * @param array<string, mixed> $data legacy columns just saved
     */
    private function mirrorSideFields(int $objectId, string $objectType, array $data): void
    {
        if (!$this->seoEngine()->isEnabled() || !in_array($objectType, ['post', 'page'], true)) {
            return;
        }
        $side = array_intersect_key($data, array_flip(\WPOS\Seo\SeoSideStore::FIELDS));
        if ($side === []) {
            return;
        }
        try {
            $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();
            (new \WPOS\Seo\SeoSideStore())->set($subject, $side);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] side-field mirror failed for post ' . $objectId . ': ' . $e->getMessage());
        }
    }

    private function mirrorToEngine(int $objectId, string $objectType, array $data, ?\WP_REST_Request $request = null): ?string
    {
        if (!$this->seoEngine()->journalsWrites() || !in_array($objectType, ['post', 'page'], true)) {
            return null;
        }
        $engineData = array_intersect_key($data, array_flip(LegacySeoMapper::engineColumns()));
        if ($engineData === []) {
            return null; // nothing the engine manages changed
        }
        $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();

        // The engine stamps its own fixed actor id on every fact, so the real actor
        // (agent turn + acting user) is recorded in each item's reason, which lands in
        // the fact's provenance.
        $changes = LegacySeoMapper::toChanges($engineData);
        $who = $this->seoEngine()->writeAttribution($request, $request !== null ? $request->get_route() : '');
        foreach ($changes['items'] as &$item) {
            $item['reason'] = substr('written by ' . $who['actor']->actorId . ' (acting user ' . ($who['acting_user'] ?: 'unknown') . ')', 0, 300);
        }
        unset($item);

        return $this->runEngineWrite('agentseo-v1/seo-update', [
            'subject_urn' => $subject,
            'changes' => $changes,
        ], $objectId, $request);
    }

    /**
     * Before the FIRST journaled write of a field, record the value the legacy row
     * held (as its own "baseline" run) so a later rollback restores the real previous
     * value instead of clearing a field the journal never knew about. Call BEFORE the
     * legacy save. Best-effort; a failure only means that field's rollback clears it.
     *
     * @param array<string, mixed> $data legacy columns about to be saved
     */
    private function journalLegacyBaseline(int $objectId, string $objectType, array $data): void
    {
        if (!$this->seoEngine()->journalsWrites() || $this->seoEngine()->isLegacyRetired()
            || !in_array($objectType, ['post', 'page'], true)) {
            return;
        }
        try {
            $cols = array_intersect(array_keys($data), LegacySeoMapper::engineColumns());
            if ($cols === []) {
                return;
            }
            $prev = $this->repository->getMetadata($objectId, $objectType);
            if (!is_array($prev) || $prev === []) {
                return;
            }
            $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();
            $get = $this->seoEngine()->dispatch('agentseo-v1/seo-get', ['subject_urn' => $subject]);
            $have = ($get->ok && is_array($get->data['fields'] ?? null)) ? $get->data['fields'] : [];
            $map = LegacySeoMapper::fieldMap();
            $baseline = [];
            foreach ($cols as $col) {
                $val = $prev[$col] ?? null;
                if ($val === null || $val === '') {
                    continue;
                }
                $journaled = $have[$map[$col]] ?? null;
                // Absent from the journal, or the legacy row drifted from it (an edit that
                // bypassed the journal): record the legacy value so rollback restores it.
                // robots is format-translated, so only absence is compared for it.
                if ($journaled === null || ($col !== 'robots_directives' && (string) $journaled !== (string) $val)) {
                    $baseline[$col] = $val;
                }
            }
            if ($baseline !== []) {
                $this->seoEngine()->importChanges(
                    $subject,
                    LegacySeoMapper::toChanges($baseline),
                    true,
                    'baseline: legacy value before first journaled write'
                );
            }
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] baseline journal failed for post ' . $objectId . ': ' . $e->getMessage());
        }
    }

    /**
     * Mirror a schema write into the WPOS SEO journal (Phase 1 — extends the
     * dual-write from metadata to `POST /seo/schema`). Additive: the legacy
     * saveMetadata already ran and is authoritative; this journals the schema so
     * it gains rollback + incumbent write-through. post/page only, flag-gated.
     *
     * @param array<string, mixed> $graph the @graph JSON-LD the legacy path saved
     */
    private function mirrorSchemaToEngine(int $objectId, string $objectType, string $schemaType, array $graph): void
    {
        if (!$this->seoEngine()->isEnabled() || !in_array($objectType, ['post', 'page'], true)) {
            return;
        }
        // ewb builds a free-form multi-node @graph (WebSite/Org/WebPage/Article/…);
        // the engine's schema-upsert validates ONE typed JSON-LD node against its
        // SchemaNode. Extract the node whose @type matches so the shapes line up.
        $node = null;
        foreach ($graph as $n) {
            if (is_array($n) && (($n['@type'] ?? null) === $schemaType)) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return; // no matching typed node to mirror (best-effort; legacy save is authoritative)
        }
        $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();
        $this->runEngineWrite('agentseo-v1/schema-upsert', [
            'subject_urn' => $subject,
            'schema_type' => $schemaType,
            'schema' => $node,
        ], $objectId);
    }

    /**
     * Mirror a redirect create into the WPOS SEO journal. Dual-writes the redirect to
     * the engine table (wp_wpos_seo_redirects) so it gains rollback + engine visibility,
     * and — once legacy is retired (D2) — becomes the SOLE redirect store. The source
     * path is promoted to an absolute URI for the engine's `aseo:subject:url:` source_urn.
     *
     * Returns true when the engine write succeeded (skipped-because-not-enabled also
     * returns true — there is nothing to mirror in the legacy-only state). The delete
     * side is mirrored separately via SeoEngineProvider::deleteEngineRedirect(), keyed
     * by source URN (not the legacy row id).
     */
    private function mirrorRedirectToEngine(string $sourcePath, string $targetUrl, int $statusCode): bool
    {
        if (!$this->seoEngine()->isEnabled()) {
            return true;
        }
        // engine status enum is 301/302/307/308/410/451; legacy already validated
        // to a subset of these, so pass through as-is.
        //
        // NB: redirect-upsert is a domain-write tool — mode:plan is a preview with
        // no persisted plan_id, so it does NOT use the seo-update plan→approve→apply
        // cycle. Apply directly with mode:apply.
        try {
            $sourceUrn = \WposSeo\Contracts\SubjectUrn::forUrl(home_url($sourcePath))->toString();
            $apply = $this->seoEngine()->dispatch('agentseo-v1/redirect-upsert', [
                'source_urn' => $sourceUrn,
                'target' => $targetUrl,
                'status_code' => $statusCode,
                'mode' => 'apply',
            ]);
            if (!$apply->ok) {
                \error_log('[wpos-seo] redirect-upsert apply failed for ' . $sourcePath
                    . ': ' . ($apply->error?->message ?? 'unknown'));
            }

            return $apply->ok;
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] redirect mirror threw for ' . $sourcePath . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Shared plan → approve → apply lifecycle for a journaled engine write.
     * WPOS owns the human-in-the-loop upstream (the user accepted before the
     * endpoint was called), so a high-risk change is approved here. Returns the apply run id (for
     * `seo-rollback`) or null. Best-effort: every failure is logged and swallowed so the endpoint can never regress —
     * the legacy write already ran and is authoritative in Phase 1.
     *
     * @param array<string, mixed> $baseInput the tool's plan-mode input (minus `mode`)
     */
    private function runEngineWrite(string $ability, array $baseInput, int $objectId, ?\WP_REST_Request $request = null): ?string
    {
        try {
            $engine = $this->seoEngine();
            $attr = $engine->writeAttribution($request, $request !== null ? $request->get_route() : '');
            $actor = $attr['actor'];

            // 1. plan (preview + risk + approval gate).
            $plan = $engine->dispatch($ability, $baseInput + ['mode' => 'plan'], $actor);
            $planId = is_array($plan->data ?? null) ? ($plan->data['plan_id'] ?? null) : null;
            if (!$plan->ok || $planId === null) {
                \error_log('[wpos-seo] ' . $ability . ' plan failed for post ' . $objectId
                    . ': ' . ($plan->error?->message ?? 'no plan_id'));
                return null;
            }

            // 2. approval. The engine state machine still requires an approval record for
            // a high-risk plan, but this path has NO human gate: the record names the real
            // actor (agent turn + acting user) and says so, instead of claiming a person
            // approved it.
            if (!empty($plan->data['requires_approval'])) {
                $approve = $engine->dispatch('agentseo-v1/approve', [
                    'plan_id' => $planId,
                    'reason' => $attr['reason'],
                ], $actor);
                if (!$approve->ok) {
                    \error_log('[wpos-seo] approve failed for post ' . $objectId
                        . ': ' . ($approve->error?->message ?? 'unknown'));
                    return null;
                }
            }

            // 3. apply (journaled, incumbent write-through, reversible).
            $apply = $engine->dispatch('agentseo-v1/apply', ['plan_id' => $planId], $actor);
            if (!$apply->ok) {
                \error_log('[wpos-seo] apply failed for post ' . $objectId
                    . ': ' . ($apply->error?->message ?? 'unknown'));
                return null;
            }

            return $apply->runId?->toString();
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] engine mirror-write (' . $ability . ') threw for post ' . $objectId . ': ' . $e->getMessage());
            return null;
        }
    }

    public function register(): void
    {
        $this->registerRoutes();
    }

    public function registerRoutes(): void
    {
        // Dashboard stats
        register_rest_route(self::NAMESPACE, '/seo/dashboard', [
            'methods' => 'GET',
            'callback' => [$this, 'getDashboard'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // SEO metadata CRUD
        register_rest_route(self::NAMESPACE, '/seo/metadata/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getMetadata'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer'],
                    'object_type' => ['default' => 'post', 'type' => 'string'],
                    // object_type 'archive': the post type whose archive this is (id is then ignored).
                    'archive_post_type' => ['type' => 'string'],
                ],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateMetadata'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer'],
                    'archive_post_type' => ['type' => 'string'],
                ],
            ],
        ]);

        // Audit queue — published posts needing SEO analysis
        register_rest_route(self::NAMESPACE, '/seo/audit-queue', [
            'methods' => 'GET',
            'callback' => [$this, 'getAuditQueue'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // List metadata with filters
        register_rest_route(self::NAMESPACE, '/seo/metadata', [
            'methods' => 'GET',
            'callback' => [$this, 'listMetadata'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Schema generation
        register_rest_route(self::NAMESPACE, '/seo/schema/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSchema'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'generateSchema'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'replace_faq' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Overwrite (or, when the page has no FAQ, remove) a hand-written FAQPage in the stored graph. Default false keeps it and returns a warning. The stored graph is always overwritten; the previous one is kept in a one-slot backup.',
                    ],
                ],
            ],
        ]);

        // Opt-in migration of graphs generated before provenance stamping existed.
        register_rest_route(self::NAMESPACE, '/seo/schema/regenerate-generated', [
            'methods' => 'POST',
            'callback' => [$this, 'regenerateGeneratedSchemas'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Links
        register_rest_route(self::NAMESPACE, '/seo/links/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getLinks'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // (Re)start the batched link-graph backfill over every published post.
        register_rest_route(self::NAMESPACE, '/seo/links/backfill', [
            'methods' => 'POST',
            'callback' => [$this, 'backfillLinks'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/seo/links/suggest/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'suggestLinks'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Entities
        register_rest_route(self::NAMESPACE, '/seo/entities', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getEntities'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'saveEntity'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/seo/entities/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getPostEntities'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // AI generation endpoints
        register_rest_route(self::NAMESPACE, '/seo/meta/generate/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'generateMeta'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/seo/alt-text/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'generateAltText'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Analysis
        register_rest_route(self::NAMESPACE, '/seo/analyze/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'analyzePost'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Robots.txt
        register_rest_route(self::NAMESPACE, '/seo/robots', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getRobots'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateRobots'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // LLMs.txt
        register_rest_route(self::NAMESPACE, '/seo/llms-txt', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getLlmsTxt'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'regenerateLlmsTxt'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Redirects
        register_rest_route(self::NAMESPACE, '/seo/redirects', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getRedirects'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createRedirect'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/seo/redirects/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'deleteRedirect'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'source_url' => [
                    'type' => 'string',
                    'required' => false,
                    'description' => 'The source path the caller means to delete (as listed). When it does not match the redirect with this id the delete is refused with 409.',
                ],
            ],
        ]);

        // Sitemap
        register_rest_route(self::NAMESPACE, '/seo/sitemap/generate', [
            'methods' => 'POST',
            'callback' => [$this, 'regenerateSitemap'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Global settings
        register_rest_route(self::NAMESPACE, '/seo/settings', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSettings'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateSettings'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Phase 2 migration: import this site's legacy ewb-seo data into the
        // WPOS SEO journal. Backend-driven per site during rollout. Defaults to a
        // dry-run; pass {"apply": true} to write.
        register_rest_route(self::NAMESPACE, '/seo/migrate', [
            'methods' => 'POST',
            'callback' => [$this, 'migrateToEngine'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Phase 4 rollout control: read/advance the per-site migration state
        // (legacy → shadow → wpos_seo) and run the parity gate. The backend
        // drives the fleet through these per site.
        register_rest_route(self::NAMESPACE, '/seo/engine', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getEngineState'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'setEngineState'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
        // Guarded enable for the React Settings panel button — runs the same
        // fresh-install / shadow→migrate→verify→canary orchestration as the
        // wp-admin AgentSEO Engine page (SeoEngineAdmin::enable()), so the
        // button doesn't need parity to already be green before it can act.
        register_rest_route(self::NAMESPACE, '/seo/engine/enable', [
            'methods' => 'POST',
            'callback' => [$this, 'guidedEnableEngine'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
        register_rest_route(self::NAMESPACE, '/seo/verify-parity', [
            'methods' => 'POST',
            'callback' => [$this, 'verifyParity'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
        // Undo a journaled SEO write by the `engine_run_id` the write returned.
        register_rest_route(self::NAMESPACE, '/seo/rollback', [
            'methods' => 'POST',
            'callback' => [$this, 'rollbackRun'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
        register_rest_route(self::NAMESPACE, '/seo/canary', [
            'methods' => 'POST',
            'callback' => [$this, 'runCanary'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Undo a journaled SEO write: compensating facts from the run's prev values, the
     * incumbent (if any) returned to its previous values, and the authoritative legacy
     * row brought back in line. The run id is the `engine_run_id` an earlier
     * `POST /seo/metadata/{id}` returned.
     */
    public function rollbackRun(\WP_REST_Request $request): \WP_REST_Response
    {
        $runId = trim((string) $request->get_param('run_id'));
        if ($runId === '') {
            return new \WP_REST_Response(['error' => 'run_id is required'], 400);
        }
        $reason = $request->get_param('reason');
        $attr = $this->seoEngine()->writeAttribution($request, $request->get_route());
        $res = $this->seoEngine()->rollbackRun(
            $runId,
            is_string($reason) && $reason !== '' ? sanitize_text_field($reason) : 'rollback by ' . $attr['actor']->actorId,
            $attr['actor']
        );
        if (!$res['ok']) {
            return new \WP_REST_Response(['ok' => false, 'error' => $res['error']], 409);
        }

        return new \WP_REST_Response(['ok' => true] + $res['data'], 200);
    }

    /**
     * Post-flip render canary: from `shadow`, snapshot the live legacy <head>,
     * flip to `wpos_seo`, snapshot again, diff the rendered SEO tags, and
     * auto-rollback if anything material regressed. The teeth the data-only
     * parity gate lacks — it catches derived tags (twitter:card, OG, JSON-LD,
     * templated title) the field check is blind to. Returns the diff report.
     */
    public function runCanary(\WP_REST_Request $request): \WP_REST_Response
    {
        $limit = (int) ($request->get_param('limit') ?: 10);
        try {
            $report = (new \WPOS\Seo\SeoCanaryVerifier($this->seoEngine()))->run($limit);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] canary endpoint aborted: ' . $e->getMessage());
            // Backstop: never leave the site on wpos_seo if the canary threw.
            try {
                $this->seoEngine()->setState(\WPOS\Seo\SeoEngineProvider::STATE_SHADOW);
            } catch (\Throwable $ignored) {
            }
            $report = ['outcome' => 'error', 'flipped' => false, 'error' => $e->getMessage()];
        }
        // Always 200 for a well-formed report (including outcome:error) so the
        // backend driver can map it to HELD rather than the wpApiClient throwing
        // on a 4xx and halting the whole cohort. (Battalion HIGH: 409-halts-cohort.)
        return new \WP_REST_Response($report, 200);
    }

    /** Rollout status: current state + the parity gate + import completeness. */
    public function getEngineState(\WP_REST_Request $request): \WP_REST_Response
    {
        $engine = $this->seoEngine();
        // Once legacy is retired the legacy table is gone, so the parity verifier (which
        // diffs engine vs the legacy row) has no oracle to compare against — skip it and
        // report the terminal retired state instead of scanning a dropped table.
        $retired = $engine->isLegacyRetired();
        $parity = $retired
            ? ['ready' => true, 'retired' => true]
            : (new \WPOS\Seo\SeoParityVerifier($engine))->verify();

        return new \WP_REST_Response([
            'state' => $engine->state(),
            'states' => \WPOS\Seo\SeoEngineProvider::STATES,
            'renders_head' => $engine->rendersHead(),
            'dual_writing' => $engine->isEnabled(),
            'legacy_retired' => $retired,
            // Last canary outcome so a silent auto-rollback is visible to the fleet
            // (a canary_held site is state=shadow but with a rolled_back marker).
            'canary_last' => \get_option('wpos_seo_canary_last', null),
            'parity' => $parity,
        ], 200);
    }

    /**
     * Guarded enable — drives the same fresh-install / shadow→migrate→verify→
     * canary flow as {@see \WPOS\Seo\SeoEngineAdmin::enable()}, so the
     * caller doesn't have to pre-run parity/canary itself before advancing.
     */
    public function guidedEnableEngine(\WP_REST_Request $request): \WP_REST_Response
    {
        $engine = $this->seoEngine();
        $outcome = (new \WPOS\Seo\SeoEngineAdmin())->enableOutcome($engine);

        if ($outcome['refused']) {
            return new \WP_REST_Response([
                'error' => $outcome['message'],
                'missing_tables' => \WPOS\Seo\SeoEngineProvider::missingTables(),
                'state' => $engine->state(),
            ], 409);
        }

        return new \WP_REST_Response([
            'message' => $outcome['message'],
            'state' => $engine->state(),
            'renders_head' => $engine->rendersHead(),
        ], 200);
    }

    /**
     * Advance / roll back the migration state. Guard: advancing to 'wpos_seo'
     * (the head-render flip) requires a passing parity gate unless {force:true}.
     * Rolling back (to shadow/legacy) is the kill switch and is unrestricted UNLESS
     * legacy has been retired (D1) — then the engine-only writes never reached the
     * legacy renderer, so setState() refuses the rollback and this returns 409.
     */
    public function setEngineState(\WP_REST_Request $request): \WP_REST_Response
    {
        $target = (string) $request->get_param('state');
        $force = filter_var($request->get_param('force'), FILTER_VALIDATE_BOOLEAN);
        $engine = $this->seoEngine();

        // Backward-compat: accept the pre-rename value 'agentseo' (from an older
        // backend or a saved link) BEFORE the STATES validation, mirroring the alias
        // in SeoEngineProvider::setState() — otherwise the endpoint would 400 first
        // and the alias would be unreachable.
        if ($target === 'agentseo') {
            $target = \WPOS\Seo\SeoEngineProvider::STATE_WPOS_SEO;
        }

        if (!in_array($target, \WPOS\Seo\SeoEngineProvider::STATES, true)) {
            return new \WP_REST_Response(['error' => 'invalid state', 'states' => \WPOS\Seo\SeoEngineProvider::STATES], 400);
        }

        // Any forward step (legacy → shadow → wpos_seo) needs the engine's tables;
        // `force` skips the parity gate, not this. Rolling back is never blocked.
        $rank = [
            \WPOS\Seo\SeoEngineProvider::STATE_LEGACY => 0,
            \WPOS\Seo\SeoEngineProvider::STATE_SHADOW => 1,
            \WPOS\Seo\SeoEngineProvider::STATE_WPOS_SEO => 2,
        ];
        if (($rank[$target] ?? 0) > ($rank[$engine->state()] ?? 0)) {
            $refusal = $engine->storageRefusal();
            if ($refusal !== '') {
                return new \WP_REST_Response([
                    'error' => $refusal,
                    'missing_tables' => \WPOS\Seo\SeoEngineProvider::missingTables(),
                    'state' => $engine->state(),
                ], 409);
            }
        }

        // Gate only the forward flip to head-rendering; rollback is unrestricted.
        if ($target === \WPOS\Seo\SeoEngineProvider::STATE_WPOS_SEO && !$force) {
            $parity = (new \WPOS\Seo\SeoParityVerifier($engine))->verify();
            if (empty($parity['ready'])) {
                return new \WP_REST_Response([
                    'error' => 'parity gate failed — engine not ready to render; migrate/verify first or pass force=true',
                    'parity' => $parity,
                ], 409);
            }
        }

        if (!$engine->setState($target)) {
            // The only way setState refuses a valid target: a rollback below wpos_seo
            // while legacy is retired. Surface it instead of a false 200/no-op.
            return new \WP_REST_Response([
                'error' => 'rollback refused — legacy is retired on this site; re-arm legacy (which backfills it from the engine) before rolling back',
                'state' => $engine->state(),
                'legacy_retired' => $engine->isLegacyRetired(),
            ], 409);
        }

        return new \WP_REST_Response(['state' => $engine->state(), 'renders_head' => $engine->rendersHead()], 200);
    }

    /** Run the parity gate and return its full report. */
    public function verifyParity(\WP_REST_Request $request): \WP_REST_Response
    {
        // No legacy oracle once retired — the legacy table is gone. Report ready+retired
        // rather than scanning a dropped table.
        if ($this->seoEngine()->isLegacyRetired()) {
            return new \WP_REST_Response(['ready' => true, 'retired' => true, 'failed' => 0, 'checked' => 0], 200);
        }
        $sample = (int) ($request->get_param('sample') ?: 25);
        $report = (new \WPOS\Seo\SeoParityVerifier($this->seoEngine()))->verify($sample);

        return new \WP_REST_Response($report, 200);
    }

    /**
     * Import the site's legacy ewb-seo tables into the WPOS SEO journal
     * ({@see \WPOS\Seo\EwbSeoImporter}). Idempotent; dry-run by default.
     */
    public function migrateToEngine(\WP_REST_Request $request): \WP_REST_Response
    {
        $apply = filter_var($request->get_param('apply'), FILTER_VALIDATE_BOOLEAN);
        // Once legacy is retired its tables are gone — there is nothing to import, and
        // scanning the dropped table would error. The engine is already the authority.
        if ($this->seoEngine()->isLegacyRetired()) {
            return new \WP_REST_Response([
                'imported' => 0,
                'metadata' => ['imported' => 0, 'errors' => 0],
                'retired' => true,
                'note' => 'legacy retired — nothing to import; engine is the sole authority',
            ], 200);
        }
        // Ensure the wp_wpos_seo_* tables exist — the backend drives migration via
        // this endpoint without an admin page load, so activation/admin_init may
        // not have created them yet on a freshly-updated site. Idempotent.
        $this->seoEngine()->migrate();
        $importer = new \WPOS\Seo\EwbSeoImporter($this->seoEngine());
        $report = $importer->import($apply);

        return new \WP_REST_Response($report, 200);
    }

    // ========================================================================
    // Permission Check
    // ========================================================================

    /**
     * Permission callback. Every SEO route runs locally (no call to the WPOS
     * service), so none is licence-gated (WordPress.org guideline 5): an admin
     * with manage_options, or the backend with its MCP key / request token,
     * may use them with or without a licence.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // Auth method 1: WordPress nonce (admin UI)
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // Auth method 2: MCP API key (backend MCP server)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Auth method 3: Signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users even without nonce
        if (current_user_can('manage_options')) {
            return true;
        }

        return Security::mcpKeyNotProvisioned($request) ?: new \WP_Error(
            'rest_forbidden',
            'Authentication required.',
            ['status' => 401]
        );
    }

    private function verifyRequestToken(string $token): bool
    {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded || !isset($decoded['timestamp'], $decoded['nonce'], $decoded['signature'])) {
                return false;
            }

            $age = time() - (int) $decoded['timestamp'];
            if ($age < 0 || $age > 300) {
                return false;
            }

            $siteId = get_option('wpos_site_id', '');
            $mcpApiKey = Security::getMcpApiKey();
            if (empty($mcpApiKey)) {
                return false;
            }

            $expectedSignature = hash_hmac(
                'sha256',
                $decoded['timestamp'] . $decoded['nonce'] . $siteId,
                $mcpApiKey
            );

            if (!hash_equals($expectedSignature, (string) $decoded['signature'])) {
                return false;
            }

            // Replay defense: a nonce is accepted only once per window (audit M5).
            return \WPOS\Rest\RequestNonceGuard::claim((string) $decoded['nonce']);
        } catch (\Exception $e) {
            return false;
        }
    }

    // ========================================================================
    // Dashboard
    // ========================================================================

    public function getDashboard(\WP_REST_Request $request): \WP_REST_Response
    {
        // D2: once legacy is retired the metadata table is gone — compute the dashboard
        // from the engine journal (state projection + side store + engine redirects)
        // instead of scanning the dropped legacy table.
        if ($this->seoEngine()->isLegacyRetired()) {
            $stats = (new \WPOS\Seo\EngineSeoStats($this->seoEngine()))->dashboardStats();

            return new \WP_REST_Response($stats, 200);
        }

        return new \WP_REST_Response($this->repository->getDashboardStats(), 200);
    }

    // ========================================================================
    // Metadata
    // ========================================================================

    public function getMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        $objectType = $request->get_param('object_type') ?: 'post';
        $validObjectTypes = ['post', 'page', 'term', 'user', 'archive'];
        if (!in_array($objectType, $validObjectTypes, true)) {
            return new \WP_REST_Response(['error' => 'Invalid object_type'], 400);
        }
        $objectId = self::metadataObjectId($request, $objectType);

        $meta = $this->seoEngine()->isLegacyRetired() ? [] : $this->repository->getMetadata($objectId, $objectType);

        // Term / author / post-type archive rows (PG-030): from the SeoSideStore
        // once legacy is retired, or when an engine site has no legacy row.
        $archiveSubject = self::archiveSubject($request, $objectType, $objectId);
        if (!$meta && $archiveSubject !== null && $this->seoEngine()->isEnabled()) {
            $sideRow = (new \WPOS\Seo\SeoSideStore())->getArchive($archiveSubject);
            if ($sideRow !== []) {
                return new \WP_REST_Response(['object_id' => $objectId, 'object_type' => $objectType] + $sideRow, 200);
            }
        }

        // Engine-backed read (C2): once WPOS SEO is authoritative, return the SEO
        // from the journal (shaped like the legacy row) instead of the legacy
        // table — the read-side of the P1 dual-write, and the step toward retiring
        // the legacy tables. SIDE_FIELDS the engine doesn't model (schema_graph,
        // scores, entities) are carried through from the legacy row until they too
        // are journaled. Falls back to the legacy row when nothing is journaled.
        if ($this->seoEngine()->isEnabled() && in_array($objectType, ['post', 'page'], true)) {
            $sideFields = is_array($meta)
                ? array_intersect_key($meta, array_flip(LegacySeoMapper::SIDE_FIELDS))
                : [];
            $engineRow = $this->seoEngine()->readLegacyShape($objectId, $objectType, $sideFields);
            if ($engineRow !== null) {
                return new \WP_REST_Response($engineRow, 200);
            }
        }

        if (!$meta) {
            return new \WP_REST_Response([
                'object_id' => $objectId,
                'object_type' => $objectType,
                'meta_title' => null,
                'meta_description' => null,
            ], 200);
        }

        return new \WP_REST_Response($meta, 200);
    }

    public function getAuditQueue(\WP_REST_Request $request): \WP_REST_Response
    {
        $perPage = (int) ($request->get_param('per_page') ?: 20);
        $perPage = max(1, min($perPage, 50));

        // D2: engine-backed audit queue when retired (projection instead of legacy scan).
        if ($this->seoEngine()->isLegacyRetired()) {
            $posts = (new \WPOS\Seo\EngineSeoStats($this->seoEngine()))->postsNeedingAudit($perPage);

            return new \WP_REST_Response($posts, 200);
        }

        $posts = $this->repository->getPostsNeedingAudit($perPage);

        return new \WP_REST_Response($posts, 200);
    }

    public function listMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        $objectType = $request->get_param('object_type');
        $validObjectTypes = ['post', 'page', 'term', 'user', 'archive'];
        if ($objectType !== null && !in_array($objectType, $validObjectTypes, true)) {
            return new \WP_REST_Response(['error' => 'Invalid object_type'], 400);
        }

        $filters = [
            'object_type' => $objectType,
            'missing_meta' => $request->get_param('missing_meta'),
            'min_seo_score' => $request->get_param('min_seo_score'),
            'max_seo_score' => $request->get_param('max_seo_score'),
            'per_page' => $request->get_param('per_page') ? min((int) $request->get_param('per_page'), 100) : null,
            'page' => $request->get_param('page'),
        ];

        $filters = array_filter($filters, function ($v) {
            return $v !== null;
        });

        // D2: engine-backed listing when retired (reshaped from the journal via
        // readLegacyShape) instead of scanning the dropped legacy table.
        if ($this->seoEngine()->isLegacyRetired()) {
            $list = (new \WPOS\Seo\EngineSeoStats($this->seoEngine()))->listMetadata($filters);

            return new \WP_REST_Response($list, 200);
        }

        return new \WP_REST_Response($this->repository->listMetadata($filters), 200);
    }

    public function updateMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        $objectType = $request->get_param('object_type') ?: 'post';
        $validObjectTypes = ['post', 'page', 'term', 'user', 'archive'];
        if (!in_array($objectType, $validObjectTypes, true)) {
            return new \WP_REST_Response(['error' => 'Invalid object_type'], 400);
        }
        $objectId = self::metadataObjectId($request, $objectType);
        if ($objectType === 'archive' && $objectId <= 0) {
            return new \WP_REST_Response(['error' => 'object_type archive needs archive_post_type (the post type whose archive this is)'], 400);
        }
        $archiveSubject = self::archiveSubject($request, $objectType, $objectId);
        if (in_array($objectType, ['term', 'user', 'archive'], true) && $archiveSubject === null
            && $this->seoEngine()->isLegacyRetired()) {
            // Retired sites store archive rows by engine subject; without one the
            // write would be lost (and reported as success).
            return new \WP_REST_Response(['error' => 'Cannot store this archive row: pass a valid id, or archive_post_type for object_type archive'], 400);
        }

        $allowedFields = [
            'meta_title', 'meta_description', 'canonical_url', 'robots_directives',
            'og_title', 'og_description', 'og_image', 'og_image_id',
            'twitter_title', 'twitter_description', 'twitter_image',
            'schema_type', 'schema_graph', 'focus_entities',
            'seo_score', 'aeo_score', 'readability_score', 'last_analyzed',
        ];

        $textFields = ['meta_title', 'meta_description', 'og_title', 'og_description', 'twitter_title', 'twitter_description', 'robots_directives', 'schema_type'];
        $urlFields = ['canonical_url', 'og_image', 'twitter_image'];
        $intFields = ['og_image_id', 'seo_score', 'aeo_score', 'readability_score'];
        $jsonFields = ['schema_graph', 'focus_entities'];

        $data = [];
        foreach ($allowedFields as $field) {
            $value = $request->get_param($field);
            if ($value !== null) {
                if (in_array($field, $textFields, true)) {
                    $data[$field] = sanitize_text_field($value);
                } elseif (in_array($field, $urlFields, true)) {
                    $data[$field] = esc_url_raw($value);
                } elseif (in_array($field, $intFields, true)) {
                    $data[$field] = (int) $value;
                } elseif (in_array($field, $jsonFields, true)) {
                    if (is_array($value)) {
                        $data[$field] = $value;
                    }
                    // Reject non-array values for JSON fields (strings could contain XSS)
                } elseif ($field === 'last_analyzed') {
                    $data[$field] = sanitize_text_field($value);
                }
            }
        }

        if (empty($data)) {
            return new \WP_REST_Response(['error' => 'No data provided'], 400);
        }

        // Legacy-retirement gate (D1/C2.4): once legacy is retired the engine is the
        // sole authority — skip the legacy table write entirely. Until then, legacy is
        // written first + authoritative (P1). The engine journal is fed by the mirror
        // below in BOTH modes, so it is the surviving write path after deletion.
        // Undo ledger: capture the engine's view of this post before anything below can change it.
        if (in_array($objectType, ['post', 'page'], true)) {
            \WPOS\Undo\UndoRecorder::captureSeoEngine($objectId);
        }
        // A caller-supplied schema_graph is hand/agent-authored from here on: replace the
        // "generated by us" stamp with the hand marker (never delete it: an unstamped
        // graph is taken for pre-stamping generator output) so no regenerate replaces it.
        // If its FAQPage is byte-identical to the stored generated one (an agent
        // round-tripped the graph to change another field), the marker records that,
        // so generate_schema still refreshes the FAQ instead of keeping it as hand-written.
        if (array_key_exists('schema_graph', $data) && in_array($objectType, ['post', 'page'], true)) {
            \WPOS\Seo\SchemaGenerator::markHandAuthored($objectId, $this->unchangedGeneratedFaq($objectId, $objectType, $data['schema_graph']));
        }
        $this->journalLegacyBaseline($objectId, $objectType, $data);
        if (!$this->seoEngine()->isLegacyRetired()) {
            $success = $this->repository->saveMetadata($objectId, $objectType, $data);
            if (!$success) {
                return new \WP_REST_Response(['error' => 'Failed to save metadata'], 500);
            }
        }

        // Mirror the write into the WPOS SEO journal (the sole write when retired;
        // additive P1 mirror otherwise). Never alters the response.
        $engineRunId = $this->mirrorToEngine($objectId, $objectType, $data, $request);
        if ($engineRunId !== null) {
            \WPOS\Undo\UndoRecorder::linkSeoRun($objectId, $engineRunId);
        }
        // C2.2b: journal the SIDE_FIELDS (schema_graph, scores, …) on live edits too.
        $this->mirrorSideFields($objectId, $objectType, $data);
        // PG-030: archive rows go to the SeoSideStore on engine sites (the only
        // store once legacy is retired; a mirror before that, so retirement keeps them).
        $archiveWarning = null;
        if ($archiveSubject !== null && $this->seoEngine()->isEnabled()) {
            try {
                $stored = (new \WPOS\Seo\SeoSideStore())->setArchive($archiveSubject, $data);
                $why = $stored ? '' : 'the SEO side table is missing or the write failed';
            } catch (\Throwable $e) {
                $why = $e->getMessage();
            }
            if ($why !== '') {
                \error_log('[wpos-seo] archive side-store write failed for ' . $archiveSubject . ': ' . $why);
                // Retired legacy: the side store is the only store, so nothing was saved.
                if ($this->seoEngine()->isLegacyRetired()) {
                    return new \WP_REST_Response(['error' => 'Failed to save metadata', 'code' => 'side_store_write_failed'], 500);
                }
                // Legacy kept the row; only the engine mirror is missing.
                $archiveWarning = 'Saved, but the copy in the SEO engine store failed (' . $why . '); it will be missing if legacy SEO is retired before this is saved again.';
            }
        }

        // Auto re-analyze SEO score when key metadata fields change
        $scoreAffectingFields = ['meta_title', 'meta_description', 'schema_graph', 'focus_entities'];
        $needsReAnalysis = !empty(array_intersect(array_keys($data), $scoreAffectingFields));

        $analysisResult = null;
        // Only posts/pages are scored: a term, user or archive ID is not a post ID,
        // and get_post() on it would re-score an unrelated post (PG-030).
        if ($needsReAnalysis && in_array($objectType, ['post', 'page'], true)) {
            $post = get_post($objectId);
            if ($post) {
                $facts = $this->contentFacts($post);
                $content = $facts['text'];
                // Score against the authoritative record: legacy row until retired,
                // engine-backed shape (which reflects the write just mirrored) after.
                $meta = $this->readMetaSafe($objectId, $objectType);
                $wordCount = $facts['words'];

                // Quick score recalculation (same logic as analyzePost)
                $score = 100;
                $metaTitle = $meta['meta_title'] ?? '';
                if (empty($metaTitle)) {
                    $score -= 15;
                } elseif (mb_strlen($metaTitle) > 60) {
                    $score -= 5;
                } elseif (mb_strlen($metaTitle) < 30) {
                    $score -= 5;
                }
                $metaDesc = $meta['meta_description'] ?? '';
                if (empty($metaDesc)) {
                    $score -= 15;
                } elseif (mb_strlen($metaDesc) > 160) {
                    $score -= 5;
                } elseif (mb_strlen($metaDesc) < 70) {
                    $score -= 5;
                }
                if ($wordCount < 300) {
                    $score -= 10;
                }
                if (empty($meta['schema_graph'])) {
                    $score -= 5;
                }
                $links = $this->repository->getLinks($objectId);
                $internalLinks = array_filter($links, fn($l) => $l['link_type'] === 'internal');
                if (empty($internalLinks)) {
                    $score -= 5;
                }
                $score = max(0, $score);

                $scoreData = ['seo_score' => $score, 'last_analyzed' => current_time('mysql')];
                if (!$this->seoEngine()->isLegacyRetired()) {
                    $this->repository->saveMetadata($objectId, $objectType, $scoreData);
                }
                $this->mirrorSideFields($objectId, $objectType, $scoreData); // survives retirement (side store)
                $analysisResult = ['seo_score' => $score, 'auto_analyzed' => true];
            }
        }

        $result = $this->readMetaSafe($objectId, $objectType, $archiveSubject);
        if ($analysisResult) {
            $result['auto_analysis'] = $analysisResult;
        }
        if ($engineRunId !== null) {
            // Undo handle: POST /seo/rollback {run_id} or ability wpos/seo-rollback.
            $result['engine_run_id'] = $engineRunId;
        }
        if ($archiveWarning !== null && is_array($result)) {
            $result['warnings'][] = $archiveWarning;
        }
        return new \WP_REST_Response($result, 200);
    }

    /**
     * The row's object_id. Post-type archives (object_type 'archive') are named
     * by archive_post_type; their row id is derived from it (ArchiveSeo).
     */
    public static function metadataObjectId(\WP_REST_Request $request, string $objectType): int
    {
        if ($objectType === 'archive') {
            $postType = sanitize_key((string) ($request->get_param('archive_post_type') ?? ''));
            if ($postType !== '') {
                return \WPOS\Seo\ArchiveSeo::postTypeArchiveId($postType);
            }
        }

        return (int) $request->get_param('id');
    }

    /**
     * The engine subject URN for a term / user / post-type archive row, or null
     * (post rows, or an archive that cannot be named).
     */
    public static function archiveSubject(\WP_REST_Request $request, string $objectType, int $objectId): ?string
    {
        if (!in_array($objectType, ['term', 'user', 'archive'], true)) {
            return null;
        }
        $postType = '';
        if ($objectType === 'archive') {
            $postType = sanitize_key((string) ($request->get_param('archive_post_type') ?? ''));
            if ($postType === '') {
                $postType = \WPOS\Seo\ArchiveSeo::postTypeForArchiveId($objectId);
            }
        }

        return \WPOS\Seo\ArchiveSeo::subjectFor($objectType, $objectId, $postType);
    }

    // ========================================================================
    // Schema
    // ========================================================================

    public function getSchema(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $meta = $this->readMetaSafe($postId, 'post');

        // STRICTLY READ-ONLY: a read never regenerates or persists anything. A graph
        // we generated with an older generator is reported as stale; rebuilding it is
        // an explicit POST (generate for one post, regenerate-generated for the site).
        $generator = new \WPOS\Seo\SchemaGenerator();

        return new \WP_REST_Response([
            'post_id' => $postId,
            'schema_type' => $meta['schema_type'] ?? null,
            'schema_graph' => $meta['schema_graph'] ?? null,
            'stale' => $generator->isStaleGeneratedGraph($postId, $meta['schema_graph'] ?? null),
        ], 200);
    }

    /**
     * Save a generated graph (legacy row while it exists, side store always) and
     * stamp it as ours. Only ever called from an explicit POST. The graph being
     * replaced is kept in one backup slot (and captured in the undo ledger when an
     * agent run is active), so a regenerate over an edited graph is recoverable.
     *
     * PG-028: a hand/agent-written FAQPage in the stored graph is kept (merged into
     * the new graph) unless $replaceFaq; the returned report says what happened.
     * Our own output is NOT hand-written: a stamped graph still matching its stamp,
     * an unstamped graph with the generator's exact shape (saved before stamping
     * existed, possibly with the old heuristic #faq node), or $knownGenerated (the
     * migration already established it). Its FAQPage is regenerated, not kept.
     *
     * @param array<int,array<string,mixed>> $graph
     * @return array{graph: array<int,array<string,mixed>>, replaced: array<string,mixed>, warnings: list<string>}
     */
    /**
     * The FAQPage node(s) of an incoming schema_graph when they are exactly the
     * stored graph's generated FAQ (nothing in the FAQ was changed); [] otherwise.
     *
     * @param mixed $incoming
     * @return list<array<string,mixed>>
     */
    private function unchangedGeneratedFaq(int $objectId, string $objectType, $incoming): array
    {
        $faq = \WPOS\Seo\SchemaGenerator::faqNodes($incoming);
        $post = $faq !== [] ? get_post($objectId) : null;
        if (!$post instanceof \WP_Post) {
            return [];
        }
        $stored = $this->readMetaSafe($objectId, $objectType)['schema_graph'] ?? null;
        $storedFaq = \WPOS\Seo\SchemaGenerator::faqNodes($stored);
        if ($storedFaq === [] || !\WPOS\Seo\SchemaGenerator::sameFaqNodes($faq, $storedFaq)) {
            return [];
        }

        return (new \WPOS\Seo\SchemaGenerator())->isStoredFaqGenerated($post, $stored) ? $faq : [];
    }

    private function persistGeneratedGraph(\WP_Post $post, array $graph, bool $replaceFaq = false, bool $knownGenerated = false): array
    {
        $postId = (int) $post->ID;
        $before = $this->readMetaSafe($postId, 'post');
        $stored = $before['schema_graph'] ?? null;
        $generator = new \WPOS\Seo\SchemaGenerator();
        // The FAQ decides what is kept: a hand-marked graph whose FAQ is still exactly
        // ours (another field was edited) has its FAQ refreshed, not kept.
        $storedIsGenerated = $generator->isStoredGraphGenerated($post, $stored, $knownGenerated);
        $storedFaqIsGenerated = $storedIsGenerated || $generator->isStoredFaqGenerated($post, $stored);
        $merge = \WPOS\Seo\SchemaGenerator::mergeStoredFaq($stored, $graph, $storedFaqIsGenerated, $replaceFaq);
        $graph = $merge['graph'];
        \WPOS\Undo\UndoRecorder::captureSeoEngine($postId);
        $backedUp = false;
        if (!empty($stored) && $stored !== $graph) {
            update_post_meta($postId, \WPOS\Seo\SchemaGenerator::META_PREVIOUS, wp_slash((string) wp_json_encode($stored)));
            $backedUp = true;
        }
        // Keep an explicit schema_type (FAQPage is the opt-in for FAQ markup).
        $existingType = (string) ($before['schema_type'] ?? '');
        $schemaType = $existingType !== '' ? $existingType : ($post->post_type === 'page' ? 'WebPage' : 'Article');
        if (!$this->seoEngine()->isLegacyRetired()) {
            $this->repository->saveMetadata($postId, 'post', [
                'schema_type' => $schemaType,
                'schema_graph' => $graph,
            ]);
        }

        // C2.2b: journal schema_graph/schema_type into the side store so JSON-LD
        // survives legacy-table retirement even for live (post-flip) schema edits.
        // (This is the sole schema write once legacy is retired.)
        $this->mirrorSideFields($postId, 'post', ['schema_type' => $schemaType, 'schema_graph' => $graph]);
        if ($merge['preserved_hand_written']) {
            // The graph now carries hand-written content: mark it hand-authored (not
            // unstamped), so every later regenerate still sees and keeps the FAQPage
            // and the migration never selects it.
            \WPOS\Seo\SchemaGenerator::markHandAuthored($postId);
        } else {
            \WPOS\Seo\SchemaGenerator::stampGenerated($postId, $graph);
        }

        $types = static function ($g): array {
            $out = [];
            foreach (is_array($g) ? $g : [] as $node) {
                $t = is_array($node) ? ($node['@type'] ?? null) : null;
                foreach ((array) $t as $one) {
                    if (is_string($one)) {
                        $out[] = $one;
                    }
                }
            }

            return $out;
        };

        return [
            'graph' => $graph,
            'replaced' => [
                'had_stored_graph' => !empty($stored),
                'stored_was_generated' => $storedIsGenerated,
                'previous_types' => $types($stored),
                'backup_meta_key' => $backedUp ? \WPOS\Seo\SchemaGenerator::META_PREVIOUS : null,
                'faq' => $merge['faq'],
            ],
            'warnings' => $merge['warnings'],
        ];
    }

    /**
     * Opt-in, one-time migration: rebuild graphs THIS generator produced earlier.
     * A candidate either carries our stamp from an older generator version (and is
     * unedited since), or is unstamped but has exactly the generator's @id sequence
     * and only keys the generator writes (values are not compared and a missing key
     * is not detected, so a hand-edited or trimmed graph in that shape is still
     * rebuilt; it is reported as unstamped_generator_shape). A graph with an unknown
     * key or a different node list is left untouched. Dry run by
     * default; batches by post id (pass the returned next_after_id to continue).
     */
    public function regenerateGeneratedSchemas(\WP_REST_Request $request): \WP_REST_Response
    {
        // Only an explicit false-like value applies; missing, empty ("dry_run=") or junk stays a dry run.
        $dryParam = $request->get_param('dry_run');
        $dryRun = $dryParam === null || $dryParam === ''
            || filter_var($dryParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        $limit = max(1, min(100, (int) ($request->get_param('limit') ?: 25)));
        $afterId = max(0, (int) $request->get_param('after_id'));

        global $wpdb;
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        $ids = [];
        if ($types) {
            $in = implode(',', array_fill(0, count($types), '%s'));
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND ID > %d AND post_type IN ({$in}) ORDER BY ID ASC LIMIT %d",
                array_merge([$afterId], $types, [$limit])
            )));
        }

        $generator = new \WPOS\Seo\SchemaGenerator();
        $regenerated = [];
        $candidates = [];
        $candidatePosts = [];
        $skipped = 0;
        foreach ($ids as $postId) {
            $post = get_post($postId);
            $graph = $post instanceof \WP_Post ? ($this->readMetaSafe($postId, 'post')['schema_graph'] ?? null) : null;
            if (!$post instanceof \WP_Post || empty($graph)) {
                continue;
            }
            $stamped = metadata_exists('post', $postId, \WPOS\Seo\SchemaGenerator::META_STAMP);
            $ours = $stamped ? $generator->isStaleGeneratedGraph($postId, $graph) : $generator->looksLikeGeneratorOutput($post, $graph);
            if (!$ours) {
                $skipped++;
                continue;
            }
            $candidates[] = $postId;
            // Enough for an agent (or a person) to review a dry run before applying it.
            $candidatePosts[] = [
                'id' => $postId,
                'title' => html_entity_decode((string) get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'url' => (string) get_permalink($post),
                'reason' => $stamped ? 'stamped_older_generator' : 'unstamped_generator_shape',
            ];
            if (!$dryRun) {
                $this->persistGeneratedGraph($post, $generator->generateForPost($post), false, true);
                $regenerated[] = $postId;
            }
        }

        return new \WP_REST_Response([
            'dry_run' => $dryRun,
            'candidates' => $candidates,
            'candidate_posts' => $candidatePosts,
            'regenerated' => $regenerated,
            'left_untouched' => $skipped,
            'next_after_id' => count($ids) === $limit ? end($ids) : null,
        ], 200);
    }

    public function generateSchema(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $post = get_post($postId);

        if (!$post) {
            return new \WP_REST_Response(['error' => 'Post not found'], 404);
        }

        $schemaGenerator = new \WPOS\Seo\SchemaGenerator();
        $replaceFaq = filter_var($request->get_param('replace_faq') ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
        $saved = $this->persistGeneratedGraph($post, $schemaGenerator->generateForPost($post), $replaceFaq);

        // Phase 2.5 (deferred): mirroring schema needs a real translation layer.
        // ewb builds a free-form multi-node @graph (@id refs, nested author/
        // publisher); the engine's schema-upsert validates ONE typed JSON-LD node
        // against a strict SchemaNode (additionalProperties:false, required props).
        // The two schema models don't line up 1:1, so this belongs with the
        // peripheral port, not the Phase-1 dual-write. mirrorSchemaToEngine() below
        // is the wiring, ready for that translation. schema_type itself is already
        // journaled via the metadata mirror.

        // The stored graph is overwritten (one-slot backup); say what was replaced.
        return new \WP_REST_Response([
            'post_id' => $postId,
            'schema_graph' => $saved['graph'],
            'replaced' => $saved['replaced'],
            'warnings' => $saved['warnings'],
        ], 200);
    }

    // ========================================================================
    // Links
    // ========================================================================

    public function getLinks(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        return new \WP_REST_Response($this->repository->getLinks($postId), 200);
    }

    /**
     * Restart the link-graph backfill: every published post is re-analysed in the
     * background (bounded cron batches) and its extracted link rows replaced. Safe to
     * repeat; returns at once with the backfill state. Refused (started: false)
     * while the backfill kill switch is on.
     */
    public function backfillLinks(\WP_REST_Request $request): \WP_REST_Response
    {
        if (!\WPOS\Seo\RenderedContent::backfillEnabled()) {
            // Kill switch (option / filter) is on: report it, start nothing.
            return new \WP_REST_Response([
                'started' => false,
                'reason' => 'backfill_disabled',
                'state' => \WPOS\Seo\RenderedContent::backfillState(),
            ], 200);
        }

        return new \WP_REST_Response(['started' => true, 'state' => \WPOS\Seo\RenderedContent::startBackfill()], 200);
    }

    public function suggestLinks(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $post = get_post($postId);

        if (!$post) {
            return new \WP_REST_Response(['error' => 'Post not found'], 404);
        }

        // Get existing suggested links or return empty for AI to populate
        $suggested = $this->repository->getSuggestedLinks($postId);

        return new \WP_REST_Response([
            'post_id' => $postId,
            'suggestions' => $suggested,
            'message' => empty($suggested) ? 'No suggestions yet. Use the MCP agent to generate internal link suggestions.' : null,
        ], 200);
    }

    // ========================================================================
    // Entities
    // ========================================================================

    public function getEntities(\WP_REST_Request $request): \WP_REST_Response
    {
        $filters = [
            'entity_type' => $request->get_param('entity_type'),
            'search' => $request->get_param('search'),
        ];

        return new \WP_REST_Response($this->repository->getEntities(array_filter($filters)), 200);
    }

    public function saveEntity(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = [
            'entity_name' => sanitize_text_field($request->get_param('entity_name')),
            'entity_type' => sanitize_text_field($request->get_param('entity_type')),
            'entity_uri' => esc_url_raw($request->get_param('entity_uri') ?: ''),
            'properties' => is_array($request->get_param('properties')) ? $request->get_param('properties') : null,
        ];

        if (empty($data['entity_name']) || empty($data['entity_type'])) {
            return new \WP_REST_Response(['error' => 'entity_name and entity_type are required'], 400);
        }

        $id = $this->repository->saveEntity($data);

        return new \WP_REST_Response(['id' => $id, 'success' => true], 200);
    }

    public function getPostEntities(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        return new \WP_REST_Response($this->repository->getPostEntities($postId), 200);
    }

    // ========================================================================
    // AI Generation (stub endpoints for MCP agent to call)
    // ========================================================================

    public function generateMeta(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $post = get_post($postId);

        if (!$post) {
            return new \WP_REST_Response(['error' => 'Post not found'], 404);
        }

        // Return post content for AI processing via MCP
        $content = \WPOS\Seo\ContentFacts::plainText((string) $post->post_content);
        $content = mb_substr($content, 0, 5000);

        return new \WP_REST_Response([
            'post_id' => $postId,
            'title' => $post->post_title,
            'content_excerpt' => $content,
            'current_meta' => $this->readMetaSafe($postId, 'post'),
            'message' => 'Post content provided for AI meta generation. Use Claude to generate optimized title and description.',
        ], 200);
    }

    public function generateAltText(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $post = get_post($postId);

        if (!$post) {
            return new \WP_REST_Response(['error' => 'Post not found'], 404);
        }

        // Find images in post content
        preg_match_all('/<img[^>]+>/i', $post->post_content, $matches);
        $images = [];

        foreach ($matches[0] as $imgTag) {
            preg_match('/src=["\']([^"\']+)/i', $imgTag, $srcMatch);
            preg_match('/alt=["\']([^"\']*)/i', $imgTag, $altMatch);
            preg_match('/class=["\']([^"\']*)/i', $imgTag, $classMatch);

            if (!empty($srcMatch[1])) {
                $images[] = [
                    'src' => $srcMatch[1],
                    'current_alt' => $altMatch[1] ?? '',
                    'class' => $classMatch[1] ?? '',
                    'missing_alt' => empty($altMatch[1]),
                ];
            }
        }

        return new \WP_REST_Response([
            'post_id' => $postId,
            'images' => $images,
            'total' => count($images),
            'missing_alt' => count(array_filter($images, fn($img) => $img['missing_alt'])),
        ], 200);
    }

    // ========================================================================
    // Analysis
    // ========================================================================

    /**
     * Rendered-content facts for a post. RenderedContent::analyse() also stores the
     * compact facts and (re)syncs the extracted link rows, the same as a save does.
     *
     * @return array{html:string, text:string, words:int, links:list<array<string,string>>}
     */
    private function contentFacts(\WP_Post $post): array
    {
        // Admin / REST path: the one place a post is rendered (as user 0); the compact
        // facts are stored for the front end.
        $a = \WPOS\Seo\RenderedContent::analyse($post);

        return ['html' => $a['html'], 'text' => $a['text'], 'words' => $a['words'], 'links' => $a['links']];
    }

    public function analyzePost(\WP_REST_Request $request): \WP_REST_Response
    {
        $postId = (int) $request->get_param('id');
        $post = get_post($postId);

        if (!$post) {
            return new \WP_REST_Response(['error' => 'Post not found'], 404);
        }

        // Analyse what the post renders to: WPOS widget blocks / Elementor widgets
        // keep their content in attributes, which post_content text never shows.
        $facts = $this->contentFacts($post);
        $content = $facts['text'];

        // Determine the correct object_type from the actual post type
        $objectType = in_array($post->post_type, ['page'], true) ? 'page' : 'post';

        // Try the correct object_type first, fall back to 'post' for backward compatibility
        $meta = $this->readMetaSafe($postId, $objectType);
        if (!$meta && $objectType !== 'post') {
            $meta = $this->readMetaSafe($postId, 'post');
        }
        $wordCount = $facts['words'];

        // Basic SEO checks
        $issues = [];
        $score = 100;

        // Title checks
        $metaTitle = $meta['meta_title'] ?? '';
        if (empty($metaTitle)) {
            $issues[] = ['type' => 'error', 'message' => 'Missing meta title'];
            $score -= 15;
        } elseif (mb_strlen($metaTitle) > 60) {
            $issues[] = ['type' => 'warning', 'message' => 'Meta title too long (> 60 chars)'];
            $score -= 5;
        } elseif (mb_strlen($metaTitle) < 30) {
            $issues[] = ['type' => 'warning', 'message' => 'Meta title too short (< 30 chars)'];
            $score -= 5;
        }

        // Description checks
        $metaDesc = $meta['meta_description'] ?? '';
        if (empty($metaDesc)) {
            $issues[] = ['type' => 'error', 'message' => 'Missing meta description'];
            $score -= 15;
        } elseif (mb_strlen($metaDesc) > 160) {
            $issues[] = ['type' => 'warning', 'message' => 'Meta description too long (> 160 chars)'];
            $score -= 5;
        } elseif (mb_strlen($metaDesc) < 70) {
            $issues[] = ['type' => 'warning', 'message' => 'Meta description too short (< 70 chars)'];
            $score -= 5;
        }

        // Content checks
        if ($wordCount < 300) {
            $issues[] = ['type' => 'warning', 'message' => "Thin content ({$wordCount} words). Aim for 300+ words."];
            $score -= 10;
        }

        // Image alt text
        $imageStats = ContentFacts::imageStats($facts['html']);
        $totalImages = $imageStats['total'];
        $missingAlt = $imageStats['missing_alt'];
        if ($missingAlt > 0) {
            $issues[] = ['type' => 'warning', 'message' => "{$missingAlt} image(s) missing alt text"];
            $score -= min(10, $missingAlt * 3);
        }

        // Headings
        preg_match_all('/<h[1-6]\b[^>]*>/i', ContentFacts::clean($facts['html']), $headingMatches);
        if (empty($headingMatches[0])) {
            $issues[] = ['type' => 'warning', 'message' => 'No headings found in content'];
            $score -= 5;
        }

        // Internal links
        $links = $this->repository->getLinks($postId);
        $internalLinks = array_filter($links, fn($l) => $l['link_type'] === 'internal');
        if (empty($internalLinks)) {
            $issues[] = ['type' => 'info', 'message' => 'No internal links found'];
            $score -= 5;
        }

        // Schema
        if (empty($meta['schema_graph'])) {
            $issues[] = ['type' => 'info', 'message' => 'No schema markup configured'];
            $score -= 5;
        }

        // OG tags
        if (empty($meta['og_title']) && empty($meta['og_description'])) {
            $issues[] = ['type' => 'info', 'message' => 'No Open Graph tags set (will fall back to meta title/desc)'];
        }

        $score = max(0, $score);

        // Readability score (basic)
        $avgSentenceLength = $wordCount > 0 ? $wordCount / max(1, preg_match_all('/[.!?]+/', $content, $m)) : 0;
        $readabilityScore = 100;
        if ($avgSentenceLength > 25) {
            $readabilityScore -= 20;
        }
        if ($avgSentenceLength > 35) {
            $readabilityScore -= 20;
        }
        $readabilityScore = max(0, $readabilityScore);

        // AEO score (basic): how easily an answer engine can lift a direct answer from the page
        $aeoScore = 0;
        if (!empty($meta['schema_graph'])) {
            $aeoScore += 25;
        }
        if (!empty($headingMatches[0])) {
            $aeoScore += 15;
        }
        if (preg_match('/<h[1-6][^>]*>[^<]*\?\s*<\/h[1-6]>/i', $facts['html']) || ContentFacts::faqItems($facts['html'], true)) {
            $aeoScore += 20; // question-style heading
        }
        if (preg_match('/<(ul|ol|table)\b/i', $facts['html'])) {
            $aeoScore += 15; // lists/tables are easy to quote
        }
        $firstParagraph = preg_match('/<p[^>]*>(.*?)<\/p>/is', ContentFacts::clean($facts['html']), $pm) ? ContentFacts::text($pm[1]) : '';
        $firstWords = ContentFacts::wordCount($firstParagraph);
        if ($firstWords >= 20 && $firstWords <= 60) {
            $aeoScore += 15; // concise lead answer
        }
        if ($wordCount >= 300) {
            $aeoScore += 10;
        }

        // Save scores using the correct object_type
        $scores = [
            'seo_score' => $score,
            'readability_score' => $readabilityScore,
            'aeo_score' => $aeoScore,
            'last_analyzed' => current_time('mysql'),
        ];
        if (!$this->seoEngine()->isLegacyRetired()) {
            $this->repository->saveMetadata($postId, $objectType, $scores);
        }
        $this->mirrorSideFields($postId, $objectType, $scores); // survives retirement (side store)

        return new \WP_REST_Response([
            'post_id' => $postId,
            'object_type' => $objectType,
            'seo_score' => $score,
            'readability_score' => $readabilityScore,
            'aeo_score' => $aeoScore,
            'word_count' => $wordCount,
            'issues' => $issues,
            'meta_title_length' => mb_strlen($metaTitle),
            'meta_description_length' => mb_strlen($metaDesc),
            'image_count' => $totalImages,
            'images_missing_alt' => $missingAlt,
            'heading_count' => count($headingMatches[0]),
            'internal_link_count' => count($internalLinks),
            'has_schema' => !empty($meta['schema_graph']),
        ], 200);
    }

    // ========================================================================
    // Robots.txt
    // ========================================================================

    public function getRobots(\WP_REST_Request $request): \WP_REST_Response
    {
        $rules = get_option('wpos_seo_robots_rules', []);
        $settings = $this->getSeoSettings();

        return new \WP_REST_Response([
            'custom_rules' => $rules,
            'ai_crawler_rules' => $settings['ai_crawler_rules'] ?? [],
        ], 200);
    }

    public function updateRobots(\WP_REST_Request $request): \WP_REST_Response
    {
        $rules = $request->get_param('custom_rules');
        $aiRules = $request->get_param('ai_crawler_rules');

        if ($rules !== null && is_array($rules)) {
            $validDirectives = ['Allow', 'Disallow', 'Crawl-delay', 'Sitemap'];
            $sanitizedRules = [];
            foreach ($rules as $rule) {
                if (!is_array($rule) || empty($rule['user_agent']) || empty($rule['directive'])) {
                    continue;
                }
                if (!in_array($rule['directive'], $validDirectives, true)) {
                    continue;
                }
                $sanitizedRules[] = [
                    'user_agent' => sanitize_text_field($rule['user_agent']),
                    'directive' => $rule['directive'],
                    'path' => sanitize_text_field($rule['path'] ?? '/'),
                ];
            }
            update_option('wpos_seo_robots_rules', $sanitizedRules);
        }

        if ($aiRules !== null && is_array($aiRules)) {
            $settings = $this->getSeoSettings();
            $sanitizedAi = [];
            foreach ($aiRules as $crawler => $action) {
                $sanitizedAi[sanitize_text_field($crawler)] = in_array($action, ['allow', 'block'], true) ? $action : 'allow';
            }
            $settings['ai_crawler_rules'] = $sanitizedAi;
            update_option('wpos_seo_settings', $settings);
        }

        return new \WP_REST_Response(['success' => true], 200);
    }

    // ========================================================================
    // LLMs.txt
    // ========================================================================

    public function getLlmsTxt(\WP_REST_Request $request): \WP_REST_Response
    {
        $cached = get_transient('wpos_seo_llms_txt');
        if (!$cached) {
            $generator = new \WPOS\Seo\LlmsTxtGenerator();
            $cached = $generator->generate();
        }

        return new \WP_REST_Response([
            'content' => $cached,
            'url' => home_url('/llms.txt'),
            // The owner-editable parts (PUT /seo/settings), so a reader sees what feeds the file.
            'settings' => (new \WPOS\Seo\LlmsTxtGenerator())->llmsSettings(),
            'file' => (new \WPOS\Seo\Llms\LlmsTxtHealth())->status(),
        ], 200);
    }

    public function regenerateLlmsTxt(\WP_REST_Request $request): \WP_REST_Response
    {
        delete_transient('wpos_seo_llms_txt');
        delete_transient(\WPOS\Seo\LlmsTxtGenerator::DIRTY_KEY);
        $generator = new \WPOS\Seo\LlmsTxtGenerator();
        $content = $generator->generate();
        // A physical file we wrote is refreshed (main site only on multisite); another file is never touched.
        $generator->refreshPhysicalFile($content);

        return new \WP_REST_Response([
            'content' => $content,
            'success' => true,
            'file' => (new \WPOS\Seo\Llms\LlmsTxtHealth($generator))->status(),
        ], 200);
    }

    // ========================================================================
    // Redirects
    // ========================================================================

    public function getRedirects(\WP_REST_Request $request): \WP_REST_Response
    {
        // PG-089: list from the store that SERVES. RobotsManager::handleRedirects
        // matches against the engine store whenever the engine is enabled (shadow or
        // wpos_seo, retired or not), so listing the legacy table there showed rules
        // that were never served. The engine list isn't paginated (redirect sets are
        // small); the legacy pagination filters are ignored there. Active rows only
        // unless include_inactive is set (replaced rows are history, not live rules).
        if ($this->seoEngine()->isEnabled()) {
            $rows = self::withServedBy(
                $this->seoEngine()->listEngineRedirects((bool) $request->get_param('include_inactive')),
                'engine'
            );
            // Legacy rows with no active engine twin (a failed mirror, an import
            // error, a rule from before the engine) are not served, but the user
            // created them: list them flagged instead of letting them vanish.
            if (!$this->seoEngine()->isLegacyRetired()) {
                $rows = array_merge($rows, $this->legacyOnlyRedirects($rows));
            }

            return new \WP_REST_Response($rows, 200);
        }

        $filters = [
            'per_page' => $request->get_param('per_page') ? min((int) $request->get_param('per_page'), 200) : null,
            'page' => $request->get_param('page'),
        ];

        return new \WP_REST_Response(self::withServedBy($this->repository->getRedirects(array_filter($filters)), 'legacy'), 200);
    }

    /**
     * Tag each listed redirect with the store it is served from, so a caller can
     * tell which ids DELETE /seo/redirects/<id> expects.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function withServedBy(array $rows, string $store): array
    {
        return array_map(static fn (array $row): array => $row + ['served_by' => $store], $rows);
    }

    /**
     * Legacy redirect rows whose source has no ACTIVE engine row, tagged
     * served_by=legacy_only + served=false. Their id is a LEGACY id; delete them
     * with source_url so the id can't be read as an engine id.
     *
     * @param array<int, array<string, mixed>> $engineRows
     * @return array<int, array<string, mixed>>
     */
    private function legacyOnlyRedirects(array $engineRows): array
    {
        $served = [];
        foreach ($engineRows as $row) {
            if (!empty($row['is_active'])) {
                $served[self::normalizeRedirectSource((string) ($row['source_url'] ?? ''))] = true;
            }
        }

        $out = [];
        foreach ($this->repository->getRedirects(['per_page' => 500]) as $row) {
            if (isset($served[self::normalizeRedirectSource((string) ($row['source_url'] ?? ''))])) {
                continue;
            }
            $out[] = $row + ['served_by' => 'legacy_only', 'served' => false];
        }

        return $out;
    }

    /** A source path compared the way the redirect stores match it (trailing slash ignored). */
    private static function normalizeRedirectSource(string $source): string
    {
        $base = rtrim($source, '/');

        return $base === '' ? '/' : $base;
    }

    /** Whether a caller-sent source (path or full URL) names the stored source. */
    private static function sameRedirectSource(string $stored, string $sent): bool
    {
        $path = (string) (wp_parse_url($sent, PHP_URL_PATH) ?: $sent);
        $stored = self::normalizeRedirectSource($stored);

        return $stored === self::normalizeRedirectSource($path)
            || $stored === self::normalizeRedirectSource(\WPOS\Seo\SeoEngineProvider::homeRelativePath($path));
    }

    /** @param array<int, array<string, mixed>> $candidates */
    private static function redirectConflict(int $id, string $message, array $candidates): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'error' => $message,
            'code' => 'redirect_id_conflict',
            'success' => false,
            'id' => $id,
            'candidates' => $candidates,
        ], 409);
    }

    public function createRedirect(\WP_REST_Request $request): \WP_REST_Response
    {
        $sourceUrl = $request->get_param('source_url');
        $targetUrl = $request->get_param('target_url');
        $statusCode = (int) ($request->get_param('status_code') ?: 301);

        if (empty($sourceUrl) || empty($targetUrl)) {
            return new \WP_REST_Response(['error' => 'source_url and target_url are required'], 400);
        }

        if (!in_array($statusCode, [301, 302, 307, 308, 410], true)) {
            return new \WP_REST_Response(['error' => 'Invalid status code'], 400);
        }

        // Normalize source_url to a path (strip domain if full URL provided)
        $sourcePath = wp_parse_url($sourceUrl, PHP_URL_PATH);
        if (empty($sourcePath)) {
            return new \WP_REST_Response(['error' => 'source_url must be a valid URL path'], 400);
        }

        // D2: redirects follow the same retirement gate as metadata. Until retired,
        // legacy is written first + additively mirrored (dual-write). Once retired the
        // legacy redirect table is gone, so the engine mirror is the SOLE write.
        // PG-088: strip control chars / encoded CR-LF and turn "\\" into "/" before
        // sanitising, so the stored target is what RedirectQuery classifies.
        $targetClean = esc_url_raw(RedirectQuery::normalizeTarget((string) $targetUrl));
        if ($targetClean === '') {
            return new \WP_REST_Response(['error' => 'target_url must be a valid URL or path'], 400);
        }
        $retired = $this->seoEngine()->isLegacyRetired();
        $id = 0;
        if (!$retired) {
            // UPSERT by source so legacy holds one row per source (the engine store
            // replaces by source); otherwise duplicate legacy rows diverge from the
            // single active engine redirect and a mirror-delete can strand it.
            $existing = $this->repository->findRedirectBySource($sourcePath);
            $data = [
                'source_url' => sanitize_text_field($sourcePath),
                'target_url' => $targetClean,
                'status_code' => $statusCode,
            ];
            if ($existing !== null && !empty($existing['id'])) {
                $data['id'] = (int) $existing['id'];
            }
            $id = $this->repository->saveRedirect($data);
        }

        $mirrored = $this->mirrorRedirectToEngine($sourcePath, $targetClean, $statusCode);

        if ($this->seoEngine()->isEnabled()) {
            // PG-089: with the engine enabled its store is the one that serves
            // (RobotsManager::handleRedirects), so a failed mirror means the redirect
            // is NOT live. Say so instead of a 201 that only error_log contradicts.
            if (!$mirrored) {
                return new \WP_REST_Response([
                    'error' => $retired
                        ? 'Failed to save redirect'
                        : 'Failed to save redirect to the store that serves redirects; it is not live',
                    'success' => false,
                    'served' => false,
                ], 500);
            }
            // Surface the engine redirect_id so the response (and a subsequent
            // delete-by-id) is consistent with the list, which is engine-backed here.
            $id = $this->seoEngine()->findEngineRedirect($sourcePath)['id'] ?? 0;
        }

        return new \WP_REST_Response(['id' => $id, 'success' => true], 201);
    }

    public function deleteRedirect(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $sent = trim((string) ($request->get_param('source_url') ?? ''));
        $sent = $sent === '' ? null : $sent;

        // D2: once retired, the list returned ENGINE redirect_ids, so delete by that id
        // directly from the engine store (the sole authority).
        if ($this->seoEngine()->isLegacyRetired()) {
            if ($sent !== null) {
                $row = $this->seoEngine()->findEngineRedirectById($id);
                if ($row !== null && !self::sameRedirectSource((string) $row['source_url'], $sent)) {
                    return self::redirectConflict($id, "Redirect {$id} is not {$sent}; nothing was deleted. List redirects again and use the id shown for that source.", [
                        ['served_by' => 'engine', 'source_url' => $row['source_url']],
                    ]);
                }
            }
            $success = $this->seoEngine()->deleteEngineRedirectById($id);

            return new \WP_REST_Response(['success' => $success], $success ? 200 : 404);
        }

        // PG-089: engine enabled (not retired). The list returns ENGINE ids for served
        // rows and LEGACY ids for legacy_only rows, and both id spaces auto-increment
        // from 1, so a bare id can name two different redirects. source_url (optional)
        // says which one the caller means; without it an id that names different
        // sources in the two stores is refused rather than guessed.
        if ($this->seoEngine()->isEnabled()) {
            $engineRow = $this->seoEngine()->findEngineRedirectById($id);
            $legacyRow = $this->repository->getRedirect($id);
            $candidates = [];
            if ($engineRow !== null) {
                $candidates[] = ['served_by' => 'engine', 'source_url' => $engineRow['source_url']];
            }
            if (is_array($legacyRow)) {
                $candidates[] = ['served_by' => 'legacy', 'source_url' => $legacyRow['source_url'] ?? null];
            }

            if ($sent !== null) {
                if ($engineRow !== null && self::sameRedirectSource((string) $engineRow['source_url'], $sent)) {
                    return $this->deleteEngineRedirectAndTwin($id, $engineRow);
                }
                if (is_array($legacyRow) && self::sameRedirectSource((string) ($legacyRow['source_url'] ?? ''), $sent)) {
                    return $this->deleteLegacyRedirect($id, $legacyRow);
                }
                if ($candidates !== []) {
                    return self::redirectConflict($id, "Redirect {$id} is not {$sent}; nothing was deleted. List redirects again and use the id shown for that source.", $candidates);
                }

                return new \WP_REST_Response(['success' => false], 404);
            }

            if ($engineRow !== null) {
                if (!is_array($legacyRow)) {
                    // A bare id that names only an engine row is not trusted either:
                    // a stale legacy id (its row since deleted) lands here and would
                    // remove an unrelated served redirect, where it used to 404.
                    // backend#904 and seo_delete_redirect send source_url, so only a
                    // caller that can't say which redirect it means is refused.
                    return self::redirectConflict($id, "Redirect id {$id} matches only a served redirect ({$engineRow['source_url']}), and a bare id can't be told apart from a stale legacy id; nothing was deleted. Send source_url with the delete to confirm it.", $candidates);
                }
                if (!self::sameRedirectSource((string) $engineRow['source_url'], (string) ($legacyRow['source_url'] ?? ''))) {
                    return self::redirectConflict($id, "Redirect id {$id} names different redirects in the served store and the legacy table; nothing was deleted. Send source_url with the delete to say which one.", $candidates);
                }

                return $this->deleteEngineRedirectAndTwin($id, $engineRow);
            }
        } elseif ($sent !== null) {
            $legacyRow = $this->repository->getRedirect($id);
            if (is_array($legacyRow) && !self::sameRedirectSource((string) ($legacyRow['source_url'] ?? ''), $sent)) {
                return self::redirectConflict($id, "Redirect {$id} is not {$sent}; nothing was deleted. List redirects again and use the id shown for that source.", [
                    ['served_by' => 'legacy', 'source_url' => $legacyRow['source_url'] ?? null],
                ]);
            }
        }

        return $this->deleteLegacyRedirect($id, $this->repository->getRedirect($id));
    }

    /**
     * Delete an engine redirect, then its legacy twin by source so the dual-written
     * legacy table can't resurrect it on a step back to legacy.
     *
     * @param array<string, mixed> $engineRow
     */
    private function deleteEngineRedirectAndTwin(int $id, array $engineRow): \WP_REST_Response
    {
        $success = $this->seoEngine()->deleteEngineRedirectById($id);
        if ($success && !empty($engineRow['is_active'])) {
            $legacy = $this->repository->findRedirectBySource((string) $engineRow['source_url']);
            if ($legacy !== null && !empty($legacy['id'])) {
                $this->repository->deleteRedirect((int) $legacy['id']);
            }
        }

        return new \WP_REST_Response(['success' => $success], $success ? 200 : 404);
    }

    /**
     * Legacy authoritative (or a legacy_only row): the source was recovered BEFORE
     * deleting so the delete can be mirrored into the engine journal — otherwise
     * the engine would keep serving a removed redirect after retirement.
     *
     * @param array<string, mixed>|null $row
     */
    private function deleteLegacyRedirect(int $id, ?array $row): \WP_REST_Response
    {
        $success = $this->repository->deleteRedirect($id);
        if ($success && is_array($row) && !empty($row['source_url']) && $this->seoEngine()->isEnabled()) {
            $this->seoEngine()->deleteEngineRedirect($row['source_url']);
        }

        return new \WP_REST_Response(['success' => $success], $success ? 200 : 404);
    }

    // ========================================================================
    // Sitemap
    // ========================================================================

    public function regenerateSitemap(\WP_REST_Request $request): \WP_REST_Response
    {
        // Clear sitemap cache
        delete_transient('wpos_seo_sitemap_generated');

        // Ping search engines if IndexNow is available
        $sitemapUrl = home_url('/wp-sitemap.xml');

        return new \WP_REST_Response([
            'success' => true,
            'sitemap_url' => $sitemapUrl,
            'message' => 'Sitemap cache cleared. WordPress will regenerate on next request.',
        ], 200);
    }

    // ========================================================================
    // Settings
    // ========================================================================

    public function getSettings(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response($this->getSeoSettings(), 200);
    }

    public function updateSettings(\WP_REST_Request $request): \WP_REST_Response
    {
        $settings = $this->getSeoSettings();
        $params = $request->get_json_params();

        $allowedKeys = [
            'site_title_template', 'post_title_template', 'page_title_template',
            'separator', 'organization_name', 'organization_logo', 'organization_type',
            'default_og_image', 'twitter_card_type',
            'enable_schema', 'enable_og', 'enable_twitter',
            'enable_sitemap', 'enable_robots_manager', 'enable_llms_txt',
            'enable_redirects', 'ai_crawler_rules', 'llms_important_pages',
            'redirect_forward_all_query',
            // PG-031 robots + sitemap rules.
            'noindex_post_types', 'noindex_taxonomies', 'noindex_author_archives', 'noindex_date_archives',
            'sitemap_exclude_post_types', 'sitemap_exclude_taxonomies', 'sitemap_exclude_users',
            // PG-034 llms.txt parts.
            'llms_summary', 'llms_intro', 'llms_sections', 'llms_include_pages', 'llms_exclude_pages',
        ];

        $stringKeys = ['site_title_template', 'post_title_template', 'page_title_template', 'separator', 'organization_name', 'organization_type', 'twitter_card_type'];
        $urlKeys = ['organization_logo', 'default_og_image'];
        $boolKeys = ['enable_schema', 'enable_og', 'enable_twitter', 'enable_sitemap', 'enable_robots_manager', 'enable_llms_txt', 'enable_redirects', 'redirect_forward_all_query',
            'noindex_author_archives', 'noindex_date_archives', 'sitemap_exclude_users'];
        // Lists of post type / taxonomy names.
        $nameListKeys = ['noindex_post_types', 'noindex_taxonomies', 'sitemap_exclude_post_types', 'sitemap_exclude_taxonomies'];

        foreach ($allowedKeys as $key) {
            if (isset($params[$key])) {
                if (in_array($key, $stringKeys, true)) {
                    $settings[$key] = sanitize_text_field($params[$key]);
                } elseif (in_array($key, $urlKeys, true)) {
                    $settings[$key] = esc_url_raw($params[$key]);
                } elseif (in_array($key, $boolKeys, true)) {
                    $settings[$key] = (bool) $params[$key];
                } elseif (in_array($key, $nameListKeys, true) && is_array($params[$key])) {
                    $settings[$key] = self::sanitizeNameList($params[$key]);
                } elseif (in_array($key, \WPOS\Seo\Llms\LlmsTxtSettings::KEYS, true)) {
                    // llms.txt: summary, intro, custom sections, and page ids or paths
                    // (important / include / exclude). A value of the wrong shape is ignored.
                    $value = \WPOS\Seo\Llms\LlmsTxtSettings::normalise($key, $params[$key]);
                    if ($value !== null) {
                        $settings[$key] = $value;
                    }
                } elseif ($key === 'ai_crawler_rules' && is_array($params[$key])) {
                    $sanitizedRules = [];
                    foreach ($params[$key] as $crawler => $action) {
                        $sanitizedRules[sanitize_text_field($crawler)] = in_array($action, ['allow', 'block'], true) ? $action : 'allow';
                    }
                    $settings[$key] = $sanitizedRules;
                }
                // Unknown type keys are silently ignored for safety
            }
        }

        update_option('wpos_seo_settings', $settings);

        return new \WP_REST_Response(['success' => true, 'settings' => $settings], 200);
    }

    // ========================================================================
    // Helpers
    // ========================================================================

    /**
     * Post type / taxonomy names for a settings list: keys, unique, at most 100.
     *
     * @param array<mixed> $names
     * @return list<string>
     */
    public static function sanitizeNameList(array $names): array
    {
        $out = [];
        foreach (array_slice($names, 0, 100) as $name) {
            if (is_string($name)) {
                $key = sanitize_key($name);
                if ($key !== '') {
                    $out[] = $key;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function getSeoSettings(): array
    {
        // One defaults table for every reader (RobotsManager included), so a site
        // that never saved settings behaves the way GET /seo/settings reports.
        return \WPOS\Seo\SeoSettings::get();
    }
}
