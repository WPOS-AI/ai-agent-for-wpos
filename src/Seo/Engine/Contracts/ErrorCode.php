<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The canonical error registry (CONTRACT §4). One code per condition. Agents
 * branch on the code (SCREAMING_SNAKE), never on the human `message`.
 *
 * Deprecated aliases (VALUE_SCHEMA_VIOLATION, CAPABILITY_REQUIRED, CONFLICT,
 * ADAPTER_UNAVAILABLE, PLUGIN_NOT_ACTIVE) are intentionally NOT enum cases:
 * emit the canonical code and, where the spec names an agent-facing alias,
 * surface it in `details` instead of as a distinct code.
 *
 * `retryable()` semantics: true means "a corrected / re-planned request may
 * succeed" — never "resubmit the same plan_id." The timing field surfaced in
 * AgentError.details is ALWAYS `retry_after_ms` (milliseconds).
 */
enum ErrorCode: string
{
    case NOT_FOUND = 'NOT_FOUND';
    case SUBJECT_UNRESOLVABLE = 'SUBJECT_UNRESOLVABLE';
    case FIELD_INVALID = 'FIELD_INVALID';
    case INTENT_INVALID = 'INTENT_INVALID';
    case VALIDATION_ERROR = 'VALIDATION_ERROR';
    case INVALID_CANONICAL_URL = 'INVALID_CANONICAL_URL';
    case VALUE_TOO_LONG = 'VALUE_TOO_LONG';
    case CAPABILITY_DENIED = 'CAPABILITY_DENIED';
    case APPROVAL_REQUIRED = 'APPROVAL_REQUIRED';
    case APPROVAL_REJECTED = 'APPROVAL_REJECTED';
    case APPROVAL_EXPIRED = 'APPROVAL_EXPIRED';
    case SCHEMA_REFUSED = 'SCHEMA_REFUSED';
    case PLAN_EXPIRED = 'PLAN_EXPIRED';
    case PLAN_TAMPERED = 'PLAN_TAMPERED';
    case OCC_CONFLICT = 'OCC_CONFLICT';
    case PRECONDITION_FAILED = 'PRECONDITION_FAILED';
    case DUPLICATE_RENDERER = 'DUPLICATE_RENDERER';
    case ADAPTER_WRITE_FAILED = 'ADAPTER_WRITE_FAILED';
    case VERIFY_MISMATCH = 'VERIFY_MISMATCH';
    case ROLLBACK_FAILED = 'ROLLBACK_FAILED';
    case ADAPTER_NOT_DETECTED = 'ADAPTER_NOT_DETECTED';
    case PLUGIN_VERSION_UNSUPPORTED = 'PLUGIN_VERSION_UNSUPPORTED';
    case RATE_LIMITED = 'RATE_LIMITED';
    case QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    case MIGRATION_IN_PROGRESS = 'MIGRATION_IN_PROGRESS';
    case INTERNAL_ERROR = 'INTERNAL_ERROR';

    /**
     * HTTP status code per CONTRACT §4. APPROVAL_REQUIRED is 202 (accepted,
     * poll agentseo.status).
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::NOT_FOUND => 404,
            self::SUBJECT_UNRESOLVABLE,
            self::FIELD_INVALID,
            self::INTENT_INVALID,
            self::VALIDATION_ERROR,
            self::INVALID_CANONICAL_URL,
            self::VALUE_TOO_LONG => 422,
            self::CAPABILITY_DENIED,
            self::APPROVAL_REJECTED,
            self::APPROVAL_EXPIRED,
            self::SCHEMA_REFUSED => 403,
            self::APPROVAL_REQUIRED => 202,
            self::PLAN_EXPIRED,
            self::PLAN_TAMPERED,
            self::OCC_CONFLICT,
            self::DUPLICATE_RENDERER => 409,
            self::PRECONDITION_FAILED,
            self::ADAPTER_NOT_DETECTED,
            self::PLUGIN_VERSION_UNSUPPORTED => 412,
            self::ADAPTER_WRITE_FAILED,
            self::VERIFY_MISMATCH,
            self::ROLLBACK_FAILED,
            self::INTERNAL_ERROR => 500,
            self::RATE_LIMITED,
            self::QUOTA_EXCEEDED => 429,
            self::MIGRATION_IN_PROGRESS => 503,
        };
    }

    /**
     * Whether a corrected / re-planned / delayed retry may succeed.
     *
     * VERIFY_MISMATCH is conditionally retryable (depends on whether a rollback
     * succeeded); the contract marks it "cond." — we expose it as retryable so
     * clients treat it as potentially-recoverable, with `rollback_run_id` in
     * details disambiguating.
     */
    public function retryable(): bool
    {
        return match ($this) {
            self::PLAN_EXPIRED,
            self::OCC_CONFLICT,
            self::ADAPTER_WRITE_FAILED,
            self::VERIFY_MISMATCH,
            self::RATE_LIMITED,
            self::MIGRATION_IN_PROGRESS,
            self::INTERNAL_ERROR => true,
            default => false,
        };
    }

    /**
     * RFC 7807 / RFC 9457 problem-type URI for the error.
     */
    public function typeUri(): string
    {
        $slug = str_replace('_', '-', strtolower($this->value));

        return 'https://agentseo.io/errors/' . $slug;
    }
}
