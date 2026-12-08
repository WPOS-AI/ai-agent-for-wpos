<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\ContentSinkInterface;
use WposSeo\Contracts\Diff;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\Fact;
use WposSeo\Contracts\FactRepositoryInterface;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\OccConflictException;
use WposSeo\Contracts\Plan;
use WposSeo\Contracts\PlanExpiredException;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\PlanTamperedException;
use WposSeo\Contracts\Provenance;
use WposSeo\Contracts\RenderedHead;
use WposSeo\Contracts\RendererInterface;
use WposSeo\Contracts\RenderStoreInterface;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\RunId;
use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\StateProjectorInterface;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Contracts\VerifyResult;
use DateTimeImmutable;
use DateTimeZone;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * The transaction engine — the heart of WPOS SEO (CONTRACT §6).
 *
 * State machine: IDLE → PLANNING → PLANNED → APPLYING → VERIFYING → DONE, with
 * → ROLLING_BACK → ROLLED_BACK on failure.
 *
 *  PLAN     resolve subjects → cap-check → FREEZE the Selector to an explicit
 *           urn list → snapshot state → compute Diff + predicted render hashes →
 *           evaluate the approval gate → HMAC-sign the plan_id. NO DB writes.
 *  APPLY    verify HMAC (PLAN_TAMPERED) → expiry (PLAN_EXPIRED) → approval
 *           (APPROVAL_REQUIRED) → per subject under an advisory lock: re-check
 *           stream_version → append fact at version+1 (OCC_CONFLICT on a taken
 *           slot) → project → adapter fanout (Takeover). Idempotent on
 *           event_ulid. Returns a ResultEnvelope carrying the run_id.
 *  VERIFY   re-read canonical state, assert each changed field matches intent,
 *           and (in Takeover) compare render_hash to the plan's prediction.
 *  ROLLBACK append a compensating fact from prev_json for each fact in the run
 *           (reverse order), re-project, adapter fanout.
 *
 * Dependencies are the frozen kernel INTERFACES only; M2 never imports a sibling
 * module's concrete classes (BUILD C5).
 */
final class TransactionEngine implements TransactionEngineInterface
{
    private readonly Clock $clock;
    private readonly SelectorResolver $selectorResolver;
    private readonly RunIdGenerator $runIds;
    private readonly SubjectLock $lock;
    private readonly PlanStore $planStore;
    private readonly PlanSigner $signer;
    private readonly ApprovalReader $approvals;

    /** Hard blast-radius cap per run (CONTRACT §6). */
    public const HARD_SUBJECT_CAP = 10000;

    public function __construct(
        private readonly FactRepositoryInterface $facts,
        private readonly StateProjectorInterface $projector,
        private readonly RendererInterface $renderer,
        private readonly RenderStoreInterface $renderStore,
        string $secret,
        private readonly ?SeoProviderAdapter $adapter = null,
        ?Clock $clock = null,
        ?SelectorResolver $selectorResolver = null,
        ?RunIdGenerator $runIds = null,
        ?SubjectLock $lock = null,
        ?PlanStore $planStore = null,
        ?ApprovalReader $approvals = null,
        // Body-content write-back seam (Contracts\ContentSinkInterface): where
        // rollback pushes a restored FieldId::Content value so wp_posts matches
        // the reverted journal. Optional/last so every existing construction
        // (unit suites included) stays source-compatible.
        private readonly ?ContentSinkInterface $contentSink = null,
    ) {
        $this->signer = new PlanSigner($secret);
        $this->clock = $clock ?? new SystemClock();
        $this->selectorResolver = $selectorResolver ?? new UrnListSelectorResolver();
        $this->runIds = $runIds ?? new RandomRunIdGenerator();
        $this->lock = $lock ?? new NullSubjectLock();
        $this->planStore = $planStore ?? new InMemoryPlanStore();
        $this->approvals = $approvals ?? new DenyAllApprovals();
    }

    // ---------------------------------------------------------------- PLAN

