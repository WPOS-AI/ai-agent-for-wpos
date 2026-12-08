<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ChangeSet;

/**
 * The outcome of {@see SchemaGraphService::buildUpsert()} — either a validated
 * ChangeSet (writing schema_type + schema_type_options) plus a preview of the
 * JSON-LD it will render, or a list of validation errors.
 *
 * On failure, `changeSet` is null and `errors` is non-empty; the tool layer maps
 * `errors` into an AgentError of code VALIDATION_ERROR with
 * `details.field_errors[]`.
 */
final class SchemaUpsertResult
{
    /**
     * @param ChangeSet|null                $changeSet  null on validation failure
     * @param list<SchemaValidationError>   $errors     empty on success
     * @param string|null                   $jsonLd     deterministic JSON-LD preview (success only)
     */
    private function __construct(
        public readonly ?ChangeSet $changeSet,
        public readonly array $errors,
        public readonly ?string $jsonLd,
    ) {
    }

    public static function valid(ChangeSet $changeSet, ?string $jsonLd): self
    {
        return new self($changeSet, [], $jsonLd);
    }

    /**
     * @param list<SchemaValidationError> $errors
     */
    public static function invalid(array $errors): self
    {
        return new self(null, $errors, null);
    }

    public function isValid(): bool
    {
        return $this->changeSet !== null;
    }

    /**
     * @return list<array{field: string, kind: string, reason: string, message: string}>
     */
    public function fieldErrors(): array
    {
        return array_map(static fn (SchemaValidationError $e): array => $e->toArray(), $this->errors);
    }
}
