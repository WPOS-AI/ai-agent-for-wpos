<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

/**
 * A single field-level validation failure when `schema_type_options` does not
 * conform to its registered {@see SchemaNode} (SPEC §2.2a).
 *
 * Surfaced inside an AgentError of code VALIDATION_ERROR as a member of
 * `details.field_errors[]`, each carrying `kind = 'value_schema_violation'`
 * (the canonical kind named by SPEC §2.2a).
 */
final class SchemaValidationError
{
    public const KIND = 'value_schema_violation';

    public const REASON_MISSING_REQUIRED = 'missing_required';
    public const REASON_UNKNOWN_PROPERTY = 'unknown_property';
    public const REASON_TYPE_MISMATCH = 'type_mismatch';
    public const REASON_ENUM_VIOLATION = 'enum_violation';
    public const REASON_UNKNOWN_TYPE = 'unknown_schema_type';

    /**
     * @param string $pointer JSON-pointer-ish path to the offending property (e.g. "author/name")
     * @param string $reason  one of the REASON_* constants
     * @param string $message human-readable explanation
     */
    public function __construct(
        public readonly string $pointer,
        public readonly string $reason,
        public readonly string $message,
    ) {
    }

    /**
     * @return array{field: string, kind: string, reason: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'field' => $this->pointer,
            'kind' => self::KIND,
            'reason' => $this->reason,
            'message' => $this->message,
        ];
    }
}