    public function plan(Selector $selector, ChangeSet $changeSet, PlanOpts $opts): Plan
    {
        // 1. Resolve + FREEZE the selector to an explicit urn list.
        $urns = $this->selectorResolver->resolve($selector);

        // 2. Cap-check blast radius.
        $cap = min($opts->maxSubjects, self::HARD_SUBJECT_CAP);
        if (count($urns) > $cap) {
            throw new TransactionException(
                ErrorCode::VALIDATION_ERROR,
                'Plan exceeds max_subjects (' . count($urns) . ' > ' . $cap . ').',
                ['max_subjects' => $cap, 'requested' => count($urns)],
            );
        }

        // 3. Snapshot state + compute diffs + predicted render hashes + expected versions.
        $diffs = [];
        $predicted = [];
        $expectedVersions = [];
        $maxRisk = Diff::RISK_LOW;

        foreach ($urns as $urn) {
            $state = $this->projector->project($urn);
            // Incumbent-relative diff: fill `before` from the active incumbent for
            // fields the journal does not yet manage, so the agent sees it is
            // OVERWRITING existing SEO (not a fresh `added`). Render prediction
            // still uses the journal projection (WPOS SEO renders from its own state).
            $adapterState = $this->adapter?->read($urn);
            $expectedVersions[$urn->toString()] = $opts->expectedVersions[$urn->toString()]
                ?? $state->streamVersion;

            $projected = $state;
            foreach ($changeSet->items as $item) {
                $diff = $this->diffField($urn, $state, $adapterState, $item);
                $diffs[] = $diff;
                $maxRisk = $this->maxRisk($maxRisk, $diff->risk);
                $projected = $this->applyIntentToState($projected, $item);
            }

            // Predicted render hash: render the post-change projected state.
            $predicted[$urn->toString()] = $this->renderer->render($projected)->renderHash;
        }

        // 4. Evaluate approval gate.
        $requiresApproval = $opts->requireApproval || $maxRisk === Diff::RISK_HIGH;

        // 5. Expiry + HMAC-signed plan_id.
        $ttl = max(1, $opts->ttlSeconds);
        $expiry = $this->clock->now()->modify('+' . $ttl . ' seconds')->format(DATE_ATOM);
        $planId = $this->signer->sign($changeSet, $expectedVersions, $expiry);

        $plan = new Plan(
            planId: $planId,
            subjectUrns: $urns,
            changeSet: $changeSet,
            diffs: $diffs,
            estimatedWrites: $this->countWrites($urns, $changeSet),
            predictedRenderHashes: $predicted,
            risk: $maxRisk,
            requiresApproval: $requiresApproval,
            expiresAt: $expiry,
        );

        // No DB writes at plan time; only the plan side-channel is recorded.
        $this->planStore->save($plan, $expectedVersions);

        return $plan;
    }

    // --------------------------------------------------------------- APPLY

    public function apply(string $planId, ?string $eventUlid): ResultEnvelope
    {
        // 1. Recover the frozen plan + re-verify the HMAC (PLAN_TAMPERED on any
        //    unknown / doctored plan_id).
        $plan = $this->planStore->find($planId);
        $expectedVersions = $this->planStore->expectedVersions($planId);
        if ($plan === null || $expectedVersions === null) {
            throw new PlanTamperedException('Unknown or tampered plan_id.');
        }
        if (!$this->signer->verify($planId, $plan->changeSet, $expectedVersions, $plan->expiresAt)) {
            throw new PlanTamperedException('Plan signature verification failed.');
        }

        // 2. Expiry (PLAN_EXPIRED).
        if ($this->isExpired($plan->expiresAt)) {
            throw new PlanExpiredException('Plan has expired; re-plan and retry.');
        }

        // 3. Approval gate (APPROVAL_REQUIRED — 202, poll agentseo.status).
        //    A requiresApproval plan applies ONLY if an `approved` decision was
        //    recorded for this exact plan_id (plan-expiry above already rejects a
        //    stale approval, since the plan_id embeds the expiry).
        if ($plan->requiresApproval && !$this->approvals->isApproved($planId)) {
            return ResultEnvelope::failure(
                AgentError::fromCode(
                    ErrorCode::APPROVAL_REQUIRED,
                    'Plan requires human approval before apply.',
                    ['plan_id' => $planId],
                ),
                $this->meta(ResultEnvelope::MODE_APPLY),
            );
        }

        // 4. Per-subject apply under an advisory lock.
        $runId = $this->runIds->generate();
        $applied = 0;
        $lossyWarnings = [];

        foreach ($plan->subjectUrns as $urn) {
            if (!$this->lock->acquire($urn)) {
                throw new TransactionException(
                    ErrorCode::OCC_CONFLICT,
                    'Could not acquire advisory lock for ' . $urn->toString() . '.',
                    ['subject_urn' => $urn->toString()],
                );
            }

            try {
                $expected = $expectedVersions[$urn->toString()] ?? 0;
                $applied += $this->applySubject($plan, $urn, $runId, $expected, $eventUlid, $lossyWarnings);
            } finally {
                $this->lock->release($urn);
            }
        }

        // Single-use plan: forget once applied so a replayed plan_id is rejected.
        $this->planStore->forget($planId);

        return ResultEnvelope::success(
            data: ['applied' => $applied, 'subjects' => count($plan->subjectUrns)],
            meta: $this->meta(ResultEnvelope::MODE_APPLY),
            runId: $runId,
            warnings: $lossyWarnings,
        );
    }

