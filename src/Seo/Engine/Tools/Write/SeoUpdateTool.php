<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Write\Support\AbstractWriteTool;
use WposSeo\Tools\Write\Support\SpecLocator;
use WposSeo\Tools\Write\Support\WriteRequest;

/**
 * agentseo.seo.update — update one subject's SEO fields (plan or apply).
 *
 * Use-when: editing the SEO meta of a SINGLE post/term/archive/special subject.
 * Do-NOT-use-when: editing many subjects at once (use agentseo.seo.bulk_update).
 *
 * Defaults to mode=plan; accepts event_ulid for idempotent apply; carries an
 * optional expected_version for OCC (from a prior agentseo.seo.get).
 */
final class SeoUpdateTool extends AbstractWriteTool
{
    public function __construct(TransactionEngineInterface $engine, ?InputParser $parser = null)
    {
        parent::__construct(SpecLocator::byLabel('agentseo.seo.update'), $engine, $parser ?? new InputParser());
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['subject_urn', 'changes'],
            'additionalProperties' => false,
            'properties' => [
                'subject_urn' => ['type' => 'string', 'description' => 'aseo:subject:… urn'],
                'changes' => self::changeSetSchema(),
                'mode' => [
                    'type' => 'string',
                    'enum' => ['plan', 'apply', 'apply_and_verify'],
                    'default' => 'plan',
                ],
                'event_ulid' => ['type' => 'string', 'description' => '26-char ULID idempotency key'],
                'expected_version' => ['type' => 'integer', 'minimum' => 0, 'description' => 'OCC version from seo.get'],
                'require_approval' => ['type' => 'boolean', 'default' => false],
            ],
        ];
    }

    protected function buildRequest(array $input, ActorContext $ctx): WriteRequest
    {
        $selector = $this->parser->singleSubjectSelector($input);
        $changeSet = $this->parser->changeSet($input);
        $mode = $this->parser->mode($input);
        $eventUlid = $this->parser->optionalEventUlid($input);
        $opts = $this->parser->planOpts($input, $ctx, $selector, $mode, $eventUlid, $this->maxSubjects());

        return new WriteRequest($selector, $changeSet, $opts);
    }

    /**
     * @return array<string, mixed>
     */
    public static function changeSetSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['items'],
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['field_id', 'intent'],
                        'properties' => [
                            'field_id' => ['type' => 'string', 'enum' => FieldId::seoWire()],
                            'intent' => [
                                'type' => 'object',
                                'required' => ['op'],
                                'properties' => [
                                    'op' => ['type' => 'string', 'enum' => ['set', 'clear', 'inherit']],
                                    'value' => ['description' => 'present iff op=set'],
                                ],
                            ],
                            'reason' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
