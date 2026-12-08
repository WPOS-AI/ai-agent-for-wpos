<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Domain\Schema\SchemaGraphService;
use WposSeo\Tools\Control\Support\ToolException;
use WposSeo\Tools\Write\Service\SchemaServiceInterface;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Live bridge binding the M4 {@see SchemaServiceInterface} (schema.upsert) to
 * the real M8 {@see SchemaGraphService} + the container's transaction engine.
 *
 * previewUpsert (mode=plan) validates the JSON-LD properties against the
 * registered SchemaNode and builds a signed plan (no facts are written) plus a
 * deterministic predicted JSON-LD; upsert (mode=apply) applies that plan so
 * the `schema_type` / `schema_type_options` facts are journaled (provenance,
 * OCC, rollback) and the render projection emits the JSON-LD block.
 *
 * Unsupported types are rejected with FIELD_INVALID (+ the supported list);
 * property violations surface as VALIDATION_ERROR field_errors. Keys starting
 * with '@' (@type/@context/@id) are stripped from the schema object before
 * validation — the type is declared via schema_type and @context is fixed by
 * the renderer. A mismatching inline @type is rejected.
 */
final class EngineSchemaService implements SchemaServiceInterface
{
    public function __construct(
        private readonly SchemaGraphService $service,
        private readonly TransactionEngineInterface $engine,
    ) {
    }

    public function previewUpsert(SubjectUrn $subject, string $schemaType, array $schema, ActorContext $ctx): array
    {
        [$changeSet, $jsonLd] = $this->build($schemaType, $schema);

        $plan = $this->engine->plan(
            Selector::urnList([$subject]),
            $changeSet,
            new PlanOpts($ctx, ResultEnvelope::MODE_PLAN),
        );

        $data = $plan->toArray();
        $data['predicted_json_ld'] = $jsonLd;

        return $data;
    }

    public function upsert(SubjectUrn $subject, string $schemaType, array $schema, ActorContext $ctx, ?string $eventUlid): array
    {
        [$changeSet, $jsonLd] = $this->build($schemaType, $schema);

        $plan = $this->engine->plan(
            Selector::urnList([$subject]),
            $changeSet,
            new PlanOpts($ctx, ResultEnvelope::MODE_APPLY, $eventUlid),
        );

        $applied = $this->engine->apply($plan->planId, $eventUlid);
        if (!$applied->ok) {
            // e.g. the approval gate; surface the engine's canonical error.
            throw ToolException::of(
                $applied->error?->code ?? ErrorCode::INTERNAL_ERROR,
                $applied->error?->message ?? 'schema.upsert apply failed.',
                $applied->error?->details,
            );
        }

        $data = is_array($applied->data) ? $applied->data : ['applied' => $applied->data];
        $data['json_ld'] = $jsonLd;
        if ($applied->runId !== null) {
            $data['run_id'] = $applied->runId->value;
        }

        return $data;
    }

    /**
     * Validate + compile the tool's JSON-LD object into the schema ChangeSet.
     *
     * @param array<string, mixed> $schema
     *
     * @return array{0: ChangeSet, 1: string|null} [changeSet, predicted JSON-LD]
     */
    private function build(string $schemaType, array $schema): array
    {
        if (!$this->service->isUpsertable($schemaType)) {
            throw ToolException::of(
                ErrorCode::FIELD_INVALID,
                'Unsupported schema_type "' . $schemaType . '".',
                ['affected_field' => 'schema_type', 'supported' => $this->service->upsertableTypes()],
            );
        }

        $inlineType = $schema['@type'] ?? null;
        if (is_string($inlineType) && $inlineType !== '' && $inlineType !== $schemaType) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                'schema.@type "' . $inlineType . '" conflicts with schema_type "' . $schemaType . '".',
                ['field_errors' => [[
                    'field' => '@type',
                    'kind' => 'value_schema_violation',
                    'reason' => 'type_mismatch',
                    'message' => 'Inline @type must match schema_type (or be omitted).',
                ]]],
            );
        }

        // Strip JSON-LD framing keys: the type is carried by schema_type and
        // @context is fixed by the renderer; only typed properties are stored.
        $properties = array_filter(
            $schema,
            static fn ($key): bool => !is_string($key) || !str_starts_with($key, '@'),
            ARRAY_FILTER_USE_KEY,
        );

        $result = $this->service->buildUpsert($schemaType, $properties);
        if (!$result->isValid()) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                'schema failed validation against the ' . $schemaType . ' SchemaNode.',
                ['field_errors' => $result->fieldErrors()],
            );
        }

        /** @var ChangeSet $changeSet */
        $changeSet = $result->changeSet;

        return [$changeSet, $result->jsonLd];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
