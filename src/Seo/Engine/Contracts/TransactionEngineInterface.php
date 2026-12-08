<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The transaction protocol — the heart of WPOS SEO (CONTRACT §6; BUILD
 * Appendix). State machine:
 *   IDLE → PLANNING → PLANNED → APPLYING → VERIFYING → DONE
 *        with → ROLLING_BACK → ROLLED_BACK on failure.
 *
 * Contract highlights (asserted by TransactionEngineContractTest):
 *  - plan() resolves + freezes the Selector to an explicit urn list, snapshots
 *    state, computes diffs/predicted render hashes, evaluates the approval gate
 *    and returns a signed Plan. NO DB writes occur in plan().
 *  - apply() verifies the plan_id HMAC (PlanTamperedException), checks expiry
 *    (PlanExpiredException), then per subject appends facts at
 *    stream_version+1 under OCC (OccConflictException → OCC_CONFLICT) and is
 *    idempotent on event_ulid. Returns a ResultEnvelope carrying the run_id.
 *  - verify() re-reads canonical state, asserts each changed field matches
 *    intent, and (in Takeover) compares render_hash to the plan's prediction.
 *  - rollback() appends compensating facts from prev_json in reverse order and
 *    re-projects state.
 */
interface TransactionEngineInterface
{
    public function plan(Selector $selector, ChangeSet $changeSet, PlanOpts $opts): Plan;

    public function apply(string $planId, ?string $eventUlid): ResultEnvelope;

    public function verify(RunId $run): VerifyResult;

    public function rollback(RunId $run, ?string $reason): ResultEnvelope;
}
