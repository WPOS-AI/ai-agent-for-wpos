<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Write\Support\SpecLocator;

/**
 * agentseo.verify — re-read canonical state for a run and assert each changed
 * field matches intent (and, in Takeover, render-hash parity) (CONTRACT §6).
 *
 * Read-only + idempotent. A mismatch returns VERIFY_MISMATCH with the
 * per-field discrepancies and any rollback_run_id.
 *
 * Use-when: confirming an apply landed. Do-NOT-use-when: you used
 * apply_and_verify (verify already ran).
 */
final class VerifyTool extends AbstractTool
{
    public function __construct(
        private readonly TransactionEngineInterface $engine,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.verify'));
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['run_id'],
            'additionalProperties' => false,
            'properties' => [
                'run_id' => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $run = $this->parser->requireRunId($input);
        $result = $this->engine->verify($run);

        if (!$result->ok) {
            return $this->fail(
                ErrorCode::VERIFY_MISMATCH,
                'Verify found mismatches between intent and observed state.',
                [
                    'mismatches' => $result->mismatches,
                    'rollback_run_id' => $result->rollbackRunId?->toString(),
                ],
                $started,
            );
        }

        return $this->ok($result->toArray(), $started, null, $result->runId);
    }
}
