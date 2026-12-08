<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Minimal injectable clock so plan expiry and fact timestamps are deterministic
 * under test. The engine never calls `new DateTimeImmutable('now')` directly —
 * it asks the Clock — which lets the unit suite freeze/advance time to exercise
 * PLAN_EXPIRED without sleeping.
 */
interface Clock
{
    /** Current instant in UTC. */
    public function now(): DateTimeImmutable;
}

/**
 * Wall-clock implementation used in production (always UTC).
 */
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

/**
 * A clock whose "now" can be set/advanced explicitly — used to exercise plan
 * expiry deterministically without sleeping. Production never uses this.
 */
final class MutableClock implements Clock
{
    public function __construct(private DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
