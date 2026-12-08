<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Control\Support\ToolException;
use WposSeo\Tools\Write\Service\SchemaServiceInterface;
use WposSeo\Tools\Write\Support\AbstractDomainWriteTool;
use WposSeo\Tools\Write\Support\SpecLocator;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * agentseo.schema.upsert — upsert a JSON-LD schema block for a subject.
 *
 * Use-when: adding/replacing structured data (Article, FAQ, Product, …) for a
 * subject. Do-NOT-use-when: the incumbent owns schema and refuses overrides
 * (the service raises SCHEMA_REFUSED).
 *
 * Requires wpos_seo_schema_write. Delegates to {@see SchemaServiceInterface}.
 */
final class SchemaUpsertTool extends AbstractDomainWriteTool
{
    public function __construct(
        private readonly SchemaServiceInterface $schema,
        ?InputParser $parser = null,
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.schema.upsert'), $parser ?? new InputParser());
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['subject_urn', 'schema_type', 'schema'],
            'additionalProperties' => false,
            'properties' => [
                'subject_urn' => ['type' => 'string'],
                'schema_type' => ['type' => 'string', 'description' => 'schema.org @type, e.g. Article'],
                'schema' => ['type' => 'object', 'description' => 'JSON-LD object'],
                'mode' => ['type' => 'string', 'enum' => ['plan', 'apply', 'apply_and_verify'], 'default' => 'plan'],
                'event_ulid' => ['type' => 'string'],
            ],
        ];
    }

    protected function preview(array $input, ActorContext $ctx): array
    {
        [$subject, $type, $schema] = $this->parse($input);

        return $this->schema->previewUpsert($subject, $type, $schema, $ctx);
    }

    protected function commit(array $input, ActorContext $ctx, ?string $eventUlid): array
    {
        [$subject, $type, $schema] = $this->parse($input);

        return $this->schema->upsert($subject, $type, $schema, $ctx, $eventUlid);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: \WposSeo\Contracts\SubjectUrn, 1: string, 2: array<string, mixed>}
     */
    private function parse(array $input): array
    {
        $subject = $this->parser->subjectUrn($input);
        $type = $this->parser->requireString($input, 'schema_type');
        $schema = $input['schema'] ?? null;
        if (!is_array($schema)) {
            throw ToolException::of(ErrorCode::VALIDATION_ERROR, '"schema" must be a JSON object.');
        }

        return [$subject, $type, $schema];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
