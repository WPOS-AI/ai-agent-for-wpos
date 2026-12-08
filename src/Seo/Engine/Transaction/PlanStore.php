<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Plan;

/**
 * Holds the frozen Plans minted by plan() so apply() can recover the frozen
 * subject list, change_set, predicted render hashes and expiry for a given
 * plan_id.
 *
 * The plan_id HMAC is what makes a plan tamper-evident; this store is the side
 * channel that carries the frozen payload the HMAC was computed over. A plan_id
 * that is not present here (and therefore cannot be re-verified) is treated as
 * tampered/unknown by the engine.
 *
 * The expected OCC versions are NOT part of the Plan DTO, so the store keeps
 * them alongside the plan for signature re-verification at apply time.
 */
interface PlanStore
{
    /**
     * @param array<string, int> $expectedVersions subject_urn => stream_version baked into the signature
     */
    public function save(Plan $plan, array $expectedVersions): void;

    public function find(string $planId): ?Plan;

    /**
     * The expected OCC versions the plan_id was signed over, or null if unknown.
     *
     * @return array<string, int>|null
     */
    public function expectedVersions(string $planId): ?array;

    /** Drop a plan once it has been applied (single-use) or expired. */
    public function forget(string $planId): void;
}

/**
 * In-process PlanStore. Sufficient for a single request (plan→apply in one PHP
 * process) and for the unit suite. A persistent (transient/options-table)
 * implementation is wired at integration for cross-request plan→apply.
 */
final class InMemoryPlanStore implements PlanStore
{
    /** @var array<string, Plan> plan_id => Plan */
    private array $plans = [];

    /** @var array<string, array<string, int>> plan_id => expected_versions */
    private array $versions = [];

    public function save(Plan $plan, array $expectedVersions): void
    {
        $this->plans[$plan->planId] = $plan;
        $this->versions[$plan->planId] = $expectedVersions;
    }

    public function find(string $planId): ?Plan
    {
        return $this->plans[$planId] ?? null;
    }

    public function expectedVersions(string $planId): ?array
    {
        return $this->versions[$planId] ?? null;
    }

    public function forget(string $planId): void
    {
        unset($this->plans[$planId], $this->versions[$planId]);
    }
}
