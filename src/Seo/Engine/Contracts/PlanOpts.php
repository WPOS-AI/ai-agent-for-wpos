<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Options governing a plan() call (BUILD Appendix; CONTRACT §6).
 *
 * `expectedVersions` carries per-subject OCC versions (subject_urn => version)
 * supplied by the caller from a prior seo.get; they are baked into the
 * `plan_id` HMAC. `requireApproval` forces the approval gate regardless of
 * computed risk. `maxSubjects` bounds blast radius (default 100, cap 1000 for
 * bulk; the txn engine enforces the hard cap of 10000 per run).
 */
final class PlanOpts
{
    public const DEFAULT_MAX_SUBJECTS = 100;
    public const INTERACTIVE_TTL_SECONDS = 900;   // now + 15 min
    public const BATCH_TTL_SECONDS = 86400;       // now + 24 h

    /**
     * @param ActorContext            $actor
     * @param string                  $mode             plan|apply|apply_and_verify (default plan)
     * @param string|null             $eventUlid        idempotency key forwarded to apply
     * @param array<string, int>      $expectedVersions subject_urn => expected stream_version (OCC)
     * @param bool                    $requireApproval  force approval gate
     * @param int                     $maxSubjects      blast-radius cap for this plan
     * @param int                     $ttlSeconds       plan lifetime; ≤900 interactive / ≤86400 batch
     */
    public function __construct(
        public readonly ActorContext $actor,
        public readonly string $mode = ResultEnvelope::MODE_PLAN,
        public readonly ?string $eventUlid = null,
        public readonly array $expectedVersions = [],
        public readonly bool $requireApproval = false,
        public readonly int $maxSubjects = self::DEFAULT_MAX_SUBJECTS,
        public readonly int $ttlSeconds = self::INTERACTIVE_TTL_SECONDS,
    ) {
    }
}
