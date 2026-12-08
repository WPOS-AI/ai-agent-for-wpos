<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

/**
 * A thin seam over the WordPress post-meta + metadata-by-mid functions Rank Math
 * persists into. The adapter depends on THIS interface (not the WP globals
 * directly) so it is unit-testable without a running WordPress: WpMetaGateway is
 * the production implementation; tests inject an in-memory fake.
 *
 * Semantics mirror the WP functions exactly:
 *  - getMeta() returns the single (unserialized) meta value, or null when absent.
 *  - updateMeta() upserts the single value (WP serializes arrays automatically).
 *  - deleteMeta() removes the row (used for clear/inherit).
 *  - getMetaRows()/updateMetaByMid()/addMeta() model the multi-row schema meta
 *    Rank Math stores under `rank_math_schema_*`, addressed by meta_id (mid).
 *
 * Note on Rank Math's in-request statics: Rank Math caches resolved meta in
 * `RankMath\Post\Post::get()` via static `Metadata::$objects` / instance
 * `$properties`, with NO public reset API. getMeta() therefore reads through the
 * WP meta cache directly (get_post_meta) rather than Rank Math's Post::get(), so
 * a same-request read after a write observes the new value. See
 * RankMathStaticEvictor for the reflection-based eviction used when Rank Math's
 * own cache MUST be cleared.
 */
interface MetaGateway
{
    /**
     * Read a single post meta value (already unserialized by WP), or null when
     * the key is absent. Bypasses Rank Math's Post::get() static cache.
     */
    public function getMeta(int $postId, string $key): mixed;

    /**
     * Upsert a single post meta value. Arrays are serialized by WP on write.
     */
    public function updateMeta(int $postId, string $key, mixed $value): bool;

    /**
     * Delete a post meta row entirely (clear/inherit).
     */
    public function deleteMeta(int $postId, string $key): bool;

    /**
     * All meta rows for a key as meta_id => value, for the multi-row schema meta
     * Rank Math stores under `rank_math_schema_*`.
     *
     * @return array<int, mixed> meta_id => value
     */
    public function getMetaRows(int $postId, string $key): array;

    /**
     * Add a new meta row, returning its new meta_id (mid) or false on failure.
     */
    public function addMeta(int $postId, string $key, mixed $value): int|false;

    /**
     * Update a specific meta row by its meta_id (Rank Math's schema persistence
     * path — `update_metadata_by_mid`).
     */
    public function updateMetaByMid(int $metaId, mixed $value, ?string $key = null): bool;

    /**
     * Delete a specific meta row by its meta_id.
     */
    public function deleteMetaByMid(int $metaId): bool;
}
