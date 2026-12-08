<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Write\SeoUpdateTool;
use WposSeo\Tools\Write\Support\SpecLocator;

/**
 * agentseo.plan — compute a signed, frozen Plan for a (selector, changes) pair
 * WITHOUT any DB writes (CONTRACT §6). Effectively read-only + idempotent.
 *
 * Use-when: you want to inspect diffs/risk/approval before applying. Do-NOT-use-
 * when: you already hold a plan_id (use agentseo.apply).
 */
final class PlanTool extends AbstractTool
{
    public function __construct(
        private readonly TransactionEngineInterface $engine,
        private readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.plan'));
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['selector', 'changes'],
            'additionalProperties' => false,
            'properties' => [
                'selector' => [
                    'type' => 'object',
                    'required' => ['type'],
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['subject_urn_list', 'query', 'all']],
                        'urns' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'filters' => ['type' => 'object'],
                        'limit' => ['type' => 'integer'],
                        'scope' => ['type' => 'string', 'enum' => ['site', 'network']],
                    ],
                ],
                'changes' => SeoUpdateTool::changeSetSchema(),
                'event_ulid' => ['type' => 'string'],
                'expected_version' => ['type' => 'integer', 'minimum' => 0],
                'require_approval' => ['type' => 'boolean', 'default' => false],
                'max_subjects' => ['type' => 'integer', 'minimum' => 1],
            ],
        ];
    }

    protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $selector = $this->parser->selector($input);
        $changeSet = $this->parser->changeSet($input);
        $eventUlid = $this->parser->optionalEventUlid($input);

        $max = $input['max_subjects'] ?? \WposSeo\Contracts\PlanOpts::DEFAULT_MAX_SUBJECTS;
        $maxSubjects = is_int($max) && $max >= 1 ? $max : \WposSeo\Contracts\PlanOpts::DEFAULT_MAX_SUBJECTS;

        $opts = $this->parser->planOpts(
            $input,
            $ctx,
            $selector,
            ResultEnvelope::MODE_PLAN,
            $eventUlid,
            $maxSubjects,
        );

        $plan = $this->engine->plan($selector, $changeSet, $opts);

        return $this->ok($plan->toArray(), $started, ResultEnvelope::MODE_PLAN);
    }
}
