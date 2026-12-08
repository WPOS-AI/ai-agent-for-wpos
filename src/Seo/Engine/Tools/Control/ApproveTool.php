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
 * agentseo.approve — approve a pending plan, unblocking its apply (CONTRACT §4
 * APPROVAL_REQUIRED flow). Requires wpos_seo_approve.
 *
 * Use-when: a plan returned requires_approval / a write returned
 * APPROVAL_REQUIRED. Do-NOT-use-when: rejecting (use agentseo.reject).
 */
final class ApproveTool extends AbstractTool
{
    public function __construct(
        private readonly ApprovalServiceInterface $approvals,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.approve'));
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

        return $this->ok($this->approvals->approve($planId, $ctx, $reason), $started);
    }
}
