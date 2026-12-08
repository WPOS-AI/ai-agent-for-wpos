<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\ToolSpec;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;

/**
 * Base for the 10 write tools (CONTRACT §5). Every write tool defaults to
 * mode=plan, accepts an optional event_ulid, and delegates to the
 * {@see TransactionEngineInterface} — it NEVER mutates state itself.
 *
 * The plan → apply → verify ladder is centralised here so each concrete write
 * tool only maps its input into a {@see WriteRequest} via {@see buildRequest()}.
 * Kernel exceptions (PlanTampered / PlanExpired / OccConflict / SubjectNotFound)
 * thrown by the engine are translated into canonical AgentError envelopes by
 * {@see AbstractTool::handle()}.
 */
abstract class AbstractWriteTool extends AbstractTool
{
    public function __construct(
        ToolSpec $spec,
        protected readonly TransactionEngineInterface $engine,
        protected readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct($spec);
    }

    /**
     * Map raw input into the (Selector, ChangeSet, PlanOpts) the engine needs.
     *
     * @param array<string, mixed> $input
     */
    abstract protected function buildRequest(array $input, ActorContext $ctx): WriteRequest;

    /**
     * @param array<string, mixed> $input
     */
    final protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $request = $this->buildRequest($input, $ctx);
        $mode = $request->opts->mode;

        $plan = $this->engine->plan($request->selector, $request->changeSet, $request->opts);

        if ($mode === ResultEnvelope::MODE_PLAN) {
            return $this->ok($plan->toArray(), $started, ResultEnvelope::MODE_PLAN);
        }

        if ($plan->requiresApproval) {
            return $this->fail(
                ErrorCode::APPROVAL_REQUIRED,
                'This plan requires approval before it can be applied.',
                ['plan_id' => $plan->planId, 'next_action' => 'agentseo.approve'],
                $started,
                $mode,
            );
        }

        $applyEnv = $this->engine->apply($plan->planId, $request->opts->eventUlid);
        if (!$applyEnv->ok || $applyEnv->runId === null) {
            return $applyEnv;
        }

        if ($mode === ResultEnvelope::MODE_APPLY) {
            return $this->ok(
                ['plan' => $plan->toArray(), 'apply' => $applyEnv->data],
                $started,
                ResultEnvelope::MODE_APPLY,
                $applyEnv->runId,
                $applyEnv->warnings,
            );
        }

        // apply_and_verify: verify and auto-rollback semantics live in the engine.
        $verify = $this->engine->verify($applyEnv->runId);
        if (!$verify->ok) {
            return $this->fail(
                ErrorCode::VERIFY_MISMATCH,
                'Applied changes did not verify; see mismatches.',
                [
                    'mismatches' => $verify->mismatches,
                    'rollback_run_id' => $verify->rollbackRunId?->toString(),
                ],
                $started,
                ResultEnvelope::MODE_APPLY_AND_VERIFY,
            );
        }

        return $this->ok(
            ['plan' => $plan->toArray(), 'apply' => $applyEnv->data, 'verify' => $verify->toArray()],
            $started,
            ResultEnvelope::MODE_APPLY_AND_VERIFY,
            $applyEnv->runId,
            $applyEnv->warnings,
        );
    }

    /**
     * Default blast-radius cap for this tool (overridden by bulk).
     */
    protected function maxSubjects(): int
    {
        return PlanOpts::DEFAULT_MAX_SUBJECTS;
    }
}
