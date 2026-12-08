<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control\Service;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;

/**
 * Backend for agentseo.adapter.import / agentseo.adapter.handoff (CONTRACT §7
 * migration ladder: SHADOW → TAKEOVER → DECOMMISSION). Supplied by the
 * adapter/migration layer (M5/M6).
 *
 * - import() reads the incumbent's per-subject SEO and writes it as WPOS SEO
 *   facts (provenance source = the incumbent id). Requires wpos_seo_migrate.
 * - sync() is the REVERSE direction (adapter.import direction=push): it
 *   mirrors journaled WPOS SEO state INTO the active incumbent's storage —
 *   the repair path when the active adapter changed after facts were written
 *   (adapter drift, USABILITY-FINDINGS #13). No new facts are written; the
 *   journal is already the source of truth.
 * - handoff() advances the migration mode; DECOMMISSION is DESTRUCTIVE
 *   (deactivates the incumbent, reversible until confirmed) and additionally
 *   requires wpos_seo_render_authority.
 */
interface AdapterMigrationServiceInterface
{
    /**
     * Preview the import WITHOUT writing facts (mode=plan).
     *
     * @param array<string, mixed> $options selector/scope/limit etc.
     *
     * @return array<string, mixed>
     */
    public function previewImport(array $options, ActorContext $ctx): array;

    /**
     * Import incumbent SEO as facts (mode=apply).
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function import(array $options, ActorContext $ctx, ?string $eventUlid): array;

    /**
     * Preview the journal→incumbent push-sync WITHOUT writing (mode=plan):
     * counts + per-subject field lists.
     *
     * @param array<string, mixed> $options subject_urn to scope to one subject;
     *                                      empty = every journaled subject
     *
     * @return array<string, mixed>
     */
    public function previewSync(array $options, ActorContext $ctx): array;

    /**
     * Push journaled SEO state into the active incumbent's storage
     * (mode=apply). Honest per-subject results {written, skipped_fields,
     * errors}; a successful whole-site push clears the adapter-drift flag.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function sync(array $options, ActorContext $ctx, ?string $eventUlid): array;

    /**
     * Advance the migration mode (shadow|takeover|decommission).
     *
     * @return array<string, mixed>
     */
    public function handoff(string $targetMode, ActorContext $ctx, ?string $reason): array;
}
