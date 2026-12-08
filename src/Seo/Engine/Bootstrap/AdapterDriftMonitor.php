<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Schema;
use WposSeo\Tools\Framework\AdapterDriftReporterInterface;

/**
 * The adapter-drift TRIPWIRE (USABILITY-FINDINGS #13). Persists the last-seen
 * adapter id in the `wpos_seo_active_adapter` option; when {@see AdapterDetector}
 * resolves a DIFFERENT id (e.g. the site ran standalone, then Yoast/Rank Math/
 * AIOSEO was activated), it records `wpos_seo_adapter_drift` =
 * {from, to, detected_at}.
 *
 * Why this matters: SEO facts written while one adapter was active are NOT
 * mirrored into an adapter activated later. In shadow mode rendering defers to
 * the (empty) incumbent, so the live site silently regresses to unoptimized
 * while the journal stays intact. While drift is pending AND the journal is
 * non-empty, {@see driftWarnings()} makes EVERY tool envelope carry a loud
 * warning (injected once, at the ToolDispatcher choke point) pointing at the
 * repair path: `agentseo.adapter.import` with `direction=push`.
 *
 * The flag clears when a whole-site push-sync completes successfully
 * ({@see AdapterMigrationService::sync()} calls {@see clear()}) or when
 * detection returns to the adapter recorded before the drift.
 *
 * All option writes are guarded on the WP functions existing, so the monitor
 * is a safe no-op in the unit (non-WP) runtime.
 */
final class AdapterDriftMonitor implements AdapterDriftReporterInterface
{
    public const ADAPTER_OPTION = 'wpos_seo_active_adapter';
    public const DRIFT_OPTION = 'wpos_seo_adapter_drift';

    /** wpdb is only needed for the journal-non-empty gate; null-safe without it. */
    public function __construct(private readonly ?object $wpdb = null)
    {
    }

    /**
     * Record the adapter id the detector resolved for this request. First
     * sighting seeds the option; a change updates it AND raises the drift flag;
     * a change BACK to the pre-drift adapter clears the flag instead.
     */
    public function observe(string $detectedId): void
    {
        if (!function_exists('get_option') || !function_exists('update_option')) {
            return; // non-WP runtime: nothing to persist against.
        }

        $last = \get_option(self::ADAPTER_OPTION, '');
        $last = is_string($last) ? $last : '';

        if ($last === '') {
            // First sighting: seed the tripwire, no drift.
            \update_option(self::ADAPTER_OPTION, $detectedId, false);

            return;
        }

        if ($last === $detectedId) {
            return; // steady state.
        }

        \update_option(self::ADAPTER_OPTION, $detectedId, false);

        $pending = $this->rawDrift();
        if ($pending !== null && $pending['from'] === $detectedId) {
            // The adapter returned to the one recorded before the drift — the
            // journaled mirror is consistent with it again.
            $this->clear();

            return;
        }

        \update_option(self::DRIFT_OPTION, [
            'from' => $last,
            'to' => $detectedId,
            'detected_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], false);
    }

    public function pendingDrift(): ?array
    {
        $drift = $this->rawDrift();
        if ($drift === null) {
            return null;
        }

        // A drift with an empty journal is harmless: there is nothing the new
        // adapter could be failing to render.
        return $this->hasJournaledSubjects() ? $drift : null;
    }

    public function driftWarnings(): array
    {
        $drift = $this->pendingDrift();
        if ($drift === null) {
            return [];
        }

        return [sprintf(
            'Active SEO adapter changed from %s to %s; journaled SEO is not mirrored into %s '
                . 'and the live site may not render it. Run agentseo.adapter.import with direction=push to sync.',
            $drift['from'],
            $drift['to'],
            $drift['to'],
        )];
    }

    /** Clear the drift flag (successful whole-site push-sync, or drift undone). */
    public function clear(): void
    {
        if (function_exists('delete_option')) {
            \delete_option(self::DRIFT_OPTION);
        }
    }

    /**
     * @return array{from: string, to: string, detected_at: string}|null
     */
    private function rawDrift(): ?array
    {
        if (!function_exists('get_option')) {
            return null; // non-WP runtime.
        }

        $raw = \get_option(self::DRIFT_OPTION, null);
        if (!is_array($raw) || !isset($raw['from'], $raw['to'])) {
            return null;
        }

        return [
            'from' => (string) $raw['from'],
            'to' => (string) $raw['to'],
            'detected_at' => (string) ($raw['detected_at'] ?? ''),
        ];
    }

    private function hasJournaledSubjects(): bool
    {
        if ($this->wpdb === null || !isset($this->wpdb->prefix) || !method_exists($this->wpdb, 'get_var')) {
            return false; // no journal access wired (unit runtime): stay quiet.
        }

        $table = $this->wpdb->prefix . Schema::TABLE_STATE;

        return $this->wpdb->get_var("SELECT subject_urn FROM {$table} LIMIT 1") !== null;
    }
}
