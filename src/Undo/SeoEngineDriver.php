<?php
/**
 * The undo ledger's view of the WPOS SEO engine: read one post's engine fields
 * and roll an engine run back. An interface so the standalone checker can drive
 * the ledger without the engine.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

interface SeoEngineDriver
{
    /** True when engine writes are journaled (otherwise there is nothing to capture or roll back). */
    public function journals(): bool;

    /**
     * Current engine field values of a post (wire name => value), null when unreadable.
     *
     * @return array<string,mixed>|null
     */
    public function fields(int $postId): ?array;

    /**
     * @return array{ok:bool,error:?string,rollback_run_id:?string}
     */
    public function rollback(string $engineRunId, string $reason): array;
}
