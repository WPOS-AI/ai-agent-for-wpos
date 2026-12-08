<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Thrown by FactRepositoryInterface::append() when the
 * UNIQUE(subject_urn, stream_version) constraint is violated — the structural
 * OCC guard (CONTRACT §6). Maps to OCC_CONFLICT.
 */
final class OccConflictException extends WposSeoException
{
    public function __construct(
        public readonly string $subjectUrn,
        public readonly int $expectedVersion,
        public readonly int $actualVersion,
        string $message = 'Optimistic concurrency conflict on stream_version.',
    ) {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::OCC_CONFLICT;
    }

    /**
     * @return array{subject_urn: string, expected_version: int, actual_version: int}
     */
    public function details(): array
    {
        return [
            'subject_urn' => $this->subjectUrn,
            'expected_version' => $this->expectedVersion,
            'actual_version' => $this->actualVersion,
        ];
    }
}
