<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Canonical agent-facing error (CONTRACT §4). Agents branch on `code`
 * (an ErrorCode), never on the unstable human `message`. The retry timing
 * field inside `details` is ALWAYS `retry_after_ms`.
 */
final class AgentError
{
    /**
     * @param ErrorCode            $code      canonical SCREAMING_SNAKE code
     * @param string               $message   human, unstable
     * @param bool                 $retryable corrected/re-planned request may succeed
     * @param string               $type      RFC 7807/9457 problem-type URI
     * @param array<string, mixed>|null $details structured context (field_errors[], retry_after_ms, …)
     */
    public function __construct(
        public readonly ErrorCode $code,
        public readonly string $message,
        public readonly bool $retryable,
        public readonly string $type,
        public readonly ?array $details = null,
    ) {
    }

    /**
     * Construct from a code, inheriting retryable + type-uri from the registry.
     *
     * @param array<string, mixed>|null $details
     */
    public static function fromCode(ErrorCode $code, string $message, ?array $details = null): self
    {
        return new self(
            code: $code,
            message: $message,
            retryable: $code->retryable(),
            type: $code->typeUri(),
            details: $details,
        );
    }

    public function httpStatus(): int
    {
        return $this->code->httpStatus();
    }

    /**
     * @return array{code: string, message: string, retryable: bool, type: string, details?: array<string, mixed>|null}
     */
    public function toArray(): array
    {
        $out = [
            'code' => $this->code->value,
            'message' => $this->message,
            'retryable' => $this->retryable,
            'type' => $this->type,
        ];
        if ($this->details !== null) {
            $out['details'] = $this->details;
        }

        return $out;
    }
}
