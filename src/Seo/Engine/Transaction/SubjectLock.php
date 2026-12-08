<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SubjectUrn;

/**
 * Per-subject advisory lock taken for the duration of an apply on one subject
 * (CONTRACT §6 — "acquire GET_LOCK('wpos_seo_'||sha1(urn),5)"). Serializes
 * concurrent applies to the same stream so the OCC re-check + append is atomic
 * across processes. The structural UNIQUE(subject_urn, stream_version)
 * constraint remains the hard guard; this lock just narrows the race window.
 */
interface SubjectLock
{
    /**
     * Acquire the lock for the subject, blocking up to $timeoutSeconds.
     *
     * @return bool true if acquired; false on timeout (caller retries/aborts)
     */
    public function acquire(SubjectUrn $subject, int $timeoutSeconds = 5): bool;

    public function release(SubjectUrn $subject): void;
}

/**
 * No-op lock for single-process / in-memory operation (unit tests, the Null
 * adapter standalone path). Always succeeds; the OCC unique constraint provides
 * correctness even without a real advisory lock. Production wiring injects a
 * WordPress GET_LOCK()-backed implementation.
 */
final class NullSubjectLock implements SubjectLock
{
    public function acquire(SubjectUrn $subject, int $timeoutSeconds = 5): bool
    {
        return true;
    }

    public function release(SubjectUrn $subject): void
    {
    }
}
