<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;

/**
 * The schema graph service backing agentseo.schema.upsert (CONTRACT §5; SPEC §3,
 * §2.2a).
 *
 * Responsibilities:
 *  - Validate a declared schema_type + schema_properties object against the
 *    registered {@see SchemaNode} (→ VALIDATION_ERROR field_errors on mismatch).
 *  - Compile the validated input into a {@see ChangeSet} that sets the
 *    `schema_type` and `schema_type_options` fields, which the transaction
 *    engine appends as facts and the renderer turns into JSON-LD.
 *  - Produce a deterministic JSON-LD preview for plan/dry-run via the
 *    {@see JsonLdBuilder}.
 *
 * The service depends ONLY on kernel Contracts (FieldId/FieldIntent/ChangeSet/
 * CanonicalSeoState) and on its own pure collaborators. It performs no DB I/O —
 * the journal write is the caller's (transaction engine's) job.
 */
final class SchemaGraphService
{
    public function __construct(
        private readonly SchemaNodeRegistry $registry,
        private readonly SchemaValidator $validator,
        private readonly JsonLdBuilder $jsonLd,
    ) {
    }

    public static function create(): self
    {
        $registry = new SchemaNodeRegistry();

        return new self($registry, new SchemaValidator($registry), new JsonLdBuilder());
    }

    /**
     * Whether a schema_type may be the top-level target of a schema.upsert.
     */
    public function isUpsertable(string $schemaType): bool
    {
        return $this->registry->isUpsertable($schemaType);
    }

    /**
     * @return list<string> the supported top-level schema types (schema.upsert enum)
     */
    public function upsertableTypes(): array
    {
        return SchemaNodeRegistry::UPSERTABLE_TYPES;
    }

    /**
     * Validate a schema_properties object against its declared type.
     *
     * @param array<string, mixed> $schemaProperties
     *
     * @return list<SchemaValidationError> empty when valid
     */
    public function validate(string $schemaType, array $schemaProperties): array
    {
        return $this->validator->validate($schemaType, $schemaProperties);
    }

    /**
     * Build the ChangeSet (+ JSON-LD preview) for a schema.upsert.
     *
     * On success the ChangeSet sets `schema_type` (the @type string) and
     * `schema_type_options` (the validated properties object). On validation
     * failure the result carries the field errors and no ChangeSet.
     *
     * @param array<string, mixed> $schemaProperties
     */
    public function buildUpsert(string $schemaType, array $schemaProperties, ?string $reason = null): SchemaUpsertResult
    {
        $errors = $this->validate($schemaType, $schemaProperties);
        if ($errors !== []) {
            return SchemaUpsertResult::invalid($errors);
        }

        $changeSet = new ChangeSet([
            new ChangeSetItem(
                FieldId::SchemaType,
                FieldIntent::set($schemaType),
                $reason,
            ),
            new ChangeSetItem(
                FieldId::SchemaTypeOptions,
                FieldIntent::set($schemaProperties),
                $reason,
            ),
        ]);

        $jsonLd = $this->jsonLd->encodeGraph([$this->jsonLd->buildNode($schemaType, $schemaProperties)]);

        return SchemaUpsertResult::valid($changeSet, $jsonLd);
    }

    /**
     * Build a ChangeSet that CLEARS the schema (reverts schema_type and
     * schema_type_options to their defaults). Used by schema.upsert when an agent
     * removes structured data from a subject.
     */
    public function buildClear(?string $reason = null): ChangeSet
    {
        return new ChangeSet([
            new ChangeSetItem(FieldId::SchemaType, FieldIntent::clear(), $reason),
            new ChangeSetItem(FieldId::SchemaTypeOptions, FieldIntent::clear(), $reason),
        ]);
    }

    /**
     * Render the deterministic JSON-LD for a subject's already-resolved
     * canonical state (the render path / render.preview). Returns null when the
     * subject has no schema_type set.
     */
    public function renderJsonLd(CanonicalSeoState $state): ?string
    {
        return $this->jsonLd->renderJsonLd($state);
    }

    /**
     * The JSON-LD node graph for a subject (parsed nodes, for render.preview's
     * `json_ld_blocks`).
     *
     * @return list<array<string, mixed>>
     */
    public function buildGraph(CanonicalSeoState $state): array
    {
        return $this->jsonLd->buildGraph($state);
    }
}
