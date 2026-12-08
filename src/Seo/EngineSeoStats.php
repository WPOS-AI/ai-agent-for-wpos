<?php
/**
 * Engine-backed SEO aggregates (D2). Reproduces the legacy SeoRepository dashboard /
 * audit-queue / metadata-list reads from the engine journal so a RETIRED site (where the
 * legacy metadata table is gone) is not degraded. Sourced from:
 *   - wp_wpos_seo_state  — current-state projection: field_id 'title'/'description'/… ,
 *                          value_json JSON-encoded, subject 'aseo:subject:post/<id>'
 *   - wp_wpos_seo_side   — SeoSideStore: scores (bare scalars), schema_graph (JSON)
 *   - wp_wpos_seo_redirects — engine redirect store
 *   - legacy _links/_entities — NOT retired at this phase, read directly (guarded)
 *
 * Every count/list is JOINed against published wp_posts, so orphaned projection rows
 * (draft/trashed/deleted posts whose append-only journal state was never purged) do not
 * inflate the aggregates. Only used on the retired branch of the REST endpoints; the
 * non-retired path keeps the legacy SeoRepository reads.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;

class EngineSeoStats
{
    /** 'aseo:subject:post/<id>' — the post-subject URN prefix (page subjects share it). */
    private const POST_URN_PREFIX = 'aseo:subject:post/';

    /** value_json forms that mean "empty" for a text field ("" JSON, null literal). */
    private const EMPTY_JSON = ['""', 'null'];

    public function __construct(private SeoEngineProvider $engine)
    {
    }

    private function stateTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . \WposSeo\Contracts\Schema::TABLE_STATE;
    }

    private function sideTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wpos_seo_side';
    }

    /** SUBSTRING() is 1-indexed; the id begins one char past the prefix. */
    private function idOffset(): int
    {
        return strlen(self::POST_URN_PREFIX) + 1;
    }

    private function tableExists(string $table): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s',
            DB_NAME,
            $table
        )) > 0;
    }

    /** COUNT(*) from a legacy table that may or may not still exist. */
    private function legacyCount(string $table, string $whereClause = ''): int
    {
        if (!$this->tableExists($table)) {
            return 0;
        }
        global $wpdb;
        $sql = "SELECT COUNT(*) FROM {$table}";
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL: plugin table name from Schema plus constant clauses; no user input.
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Dashboard aggregate, matching SeoRepository::getDashboardStats' shape.
     *
     * @return array<string, mixed>
     */
    public function dashboardStats(): array
    {
        global $wpdb;
        $state = $this->stateTable();
        $side = $this->sideTable();
        $like = $wpdb->esc_like(self::POST_URN_PREFIX) . '%';
        $idStart = $this->idOffset();
        [$e1, $e2] = self::EMPTY_JSON;

        $totalPosts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page')"
        );

        // Per-subject presence of a non-empty title / description, JOINed to PUBLISHED
        // posts so orphaned projection rows (deleted/draft/trashed) don't count.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.subject_urn,
                    MAX(CASE WHEN s.field_id='title' AND s.value_json IS NOT NULL AND s.value_json NOT IN (%s,%s) THEN 1 ELSE 0 END) has_title,
                    MAX(CASE WHEN s.field_id='description' AND s.value_json IS NOT NULL AND s.value_json NOT IN (%s,%s) THEN 1 ELSE 0 END) has_desc
                 FROM %i s
                 JOIN {$wpdb->posts} p ON p.ID = CAST(SUBSTRING(s.subject_urn, %d) AS UNSIGNED)
                 WHERE s.subject_urn LIKE %s AND p.post_status='publish' AND p.post_type IN ('post','page')
                 GROUP BY s.subject_urn",
                $e1, $e2, $e1, $e2, $state, $idStart, $like
            ),
            ARRAY_A
        );
        $postsWithMeta = count($rows);
        $postsMissingMeta = 0;
        foreach ($rows as $r) {
            if ((int) $r['has_title'] === 0 || (int) $r['has_desc'] === 0) {
                $postsMissingMeta++;
            }
        }

        // Scores live in the side store as bare scalars (e.g. 70); strip any quotes
        // defensively before CAST. NB: each average is over its own present rows — a post
        // with an aeo_score but no seo_score still contributes to avg_aeo (this differs
        // slightly from legacy, which gated all three on seo_score IS NOT NULL; the
        // per-field average is the more correct reading). Restricted to published posts.
        // The side table can be missing on a host where it could not be created
        // (SeoSideStore::tableExists); scores and schema coverage then read as none.
        $avg = null;
        $schemaCoverage = 0;
        if (SeoSideStore::tableExists()) {
            $avg = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT
                        AVG(CASE WHEN sd.field='seo_score' THEN CAST(REPLACE(sd.value_json,'\"','') AS DECIMAL(6,2)) END) avg_seo,
                        AVG(CASE WHEN sd.field='aeo_score' THEN CAST(REPLACE(sd.value_json,'\"','') AS DECIMAL(6,2)) END) avg_aeo,
                        AVG(CASE WHEN sd.field='readability_score' THEN CAST(REPLACE(sd.value_json,'\"','') AS DECIMAL(6,2)) END) avg_read
                     FROM %i sd
                     JOIN {$wpdb->posts} p ON p.ID = CAST(SUBSTRING(sd.subject_urn, %d) AS UNSIGNED)
                     WHERE sd.subject_urn LIKE %s AND p.post_status='publish'",
                    $side, $idStart, $like
                ),
                ARRAY_A
            );

            $schemaCoverage = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(DISTINCT sd.subject_urn) FROM %i sd
                     JOIN {$wpdb->posts} p ON p.ID = CAST(SUBSTRING(sd.subject_urn, %d) AS UNSIGNED)
                     WHERE sd.subject_urn LIKE %s AND p.post_status='publish'
                       AND sd.field='schema_graph' AND sd.value_json IS NOT NULL AND sd.value_json NOT IN (%s,%s)",
                    $side, $idStart, $like, $e1, $e2
                )
            );
        }

        // Links + entities are NOT retired at this phase — read the legacy tables if they
        // still exist (they do until their own port), else degrade to 0.
        $internalLinks = $this->legacyCount(Schema::seoLinksTable(), "link_type = 'internal'");
        $externalLinks = $this->legacyCount(Schema::seoLinksTable(), "link_type = 'external'");
        $entityCount = $this->legacyCount(Schema::seoEntitiesTable());

        // Active redirects = the live redirect set (the engine store keeps replaced rows
        // inactive; counting active mirrors "how many redirects the site serves").
        $redirectCount = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}wpos_seo_redirects WHERE is_active = 1"
        );

        return [
            'total_posts' => $totalPosts,
            'posts_with_meta' => $postsWithMeta,
            'posts_without_meta' => max(0, $totalPosts - $postsWithMeta),
            'posts_missing_meta' => $postsMissingMeta,
            'avg_seo_score' => ($avg && $avg['avg_seo'] !== null) ? round((float) $avg['avg_seo'], 1) : null,
            'avg_aeo_score' => ($avg && $avg['avg_aeo'] !== null) ? round((float) $avg['avg_aeo'], 1) : null,
            'avg_readability_score' => ($avg && $avg['avg_read'] !== null) ? round((float) $avg['avg_read'], 1) : null,
            'schema_coverage' => $schemaCoverage,
            'internal_links' => $internalLinks,
            'external_links' => $externalLinks,
            'entity_count' => $entityCount,
            'redirect_count' => $redirectCount,
            'engine_backed' => true,
        ];
    }

    /**
     * Published posts/pages that still need SEO work (no non-empty title AND description
     * in the projection), matching SeoRepository::getPostsNeedingAudit's shape. Uses a
     * correlated NOT EXISTS (not a PHP-built NOT IN list) so it scales on large sites.
     * meta_title/meta_description surface as null — the queue flags incomplete posts; the
     * exact partial values aren't needed here.
     *
     * @return array<int, array<string, mixed>>
     */
    public function postsNeedingAudit(int $limit): array
    {
        global $wpdb;
        $state = $this->stateTable();
        [$e1, $e2] = self::EMPTY_JSON;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_type FROM {$wpdb->posts} p
                 WHERE p.post_status = 'publish' AND p.post_type IN ('post','page')
                   AND NOT EXISTS (
                     SELECT 1 FROM {$state} s
                     WHERE s.subject_urn = CONCAT(%s, p.ID)
                       AND s.field_id IN ('title','description')
                       AND s.value_json IS NOT NULL AND s.value_json NOT IN (%s,%s)
                     HAVING COUNT(DISTINCT s.field_id) = 2
                   )
                 ORDER BY p.post_date DESC LIMIT %d",
                self::POST_URN_PREFIX, $e1, $e2, $limit
            ),
            ARRAY_A
        );
        if (!is_array($rows)) {
            return [];
        }

        return array_map(static function (array $r): array {
            return [
                'ID' => (int) $r['ID'],
                'post_title' => $r['post_title'],
                'post_type' => $r['post_type'],
                'meta_title' => null,
                'meta_description' => null,
            ];
        }, $rows);
    }

    /**
     * Paged metadata listing, reshaped to the legacy row via readLegacyShape. Filters
     * (object_type / missing_meta / min_seo_score / max_seo_score) are resolved to a set
     * of matching post ids in SQL and intersected BEFORE pagination — matching legacy,
     * which filtered in the WHERE before LIMIT (so a filtered page is never short). Only
     * the resulting page of ids is reshaped. Ordered by post id desc (the projection has
     * no single per-subject updated_at). object_type is limited to post/page — the engine
     * keys post AND page subjects as post/<id>; term/user/archive have no engine list here.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listMetadata(array $filters): array
    {
        global $wpdb;
        $state = $this->stateTable();
        $side = $this->sideTable();
        $like = $wpdb->esc_like(self::POST_URN_PREFIX) . '%';
        $idStart = $this->idOffset();
        [$e1, $e2] = self::EMPTY_JSON;

        $objectType = $filters['object_type'] ?? null;
        if ($objectType !== null && !in_array($objectType, ['post', 'page'], true)) {
            return []; // engine models only post/page subjects in this list
        }

        // Base set: published post/page subject ids present in the projection.
        $typeClause = $objectType !== null
            ? $wpdb->prepare('AND p.post_type = %s', $objectType)
            : "AND p.post_type IN ('post','page')";
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT CAST(SUBSTRING(s.subject_urn, %d) AS UNSIGNED) id
             FROM {$state} s
             JOIN {$wpdb->posts} p ON p.ID = CAST(SUBSTRING(s.subject_urn, %d) AS UNSIGNED)
             WHERE s.subject_urn LIKE %s AND p.post_status='publish' {$typeClause}",
            $idStart, $idStart, $like
        )));

        if (!empty($filters['missing_meta'])) {
            // complete = has BOTH a non-empty title AND description; missing = base − complete.
            $complete = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT CAST(SUBSTRING(subject_urn, %d) AS UNSIGNED) FROM {$state}
                 WHERE subject_urn LIKE %s AND field_id IN ('title','description')
                   AND value_json IS NOT NULL AND value_json NOT IN (%s,%s)
                 GROUP BY subject_urn HAVING COUNT(DISTINCT field_id) = 2",
                $idStart, $like, $e1, $e2
            )));
            $ids = array_values(array_diff($ids, $complete));
        }

        if (isset($filters['min_seo_score']) || isset($filters['max_seo_score'])) {
            $min = isset($filters['min_seo_score']) ? (int) $filters['min_seo_score'] : 0;
            $max = isset($filters['max_seo_score']) ? (int) $filters['max_seo_score'] : 1000000;
            $scoreIds = !SeoSideStore::tableExists() ? [] : array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT CAST(SUBSTRING(subject_urn, %d) AS UNSIGNED) FROM {$side}
                 WHERE field='seo_score'
                   AND CAST(REPLACE(value_json,'\"','') AS DECIMAL(6,2)) BETWEEN %d AND %d",
                $idStart, $min, $max
            )));
            $ids = array_values(array_intersect($ids, $scoreIds));
        }

        rsort($ids); // newest post id first (proxy for recency)
        $limit = isset($filters['per_page']) ? max(1, (int) $filters['per_page']) : 50;
        $page = isset($filters['page']) ? max(1, (int) $filters['page']) : 1;
        $pageIds = array_slice($ids, ($page - 1) * $limit, $limit);

        $out = [];
        foreach ($pageIds as $id) {
            $row = $this->engine->readLegacyShape((int) $id, 'post', []);
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
