<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Write\Support\SpecLocator;

/**
 * agentseo.apply — apply a previously-computed signed plan (CONTRACT §6).
 *
 * Verifies the plan_id HMAC (PLAN_TAMPERED), checks expiry (PLAN_EXPIRED), then
 * appends facts under OCC. Idempotent via plan_id + event_ulid. Mutating.
 *
 * Use-when: you hold a plan_id from agentseo.plan / a write tool's plan mode.
 * Do-NOT-use-when: you have not planned yet (use agentseo.plan first).
 */
final class ApplyTool extends AbstractTool
{
    public function __construct(
        private readonly TransactionEngineInterface $engine,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.apply'));
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['plan_id'],
            'additionalProperties' => false,
            'properties' => [
                'plan_id' => ['type' => 'string'],
                'event_ulid' => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $planId = $this->parser->requireString($input, 'plan_id');
        $eventUlid = $this->parser->optionalEventUlid($input);

        $env = $this->engine->apply($planId, $eventUlid);

        // The engine already returns a ResultEnvelope; re-stamp meta with our
        // timing/mode while preserving its data, run_id and warnings.
        if (!$env->ok) {
            return $env;
        }

        return $this->ok($env->data, $started, ResultEnvelope::MODE_APPLY, $env->runId, $env->warnings);
    }
}
