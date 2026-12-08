<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\Capability;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\ToolInterface;
use InvalidArgumentException;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Shared spine for the 12 read tools (CONTRACT §5; BUILD M3).
 *
 * Each read tool is `readonly:true`, `idempotent:true`, gates on `wpos_seo_read`,
 * and returns a ResultEnvelope (never throws across the boundary). This base:
 *   1. starts the duration timer,
 *   2. consumes a rate-limit token (RATE_LIMITED when exhausted),
 *   3. enforces the capability via the Gate (CAPABILITY_DENIED otherwise),
 *   4. delegates to the subclass {@see fetch()},
 *   5. translates any thrown exception into a canonical AgentError envelope.
 *
 * Subclasses provide name()/abilityId() and implement fetch(); they receive an
 * already-authorized ActorContext and return the `data` payload (or throw a
 * {@see ToolException} to surface a specific canonical error).
 */
abstract class AbstractReadTool implements ToolInterface
{
    /** @var list<string> warnings the subclass accumulated during fetch(). */
    protected array $collectedWarnings = [];

    public function __construct(
        protected readonly Gate $gate,
        protected readonly EnvelopeFactory $envelopes,
        protected readonly RateLimiter $rateLimiter,
        protected readonly Clock $clock,
    ) {
    }

    public function capability(): Capability
    {
        return Capability::Read;
    }

    public function annotations(): array
    {
        return [
            'readOnlyHint' => true,
            'idempotentHint' => true,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ];
    }

    public function outputSchema(): array
    {
        // Every tool returns a ResultEnvelope. Reference the canonical shape.
        return [
            'type' => 'object',
            'required' => ['ok', 'meta'],
            'properties' => [
                'ok' => ['type' => 'boolean'],
                'run_id' => ['type' => ['string', 'null']],
                'data' => ['type' => ['object', 'array', 'null']],
                'error' => ['type' => ['object', 'null']],
                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                'meta' => ['type' => 'object'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    final public function handle(array $input, ActorContext $ctx): ResultEnvelope
    {
        $start = $this->clock->nowMs();
        // Reset per-invocation accumulators (tool instances are reused).
        $this->collectedWarnings = [];
        $actorKey = $this->actorKey($ctx);

        $snapshot = $this->rateLimiter->consume($actorKey);
        if ($snapshot->isExceeded()) {
            return $this->envelopes->failure(
                AgentError::fromCode(
                    ErrorCode::RATE_LIMITED,
                    'Rate limit exceeded; retry after the window resets.',
                    ['retry_after_ms' => $snapshot->retryAfterMs($this->clock->nowEpoch())],
                ),
                $this->elapsed($start),
                rateLimit: $snapshot,
            );
        }

        if (!$this->gate->check($this->capability()->value, $ctx)) {
            return $this->envelopes->failure(
                AgentError::fromCode(
                    ErrorCode::CAPABILITY_DENIED,
                    'Missing required capability.',
                    ['required_capability' => $this->capability()->value],
                ),
                $this->elapsed($start),
                rateLimit: $snapshot,
            );
        }

        try {
            $result = $this->fetch($input, $ctx);
        } catch (ToolException $e) {
            return $this->envelopes->failure($e->toAgentError(), $this->elapsed($start), rateLimit: $snapshot);
        } catch (Throwable $e) {
            return $this->envelopes->failure(
                AgentError::fromCode(
                    ErrorCode::INTERNAL_ERROR,
                    'Unexpected tool failure.',
                    ['trace_id' => $this->traceId(), 'detail' => $e->getMessage()],
                ),
                $this->elapsed($start),
                rateLimit: $snapshot,
            );
        }

        return $this->envelopes->success(
            $result,
            $this->elapsed($start),
            warnings: $this->collectedWarnings,
            rateLimit: $snapshot,
        );
    }

    /**
     * Produce the `data` payload. The ActorContext is already authorized for
     * wpos_seo_read. Throw a ToolException to surface a specific canonical error.
     *
     * @param array<string, mixed> $input
     *
     * @return mixed serializable data payload
     */
    abstract protected function fetch(array $input, ActorContext $ctx): mixed;

    /**
     * Resolve and validate a required `subject_urn` input.
     *
     * @param array<string, mixed> $input
     *
     * @throws ToolException SUBJECT_UNRESOLVABLE / VALIDATION_ERROR
     */
    protected function requireSubject(array $input, string $key = 'subject_urn'): SubjectUrn
    {
        $raw = $input[$key] ?? null;
        if (!is_string($raw) || $raw === '') {
            throw new ToolException(
                ErrorCode::VALIDATION_ERROR,
                'Missing required "' . $key . '".',
                ['field_errors' => [$key => 'required']],
            );
        }

        try {
            return SubjectUrn::parse($raw);
        } catch (InvalidArgumentException $e) {
            throw new ToolException(
                ErrorCode::SUBJECT_UNRESOLVABLE,
                'Unresolvable subject_urn: ' . $e->getMessage(),
                ['subject_urn' => $raw],
            );
        }
    }

    protected function addWarning(string $warning): void
    {
        $this->collectedWarnings[] = $warning;
    }

    private function elapsed(int $start): int
    {
        return max(0, $this->clock->nowMs() - $start);
    }

    private function actorKey(ActorContext $ctx): string
    {
        return $ctx->actorKind . ':' . $ctx->actorId;
    }

    private function traceId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
