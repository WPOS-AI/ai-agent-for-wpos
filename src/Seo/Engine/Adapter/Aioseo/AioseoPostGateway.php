<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Aioseo;

defined('ABSPATH') || exit;

/**
 * Seam over AIOSEO's `Post` model so {@see AioseoAdapter} can be unit-tested
 * without a live WordPress + AIOSEO install (CONTRACT §7, AIOSEO 4.9.9).
 *
 * The truth for AIOSEO per-post SEO is the custom table `{prefix}aioseo_posts`
 * read/written through `AIOSEO\Plugin\Common\Models\Post`:
 *
 *   - `Post::getPost( $postId )` returns a Post model row. CRUCIALLY it MUTATES
 *     ON READ — `migrateRemovedQaSchema()` (and sibling lazy migrations) can
 *     PERSIST changes back to the table during a getPost call. The adapter
 *     therefore reads TWICE and only snapshots once two consecutive reads are
 *     equal (read-twice-equal), so the snapshot reflects the settled row, not a
 *     mid-migration state.
 *
 *   - `Post::savePost( $postId, $columns )` is PATCH-aware: it merges the given
 *     columns onto the existing row. Absent columns are left untouched, so the
 *     adapter only sends the columns it is changing (op:set) or clearing.
 *
 * Implementations return the row as a plain associative array of column => value
 * (NULL meaning "inherit / unset" per AIOSEO semantics).
 */
interface AioseoPostGateway
{
    /**
     * Read the current aioseo_posts row for a post as column => value.
     * Returns an empty array when no row exists yet (all-inherit).
     *
     * @return array<string, mixed>
     */
    public function getPost(int $postId): array;

    /**
     * PATCH the aioseo_posts row: merge $columns onto the existing row and
     * persist. Only the supplied columns are written.
     *
     * @param array<string, mixed> $columns column => value (null = clear column)
     */
    public function savePost(int $postId, array $columns): void;

    /**
     * Evict any AIOSEO in-request cache for the post so a subsequent getPost
     * reflects freshly-written values (same-request verify).
     */
    public function flushCache(int $postId): void;
}
