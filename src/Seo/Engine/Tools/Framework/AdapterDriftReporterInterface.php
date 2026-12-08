<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

/**
 * Read port for the adapter-drift tripwire (USABILITY-FINDINGS #13): reports
 * whether the active SEO adapter has CHANGED since journaled SEO was last
 * mirrored, so every tool envelope can carry a loud warning instead of the
 * live site silently regressing (journal intact, incumbent storage empty).
 *
 * Follows the M3 read-port pattern (AuditProviderInterface & co.): the
 * interface lives in Tools\Framework so the dispatcher/tools never import a
 * Bootstrap concrete; {@see \WposSeo\Bootstrap\AdapterDriftMonitor} is the
 * WP-option-backed implementation the Container binds.
 */
interface AdapterDriftReporterInterface
{
    /**
     * The pending drift record, or null when there is none. Drift is only
     * "pending" when BOTH hold: the recorded adapter id changed AND there are
     * journaled subjects (wp_wpos_seo_state non-empty) whose SEO the new adapter
     * does not mirror — a drift with an empty journal is harmless.
     *
     * @return array{from: string, to: string, detected_at: string}|null
     */
    public function pendingDrift(): ?array;

    /**
     * Human/agent-readable warning lines for the pending drift (empty when
     * none). Injected into EVERY tool envelope at the dispatcher choke point.
     *
     * @return list<string>
     */
    public function driftWarnings(): array;
}
