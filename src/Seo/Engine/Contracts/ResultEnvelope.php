<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The universal response wrapper (CONTRACT §4). Every tool returns one.
 * Callers inspect `ok` first: on success read `data`; on failure read `error`.
 * `warnings` is never silently ignored.
 *
 * @template T
 */
final class ResultEnvelope
{
    public const ADAPTER_YOAST = 'yoast';
    public const ADAPTER_RANKMATH = 'rankmath';
    public const ADAPTER_AIOSEO = 'aioseo';
    public const ADAPTER_NONE = 'none';

    public const MODE_PLAN = 'plan';
    public const MODE_APPLY = 'apply';
    public const MODE_APPLY_AND_VERIFY = 'apply_and_verify';

    public const L1 = 'L1';
    public const L2 = 'L2';
    public const L3 = 'L3';
    public const L4 = 'L4';

    /**
     * @param bool                 $ok
     * @param array<string, mixed> $meta     duration_ms, agentseo_version, adapter, mode?, ax_conformance, rate_limit?
     * @param T|null               $data     present iff ok
     * @param AgentError|null      $error    present iff !ok
     * @param RunId|null           $runId    present for mutations
     * @param list<string>         $warnings
     */
    private function __construct(
        public readonly bool $ok,
        public readonly array $meta,
        public readonly mixed $data = null,
        public readonly ?AgentError $error = null,
        public readonly ?RunId $runId = null,
        public readonly array $warnings = [],
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param list<string>         $warnings
     */
    public static function success(mixed $data, array $meta, ?RunId $runId = null, array $warnings = []): self
    {
        return new self(ok: true, meta: $meta, data: $data, runId: $runId, warnings: $warnings);
    }

    /**
     * @param array<string, mixed> $meta
     * @param list<string>         $warnings
     */
    public static function failure(AgentError $error, array $meta, ?RunId $runId = null, array $warnings = []): self
    {
        return new self(ok: false, meta: $meta, error: $error, runId: $runId, warnings: $warnings);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'ok' => $this->ok,
            'run_id' => $this->runId?->toString(),
            'meta' => $this->meta,
        ];
        if ($this->ok) {
            $out['data'] = $this->data;
        } else {
            $out['error'] = $this->error?->toArray();
        }
        if ($this->warnings !== []) {
            $out['warnings'] = $this->warnings;
        }

        return $out;
    }
}
