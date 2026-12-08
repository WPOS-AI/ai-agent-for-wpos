<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * A single WPOS SEO tool — one definition served across four transports (MCP /
 * WP Ability / REST / CLI) (CONTRACT §5; BUILD Appendix).
 *
 * name() is the dot-form catalog label (e.g. "agentseo.seo.update"); it is a
 * LABEL only. abilityId() is the registered hyphen id (e.g.
 * "agentseo-v1/seo-update") matching ^[a-zA-Z0-9_/-]+$. The MCP wire name is
 * auto-derived: str_replace('/', '-', abilityId()).
 *
 * annotations() returns the MCP hints
 * {readOnlyHint, idempotentHint, destructiveHint, openWorldHint}.
 */
interface ToolInterface
{
    /** Dot-form catalog label, e.g. "agentseo.seo.update". */
    public function name(): string;

    /** Registered ability id, e.g. "agentseo-v1/seo-update". */
    public function abilityId(): string;

    /** @return array<string, mixed> JSON Schema for the input. */
    public function inputSchema(): array;

    /** @return array<string, mixed> JSON Schema for the output (a ResultEnvelope). */
    public function outputSchema(): array;

    /** The capability the Gate checks before execution. */
    public function capability(): Capability;

    /** @return array{readOnlyHint: bool, idempotentHint: bool, destructiveHint: bool, openWorldHint: bool} */
    public function annotations(): array;

    /**
     * Execute the tool. MUST return a ResultEnvelope (never throw across the
     * boundary — translate failures into an AgentError envelope).
     *
     * @param array<string, mixed> $input
     */
    public function handle(array $input, ActorContext $ctx): ResultEnvelope;
}
