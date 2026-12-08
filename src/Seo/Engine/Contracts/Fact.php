<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * One append-only row of the truth journal `wpos_seo_facts` (CONTRACT §2).
 *
 * `factId` is null until the row is persisted (assigned by AUTO_INCREMENT and
 * returned by FactRepositoryInterface::append()). `streamVersion` is the
 * monotonic per-subject version this fact occupies; the UNIQUE(subject_urn,
 * stream_version) constraint is the structural OCC guard.
 *
 * `prevJson` carries the inline reverse-diff used for rollback. `valueJson`
 * and `prevJson` are the JSON-encoded canonical values (null for clear/inherit
 * where applicable).
 */
final class Fact
{
    public const APPROVAL_AUTO = 'auto';
    public const APPROVAL_PENDING = 'pending';
    public const APPROVAL_APPROVED = 'approved';
    public const APPROVAL_REJECTED = 'rejected';
    public const APPROVAL_EXPIRED = 'expired';
    public const APPROVAL_SUPERSEDED = 'superseded';

    /** @var list<string> */
    public const APPROVAL_STATES = [
        self::APPROVAL_AUTO,
        self::APPROVAL_PENDING,
        self::APPROVAL_APPROVED,
        self::APPROVAL_REJECTED,
        self::APPROVAL_EXPIRED,
        self::APPROVAL_SUPERSEDED,
    ];

    /**
     * @param string      $eventUlid     client idempotency key (uq_event)
     * @param SubjectUrn  $subject
     * @param int         $streamVersion monotonic per-subject version
     * @param FieldId     $fieldId
     * @param string      $intent        FieldIntent::OP_* (set|clear|inherit)
     * @param string|null $valueJson     JSON-encoded canonical value (null for clear/inherit)
     * @param string|null $prevJson      inline reverse-diff for rollback
     * @param string      $valueHash     sha256 of the canonical value
     * @param string      $approvalState one of APPROVAL_STATES
     * @param Provenance  $provenance
     * @param string|null $runId         ULID correlation
     * @param string|null $planId        signed plan id
     * @param int         $schemaVersion fact schema version
     * @param int|null    $supersededBy  fact_id that supersedes this (rollback subsystem only)
     * @param string|null $createdAt     DATETIME(6) ISO string; null until persisted
     * @param int|null    $factId        AUTO_INCREMENT pk; null until persisted
     */
    public function __construct(
        public readonly string $eventUlid,
        public readonly SubjectUrn $subject,
        public readonly int $streamVersion,
        public readonly FieldId $fieldId,
        public readonly string $intent,
        public readonly ?string $valueJson,
        public readonly ?string $prevJson,
        public readonly string $valueHash,
        public readonly string $approvalState,
        public readonly Provenance $provenance,
        public readonly ?string $runId = null,
        public readonly ?string $planId = null,
        public readonly int $schemaVersion = 1,
        public readonly ?int $supersededBy = null,
        public readonly ?string $createdAt = null,
        public readonly ?int $factId = null,
    ) {
    }

    /**
     * Return a copy with the persisted identity assigned (used by repositories
     * after INSERT). Keeps the DTO immutable.
     */
    public function withPersistedIdentity(int $factId, string $createdAt): self
    {
        return new self(
            eventUlid: $this->eventUlid,
            subject: $this->subject,
            streamVersion: $this->streamVersion,
            fieldId: $this->fieldId,
            intent: $this->intent,
            valueJson: $this->valueJson,
            prevJson: $this->prevJson,
            valueHash: $this->valueHash,
            approvalState: $this->approvalState,
            provenance: $this->provenance,
            runId: $this->runId,
            planId: $this->planId,
            schemaVersion: $this->schemaVersion,
            supersededBy: $this->supersededBy,
            createdAt: $createdAt,
            factId: $factId,
        );
    }

    /**
     * Return a copy bound to a new stream_version (used when retrying an append
     * at the next free version after an OCC re-check).
     */
    public function withStreamVersion(int $streamVersion): self
    {
        return new self(
            eventUlid: $this->eventUlid,
            subject: $this->subject,
            streamVersion: $streamVersion,
            fieldId: $this->fieldId,
            intent: $this->intent,
            valueJson: $this->valueJson,
            prevJson: $this->prevJson,
            valueHash: $this->valueHash,
            approvalState: $this->approvalState,
            provenance: $this->provenance,
            runId: $this->runId,
            planId: $this->planId,
            schemaVersion: $this->schemaVersion,
            supersededBy: $this->supersededBy,
            createdAt: $this->createdAt,
            factId: $this->factId,
        );
    }
}
