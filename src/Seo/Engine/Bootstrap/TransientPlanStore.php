<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Plan;
use WposSeo\Transaction\InMemoryPlanStore;
use WposSeo\Transaction\PlanStore;

/**
 * Persistent {@see PlanStore} backed by WordPress transients, so a plan minted
 * by plan() survives across the request boundary and can be recovered by a
 * later apply() (seam 3c). Keyed by plan_id; the transient TTL mirrors the
 * plan's own expiry window.
 *
 * The frozen Plan DTO does NOT carry the per-subject expected OCC versions the
 * plan_id HMAC was signed over, so they are persisted alongside the plan here
 * (the PlanStore contract's expectedVersions() side channel).
 *
 * The Plan is a plain immutable value object, so it round-trips losslessly via
 * PHP serialize()/unserialize() — avoiding a brittle array reconstruction. The
 * envelope {plan, expected_versions} is serialized as a whole.
 *
 * When the WP transient API is unavailable (CLI / unit tests) this delegates to
 * an in-process {@see InMemoryPlanStore}, so plan→apply still works within a
 * single process.
 *
 * KNOWN LIMITATION (v0.3 backlog): cross-request HMAC re-verification is
 * best-effort. Because Plan::expectedVersions is not part of the DTO and the
 * transient can be evicted under memory pressure, an apply() for a plan whose
 * transient has vanished is treated as PLAN_TAMPERED/unknown by the engine.
 */
final class TransientPlanStore implements PlanStore
{
    private const PREFIX = 'wpos_seo_plan_';

    private readonly InMemoryPlanStore $fallback;

    public function __construct()
    {
        $this->fallback = new InMemoryPlanStore();
    }

    public function save(Plan $plan, array $expectedVersions): void
    {
        if (!$this->wpAvailable()) {
            // @codeCoverageIgnoreStart
            // non-WP fallback (transient API always present under WordPress)
            $this->fallback->save($plan, $expectedVersions);

            return;
            // @codeCoverageIgnoreEnd
        }
        $ttl = max(60, $this->ttlFor($plan));
        $blob = serialize(['plan' => $plan, 'expected_versions' => $expectedVersions]);
        \set_transient(self::PREFIX . $plan->planId, $blob, $ttl);
    }

    public function find(string $planId): ?Plan
    {
        if (!$this->wpAvailable()) {
            // non-WP fallback (transient API always present under WordPress)
            return $this->fallback->find($planId); // @codeCoverageIgnore
        }
        $envelope = $this->read($planId);
        $plan = $envelope['plan'] ?? null;

        return $plan instanceof Plan ? $plan : null;
    }

    public function expectedVersions(string $planId): ?array
    {
        if (!$this->wpAvailable()) {
            // non-WP fallback (transient API always present under WordPress)
            return $this->fallback->expectedVersions($planId); // @codeCoverageIgnore
        }
        $envelope = $this->read($planId);
        $versions = $envelope['expected_versions'] ?? null;

        /** @var array<string, int>|null $versions */
        return is_array($versions) ? $versions : null;
    }

    public function forget(string $planId): void
    {
        if (!$this->wpAvailable()) {
            // @codeCoverageIgnoreStart
            // non-WP fallback (transient API always present under WordPress)
            $this->fallback->forget($planId);

            return;
            // @codeCoverageIgnoreEnd
        }
        \delete_transient(self::PREFIX . $planId);
    }

    /**
     * @return array{plan?: Plan, expected_versions?: array<string, int>}
     */
    private function read(string $planId): array
    {
        $raw = \get_transient(self::PREFIX . $planId);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = unserialize($raw, ['allowed_classes' => $this->allowedClasses()]);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Whitelist of classes permitted during unserialize() of a stored plan
     * envelope (the Plan graph: Plan + its value-object members).
     *
     * @return list<class-string>
     */
    private function allowedClasses(): array
    {
        return [
            Plan::class,
            \WposSeo\Contracts\ChangeSet::class,
            \WposSeo\Contracts\ChangeSetItem::class,
            \WposSeo\Contracts\FieldIntent::class,
            \WposSeo\Contracts\FieldId::class,
            \WposSeo\Contracts\Diff::class,
            \WposSeo\Contracts\SubjectUrn::class,
            \WposSeo\Contracts\Provenance::class,
            \WposSeo\Contracts\RobotsDirective::class,
        ];
    }

    private function ttlFor(Plan $plan): int
    {
        $expires = strtotime($plan->expiresAt);
        if ($expires === false) {
            return 900;
        }

        return $expires - time();
    }

    private function wpAvailable(): bool
    {
        return function_exists('set_transient')
            && function_exists('get_transient')
            && function_exists('delete_transient');
    }
}
