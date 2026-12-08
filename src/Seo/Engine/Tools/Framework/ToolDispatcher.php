<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\ToolInterface;

/**
 * The single registration + dispatch point for tools (CONTRACT §5 "one
 * definition → 4 transports": MCP / WP Ability / REST / CLI).
 *
 * A tool is registered once here, keyed by its ability id. The dispatcher:
 *   - exposes the registry to each transport (Abilities, REST, CLI),
 *   - resolves a transport request (ability id / wire name / dot label) to a
 *     tool,
 *   - runs the tool's handle() with the resolved ActorContext, returning a
 *     ResultEnvelope (never throws — unknown tool → NOT_FOUND envelope).
 *
 * registerWithAbilities() calls wp_register_ability() per tool when WordPress is
 * present; the permission_callback and execute_callback both route back through
 * this dispatcher so all four transports share one path (same gate, same
 * envelope).
 */
final class ToolDispatcher
{
    /** @var array<string, ToolInterface> abilityId => tool */
    private array $byAbilityId = [];

    /** @var array<string, string> wireName => abilityId */
    private array $wireIndex = [];

    /** @var array<string, string> dot label => abilityId */
    private array $labelIndex = [];

    /** Guards against re-running the (request-persistent) Abilities registration. */
    private bool $categoryRegistered = false;
    private bool $abilitiesRegistered = false;

    /**
     * $drift is the adapter-drift tripwire (USABILITY-FINDINGS #13). The
     * dispatcher is the ONE choke point every transport funnels through
     * (Abilities/MCP, REST, CLI all call dispatch()), so drift warnings are
     * injected here rather than per-tool — AbstractTool-based write/control
     * tools build their envelopes without the EnvelopeFactory, which is why
     * the factory is not a sufficient injection point.
     */
    public function __construct(
        private readonly EnvelopeFactory $envelopes,
        private readonly Clock $clock,
        private readonly ?AdapterDriftReporterInterface $drift = null,
    ) {
    }

    public function register(ToolInterface $tool): void
    {
        $abilityId = $tool->abilityId();
        $this->byAbilityId[$abilityId] = $tool;
        $this->wireIndex[$this->wireName($abilityId)] = $abilityId;
        $this->labelIndex[$tool->name()] = $abilityId;
    }

