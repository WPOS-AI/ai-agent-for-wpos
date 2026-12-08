<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ChangeSet;

/**
 * Computes and verifies the HMAC that makes a Plan tamper-evident
 * (CONTRACT §3/§6).
 *
 *   plan_id = HMAC-SHA256(secret, changeset_hash ‖ expected_versions ‖ expiry)
 *
 * The same canonical payload is reconstructed at apply time; a mismatch (an
 * unknown or doctored plan_id) is surfaced by the engine as PLAN_TAMPERED.
 * All comparisons go through hash_equals() to stay constant-time.
 */
final class PlanSigner
{
    public function __construct(private readonly string $secret)
    {
    }

    /**
     * Build the canonical signing payload. Stable across PHP runs: the
     * changeset is hashed via its deterministic wire array, expected_versions
     * is sorted by subject_urn before encoding so map ordering cannot change
     * the signature, and the expiry is the ISO string baked into the plan.
     *
     * @param array<string, int> $expectedVersions subject_urn => stream_version
     */
    public function payload(ChangeSet $changeSet, array $expectedVersions, string $expiry): string
    {
        $changesetHash = hash(
            'sha256',
            json_encode($changeSet->toArray(), JSON_UNESCAPED_SLASHES) ?: ''
        );

        ksort($expectedVersions);
        $versionsJson = json_encode($expectedVersions, JSON_UNESCAPED_SLASHES) ?: '{}';

        return $changesetHash . '|' . $versionsJson . '|' . $expiry;
    }

    /**
     * @param array<string, int> $expectedVersions
     */
    public function sign(ChangeSet $changeSet, array $expectedVersions, string $expiry): string
    {
        return hash_hmac('sha256', $this->payload($changeSet, $expectedVersions, $expiry), $this->secret);
    }

    /**
     * Constant-time verification that `$planId` is the HMAC of the supplied
     * payload under this secret.
     *
     * @param array<string, int> $expectedVersions
     */
    public function verify(string $planId, ChangeSet $changeSet, array $expectedVersions, string $expiry): bool
    {
        $expected = $this->sign($changeSet, $expectedVersions, $expiry);

        return hash_equals($expected, $planId);
    }
}
