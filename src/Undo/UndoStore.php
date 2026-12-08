<?php
/**
 * Storage contract for the undo ledger.
 *
 * One entry = the PRIOR value of one object, captured the first time an agent
 * run touched it. Keyed by (run id, object). Two implementations: the wpdb
 * table used on a site, and an in-memory one the unit tests drive.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

interface UndoStore
{
    /**
     * Insert an entry unless (run_id, ukey) already exists.
     *
     * @param array<string,mixed> $entry
     * @return bool true when a new row was written
     */
    public function insertIfAbsent(array $entry): bool;

    /** Record the object's state at the end of the request that touched it. */
    public function setAfterHash(string $runId, string $ukey, string $hash): void;

    /**
     * @return list<array<string,mixed>> entries of one run, oldest first
     */
    public function forRun(string $runId): array;

    /**
     * @return list<array<string,mixed>> newest run first: run_id, chat_id, entries, first_at, last_at, restored
     */
    public function runs(int $limit): array;

    /** Attach an external id (e.g. an SEO engine run id) to an entry; duplicates ignored. */
    public function addLink(string $runId, string $ukey, string $link): void;

    public function markRestored(int $entryId, string $byRun): void;

    /** Number of entries already in this run. */
    public function countRun(string $runId): int;

    /**
     * Retention. Only WHOLE runs are ever deleted, so a surviving run is complete:
     *  - a run whose last entry is older than $olderThan (unix) goes;
     *  - then, oldest run first, runs go until the remaining rows fit $maxRows and
     *    bytes fit $maxBytes; the newest run is never evicted, however large;
     *  - runs whose id starts with one of $logicalPrefixes (the SEO backfill) are
     *    counted as a separate class against $logicalMaxRows / $logicalMaxBytes, so a
     *    big backfill cannot evict other runs and they cannot evict it.
     *
     * Returns the number of entries deleted.
     *
     * @param list<string> $logicalPrefixes
     */
    public function purge(int $olderThan, int $maxRows, int $maxBytes, array $logicalPrefixes = [], int $logicalMaxRows = 50000, int $logicalMaxBytes = 268435456): int;
}