    /**
     * @param iterable<ToolInterface> $tools
     */
    public function registerAll(iterable $tools): void
    {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    /**
     * Resolve a tool by ability id, MCP wire name, or dot-form label.
     */
    public function find(string $reference): ?ToolInterface
    {
        if (isset($this->byAbilityId[$reference])) {
            return $this->byAbilityId[$reference];
        }
        if (isset($this->wireIndex[$reference])) {
            return $this->byAbilityId[$this->wireIndex[$reference]];
        }
        if (isset($this->labelIndex[$reference])) {
            return $this->byAbilityId[$this->labelIndex[$reference]];
        }

        return null;
    }

    /** @return list<ToolInterface> */
    public function all(): array
    {
        return array_values($this->byAbilityId);
    }

    public function has(string $reference): bool
    {
        return $this->find($reference) !== null;
    }

    /**
     * Dispatch a request to the named tool. Returns a ResultEnvelope for ALL
     * outcomes (unknown tool → NOT_FOUND), so every transport gets a uniform
     * shape.
     *
     * @param array<string, mixed> $input
     */
    public function dispatch(string $reference, array $input, ActorContext $ctx): ResultEnvelope
    {
        $tool = $this->find($reference);
        if ($tool === null) {
            return $this->withDriftWarnings($this->envelopes->failure(
                AgentError::fromCode(
                    ErrorCode::NOT_FOUND,
                    'Unknown tool "' . $reference . '".',
                    ['reference' => $reference],
                ),
                0,
            ));
        }

        // Bind the resolved tool id onto the actor's provenance context.
        $bound = new ActorContext(
            actorKind: $ctx->actorKind,
            actorId: $ctx->actorId,
            capabilities: $ctx->capabilities,
            tool: $ctx->tool ?? $tool->abilityId(),
            runId: $ctx->runId,
            attributes: $ctx->attributes,
        );

        return $this->withDriftWarnings($tool->handle($input, $bound));
    }

    /**
     * Append the pending adapter-drift warning (if any) to an envelope. The
     * envelope is immutable, so a new one is assembled from its public parts;
     * data/error/meta/run_id are carried through untouched.
     */
    private function withDriftWarnings(ResultEnvelope $envelope): ResultEnvelope
    {
        $extra = $this->drift?->driftWarnings() ?? [];
        if ($extra === []) {
            return $envelope;
        }

        $warnings = [...$envelope->warnings, ...$extra];

        return $envelope->ok
            ? ResultEnvelope::success($envelope->data, $envelope->meta, $envelope->runId, $warnings)
            : ResultEnvelope::failure(
                $envelope->error ?? AgentError::fromCode(ErrorCode::INTERNAL_ERROR, 'Unknown failure.'),
                $envelope->meta,
                $envelope->runId,
                $warnings,
            );
    }

    /**
     * Register the 'agentseo' ability category. MUST run on the
     * wp_abilities_api_categories_init action — categories have their own hook,
     * separate from and earlier than ability registration (WP 6.9).
     */
    public function registerCategory(): void
    {
        if (function_exists('wp_register_ability_category')) {
            // Idempotent: a duplicate category registration is a _doing_it_wrong.
            // Track our own state rather than querying the registry (its lookups
            // emit a not-found _doing_it_wrong notice on a miss).
            if ($this->categoryRegistered) {
                return;
            }
            $this->categoryRegistered = true;
            \wp_register_ability_category('agentseo', [
                'label' => 'WPOS SEO',
                'description' => 'WPOS SEO agent-native SEO tools (read, plan, apply, verify, rollback).',
            ]);
        }
    }

    /**
     * Register every tool with the WordPress Abilities API (CONTRACT §5). No-op
     * when wp_register_ability() is unavailable (e.g. CLI/REST-only or unit
     * tests) — the dispatcher remains usable for the other transports.
     *
     * @return list<string> the ability ids that were registered
     */
    public function registerWithAbilities(): array
    {
        $registered = [];
        // wp_register_ability ships with WP 6.9+ (the only environment WPOS SEO
        // boots in); the no-WP fallback is unreachable in a real-WP test.
        // @codeCoverageIgnoreStart
        if (!function_exists('wp_register_ability')) {
            return $registered;
        }
        // @codeCoverageIgnoreEnd

        // Idempotent: registrations persist for the whole request and a duplicate
        // wp_register_ability is a _doing_it_wrong. Re-running this hook (e.g.
        // wp_abilities_api_init firing more than once) must therefore be a no-op.
        // We track our own flag instead of querying the registry, whose lookups
        // emit a not-found notice on a miss.
        if ($this->abilitiesRegistered) {
            return array_keys($this->byAbilityId);
        }
        $this->abilitiesRegistered = true;

        foreach ($this->byAbilityId as $abilityId => $tool) {
            $annotations = $tool->annotations();
            \wp_register_ability($abilityId, [
                'label' => $tool->name(),
                'description' => $this->describe($tool),
                'category' => 'agentseo',
                'input_schema' => $tool->inputSchema(),
                'output_schema' => $tool->outputSchema(),
                'meta' => [
                    'mcp' => ['public' => true],
                    'readonly' => $annotations['readOnlyHint'],
                    'idempotent' => $annotations['idempotentHint'],
                    'destructive' => $annotations['destructiveHint'],
                    'annotations' => $annotations,
                    'capabilities' => [$tool->capability()->value],
                ],
                'permission_callback' => fn (array $request = []): bool => $this->abilityPermission($abilityId, $request),
                'execute_callback' => fn (array $request = []): array => $this->abilityExecute($abilityId, $request),
            ]);
            $registered[] = $abilityId;
        }

        return $registered;
    }

    /**
     * Ability permission callback: checks the tool's capability via the gate
     * using the current WP actor context.
     *
     * @param array<string, mixed> $request
     */
    public function abilityPermission(string $abilityId, array $request): bool
    {
        $tool = $this->find($abilityId);
        if ($tool === null) {
            return false;
        }
        $ctx = WpActorContext::current($abilityId);

        // Read tools require wpos_seo_read; the gate enforces it (deny-by-default).
        return (new Gate())->check($tool->capability()->value, $ctx);
    }

    /**
     * Ability execute callback: dispatches and returns the envelope as an array.
     *
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    public function abilityExecute(string $abilityId, array $request): array
    {
        $ctx = WpActorContext::current($abilityId);

        return $this->dispatch($abilityId, $request, $ctx)->toArray();
    }

    private function describe(ToolInterface $tool): string
    {
        // The full Use-when/Do-NOT-use-when prose lives in the tool docblocks;
        // a stable short description is derived from the label for the catalog.
        return $tool->name();
    }

    private function wireName(string $abilityId): string
    {
        return str_replace('/', '-', $abilityId);
    }
}
