<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The frozen registry of all 35 tools (CONTRACT §5): 12 read + 10 write + 13
 * control. Each entry carries the dot-form label, hyphen ability id, group,
 * required capabilities and the readOnly/idempotent/destructive flags.
 *
 * Capability assignments follow CONTRACT §5 verbatim:
 *  - Read (12): cap wpos_seo_read, readonly+idempotent.
 *  - Write (10): default mode:plan; every write tool requires wpos_seo_plan plus
 *    its domain capability. Writes are idempotent (accept event_ulid).
 *  - Control (13): plan→apply→verify→rollback + status/run/approve/adapter.
 *
 * destructiveHint:true ONLY for redirect.delete and adapter.handoff
 * (DECOMMISSION) per §5.
 */
final class ToolRegistry
{
    /**
     * @return list<ToolSpec>
     */
    public static function all(): array
    {
        return [...self::readTools(), ...self::writeTools(), ...self::controlTools()];
    }

    /**
     * The 12 read tools — readonly:true, cap wpos_seo_read.
     *
     * @return list<ToolSpec>
     */
    public static function readTools(): array
    {
        $read = static fn (string $dot, string $verbNoun): ToolSpec => new ToolSpec(
            label: 'agentseo.' . $dot,
            abilityId: 'agentseo-v1/' . $verbNoun,
            group: ToolSpec::GROUP_READ,
            capabilities: [Capability::Read],
            readOnly: true,
            idempotent: true,
            destructive: false,
        );

        return [
            $read('subject.resolve', 'subject-resolve'),
            $read('seo.get', 'seo-get'),
            $read('seo.diff', 'seo-diff'),
            $read('render.preview', 'render-preview'),
            $read('audit.query', 'audit-query'),
            $read('score.evaluate', 'score-evaluate'),
            $read('history.list', 'history-list'),
            $read('links.report', 'links-report'),
            $read('gsc.metrics', 'gsc-metrics'),
            $read('redirect.export', 'redirect-export'),
            $read('link.suggest', 'link-suggest'),
            $read('link.audit', 'link-audit'),
        ];
    }

    /**
     * The 10 write tools — default mode:plan, idempotent (accept event_ulid).
     *
     * @return list<ToolSpec>
     */
    public static function writeTools(): array
    {
        $write = static fn (
            string $dot,
            string $verbNoun,
            array $caps,
            bool $destructive = false,
        ): ToolSpec => new ToolSpec(
            label: 'agentseo.' . $dot,
            abilityId: 'agentseo-v1/' . $verbNoun,
            group: ToolSpec::GROUP_WRITE,
            capabilities: $caps,
            readOnly: false,
            idempotent: true,
            destructive: $destructive,
            defaultMode: ResultEnvelope::MODE_PLAN,
        );

        return [
            $write('seo.update', 'seo-update', [Capability::Plan, Capability::EditSeo]),
            $write('seo.bulk_update', 'seo-bulk-update', [Capability::Plan, Capability::EditSeo, Capability::Bulk]),
            $write('redirect.upsert', 'redirect-upsert', [Capability::Plan, Capability::ManageRedirects]),
            // redirect.delete is the only destructive write tool.
            $write('redirect.delete', 'redirect-delete', [Capability::Plan, Capability::ManageRedirects], destructive: true),
            $write('redirect.import', 'redirect-import', [Capability::Plan, Capability::ManageRedirects]),
            $write('link.apply', 'link-apply', [Capability::Plan, Capability::ManageLinks]),
            $write('schema.upsert', 'schema-upsert', [Capability::Plan, Capability::SchemaWrite]),
            $write('content.optimize', 'content-optimize', [Capability::Plan, Capability::EditSeo]),
            $write('gsc.ingest', 'gsc-ingest', [Capability::Plan, Capability::EditSeo]),
            $write('indexnow.ping', 'indexnow-ping', [Capability::Plan, Capability::EditSeo]),
        ];
    }

    /**
     * The 13 control tools.
     *
     * @return list<ToolSpec>
     */
    public static function controlTools(): array
    {
        $ctrl = static fn (
            string $dot,
            string $verbNoun,
            array $caps,
            bool $readOnly,
            bool $idempotent,
            bool $destructive = false,
        ): ToolSpec => new ToolSpec(
            label: 'agentseo.' . $dot,
            abilityId: 'agentseo-v1/' . $verbNoun,
            group: ToolSpec::GROUP_CONTROL,
            capabilities: $caps,
            readOnly: $readOnly,
            idempotent: $idempotent,
            destructive: $destructive,
        );

        return [
            // plan computes a signed plan with no DB writes → effectively read-only + idempotent.
            $ctrl('plan', 'plan', [Capability::Plan], readOnly: true, idempotent: true),
            // apply mutates; idempotent via plan_id + event_ulid.
            $ctrl('apply', 'apply', [Capability::Plan], readOnly: false, idempotent: true),
            $ctrl('verify', 'verify', [Capability::Read], readOnly: true, idempotent: true),
            $ctrl('rollback', 'rollback', [Capability::Rollback], readOnly: false, idempotent: true),
            $ctrl('status', 'status', [Capability::Read], readOnly: true, idempotent: true),
            $ctrl('run.batch', 'run-batch', [Capability::Plan], readOnly: false, idempotent: true),
            $ctrl('run.cancel', 'run-cancel', [Capability::Plan], readOnly: false, idempotent: true),
            $ctrl('approve', 'approve', [Capability::Approve], readOnly: false, idempotent: true),
            $ctrl('reject', 'reject', [Capability::Approve], readOnly: false, idempotent: true),
            $ctrl('adapter.detect', 'adapter-detect', [Capability::Read], readOnly: true, idempotent: true),
            $ctrl('adapter.import', 'adapter-import', [Capability::Migrate], readOnly: false, idempotent: true),
            // adapter.handoff(DECOMMISSION) is destructive; requires migrate + render authority.
            $ctrl('adapter.handoff', 'adapter-handoff', [Capability::Migrate, Capability::RenderAuthority], readOnly: false, idempotent: false, destructive: true),
            $ctrl('audit.export', 'audit-export', [Capability::Read], readOnly: true, idempotent: true),
        ];
    }

    /**
     * @return array<string, ToolSpec> keyed by dot-form label
     */
    public static function byLabel(): array
    {
        $out = [];
        foreach (self::all() as $spec) {
            $out[$spec->label] = $spec;
        }

        return $out;
    }

    /**
     * @return array<string, ToolSpec> keyed by ability id
     */
    public static function byAbilityId(): array
    {
        $out = [];
        foreach (self::all() as $spec) {
            $out[$spec->abilityId] = $spec;
        }

        return $out;
    }

    /**
     * @return array<string, ToolSpec> keyed by MCP wire name
     */
    public static function byWireName(): array
    {
        $out = [];
        foreach (self::all() as $spec) {
            $out[$spec->wireName()] = $spec;
        }

        return $out;
    }

    public static function count(): int
    {
        return count(self::all());
    }
}
