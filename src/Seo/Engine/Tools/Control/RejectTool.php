<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Tools\Control\Service\ApprovalServiceInterface;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Write\Support\SpecLocator;

/**
 * agentseo.reject — reject a pending plan; subsequent apply attempts raise
 * APPROVAL_REJECTED (CONTRACT §4). Requires wpos_seo_approve.
 *
 * Use-when: declining a queued plan. Do-NOT-use-when: approving (use
 * agentseo.approve).
 */
final class RejectTool extends AbstractTool
{
    public function __construct(
        private readonly ApprovalServiceInterface $approvals,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.reject'));
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['plan_id'],
            'additionalProperties' => false,
            'properties' => [
                'plan_id' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $planId = $this->parser->requireString($input, 'plan_id');
        $reason = $this->parser->optionalReason($input);

        return $this->ok($this->approvals->reject($planId, $ctx, $reason), $started);
    }
}