    /**
     * Append every changed field for one subject, then project + fanout.
     *
     * @param list<string> $lossyWarnings collected by reference
     *
     * @return int number of facts written (excluding inherit no-ops)
     */
    private function applySubject(
        Plan $plan,
        SubjectUrn $urn,
        RunId $runId,
        int $expectedVersion,
        ?string $baseEventUlid,
        array &$lossyWarnings,
    ): int {
        // Re-check stream_version against the head observed at plan time (OCC).
        $head = $this->facts->head($urn);
        if ($head !== $expectedVersion) {
            throw new OccConflictException(
                subjectUrn: $urn->toString(),
                expectedVersion: $expectedVersion,
                actualVersion: $head,
            );
        }

        $state = $this->projector->project($urn);
        // Incumbent-relative prev snapshot: when the journal has no prior value
        // for a field but the active incumbent does, we must capture the
        // incumbent's current value as prev_json so rollback can restore it
        // (otherwise apply→rollback would destroy the user's pre-existing SEO).
        $adapterState = $this->adapter?->read($urn);
        $version = $head;
        $written = 0;
        $writtenItems = [];

        foreach ($plan->changeSet->items as $item) {
            if ($item->intent->isInherit()) {
                continue; // inherit = leave untouched; no fact.
            }

            $version++;
            $fact = $this->buildFact(
                $urn,
                $version,
                $item,
                $state,
                $adapterState,
                $runId,
                $plan->planId,
                $this->factEventUlid($baseEventUlid, $urn, $item->fieldId),
            );

            // Append at version+1; a taken (subject_urn, stream_version) slot
            // surfaces as OccConflictException straight from the repository.
            $this->facts->append($fact);
            $this->projector->applyFact($fact);
            $writtenItems[] = $item;
            $written++;
        }

        // Adapter fanout in Takeover (or when a Null adapter always renders).
        if ($this->adapter !== null && $writtenItems !== []) {
            $this->fanout($urn, $writtenItems, $lossyWarnings);
        }

        // Re-render + freeze the head projection if any field changed.
        if ($written > 0) {
            $newState = $this->projector->project($urn);
            $this->renderStore->put($this->renderer->render($newState));
        }

        return $written;
    }

