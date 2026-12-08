<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * A frozen registry entry describing one of the 35 tools (CONTRACT §5).
 *
 * `label` is the dot-form catalog name (human/spec). `abilityId` is the
 * registered hyphen id (^[a-zA-Z0-9_/-]+$). `wireName` is the MCP wire name,
 * auto-derived as str_replace('/', '-', abilityId).
 *
 * `capabilities` is the FULL set the tool requires (a write tool typically
 * needs wpos_seo_plan plus its domain capability); the Gate checks all of them.
 */
final class ToolSpec
{
    public const GROUP_READ = 'read';
    public const GROUP_WRITE = 'write';
    public const GROUP_CONTROL = 'control';

    /**
     * @param string           $label        dot-form catalog label, e.g. "agentseo.seo.update"
     * @param string           $abilityId    hyphen id, e.g. "agentseo-v1/seo-update"
     * @param string           $group        read|write|control
     * @param list<Capability> $capabilities required capabilities (all checked)
     * @param bool             $readOnly     readOnlyHint
     * @param bool             $idempotent   idempotentHint
     * @param bool             $destructive  destructiveHint (only redirect.delete + adapter.handoff DECOMMISSION)
     * @param string|null      $defaultMode  plan|apply|apply_and_verify for write tools; null for read/control
     */
    public function __construct(
        public readonly string $label,
        public readonly string $abilityId,
        public readonly string $group,
        public readonly array $capabilities,
        public readonly bool $readOnly,
        public readonly bool $idempotent,
        public readonly bool $destructive,
        public readonly ?string $defaultMode = null,
    ) {
    }

    /** MCP wire name: dots are illegal in ability ids; derive from the hyphen id. */
    public function wireName(): string
    {
        return str_replace('/', '-', $this->abilityId);
    }

    /**
     * @return array{readOnlyHint: bool, idempotentHint: bool, destructiveHint: bool, openWorldHint: bool}
     */
    public function annotations(): array
    {
        return [
            'readOnlyHint' => $this->readOnly,
            'idempotentHint' => $this->idempotent,
            'destructiveHint' => $this->destructive,
            'openWorldHint' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'ability_id' => $this->abilityId,
            'wire_name' => $this->wireName(),
            'group' => $this->group,
            'capabilities' => array_map(static fn (Capability $c): string => $c->value, $this->capabilities),
            'readonly' => $this->readOnly,
            'idempotent' => $this->idempotent,
            'destructive' => $this->destructive,
            'default_mode' => $this->defaultMode,
            'annotations' => $this->annotations(),
        ];
    }
}
