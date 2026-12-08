<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

/**
 * An immutable view of an actor's rate-limit window (CONTRACT §4).
 *
 * Drives both the required X-RateLimit-* headers (all responses) and the
 * `meta.rate_limit` block, which MUST appear when `remaining < 20%` of `limit`.
 */
final class RateLimitSnapshot
{
    public function __construct(
        public readonly int $limit,
        public readonly int $remaining,
        public readonly int $resetAtEpoch,
        public readonly bool $exceeded = false,
    ) {
    }

    /** ISO-8601 reset instant for `meta.rate_limit.reset_at` and the reset header. */
    public function resetAtIso(): string
    {
        return (new \DateTimeImmutable('@' . $this->resetAtEpoch))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    /** Whether the contract requires surfacing rate_limit in meta (< 20% remaining). */
    public function isLow(): bool
    {
        if ($this->limit <= 0) {
            return false;
        }

        return $this->remaining < ($this->limit * 0.2);
    }

    /**
     * Whether the request that produced this snapshot overflowed the window
     * (i.e. the actor had already used its full allowance). Note remaining can
     * legitimately be 0 on the LAST permitted request without being exceeded.
     */
    public function isExceeded(): bool
    {
        return $this->exceeded;
    }

    /**
     * Milliseconds until the window resets (for RATE_LIMITED retry_after_ms).
     */
    public function retryAfterMs(int $nowEpoch): int
    {
        return max(0, ($this->resetAtEpoch - $nowEpoch) * 1000);
    }

    /**
     * @return array{remaining: int, reset_at: string}
     */
    public function toMeta(): array
    {
        return [
            'remaining' => $this->remaining,
            'reset_at' => $this->resetAtIso(),
        ];
    }

    /**
     * The required X-RateLimit-* headers (CONTRACT §4).
     *
     * @return array<string, string>
     */
    public function toHeaders(): array
    {
        return [
            'X-RateLimit-Limit' => (string) $this->limit,
            'X-RateLimit-Remaining' => (string) $this->remaining,
            'X-RateLimit-Reset' => (string) $this->resetAtEpoch,
        ];
    }
}