    /**
     * Mirror the applied changes to the incumbent adapter and collect lossy
     * down-encode warnings. Facts are already durable; an adapter write failure
     * is surfaced as a warning here (the canonical ADAPTER_WRITE_FAILED path —
     * resend the same event_ulid — is handled by the controller layer).
     *
     * @param list<ChangeSetItem> $items
     * @param list<string>        $lossyWarnings collected by reference
     */
    private function fanout(SubjectUrn $urn, array $items, array &$lossyWarnings): void
    {
        // Defensive: fanout() is only ever called by applySubject()/
        // fanoutFullState() under an `adapter !== null` guard, so this null-guard
        // is unreachable in any real-WP path.
        // @codeCoverageIgnoreStart
        if ($this->adapter === null) {
            return;
        }
        // @codeCoverageIgnoreEnd

        // Host seam: let the embedding plugin suppress incumbent write-through.
        // WPOS gates this ON while WPOS SEO manages SEO (shadow/wpos_seo), so
        // migration imports never clobber the incumbent's own storage and the
        // incumbent stays a clean, unmodified rollback point. Default false keeps
        // stock behaviour (write-through) for any non-gated host.
        if (function_exists('apply_filters')
            && apply_filters('wpos_seo_suppress_adapter_writethrough', false, $urn->toString(), $this->adapter->id())) {
            $this->adapter->invalidate($urn);

            return;
        }

        $result = $this->adapter->write($urn, new ChangeSet($items));
        $this->adapter->invalidate($urn);

        foreach ($result->lossy as $field) {
            $lossyWarnings[] = 'Field "' . $field->value . '" was down-encoded with loss on '
                . $this->adapter->id() . ' for ' . $urn->toString() . '.';
        }
        if (!$result->ok) {
            $lossyWarnings[] = 'Adapter mirror failed for ' . $urn->toString()
                . ' (facts are durable; resend the same event_ulid to retry the mirror).';
        }
    }

    // -------------------------------------------------------------- VERIFY

    public function verify(RunId $run): VerifyResult
    {
        $factsInRun = $this->facts->byRun($run);
        $mismatches = [];

        // Group facts by subject so we re-read each subject's state once.
        $subjects = [];
        foreach ($factsInRun as $fact) {
            $subjects[$fact->subject->toString()] = $fact->subject;
        }

        foreach ($factsInRun as $fact) {
            $state = $this->projector->project($fact->subject);
            $observed = $state->hashOf($fact->fieldId);

            if ($fact->intent === FieldIntent::OP_SET) {
                // The head value must match the value we wrote.
                if ($observed !== $fact->valueHash) {
                    $mismatches[] = [
                        'subject_urn' => $fact->subject->toString(),
                        'field_id' => $fact->fieldId->value,
                        'expected' => $fact->valueHash,
                        'actual' => $observed,
                        'kind' => 'value',
                    ];
                }
            } else {
                // clear/inherit: the field must be absent from the projection.
                if ($state->has($fact->fieldId)) {
                    $mismatches[] = [
                        'subject_urn' => $fact->subject->toString(),
                        'field_id' => $fact->fieldId->value,
                        'expected' => null,
                        'actual' => $observed,
                        'kind' => 'value',
                    ];
                }
            }
        }

        // Render-parity check (Takeover): the frozen head must hash-match a
        // fresh render of the current state.
        if ($this->isTakeover()) {
            foreach ($subjects as $subject) {
                $state = $this->projector->project($subject);
                $fresh = $this->renderer->render($state)->renderHash;
                $frozen = $this->renderStore->get($subject)?->renderHash;
                if ($frozen !== null && $frozen !== $fresh) {
                    $mismatches[] = [
                        'subject_urn' => $subject->toString(),
                        'field_id' => null,
                        'expected' => $frozen,
                        'actual' => $fresh,
                        'kind' => 'render',
                    ];
                }
            }
        }

        return new VerifyResult(
            ok: $mismatches === [],
            runId: $run,
            mismatches: $mismatches,
        );
    }

    // ------------------------------------------------------------ ROLLBACK

