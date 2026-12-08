<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The outcome of TransactionEngineInterface::verify() (CONTRACT §6).
 *
 * On `ok=false`, `mismatches` lists per-subject/field discrepancies between
 * intended and observed state (and, in Takeover, render-hash parity failures).
 * `apply_and_verify` triggers an auto-rollback on a failed verify; the
 * resulting run is surfaced via `rollbackRunId`.
 */
final class VerifyResult
{
    /**
     * @param bool                          $ok
     * @param RunId                         $runId        the run being verified
     * @param list<array<string, mixed>>    $mismatches   {subject_urn, field_id, expected, actual, kind}
     * @param RunId|null                    $rollbackRunId set when verify drove an auto-rollback
     */
    public function __construct(
        public readonly bool $ok,
        public readonly RunId $runId,
        public readonly array $mismatches = [],
        public readonly ?RunId $rollbackRunId = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'run_id' => $this->runId->toString(),
            'mismatches' => $this->mismatches,
            'rollback_run_id' => $this->rollbackRunId?->toString(),
        ];
    }
}
