<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

/**
 * Phase 2 of the WPOS SEO migration: import the plugin's own legacy SEO data
 * (the `wp_wpos_seo_*` tables written by src/Seo / SeoRepository) into
 * the WPOS SEO journal, so a Standalone (ewb-seo) site gains the journal +
 * plan/apply/rollback without an incumbent SEO plugin.
 *
 * Why a plugin-side importer and not an engine adapter: the engine's
 * SeoProviderAdapter contract fixes id() to {yoast, rankmath, aioseo, null}, so
 * ewb-seo cannot be a first-class adapter without breaking that contract (and
 * its test). Instead we read the ewb rows here and drive the engine's own
 * seo-update plan→apply through {@see SeoEngineProvider::importChanges()},
 * reusing {@see LegacySeoMapper} (the exact column↔FieldId map the live
 * dual-write already uses). The vendored engine stays pristine.
 *
 * Idempotent: re-running converges to the same journal state (apply is a no-op
 * when the field value is unchanged). Safe to run repeatedly during a rollout.
 * Enumeration lives here (the caller/site), per the engine's "subject
 * enumeration is outside the kernel" boundary.
 */
final class EwbSeoImporter
{
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly SeoEngineProvider $engine,
        private readonly SeoRepository $repository = new SeoRepository(),
        private readonly SeoSideStore $sideStore = new SeoSideStore(),
    ) {
    }

    /**
     * Import all ewb-seo metadata + redirects into the journal.
     *
     * @param bool $apply false = dry-run (plan only, journal untouched);
     *                    true  = apply (journaled, reversible).
     * @return array<string, mixed> a structured report
     */
    public function import(bool $apply = false): array
    {
        $report = [
            'apply' => $apply,
            'metadata' => ['scanned' => 0, 'imported' => 0, 'skipped_empty' => 0, 'skipped_stale' => 0, 'gap_filled' => 0, 'errors' => 0, 'fields' => 0],
            'redirects' => ['scanned' => 0, 'imported' => 0, 'errors' => 0],
            'incumbent' => null,
            'failures' => [],
        ];

        // On a site with an active incumbent (Yoast/RankMath/AIOSEO), import the
        // INCUMBENT'S data FIRST so the journal reflects the SEO the user
        // configured, then let ewb GAP-FILL only the fields the incumbent didn't
        // set. Write-through is gated off (Core\Plugin's suppress filter) whenever
        // WPOS SEO is engaged, so none of this touches the incumbent's own storage
        // — it stays a clean rollback point. Standalone sites skip straight to ewb.
        $adapterId = $this->engine->container()->adapter()->id();
        $hasIncumbent = $adapterId !== 'null';
        if ($hasIncumbent) {
            $this->importIncumbent($apply, $report);
        }

        $this->importMetadata($apply, $report, $hasIncumbent);
        $this->importRedirects($apply, $report);

        return $report;
    }

    /**
     * Import an active incumbent's per-post SEO into the journal via the engine
     * adapter's read. Runs BEFORE the ewb import so the incumbent wins on shared
     * fields. Write-through is gated off while WPOS SEO is engaged, so reading and
     * re-journaling the incumbent does not modify the incumbent's own storage.
     *
     * @param array<string, mixed> $report
     */
    private function importIncumbent(bool $apply, array &$report): void
    {
        $adapter = $this->engine->container()->adapter();
        $report['incumbent'] = ['adapter' => $adapter->id(), 'scanned' => 0, 'imported' => 0, 'errors' => 0];

        $ids = \get_posts([
            'post_type' => ['post', 'page'],
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields' => 'ids',
        ]);
        foreach ($ids as $postId) {
            $report['incumbent']['scanned']++;
            $subject = \WposSeo\Contracts\SubjectUrn::forPost((int) $postId);
            try {
                $fields = $adapter->read($subject)->toArray()['fields'] ?? [];
            } catch (\Throwable $e) {
                $report['incumbent']['errors']++;
                continue;
            }

            $items = [];
            foreach ($fields as $wire => $value) {
                if ($value === null || $value === '' || $value === []) {
                    continue;
                }
                $items[] = ['field_id' => $wire, 'intent' => ['op' => 'set', 'value' => $value]];
            }
            if ($items === []) {
                continue; // incumbent doesn't manage this subject
            }

            $result = $this->engine->importChanges(
                $subject->toString(),
                ['items' => $items],
                $apply,
                'imported from ' . $adapter->id()
            );
            if ($result['ok']) {
                $report['incumbent']['imported']++;
            } else {
                $report['incumbent']['errors']++;
                $report['failures'][] = "incumbent {$postId}: " . ($result['reason'] ?? 'unknown');
            }
        }
    }

    /**
     * Drop change items whose field the journal already carries (set by the
     * incumbent import), so ewb only fills gaps and never overrides incumbent
     * data. Returns the surviving items.
     *
     * @param list<array{field_id: string, intent: array<string, mixed>}> $items
     * @return list<array{field_id: string, intent: array<string, mixed>}>
     */
    private function dropAlreadySet(string $subjectUrn, array $items): array
    {
        try {
            $get = $this->engine->dispatch('agentseo-v1/seo-get', ['subject_urn' => $subjectUrn]);
            $existing = is_array($get->data['fields'] ?? null) ? $get->data['fields'] : [];
        } catch (\Throwable $e) {
            return $items; // can't read → don't drop (fail open toward importing)
        }

        return array_values(array_filter($items, static function ($item) use ($existing): bool {
            $wire = $item['field_id'];
            return !array_key_exists($wire, $existing) || $existing[$wire] === null || $existing[$wire] === '';
        }));
    }

    /**
     * @param array<string, mixed> $report
     */
    private function importMetadata(bool $apply, array &$report, bool $gapFill = false): void
    {
        $engineColumns = LegacySeoMapper::engineColumns();
        $page = 1;

        while (true) {
            $rows = $this->repository->listMetadata(['per_page' => self::PAGE_SIZE, 'page' => $page]);
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $report['metadata']['scanned']++;

                // PG-030: term / author / post-type archive rows are not engine
                // subjects; copy them whole into the side store so they survive
                // legacy retirement. (rowToEngineData below skips them.)
                if ($apply) {
                    $this->importArchiveRow($row);
                }

                // Pure row transform (post-row selection + OG materialization),
                // extracted so it can be unit-tested — see self::rowToEngineData().
                $transform = self::rowToEngineData($row, $engineColumns);
                if ($transform['skip'] !== null) {
                    $report['metadata'][$transform['skip'] === 'stale' ? 'skipped_stale' : 'skipped_empty']++;
                    continue;
                }

                $changes = LegacySeoMapper::toChanges($transform['data']);
                $objectId = (int) $row['object_id'];
                $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();

                // C2.2: journal the SIDE_FIELDS the engine doesn't model
                // (schema_graph, scores, entities) into the side store, so the
                // legacy row holds nothing un-journaled. Done regardless of the
                // gap-fill outcome below — side data is ewb-specific, never
                // incumbent-covered.
                if ($apply) {
                    $side = array_intersect_key($row, array_flip(SeoSideStore::FIELDS));
                    if ($side !== []) {
                        $this->sideStore->set($subject, $side);
                    }
                }

                // Gap-fill: on an incumbent site the incumbent import already ran,
                // so drop any ewb field the journal already carries — the
                // incumbent wins on shared fields; ewb only fills what it lacks.
                if ($gapFill) {
                    $changes['items'] = $this->dropAlreadySet($subject, $changes['items']);
                }
                if (($changes['items'] ?? []) === []) {
                    $report['metadata'][$gapFill ? 'gap_filled' : 'skipped_empty']++;
                    continue;
                }

                $result = $this->engine->importChanges($subject, $changes, $apply);
                if ($result['ok']) {
                    $report['metadata']['imported']++;
                    $report['metadata']['fields'] += count($changes['items']);
                } else {
                    $report['metadata']['errors']++;
                    $report['failures'][] = "post {$objectId}: " . ($result['reason'] ?? 'unknown');
                }
            }

            if (count($rows) < self::PAGE_SIZE) {
                break;
            }
            $page++;
        }
    }

    /** Copy one legacy archive row (term/user/archive) into the SeoSideStore. */
    private function importArchiveRow(array $row): void
    {
        $type = (string) ($row['object_type'] ?? '');
        if (!in_array($type, ['term', 'user', 'archive'], true)) {
            return;
        }
        $id = (int) ($row['object_id'] ?? 0);
        $urn = ArchiveSeo::subjectFor($type, $id, $type === 'archive' ? ArchiveSeo::postTypeForArchiveId($id) : '');
        if ($urn === null) {
            return;
        }
        $fields = array_filter(
            array_intersect_key($row, array_flip(SeoSideStore::ARCHIVE_FIELDS)),
            static fn ($v): bool => $v !== null && $v !== ''
        );
        if ($fields !== []) {
            $this->sideStore->setArchive($urn, $fields);
        }
    }

    /**
     * Pure transform of one ewb-seo row → the engine-managed data to import, or a
     * skip reason. Two subtleties live here (both surfaced by the e2e), which is
     * why it is isolated + unit-tested:
     *   - post-row selection: the legacy SeoFrontend hardcodes
     *     getMetadata($id, 'post'), so real prod data carries a populated
     *     object_type='post' row plus an EMPTY object_type='page' artifact per
     *     page. We import the 'post' row (what legacy renders) and skip the rest.
     *   - OG materialization: ewb derives og:title ?? meta_title at render; the
     *     engine renderer has no such fallback, so we fill og_* from meta_* when
     *     ewb set no explicit OG (never clobbering an explicit OG).
     *
     * @param array<string, mixed> $row
     * @param list<string>         $engineColumns
     * @return array{skip: ?string, data: array<string, mixed>} skip ∈ {null,'empty','stale'}
     */
    public static function rowToEngineData(array $row, array $engineColumns): array
    {
        $objectId = (int) ($row['object_id'] ?? 0);
        $objectType = (string) ($row['object_type'] ?? 'post');
        if ($objectId <= 0 || !in_array($objectType, ['post', 'page'], true)) {
            return ['skip' => 'empty', 'data' => []];
        }
        if ($objectType !== 'post') {
            return ['skip' => 'stale', 'data' => []];
        }

        $engineData = array_intersect_key($row, array_flip($engineColumns));
        $engineData = array_filter($engineData, static fn ($v): bool => $v !== null && $v !== '');
        if ($engineData === []) {
            return ['skip' => 'empty', 'data' => []];
        }

        if (!isset($engineData['og_title']) && isset($engineData['meta_title'])) {
            $engineData['og_title'] = $engineData['meta_title'];
        }
        if (!isset($engineData['og_description']) && isset($engineData['meta_description'])) {
            $engineData['og_description'] = $engineData['meta_description'];
        }

        return ['skip' => null, 'data' => $engineData];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function importRedirects(bool $apply, array &$report): void
    {
        $page = 1;

        while (true) {
            $rows = $this->repository->getRedirects(['per_page' => self::PAGE_SIZE, 'page' => $page]);
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $report['redirects']['scanned']++;
                $source = (string) ($row['source_url'] ?? '');
                $target = (string) ($row['target_url'] ?? '');
                $status = (int) ($row['status_code'] ?? 301);
                if ($source === '' || $target === '') {
                    continue;
                }

                if (!$apply) {
                    // dry-run: count as importable without touching the journal.
                    $report['redirects']['imported']++;
                    continue;
                }

                try {
                    $sourceUrn = \WposSeo\Contracts\SubjectUrn::forUrl(\home_url($source))->toString();
                    $res = $this->engine->dispatch('agentseo-v1/redirect-upsert', [
                        'source_urn' => $sourceUrn,
                        'target' => $target,
                        'status_code' => $status,
                        'mode' => 'apply',
                    ]);
                    if ($res->ok) {
                        $report['redirects']['imported']++;
                    } else {
                        $report['redirects']['errors']++;
                        $report['failures'][] = "redirect {$source}: " . ($res->error?->message ?? 'unknown');
                    }
                } catch (\Throwable $e) {
                    $report['redirects']['errors']++;
                    $report['failures'][] = "redirect {$source}: " . $e->getMessage();
                }
            }

            if (count($rows) < self::PAGE_SIZE) {
                break;
            }
            $page++;
        }
    }
}