    public function rollback(RunId $run, ?string $reason): ResultEnvelope
    {
        $factsInRun = $this->facts->byRun($run);
        if ($factsInRun === []) {
            return ResultEnvelope::failure(
                AgentError::fromCode(
                    ErrorCode::NOT_FOUND,
                    'No facts found for run ' . $run->toString() . '.',
                    ['run_id' => $run->toString()],
                ),
                $this->meta(ResultEnvelope::MODE_APPLY),
            );
        }

        $compensationRun = $this->runIds->generate();
        $reverted = 0;
        $touched = [];
        /** @var array<string, array<string, FieldId>> $touchedFields subjectUrn => fieldId => FieldId */
        $touchedFields = [];
        $lossyWarnings = [];

        // Append compensating facts in reverse append order.
        foreach (array_reverse($factsInRun) as $fact) {
            if (!$this->lock->acquire($fact->subject)) {
                throw new TransactionException(
                    ErrorCode::ROLLBACK_FAILED,
                    'Could not acquire advisory lock to roll back ' . $fact->subject->toString() . '.',
                    ['subject_urn' => $fact->subject->toString()],
                );
            }

            try {
                $compensation = $this->compensatingFact($fact, $compensationRun, $reason);
                $this->facts->append($compensation);
                $this->projector->applyFact($compensation);
                $touched[$fact->subject->toString()] = $fact->subject;
                $touchedFields[$fact->subject->toString()][$fact->fieldId->value] = $fact->fieldId;
                $reverted++;
            } catch (OccConflictException $e) {
                throw new TransactionException(
                    ErrorCode::ROLLBACK_FAILED,
                    'Rollback hit an OCC conflict on ' . $fact->subject->toString()
                        . '; manual intervention required.',
                    $e->details(),
                    $e,
                );
            } finally {
                $this->lock->release($fact->subject);
            }
        }

        // Re-render the heads we touched + adapter fanout of the reverted fields.
        // Fan out the EXACT reverted fields (SET restored value, or CLEAR when the
        // field has no value after rollback) so the incumbent is returned to its
        // pre-apply state — including clearing fields the agent had added.
        //
        // FieldId::Content is split out first: adapters map SEO *meta* only and
        // must never receive body content. Its restored value goes to the
        // content sink instead, so wp_posts matches the reverted journal
        // (README backlog #6: without this, rolling back a link.apply restored
        // the journal but silently left the live post carrying the undone edit).
        foreach ($touched as $key => $subject) {
            $state = $this->projector->project($subject);
            $this->renderStore->put($this->renderer->render($state));

            $metaFields = [];
            $contentReverted = false;
            foreach (array_values($touchedFields[$key] ?? []) as $field) {
                if ($field === FieldId::Content) {
                    $contentReverted = true;
                    continue;
                }
                $metaFields[] = $field;
            }

            if ($contentReverted) {
                $this->writeBackContent($subject, $state, $lossyWarnings);
            }
            if ($this->adapter !== null) {
                $this->fanoutReverted($subject, $state, $metaFields, $lossyWarnings);
            }
        }

        return ResultEnvelope::success(
            data: [
                'rolled_back' => $run->toString(),
                'compensation_run_id' => $compensationRun->toString(),
                'reverted' => $reverted,
                'reason' => $reason,
            ],
            meta: $this->meta(ResultEnvelope::MODE_APPLY),
            runId: $compensationRun,
            warnings: $lossyWarnings,
        );
    }

    /**
     * Build the compensating fact that reverses `$fact` from its inline
     * prev_json reverse-diff. A null prev_json means the field had no prior
     * value → the compensation is a `clear`. The compensating fact occupies the
     * next free stream_version for the subject.
     */
    private function compensatingFact(Fact $fact, RunId $compensationRun, ?string $reason): Fact
    {
        $nextVersion = $this->facts->head($fact->subject) + 1;
        $prevJson = $fact->prevJson;

        $prov = new Provenance(
            actorKind: Provenance::KIND_SYSTEM,
            actorId: 'rollback',
            tool: 'agentseo-v1/rollback',
            runId: $compensationRun->toString(),
            planId: null,
            reason: $reason ?? ('rollback of fact ' . ($fact->factId ?? 0)),
            confidence: 100,
            source: 'rollback',
        );

        if ($prevJson === null) {
            // No prior value → revert to default (clear).
            return new Fact(
                eventUlid: $this->rollbackEventUlid($compensationRun, $fact),
                subject: $fact->subject,
                streamVersion: $nextVersion,
                fieldId: $fact->fieldId,
                intent: FieldIntent::OP_CLEAR,
                valueJson: null,
                prevJson: $fact->valueJson,
                valueHash: ValueCodec::hash(null),
                approvalState: Fact::APPROVAL_AUTO,
                provenance: $prov,
                runId: $compensationRun->toString(),
            );
        }

        // Restore the prior value (set).
        return new Fact(
            eventUlid: $this->rollbackEventUlid($compensationRun, $fact),
            subject: $fact->subject,
            streamVersion: $nextVersion,
            fieldId: $fact->fieldId,
            intent: FieldIntent::OP_SET,
            valueJson: $prevJson,
            prevJson: $fact->valueJson,
            valueHash: hash('sha256', $prevJson),
            approvalState: Fact::APPROVAL_AUTO,
            provenance: $prov,
            runId: $compensationRun->toString(),
        );
    }

