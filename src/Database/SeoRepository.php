<?php
/**
 * SEO Data Repository
 *
 * Data access layer for all SEO-related database operations.
 *
 * @package WPOS\Database
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

class SeoRepository
{
    // ========================================================================
    // SEO Metadata
    // ========================================================================

    /**
     * Get SEO metadata for an object.
     */
    public function getMetadata(int $objectId, string $objectType = 'post'): ?array
    {
        global $wpdb;
        $table = Schema::seoMetadataTable();

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE object_id = %d AND object_type = %s",
                $objectId,
                $objectType
            ),
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        // Decode JSON, but preserve raw string if json_decode fails (e.g. plain text from meta box)
        if (!empty($row['focus_entities'])) {
            $decoded = json_decode($row['focus_entities'], true);
            $row['focus_entities'] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $row['focus_entities'];
        } else {
            $row['focus_entities'] = null;
        }
        $row['schema_graph'] = $row['schema_graph'] ? json_decode($row['schema_graph'], true) : null;

        return $row;
    }

    /**
     * Save SEO metadata for an object (insert or update).
     */
    public function saveMetadata(int $objectId, string $objectType, array $data): bool
    {
        global $wpdb;
        $table = Schema::seoMetadataTable();

        $existing = $this->getMetadata($objectId, $objectType);

        // A post that had nothing to copy to the incumbent SEO plugin may have something now.
        \WPOS\Seo\IncumbentBackfill::forgetNothingToCopy($objectId, $objectType);

        // Undo ledger: custom table, so no WordPress pre-write hook exists; capture the row here.
        \WPOS\Undo\UndoRecorder::captureRow($table, ['object_id' => $objectId, 'object_type' => $objectType]);

        // Whitelist allowed columns to prevent writing to id, created_at, etc.
        $allowedColumns = [
            'meta_title', 'meta_description', 'canonical_url', 'robots_directives',
            'og_title', 'og_description', 'og_image', 'og_image_id',
            'twitter_title', 'twitter_description', 'twitter_image',
            'schema_type', 'schema_graph', 'focus_entities',
            'seo_score', 'aeo_score', 'readability_score', 'last_analyzed',
        ];
        $data = array_intersect_key($data, array_flip($allowedColumns));

        // JSON-encode complex fields
        if (isset($data['focus_entities']) && is_array($data['focus_entities'])) {
            $data['focus_entities'] = wp_json_encode($data['focus_entities']);
        }
        if (isset($data['schema_graph']) && is_array($data['schema_graph'])) {
            $data['schema_graph'] = wp_json_encode($data['schema_graph']);
        }

        $data['object_id'] = $objectId;
        $data['object_type'] = $objectType;

        if ($existing) {
            $data['updated_at'] = current_time('mysql');
            $result = $wpdb->update(
                $table,
                $data,
                ['object_id' => $objectId, 'object_type' => $objectType]
            );
            return $result !== false;
        }

        $data['created_at'] = current_time('mysql');
        $data['updated_at'] = current_time('mysql');
        return $wpdb->insert($table, $data) !== false;
    }

    /**
     * Get all metadata records with optional filters.
     */
    public function listMetadata(array $filters = []): array
    {
        global $wpdb;
        $table = Schema::seoMetadataTable();

        $where = ['1=1'];
        $params = [];

        if (!empty($filters['object_type'])) {
            $where[] = 'object_type = %s';
            $params[] = $filters['object_type'];
        }

        if (isset($filters['missing_meta']) && $filters['missing_meta']) {
            $where[] = '(meta_title IS NULL OR meta_title = "" OR meta_description IS NULL OR meta_description = "")';
        }

        if (isset($filters['min_seo_score'])) {
            $where[] = 'seo_score >= %d';
            $params[] = (int) $filters['min_seo_score'];
        }

        if (isset($filters['max_seo_score'])) {
            $where[] = 'seo_score <= %d';
            $params[] = (int) $filters['max_seo_score'];
        }

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : 50;
        $offset = isset($filters['page']) ? (((int) $filters['page']) - 1) * $limit : 0;

        $whereClause = implode(' AND ', $where);
        $sql = "SELECT * FROM {$table} WHERE {$whereClause} ORDER BY updated_at DESC LIMIT %d OFFSET %d";
        $params[] = $limit;
        $params[] = $offset;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        return $rows ?: [];
    }

    /**
     * Get published posts that need SEO audit (no metadata row, or incomplete meta).
     */
    public function getPostsNeedingAudit(int $limit = 20): array
    {
        global $wpdb;
        $metaTable = Schema::seoMetadataTable();

        // Find published posts/pages with no metadata row OR incomplete meta
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_type, m.meta_title, m.meta_description
                 FROM {$wpdb->posts} p
                 LEFT JOIN %i m ON p.ID = m.object_id AND m.object_type = p.post_type
                 WHERE p.post_status = 'publish'
                   AND p.post_type IN ('post', 'page')
                   AND (m.id IS NULL OR m.meta_title IS NULL OR m.meta_title = '' OR m.meta_description IS NULL OR m.meta_description = '')
                 ORDER BY p.post_date DESC
                 LIMIT %d",
                $metaTable,
                $limit
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    // ========================================================================
    // Links
    // ========================================================================

    /**
     * Get links for a post.
     */
    public function getLinks(int $postId): array
    {
        global $wpdb;
        $table = Schema::seoLinksTable();

        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE source_post_id = %d ORDER BY relevance_score DESC", $postId),
            ARRAY_A
        );

        return $rows ?: [];
    }

    /**
     * Save links for a post (replaces existing).
     */
    public function saveLinks(int $postId, array $links): bool
    {
        global $wpdb;
        $table = Schema::seoLinksTable();

        // Delete existing links for this post
        $wpdb->delete($table, ['source_post_id' => $postId], ['%d']);

        // Insert new links, track failures
        $failed = false;
        foreach ($links as $link) {
            $result = $wpdb->insert($table, [
                'source_post_id' => $postId,
                'target_post_id' => $link['target_post_id'] ?? null,
                'target_url' => $link['target_url'] ?? null,
                'anchor_text' => $link['anchor_text'] ?? null,
                'link_type' => $link['link_type'] ?? 'internal',
                'relevance_score' => $link['relevance_score'] ?? null,
                'created_at' => current_time('mysql'),
            ]);
            if ($result === false) {
                $failed = true;
            }
        }

        return !$failed;
    }

    /**
     * Resolve internal targets to post ids (first 200 links) and replace the post's
     * extracted link rows. The one writer every analysis path uses: the REST analyse
     * and metadata routes and the save-time / backfill refresh in RenderedContent.
     * Never throws; a failure is logged and reported as false.
     *
     * @param list<array<string,string>> $links as returned by ContentFacts::links()
     */
    public function syncExtractedLinks(int $postId, array $links): bool
    {
        foreach ($links as $i => $link) {
            $links[$i]['target_post_id'] = null;
            if (($link['link_type'] ?? '') === 'internal' && $i < 200 && function_exists('url_to_postid')) {
                $tid = (int) url_to_postid((string) ($link['target_url'] ?? ''));
                $links[$i]['target_post_id'] = $tid > 0 ? $tid : null;
            }
        }
        try {
            return $this->replaceExtractedLinks($postId, $links);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] link sync failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Replace the post's EXTRACTED links (internal/external) with a fresh scan of its
     * rendered content, leaving 'suggested' rows untouched.
     *
     * @param list<array<string,mixed>> $links
     */
    public function replaceExtractedLinks(int $postId, array $links): bool
    {
        global $wpdb;
        $table = Schema::seoLinksTable();

        // One transaction: two concurrent analyses of the same post serialise on the
        // delete and cannot interleave their inserts into duplicate rows. Only when no
        // transaction is already open: START TRANSACTION / COMMIT here would silently
        // commit the CALLER's work (autocommit = 0 means the session is inside one,
        // e.g. the API test harness's per-test rollback), so then the caller owns it.
        $ownTransaction = (string) $wpdb->get_var('SELECT @@autocommit') !== '0';
        if ($ownTransaction) {
            $wpdb->query('START TRANSACTION');
        }
        $ok = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE source_post_id = %d AND link_type IN ('internal','external')",
            $postId
        )) !== false;

        $now = current_time('mysql');
        foreach (array_chunk($links, 100) as $chunk) {
            if (!$ok) {
                break;
            }
            $values = [];
            $args = [];
            foreach ($chunk as $link) {
                $targetPost = (int) ($link['target_post_id'] ?? 0);
                $values[] = $targetPost > 0 ? '(%d, %d, %s, %s, %s, NULL, %s)' : '(%d, NULL, %s, %s, %s, NULL, %s)';
                $args[] = $postId;
                if ($targetPost > 0) {
                    $args[] = $targetPost;
                }
                $args[] = (string) ($link['target_url'] ?? '');
                $args[] = (string) ($link['anchor_text'] ?? '');
                $args[] = ($link['link_type'] ?? 'internal') === 'external' ? 'external' : 'internal';
                $args[] = $now;
            }
            $sql = "INSERT INTO {$table} (source_post_id, target_post_id, target_url, anchor_text, link_type, relevance_score, created_at) VALUES "
                . implode(', ', $values);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
            $ok = $wpdb->query($wpdb->prepare($sql, ...$args)) !== false;
        }

        if ($ownTransaction) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Literal COMMIT or ROLLBACK; no user input.
            $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        }

        return $ok;
    }

    /**
     * Get suggested internal links for a post.
     */
    public function getSuggestedLinks(int $postId): array
    {
        global $wpdb;
        $table = Schema::seoLinksTable();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE source_post_id = %d AND link_type = 'suggested' ORDER BY relevance_score DESC",
                $postId
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    // ========================================================================
    // Entities
    // ========================================================================

    /**
     * Get all entities.
     */
    public function getEntities(array $filters = []): array
    {
        global $wpdb;
        $table = Schema::seoEntitiesTable();

        $where = ['1=1'];
        $params = [];

        if (!empty($filters['entity_type'])) {
            $where[] = 'entity_type = %s';
            $params[] = $filters['entity_type'];
        }

        if (!empty($filters['search'])) {
            $where[] = 'entity_name LIKE %s';
            $params[] = '%' . $wpdb->esc_like($filters['search']) . '%';
        }

        $whereClause = implode(' AND ', $where);
        $sql = "SELECT * FROM {$table} WHERE {$whereClause} ORDER BY entity_name ASC";

        if (!empty($params)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
            $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL: plugin table name from Schema plus constant clauses; no user input.
            $rows = $wpdb->get_results($sql, ARRAY_A);
        }

        foreach ($rows as &$row) {
            $row['properties'] = $row['properties'] ? json_decode($row['properties'], true) : null;
        }

        return $rows ?: [];
    }

    /**
     * Save an entity (insert or update by name+type).
     */
    public function saveEntity(array $data): int
    {
        global $wpdb;
        $table = Schema::seoEntitiesTable();

        // Extract id before whitelist filtering
        $existingId = !empty($data['id']) ? (int) $data['id'] : null;

        // Whitelist allowed columns
        $allowedColumns = ['entity_name', 'entity_type', 'entity_uri', 'properties'];
        $data = array_intersect_key($data, array_flip($allowedColumns));

        if (isset($data['properties']) && is_array($data['properties'])) {
            $data['properties'] = wp_json_encode($data['properties']);
        }

        if ($existingId) {
            $wpdb->update($table, $data, ['id' => $existingId]);
            return $existingId;
        }

        $data['created_at'] = current_time('mysql');
        $wpdb->insert($table, $data);
        return (int) $wpdb->insert_id;
    }

    /**
     * Get entities for a post.
     */
    public function getPostEntities(int $postId): array
    {
        global $wpdb;
        $junction = Schema::seoPostEntitiesTable();
        $entities = Schema::seoEntitiesTable();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT e.*, pe.salience FROM {$junction} pe
                 JOIN {$entities} e ON e.id = pe.entity_id
                 WHERE pe.post_id = %d
                 ORDER BY pe.salience DESC",
                $postId
            ),
            ARRAY_A
        );

        foreach ($rows as &$row) {
            $row['properties'] = $row['properties'] ? json_decode($row['properties'], true) : null;
        }

        return $rows ?: [];
    }

    /**
     * Save post-entity relationships (replaces existing).
     */
    public function savePostEntities(int $postId, array $entities): bool
    {
        global $wpdb;
        $table = Schema::seoPostEntitiesTable();

        $wpdb->delete($table, ['post_id' => $postId], ['%d']);

        $failed = false;
        foreach ($entities as $entity) {
            $result = $wpdb->insert($table, [
                'post_id' => $postId,
                'entity_id' => (int) $entity['entity_id'],
                'salience' => (float) ($entity['salience'] ?? 0),
            ]);
            if ($result === false) {
                $failed = true;
            }
        }

        return !$failed;
    }

    // ========================================================================
    // Redirects
    // ========================================================================

    /**
     * Get all redirects.
     */
    public function getRedirects(array $filters = []): array
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : 100;
        $offset = isset($filters['page']) ? (((int) $filters['page']) - 1) * $limit : 0;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    /**
     * Save a redirect.
     */
    public function saveRedirect(array $data): int
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();

        // Extract id before whitelist filtering
        $existingId = !empty($data['id']) ? (int) $data['id'] : null;

        // Whitelist allowed columns
        $allowedColumns = ['source_url', 'target_url', 'status_code'];
        $data = array_intersect_key($data, array_flip($allowedColumns));

        if ($existingId) {
            $wpdb->update($table, $data, ['id' => $existingId]);
            return $existingId;
        }

        $data['created_at'] = current_time('mysql');
        $wpdb->insert($table, $data);
        return (int) $wpdb->insert_id;
    }

    /**
     * The redirect row for a source PATH (slash-insensitive, like matchRedirect), or
     * null. Used by createRedirect to UPSERT by source so the legacy table holds one
     * row per source — matching the engine store's replace-by-source semantics. Without
     * this, repeated creates for the same source made duplicate legacy rows while the
     * engine kept one active, and a source-keyed mirror-delete could nuke the live
     * engine redirect (D2 audit defect).
     */
    public function findRedirectBySource(string $sourcePath): ?array
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();
        $base = rtrim($sourcePath, '/');
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE source_url IN (%s, %s) ORDER BY id DESC LIMIT 1",
                $base === '' ? '/' : $base,
                ($base === '' ? '' : $base) . '/'
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * A single redirect row by id, or null. Used to recover the source_url before a
     * delete so the delete can be mirrored into the engine journal (D2).
     */
    public function getRedirect(int $id): ?array
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Delete a redirect.
     */
    public function deleteRedirect(int $id): bool
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();
        return $wpdb->delete($table, ['id' => $id], ['%d']) !== false;
    }

    /**
     * Match a redirect for a URL.
     */
    public function matchRedirect(string $url): ?array
    {
        global $wpdb;
        $table = Schema::seoRedirectsTable();

        // Normalize URL - remove trailing slash, compare path
        $path = wp_parse_url($url, PHP_URL_PATH);
        if ($path === null || $path === false || $path === '') {
            return null;
        }
        $path = rtrim($path, '/');

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE source_url = %s OR source_url = %s LIMIT 1",
                $path,
                $path . '/'
            ),
            ARRAY_A
        );

        if ($row) {
            // Increment hit count
            $wpdb->update($table, [
                'hit_count' => (int) $row['hit_count'] + 1,
                'last_hit' => current_time('mysql'),
            ], ['id' => $row['id']]);
        }

        return $row;
    }

    // ========================================================================
    // Dashboard Stats
    // ========================================================================

    /**
     * Get aggregated dashboard statistics.
     */
    public function getDashboardStats(): array
    {
        global $wpdb;
        $metaTable = Schema::seoMetadataTable();
        $linksTable = Schema::seoLinksTable();
        $entitiesTable = Schema::seoEntitiesTable();
        $redirectsTable = Schema::seoRedirectsTable();

        // Total posts
        $totalPosts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page')"
        );

        // Posts with SEO metadata (count both post and page types to match totalPosts)
        $postsWithMeta = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$metaTable} WHERE object_type IN ('post', 'page')"
        );

        // Posts missing meta title or description
        $postsMissingMeta = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$metaTable} WHERE object_type IN ('post', 'page') AND (meta_title IS NULL OR meta_title = '' OR meta_description IS NULL OR meta_description = '')"
        );

        // Average scores
        $avgScores = $wpdb->get_row(
            "SELECT AVG(seo_score) as avg_seo, AVG(aeo_score) as avg_aeo, AVG(readability_score) as avg_readability
             FROM {$metaTable} WHERE seo_score IS NOT NULL",
            ARRAY_A
        );

        // Schema coverage
        $postsWithSchema = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$metaTable} WHERE schema_graph IS NOT NULL AND schema_graph != ''"
        );

        // Link stats
        $internalLinks = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$linksTable} WHERE link_type = 'internal'"
        );
        $externalLinks = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$linksTable} WHERE link_type = 'external'"
        );

        // Entity count
        $entityCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$entitiesTable}");

        // Redirect count
        $redirectCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$redirectsTable}");

        return [
            'total_posts' => $totalPosts,
            'posts_with_meta' => $postsWithMeta,
            'posts_without_meta' => max(0, $totalPosts - $postsWithMeta),
            'posts_missing_meta' => $postsMissingMeta,
            'avg_seo_score' => ($avgScores && $avgScores['avg_seo'] !== null) ? round((float) $avgScores['avg_seo'], 1) : null,
            'avg_aeo_score' => ($avgScores && $avgScores['avg_aeo'] !== null) ? round((float) $avgScores['avg_aeo'], 1) : null,
            'avg_readability_score' => ($avgScores && $avgScores['avg_readability'] !== null) ? round((float) $avgScores['avg_readability'], 1) : null,
            'schema_coverage' => $postsWithSchema,
            'internal_links' => $internalLinks,
            'external_links' => $externalLinks,
            'entity_count' => $entityCount,
            'redirect_count' => $redirectCount,
        ];
    }
}
