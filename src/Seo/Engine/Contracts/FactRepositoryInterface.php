<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The append-only truth journal `wpos_seo_facts` (CONTRACT §2/§6; BUILD Appendix).
 *
 * Behavioral contract (asserted by FactRepositoryContractTest):
 *  - append() returns the new fact_id and advances head() to the appended
 *    stream_version.
 *  - A second append() with an event_ulid already present is a NO-OP: it
 *    returns the existing fact_id (uq_event idempotency) and does NOT advance
 *    the stream.
 *  - A second append() at a stream_version already occupied for the subject
 *    throws OccConflictException (uq_stream_version structural OCC).
 *  - The journal is append-only: no UPDATE/DELETE of committed rows (rollback
 *    appends compensating facts).
 */
interface FactRepositoryInterface
{
    /**
     * Append a fact. Returns the persisted fact_id.
     *
     * @throws OccConflictException when (subject_urn, stream_version) is taken
     *         by a DIFFERENT event_ulid.
     */
    public function append(Fact $fact): int;

    /**
     * Current (highest) stream_version for the subject; 0 if none.
     */
    public function head(SubjectUrn $subject): int;

    /**
     * All facts written under a run, in append order (for rollback, which
     * replays them in reverse).
     *
     * @return list<Fact>
     */
    public function byRun(RunId $run): array;

    /**
     * Idempotency lookup: the fact previously written for this event_ulid, or
     * null.
     */
    public function findByEventUlid(string $ulid): ?Fact;
}
