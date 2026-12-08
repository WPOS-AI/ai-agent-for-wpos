<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

/**
 * The automated migration gate (Phase 4). Before a site is flipped from `shadow`
 * to `wpos_seo`, this proves the engine is ready: every subject that carries
 * legacy ewb-seo data has a matching engine journal + a frozen render, so the
 * head-rendering swap is lossless.
 *
 * It compares DATA, not HTML: for each sampled subject it reads the engine field
 * state (seo-get) and the legacy stored row, and asserts the engine-managed
 * fields match and a frozen render exists. This is deterministic and needs no
 * front-end request context (the render mechanism's byte-level parity is already
 * proven in P2.5a; here we gate on completeness + data parity per site).
 *
 * The backend calls this per site during rollout; `ready === true` is the green
 * light to advance the state to `wpos_seo`.
 */
final class SeoParityVerifier
{
    /** Engine field wire-name => legacy column it must match. */
    private const CHECK_FIELDS = [
        'title' => 'meta_title',
        'description' => 'meta_description',
        'robots' => 'robots_directives',
    ];

    public function __construct(
        private readonly SeoEngineProvider $engine,
        private readonly SeoRepository $repository = new SeoRepository(),
    ) {
    }

    /**
     * @return array<string, mixed> {ready, checked, passed, failed, missing_render,
     *   legacy_total, frozen_total, mismatches}
     */
    public function verify(int $sampleSize = 25): array
    {
        $report = [
            'ready' => false,
            'checked' => 0,
            'passed' => 0,
            'failed' => 0,
            'missing_render' => 0,
            'legacy_total' => $this->countLegacy(),
            'frozen_total' => $this->countFrozen(),
            'mismatches' => [],
        ];

        // Sample the subjects that were actually MIGRATED (frozen renders in
        // wp_wpos_seo_render) rather than the ewb seo table. On a pure-incumbent site
        // (Yoast/RankMath/AIOSEO) the ewb table is empty, so sampling it checked
        // zero subjects and the gate could never go ready even though the incumbent
        // import produced frozen renders. The journal holds every migrated subject
        // (ewb- AND incumbent-sourced); the ewb row (or [] on an incumbent site)
        // supplies the baseline, and baselineFields() overlays the incumbent
        // adapter where it manages the subject.
        foreach ($this->sampleMigratedSubjects($sampleSize) as $objectId) {
            $row = $this->repository->getMetadata($objectId, 'post') ?: [];
            $report['checked']++;
            $issues = $this->checkSubject($objectId, $row);
            if ($issues === []) {
                $report['passed']++;
            } else {
                $report['failed']++;
                if (in_array('no frozen render', $issues, true)) {
                    $report['missing_render']++;
                }
                $report['mismatches'][] = ['object_id' => $objectId, 'issues' => $issues];
            }
        }

        // Ready when: something was checked, every sampled subject matched, and
        // every legacy subject has a frozen render (no un-migrated data).
        $report['ready'] = $report['checked'] > 0
            && $report['failed'] === 0
            && $report['frozen_total'] >= $report['legacy_total'];

        return $report;
    }

    /**
     * @param array<string, mixed> $legacyRow
     * @return list<string> issues (empty = pass)
     */
    private function checkSubject(int $objectId, array $legacyRow): array
    {
        $issues = [];
        $subject = \WposSeo\Contracts\SubjectUrn::forPost($objectId)->toString();

        $frozen = null;
        try {
            $frozen = $this->engine->container()->renderStore()->get(
                \WposSeo\Contracts\SubjectUrn::forPost($objectId)
            );
        } catch (\Throwable $e) {
            $issues[] = 'render read error: ' . $e->getMessage();
        }
        if ($frozen === null) {
            $issues[] = 'no frozen render';
        }

        // Engine field state vs the AUTHORITATIVE pre-flip baseline for this
        // subject: the active incumbent's data where it manages the subject
        // (that is the SEO the site renders today), else the ewb stored row.
        try {
            $get = $this->engine->dispatch('agentseo-v1/seo-get', ['subject_urn' => $subject]);
            $fields = is_array($get->data ?? null) ? ($get->data['fields'] ?? []) : [];
        } catch (\Throwable $e) {
            return array_merge($issues, ['seo-get error: ' . $e->getMessage()]);
        }

        $baseline = $this->baselineFields($objectId, $legacyRow);
        foreach (self::CHECK_FIELDS as $wire => $col) {
            $baseNorm = self::normalize($wire, $baseline[$wire] ?? null);
            if ($baseNorm === '') {
                continue; // nothing set upstream → nothing to match
            }
            $engineVal = self::normalize($wire, $fields[$wire] ?? null);
            if ($engineVal !== $baseNorm) {
                $issues[] = "{$wire}: engine='{$engineVal}' baseline='{$baseNorm}'";
            }
        }

        return $issues;
    }

