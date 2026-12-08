<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The authenticated caller's identity + granted capabilities, threaded through
 * every tool (BUILD Appendix ToolInterface::handle; CONTRACT §8).
 *
 * `capabilities` is the WPOS SEO-layer narrowed set (per-actor narrowing via
 * the `wpos_seo_actor_capabilities` filter), NOT the raw WP caps. The Gate
 * checks membership in this set.
 */
final class ActorContext
{
    /**
     * @param string             $actorKind    Provenance::KIND_* (human|agent|system|import)
     * @param string             $actorId      stable actor identifier
     * @param list<Capability>   $capabilities granted capabilities
     * @param string|null        $tool         current MCP tool / ability id
     * @param string|null        $runId        ULID correlation for this request
     * @param array<string,mixed> $attributes   transport-specific extras (ip, auth method, …)
     */
    public function __construct(
        public readonly string $actorKind,
        public readonly string $actorId,
        public readonly array $capabilities = [],
        public readonly ?string $tool = null,
        public readonly ?string $runId = null,
        public readonly array $attributes = [],
    ) {
    }

    public function has(Capability $cap): bool
    {
        foreach ($this->capabilities as $granted) {
            if ($granted === $cap) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a Provenance stamped with this actor's identity for a written fact.
     */
    public function toProvenance(
        ?string $reason = null,
        int $confidence = 100,
        ?string $source = null,
        ?string $planId = null,
    ): Provenance {
        return new Provenance(
            actorKind: $this->actorKind,
            actorId: $this->actorId,
            tool: $this->tool,
            runId: $this->runId,
            planId: $planId,
            reason: $reason,
            confidence: $confidence,
            source: $source,
        );
    }
}
