<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\WposSeoException;
use WposSeo\Contracts\Capability;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\ToolInterface;
use WposSeo\Contracts\ToolSpec;
use Throwable;

/**
 * Shared base for every WPOS SEO write & control tool (M4).
 *
 * It carries the frozen {@see ToolSpec} (the single source of truth for label,
 * ability id, annotations and the FULL capability set the Gate checks) and
 * implements the {@see ToolInterface} boilerplate so concrete tools only supply
 * their input schema and an {@see execute()} body.
 *
 * Contract obligations realised here (CONTRACT §4/§5):
 *  - handle() NEVER throws across the boundary — any Throwable is translated
 *    into a canonical AgentError envelope (INTERNAL_ERROR fallback).
 *  - The capability gate runs before any side effect: ALL capabilities listed
 *    on the ToolSpec must be present (a write tool needs wpos_seo_plan plus its
 *    domain capability), else a CAPABILITY_DENIED envelope is returned.
 *  - Every envelope carries the standard meta block.
 */
abstract class AbstractTool implements ToolInterface
{
    public const VERSION = '0.2.0';

    public function __construct(protected readonly ToolSpec $spec)
    {
    }

    final public function name(): string
    {
        return $this->spec->label;
    }

    final public function abilityId(): string
    {
        return $this->spec->abilityId;
    }

    /**
     * The PRIMARY capability the Gate checks (ToolInterface::capability()).
     * The full set is enforced in {@see handle()} via {@see requiredCapabilities()}.
     */
    public function capability(): Capability
    {
        return $this->spec->capabilities[0];
    }

    /**
     * The FULL capability set the Gate must check before any side effect.
     *
     * @return list<Capability>
     */
    final public function requiredCapabilities(): array
    {
        return $this->spec->capabilities;
    }

    /**
     * @return array{readOnlyHint: bool, idempotentHint: bool, destructiveHint: bool, openWorldHint: bool}
     */
    final public function annotations(): array
    {
        return $this->spec->annotations();
    }

    abstract public function inputSchema(): array;

    /**
     * The ResultEnvelope output schema is identical for every tool (CONTRACT §4).
     */
    public function outputSchema(): array
    {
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
     * Template method: gate → execute → translate failures.
     *
     * @param array<string, mixed> $input
     */
    final public function handle(array $input, ActorContext $ctx): ResultEnvelope
    {
        $started = $this->nowMs();

        $missing = $this->firstMissingCapability($ctx);
        if ($missing !== null) {
            return $this->fail(
                ErrorCode::CAPABILITY_DENIED,
                'Missing capability "' . $missing->value . '".',
                ['required_capability' => $missing->value],
                $started,
            );
        }

        try {
            return $this->execute($input, $ctx, $started);
        } catch (ToolException $e) {
            return $this->fail($e->errorCode, $e->getMessage(), $e->details, $started);
        } catch (WposSeoException $e) {
            // Any kernel exception that escapes a service/engine call.
            return ResultEnvelope::failure($e->toAgentError(), $this->meta($started));
        } catch (Throwable $e) {
            return $this->fail(
                ErrorCode::INTERNAL_ERROR,
                'Unexpected error: ' . $e->getMessage(),
                ['trace_id' => bin2hex(random_bytes(8))],
                $started,
            );
        }
    }

    /**
     * Concrete tool logic. MUST return a ResultEnvelope and MAY throw
     * {@see ToolException} to surface a canonical AgentError.
     *
     * @param array<string, mixed> $input
     */
    abstract protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope;

    /** First required capability the actor lacks, or null when all are held. */
    private function firstMissingCapability(ActorContext $ctx): ?Capability
    {
        foreach ($this->requiredCapabilities() as $cap) {
            if (!$ctx->has($cap)) {
                return $cap;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $details
     */
    protected function fail(
        ErrorCode $code,
        string $message,
        ?array $details,
        float $started,
        ?string $mode = null,
    ): ResultEnvelope {
        return ResultEnvelope::failure(
            AgentError::fromCode($code, $message, $details),
            $this->meta($started, $mode),
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    protected function ok(mixed $data, float $started, ?string $mode = null, ?\WposSeo\Contracts\RunId $runId = null, array $warnings = [], array $meta = []): ResultEnvelope
    {
        return ResultEnvelope::success($data, [...$this->meta($started, $mode), ...$meta], $runId, $warnings);
    }

    /**
     * @return array<string, mixed>
     */
    protected function meta(float $started, ?string $mode = null): array
    {
        $meta = [
            'duration_ms' => max(0, (int) round($this->nowMs() - $started)),
            'agentseo_version' => self::VERSION,
            'adapter' => ResultEnvelope::ADAPTER_NONE,
            'ax_conformance' => ResultEnvelope::L3,
        ];
        if ($mode !== null) {
            $meta['mode'] = $mode;
        }

        return $meta;
    }

    private function nowMs(): float
    {
        return microtime(true) * 1000.0;
    }
}
