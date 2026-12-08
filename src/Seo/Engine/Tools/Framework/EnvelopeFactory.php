<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\RunId;

/**
 * Assembles ResultEnvelopes with the required `meta` block (CONTRACT §4).
 *
 * Every tool response carries:
 *   duration_ms, agentseo_version, adapter, ax_conformance, [mode], [rate_limit]
 *
 * The factory is configured once (version + detected adapter + conformance
 * level) and stamps each envelope. `rate_limit` is only added to `meta` when the
 * snapshot reports `< 20%` remaining (per §4), but the X-RateLimit-* headers are
 * always emitted by the transport.
 */
final class EnvelopeFactory
{
    public function __construct(
        private readonly string $wposSeoVersion = '0.2.0',
        private readonly string $adapter = ResultEnvelope::ADAPTER_NONE,
        private readonly string $axConformance = ResultEnvelope::L2,
    ) {
    }

    /**
     * Build the meta array for a response.
     *
     * @return array<string, mixed>
     */
    public function meta(
        int $durationMs,
        ?string $mode = null,
        ?RateLimitSnapshot $rateLimit = null,
    ): array {
        $meta = [
            'duration_ms' => max(0, $durationMs),
            'agentseo_version' => $this->wposSeoVersion,
            'adapter' => $this->adapter,
            'ax_conformance' => $this->axConformance,
        ];
        if ($mode !== null) {
            $meta['mode'] = $mode;
        }
        // §4: rate_limit MUST appear when remaining < 20%.
        if ($rateLimit !== null && $rateLimit->isLow()) {
            $meta['rate_limit'] = $rateLimit->toMeta();
        }

        return $meta;
    }

    /**
     * @param mixed                  $data
     * @param list<string>           $warnings
     */
    public function success(
        mixed $data,
        int $durationMs,
        ?RunId $runId = null,
        array $warnings = [],
        ?string $mode = null,
        ?RateLimitSnapshot $rateLimit = null,
    ): ResultEnvelope {
        return ResultEnvelope::success(
            $data,
            $this->meta($durationMs, $mode, $rateLimit),
            $runId,
            $warnings,
        );
    }

    /**
     * @param list<string> $warnings
     */
    public function failure(
        AgentError $error,
        int $durationMs,
        ?RunId $runId = null,
        array $warnings = [],
        ?string $mode = null,
        ?RateLimitSnapshot $rateLimit = null,
    ): ResultEnvelope {
        return ResultEnvelope::failure(
            $error,
            $this->meta($durationMs, $mode, $rateLimit),
            $runId,
            $warnings,
        );
    }
}