    /**
     * Mirror the EXACT reverted fields to the adapter after a rollback. For each
     * touched field: SET its post-rollback value if present, else CLEAR it (so a
     * field the agent had ADDED is removed from the incumbent, and a field the
     * agent had OVERWRITTEN is restored to the incumbent's original value). This
     * is what returns the incumbent to its pre-apply state — unlike a present-only
     * mirror, which can never clear a field.
     *
     * @param list<FieldId> $fields         the fields touched by this rollback
     * @param list<string>  $lossyWarnings  collected by reference
     */
    private function fanoutReverted(SubjectUrn $urn, CanonicalSeoState $state, array $fields, array &$lossyWarnings): void
    {
        // Defensive: only called from rollback() under an `adapter !== null`
        // guard, so this branch is unreachable in real-WP.
        // @codeCoverageIgnoreStart
        if ($this->adapter === null) {
            return;
        }
        // @codeCoverageIgnoreEnd

        $items = [];
        foreach ($fields as $field) {
            $items[] = $state->has($field)
                ? new ChangeSetItem($field, FieldIntent::set($state->get($field)))
                : new ChangeSetItem($field, FieldIntent::clear());
        }
        if ($items === []) {
            $this->adapter->invalidate($urn);

            return;
        }

        $this->fanout($urn, $items, $lossyWarnings);
    }

    /**
     * Push a rolled-back FieldId::Content value into the content sink so the
     * live post body matches the reverted journal. The compensation restores
     * prev_json — for a link.apply that is the pre-link content. When the
     * post-rollback state has NO content fact (the compensation was a CLEAR
     * because prev_json was null), there is no known prior body to restore:
     * skip gracefully rather than blank the post (unreachable for real
     * link.apply facts — LinkApplier always snapshots the pre-edit content).
     *
     * @param list<string> $warnings collected by reference
     */
    private function writeBackContent(SubjectUrn $urn, CanonicalSeoState $state, array &$warnings): void
    {
        if (!$state->has(FieldId::Content)) {
            return;
        }

        if ($this->contentSink === null) {
            $warnings[] = 'Content fact reverted for ' . $urn->toString()
                . ' but no content sink is wired; the live post body was NOT updated.';

            return;
        }

        $restored = $this->decodeContentEnvelope($state->get(FieldId::Content));
        if ($restored === null) {
            $warnings[] = 'Reverted content for ' . $urn->toString()
                . ' is not in the {"content": ...} envelope; the live post body was NOT updated.';

            return;
        }

        if (!$this->contentSink->saveContent($urn, $restored)) {
            $warnings[] = 'Content write-back failed for ' . $urn->toString()
                . ' (journal is rolled back; the live post body may still carry the undone edit).';
        }
    }

    /**
     * Decode the `{"content": ...}` JSON envelope that LinkApplier::encodeContent
     * writes for FieldId::Content facts. The state projection JSON-decodes
     * value_json, so the value arrives here as an array; a bare string is
     * accepted defensively (a raw-string content fact round-trips as itself).
     */
    private function decodeContentEnvelope(mixed $value): ?string
    {
        if (is_array($value) && isset($value['content']) && is_string($value['content'])) {
            return $value['content'];
        }
        if (is_string($value)) {
            return $value;
        }

        return null;
    }

    // ------------------------------------------------------------- helpers

