<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The frozen, signed plan returned by TransactionEngineInterface::plan()
 * (CONTRACT §3/§6). No DB writes occur at plan time.
 *
 * `planId` = HMAC-SHA256(secret, changeset_hash ‖ per-stream expected_versions
 * ‖ expiry). Subject urns are frozen here; APPLY never re-evaluates a Selector.
 * `predictedRenderHashes` maps subject_urn => predicted render_hash for the
 * verify render-parity check.
 */
final class Plan
{
    public const RISK_LOW = 'low';
    public const RISK_MEDIUM = 'medium';
    public const RISK_HIGH = 'high';

    /**
     * @param string                $planId
     * @param list<SubjectUrn>      $subjectUrns           frozen
     * @param ChangeSet             $changeSet
     * @param list<Diff>            $diffs
     * @param int                   $estimatedWrites
     * @param array<string, string> $predictedRenderHashes subject_urn => predicted render_hash
     * @param string                $risk                  low|medium|high
     * @param bool                  $requiresApproval
     * @param string                $expiresAt             ISO 8601
     * @param array<string, mixed>|null $dryRunResult
     */
    public function __construct(
        public readonly string $planId,
        public readonly array $subjectUrns,
        public readonly ChangeSet $changeSet,
        public readonly array $diffs,
        public readonly int $estimatedWrites,
        public readonly array $predictedRenderHashes,
        public readonly string $risk,
        public readonly bool $requiresApproval,
        public readonly string $expiresAt,
        public readonly ?array $dryRunResult = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plan_id' => $this->planId,
            'subject_urns' => array_map(static fn (SubjectUrn $u): string => $u->toString(), $this->subjectUrns),
            'change_set' => $this->changeSet->toArray(),
            'diffs' => array_map(static fn (Diff $d): array => $d->toArray(), $this->diffs),
            'estimated_writes' => $this->estimatedWrites,
            'predicted_render_hashes' => $this->predictedRenderHashes,
            'risk' => $this->risk,
            'requires_approval' => $this->requiresApproval,
            'expires_at' => $this->expiresAt,
            'dry_run_result' => $this->dryRunResult,
        ];
    }
}
