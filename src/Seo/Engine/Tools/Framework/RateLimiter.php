<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

/**
 * A simple per-actor fixed-window rate limiter (CONTRACT §4/§6).
 *
 * The contract requires rate-limit headers on every response and the
 * `meta.rate_limit` block to appear when `remaining < 20%`. This implementation
 * tracks counts in-process; a production build backs it with a transient /
 * object cache, but the public surface (consume()/snapshot()) is stable.
 *
 * Defaults follow CONTRACT §6: max_runs_per_hour default 10 for agents — but
 * read tools are cheaper, so the read limit defaults higher and is injectable.
 */
final class RateLimiter
{
    /** @var array<string, array{count: int, window_start: int}> */
    private array $buckets = [];

    /**
     * @param int $limit          requests allowed per window
     * @param int $windowSeconds  window length in seconds
     */
    public function __construct(
        private readonly int $limit = 120,
        private readonly int $windowSeconds = 3600,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Record a request for the actor and return the post-consumption snapshot.
     *
     * @return RateLimitSnapshot
     */
    public function consume(string $actorKey): RateLimitSnapshot
    {
        $now = $this->now();
        $bucket = $this->buckets[$actorKey] ?? null;
        if ($bucket === null || ($now - $bucket['window_start']) >= $this->windowSeconds) {
            $bucket = ['count' => 0, 'window_start' => $now];
        }

        $bucket['count']++;
        $this->buckets[$actorKey] = $bucket;

        // The request overflows when it pushes the count past the limit.
        $exceeded = $bucket['count'] > $this->limit;

        return $this->toSnapshot($bucket, $now, $exceeded);
    }

    /**
     * Inspect the actor's current window without consuming a request.
     */
    public function snapshot(string $actorKey): RateLimitSnapshot
    {
        $now = $this->now();
        $bucket = $this->buckets[$actorKey] ?? ['count' => 0, 'window_start' => $now];
        if (($now - $bucket['window_start']) >= $this->windowSeconds) {
            $bucket = ['count' => 0, 'window_start' => $now];
        }

        // Non-consuming view: exceeded means no allowance remains.
        return $this->toSnapshot($bucket, $now, $bucket['count'] >= $this->limit);
    }

    /**
     * @param array{count: int, window_start: int} $bucket
     */
    private function toSnapshot(array $bucket, int $now, bool $exceeded): RateLimitSnapshot
    {
        $remaining = max(0, $this->limit - $bucket['count']);
        $resetAt = $bucket['window_start'] + $this->windowSeconds;

        return new RateLimitSnapshot(
            limit: $this->limit,
            remaining: $remaining,
            resetAtEpoch: $resetAt,
            exceeded: $exceeded,
        );
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return time();
    }
}