    /**
     * Compute the before/after diff for one field against the snapshotted state.
     */
    private function diffField(SubjectUrn $urn, CanonicalSeoState $state, ?CanonicalSeoState $adapterState, ChangeSetItem $item): Diff
    {
        $field = $item->fieldId;
        // `before` = the journal value if agent-managed, else the incumbent's
        // current value (so an overwrite of existing incumbent SEO reads as
        // MODIFIED, not ADDED), else null (truly new).
        if ($state->has($field)) {
            $before = ['value' => $state->get($field), 'provenance' => $state->provenanceOf($field) ?? $this->systemProvenance()];
            $hasBefore = true;
        } elseif ($adapterState !== null && $adapterState->has($field)) {
            $before = ['value' => $adapterState->get($field), 'provenance' => $this->systemProvenance()];
            $hasBefore = true;
        } else {
            $before = null;
            $hasBefore = false;
        }

        if ($item->intent->isInherit()) {
            return new Diff($urn, $field, $before, $before === null ? null : ['value' => $before['value']], Diff::UNCHANGED, Diff::RISK_LOW);
        }

        if ($item->intent->isClear()) {
            $changeType = $hasBefore ? Diff::REMOVED : Diff::UNCHANGED;

            return new Diff($urn, $field, $before, null, $changeType, $this->fieldRisk($field, $changeType));
        }

        // set
        $afterValue = $item->intent->value;
        if (!$hasBefore) {
            $changeType = Diff::ADDED;
        } else {
            // Compare against the resolved `before` (journal or incumbent), not the
            // journal alone — the before value may come from the active incumbent.
            $changeType = ValueCodec::hash($before['value']) === ValueCodec::hash($afterValue)
                ? Diff::UNCHANGED
                : Diff::MODIFIED;
        }

        return new Diff($urn, $field, $before, ['value' => $afterValue], $changeType, $this->fieldRisk($field, $changeType));
    }

    /**
     * Project an intent forward onto a CanonicalSeoState (used to predict the
     * post-change render hash without writing anything).
     */
    private function applyIntentToState(CanonicalSeoState $state, ChangeSetItem $item): CanonicalSeoState
    {
        $fields = $state->fields;
        $hashes = $state->valueHashes;
        $prov = $state->provenance;
        $key = $item->fieldId->value;

        if ($item->intent->isSet()) {
            $fields[$key] = $item->intent->value;
            $hashes[$key] = ValueCodec::hash($item->intent->value);
        } elseif ($item->intent->isClear()) {
            unset($fields[$key], $hashes[$key], $prov[$key]);
        }
        // inherit: leave untouched.

        return new CanonicalSeoState(
            subject: $state->subject,
            fields: $fields,
            valueHashes: $hashes,
            streamVersion: $state->streamVersion,
            provenance: $prov,
        );
    }

    private function buildFact(
        SubjectUrn $urn,
        int $version,
        ChangeSetItem $item,
        CanonicalSeoState $stateBefore,
        ?CanonicalSeoState $adapterState,
        RunId $runId,
        string $planId,
        string $eventUlid,
    ): Fact {
        // prev_json captures the value rollback must restore: the journal's prior
        // value if the field was already agent-managed, otherwise the incumbent's
        // current value (incumbent-relative), otherwise null (truly new field).
        if ($stateBefore->has($item->fieldId)) {
            $prevJson = ValueCodec::encode($stateBefore->get($item->fieldId));
        } elseif ($adapterState !== null && $adapterState->has($item->fieldId)) {
            $prevJson = ValueCodec::encode($adapterState->get($item->fieldId));
        } else {
            $prevJson = null;
        }

        if ($item->intent->isSet()) {
            $valueJson = ValueCodec::encode($item->intent->value);
            $intent = FieldIntent::OP_SET;
            $valueHash = ValueCodec::hash($item->intent->value);
        } else {
            // clear
            $valueJson = null;
            $intent = FieldIntent::OP_CLEAR;
            $valueHash = ValueCodec::hash(null);
        }

        $prov = new Provenance(
            actorKind: Provenance::KIND_AGENT,
            actorId: 'transaction-engine',
            tool: 'agentseo-v1/apply',
            runId: $runId->toString(),
            planId: $planId,
            reason: $item->reason,
            confidence: 100,
            source: null,
        );

        return new Fact(
            eventUlid: $eventUlid,
            subject: $urn,
            streamVersion: $version,
            fieldId: $item->fieldId,
            intent: $intent,
            valueJson: $valueJson,
            prevJson: $prevJson,
            valueHash: $valueHash,
            approvalState: Fact::APPROVAL_AUTO,
            provenance: $prov,
            runId: $runId->toString(),
            planId: $planId,
        );
    }

