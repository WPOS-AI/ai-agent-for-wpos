<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The result of SeoProviderAdapter::write() (CONTRACT §7).
 *
 *   WriteResult { ok, written_fields, lossy, error? }
 *
 * `lossy` lists fields that were written but down-encoded with loss (the caller
 * surfaces these as envelope warnings). On `ok=false`, `error` carries the
 * canonical AgentError (typically ADAPTER_WRITE_FAILED — facts are durable,
 * the mirror failed, resend the same event_ulid).
 */
final class WriteResult
{
    /**
     * @param bool            $ok
     * @param list<FieldId>   $writtenFields
     * @param list<FieldId>   $lossy
     * @param AgentError|null $error
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $writtenFields = [],
        public readonly array $lossy = [],
        public readonly ?AgentError $error = null,
    ) {
    }

    /**
     * @param list<FieldId> $writtenFields
     * @param list<FieldId> $lossy
     */
    public static function success(array $writtenFields, array $lossy = []): self
    {
        return new self(ok: true, writtenFields: $writtenFields, lossy: $lossy);
    }

    /**
     * @param list<FieldId> $writtenFields
     */
    public static function failure(AgentError $error, array $writtenFields = []): self
    {
        return new self(ok: false, writtenFields: $writtenFields, error: $error);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'written_fields' => array_map(static fn (FieldId $f): string => $f->value, $this->writtenFields),
            'lossy' => array_map(static fn (FieldId $f): string => $f->value, $this->lossy),
            'error' => $this->error?->toArray(),
        ];
    }
}