    /**
     * The pre-flip authoritative values for a subject, keyed by engine wire name:
     * the incumbent's data (where it manages the subject) layered over the ewb
     * stored values. On a standalone site this is just the ewb row.
     *
     * @param array<string, mixed> $legacyRow
     * @return array<string, mixed>
     */
    private function baselineFields(int $objectId, array $legacyRow): array
    {
        $base = [];
        foreach (self::CHECK_FIELDS as $wire => $col) {
            $base[$wire] = (string) ($legacyRow[$col] ?? '');
        }

        $adapter = $this->engine->container()->adapter();
        if ($adapter->id() !== 'null') {
            try {
                $state = $adapter->read(\WposSeo\Contracts\SubjectUrn::forPost($objectId));
                $incumbent = $state->toArray()['fields'] ?? [];
                foreach (self::CHECK_FIELDS as $wire => $col) {
                    if (array_key_exists($wire, $incumbent) && $incumbent[$wire] !== null && $incumbent[$wire] !== '') {
                        $base[$wire] = $incumbent[$wire]; // incumbent wins where it has data
                    }
                }
            } catch (\Throwable $e) {
                // incumbent unreadable → fall back to ewb baseline
            }
        }

        return $base;
    }

    /**
     * Normalize an engine/legacy field value for parity comparison. Pure +
     * static so it can be unit-tested directly. For robots it collapses BOTH the
     * engine assoc ({index,follow,advanced}) and the legacy string
     * ("noindex,nofollow") to the same SORTED token set, so ordering / spacing /
     * list-vs-assoc differences never false-fail the gate.
     */
    public static function normalize(string $wire, mixed $value): string
    {
        if ($wire === 'robots') {
            $tokens = is_array($value) ? self::assocToTokens($value) : self::robotsTokens((string) $value);
            sort($tokens);
            return implode(',', $tokens);
        }

        return trim((string) (is_scalar($value) ? $value : ''));
    }

    /** @return list<string> */
    private static function robotsTokens(string $s): array
    {
        $t = array_filter(array_map(static fn ($x) => strtolower(trim($x)), explode(',', $s)), static fn ($x) => $x !== '');
        return array_values($t);
    }

    /**
     * @param array<string, mixed> $assoc
     * @return list<string>
     */
    private static function assocToTokens(array $assoc): array
    {
        $t = [];
        if (($assoc['index'] ?? null) !== null) {
            $t[] = $assoc['index'] ? 'index' : 'noindex';
        }
        if (($assoc['follow'] ?? null) !== null) {
            $t[] = $assoc['follow'] ? 'follow' : 'nofollow';
        }
        foreach ($assoc['advanced'] ?? [] as $a) {
            $t[] = (string) $a;
        }
        return $t;
    }

    private function countLegacy(): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_metadata';

        // Count exactly the subjects the importer migrates: DISTINCT published
        // objects with a populated object_type='post' row (the row legacy renders
        // — SeoFrontend hardcodes getMetadata($id,'post')). Prod data carries
        // empty 'page' artifact rows too, so counting all rows would over-count.
        return (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT m.object_id)
             FROM {$table} m
             JOIN {$wpdb->posts} p ON p.ID = m.object_id
             WHERE m.object_type = 'post' AND p.post_status = 'publish'
               AND ( COALESCE(m.meta_title,'')       <> ''
                  OR COALESCE(m.meta_description,'')  <> ''
                  OR COALESCE(m.canonical_url,'')     <> ''
                  OR COALESCE(m.robots_directives,'') <> ''
                  OR COALESCE(m.og_title,'')          <> '' )"
        );
    }

    private function countFrozen(): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_render';

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    /**
     * Post object-ids that were actually migrated — the post-kind subjects with a
     * frozen render in wp_wpos_seo_render. Works on both Standalone (ewb-sourced) and
     * pure-incumbent sites (where the ewb table is empty).
     *
     * @return list<int>
     */
    private function sampleMigratedSubjects(int $limit): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_render';

        $urns = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT subject_urn FROM {$table} WHERE subject_urn LIKE %s ORDER BY subject_urn LIMIT %d",
                'aseo:subject:post/%',
                max(1, $limit)
            )
        );

        $ids = [];
        foreach ((array) $urns as $urn) {
            if (preg_match('#post/(\d+)$#', (string) $urn, $m)) {
                $ids[] = (int) $m[1];
            }
        }

        return array_values(array_unique($ids));
    }
}
