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
 * agentseo.rollback — append compensating facts from a run's prev_json in
 * reverse order and re-project state (CONTRACT §6). Requires wpos_seo_rollback.
 *
 * Use-when: undoing a previously-applied run. Do-NOT-use-when: a verify already
 * auto-rolled-back (apply_and_verify) — the rollback_run_id is in that response.
 */
final class RollbackTool extends AbstractTool
{
    public function __construct(
        private readonly TransactionEngineInterface $engine,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.rollback'));
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['run_id'],
            'additionalProperties' => false,
            'properties' => [
                'run_id' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $run = $this->parser->requireRunId($input);
        $reason = $this->parser->optionalReason($input);

        $env = $this->engine->rollback($run, $reason);
        if (!$env->ok) {
            return $env;
        }

        return $this->ok($env->data, $started, ResultEnvelope::MODE_APPLY, $env->runId, $env->warnings);
    }
}