    /**
     * Derive a deterministic per-fact event_ulid from the caller-supplied base
     * ulid (so a retried apply with the same base ulid is a no-op via uq_event).
     * When no base is given, mint a fresh ulid per fact.
     */
    private function factEventUlid(?string $base, SubjectUrn $urn, FieldId $field): string
    {
        if ($base === null) {
            return $this->randomUlid();
        }

        // Derive a stable, ULID-shaped key from base ‖ urn ‖ field.
        return $this->deriveUlid($base . '|' . $urn->toString() . '|' . $field->value);
    }

    private function rollbackEventUlid(RunId $compensationRun, Fact $fact): string
    {
        return $this->deriveUlid(
            'rollback|' . $compensationRun->toString() . '|' . ($fact->factId ?? 0)
                . '|' . $fact->subject->toString() . '|' . $fact->fieldId->value
        );
    }

    /** Hash an arbitrary string into a 26-char Crockford-base32 ULID-shaped key. */
    private function deriveUlid(string $seed): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $hex = hash('sha256', $seed);
        $out = '';
        for ($i = 0; $i < RunId::LENGTH; $i++) {
            // Map each hex pair (0-255) into the 32-char alphabet.
            $byte = hexdec(substr($hex, ($i * 2) % 64, 2));
            $out .= $alphabet[$byte % 32];
        }

        return $out;
    }

    private function randomUlid(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $s = '';
        for ($i = 0; $i < RunId::LENGTH; $i++) {
            $s .= $alphabet[random_int(0, 31)];
        }

        return $s;
    }

    private function isExpired(string $expiresAt): bool
    {
        return new DateTimeImmutable($expiresAt) < $this->clock->now();
    }

    private function isTakeover(): bool
    {
        // We own the head when there is no incumbent adapter or it no longer
        // renders the head (it was handed over to WPOS SEO).
        return $this->adapter === null || !$this->adapter->rendersHead();
    }

    private function countWrites(array $urns, ChangeSet $changeSet): int
    {
        $writingItems = 0;
        foreach ($changeSet->items as $item) {
            if (!$item->intent->isInherit()) {
                $writingItems++;
            }
        }

        return count($urns) * $writingItems;
    }

    private function fieldRisk(FieldId $field, string $changeType): string
    {
        if ($changeType === Diff::UNCHANGED) {
            return Diff::RISK_LOW;
        }

        // Removing/altering indexing or canonical signals is higher risk.
        return match ($field) {
            FieldId::Robots, FieldId::Canonical => Diff::RISK_HIGH,
            FieldId::Title, FieldId::Description => Diff::RISK_MEDIUM,
            default => Diff::RISK_LOW,
        };
    }

    private function maxRisk(string $a, string $b): string
    {
        $rank = [Diff::RISK_LOW => 0, Diff::RISK_MEDIUM => 1, Diff::RISK_HIGH => 2];

        return ($rank[$b] ?? 0) > ($rank[$a] ?? 0) ? $b : $a;
    }

    private function systemProvenance(): Provenance
    {
        // Fallback for a present-but-provenance-less field. The wpdb
        // StateProjector always writes provenance alongside a field's value, so
        // provenanceOf() never returns null for a present field in a real-WP
        // projection; this is unreachable there.
        // @codeCoverageIgnoreStart
        return new Provenance(Provenance::KIND_SYSTEM, 'unknown');
        // @codeCoverageIgnoreEnd
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(string $mode): array
    {
        return [
            'duration_ms' => 0,
            'agentseo_version' => '0.2.0',
            'adapter' => $this->adapterLabel(),
            'mode' => $mode,
            'ax_conformance' => ResultEnvelope::L3,
        ];
    }

    private function adapterLabel(): string
    {
        if ($this->adapter === null) {
            return ResultEnvelope::ADAPTER_NONE;
        }

        return match ($this->adapter->id()) {
            ResultEnvelope::ADAPTER_YOAST => ResultEnvelope::ADAPTER_YOAST,
            ResultEnvelope::ADAPTER_RANKMATH => ResultEnvelope::ADAPTER_RANKMATH,
            ResultEnvelope::ADAPTER_AIOSEO => ResultEnvelope::ADAPTER_AIOSEO,
            default => ResultEnvelope::ADAPTER_NONE,
        };
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
