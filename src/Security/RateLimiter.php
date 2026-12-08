<?php
/**
 * Rate Limiter for Widget Operations
 *
 * Prevents abuse of widget create/update endpoints using WordPress transients.
 * Tracks requests per IP + user combination.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

/**
 * Rate limiter using WordPress transients
 */
class RateLimiter
{
    /**
     * Rate limit configuration (per IP + user, per window).
     *
     * This is a burst guard against a runaway loop, not a security or cost
     * boundary: the key trusts client-supplied proxy headers, the credential
     * scope and the backend credit meter are the real controls (see
     * security-of-loosening.md section 0 and 4). Agents legitimately build a
     * page of 10-30 widgets in one turn, so the old 10 creates/minute made the
     * 11th create fail while protecting nothing.
     *
     * Raised from 10 create / 50 update. Override per site with the
     * `wpos_rate_limit` filter (return 0 or less to disable):
     *
     *   add_filter('wpos_rate_limit', fn($limit, $action) => 20, 10, 2);
     */
    private const LIMITS = [
        'create' => 60,  // 60 creates per minute
        'update' => 300, // 300 updates per minute
    ];

    /**
     * Time window in seconds
     */
    private const WINDOW = 60;

    /**
     * Check if request should be rate limited
     *
     * @param string $action Action type ('create' or 'update')
     * @return array ['allowed' => bool, 'limit' => int, 'remaining' => int, 'reset' => int]
     */
    public function checkLimit(string $action): array
    {
        $limit = $this->getLimit($action);

        // A non-positive limit disables the guard (site-level override).
        if ($limit <= 0) {
            return [
                'allowed' => true,
                'limit' => 0,
                'remaining' => PHP_INT_MAX,
                'reset' => time() + self::WINDOW,
            ];
        }

        $key = $this->getKey($action);

        // Get current count
        $count = (int) get_transient($key);

        // Check if limit exceeded
        if ($count >= $limit) {
            return [
                'allowed' => false,
                'limit' => $limit,
                'remaining' => 0,
                'reset' => $this->getResetTime($key),
            ];
        }

        // Increment counter
        $newCount = $count + 1;
        set_transient($key, $newCount, self::WINDOW);

        return [
            'allowed' => true,
            'limit' => $limit,
            'remaining' => $limit - $newCount,
            'reset' => time() + self::WINDOW,
        ];
    }

    /**
     * Effective limit for an action, after the site-level filter.
     */
    private function getLimit(string $action): int
    {
        $limit = self::LIMITS[$action] ?? 60;

        if (function_exists('apply_filters')) {
            $limit = (int) apply_filters('wpos_rate_limit', $limit, $action);
        }

        return $limit;
    }

    /**
     * Get rate limit key for current request
     *
     * @param string $action Action type
     * @return string Transient key
     */
    private function getKey(string $action): string
    {
        $ip = $this->getClientIp();
        $userId = get_current_user_id();

        return sprintf(
            'ewb_ratelimit_%s_%s_%d',
            $action,
            md5($ip), // Hash IP for privacy
            $userId
        );
    }

    /**
     * Get client IP address
     *
     * @return string Client IP
     */
    private function getClientIp(): string
    {
        // Check for proxy headers
        $headers = [
            'HTTP_CF_CONNECTING_IP', // Cloudflare
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];

        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];

                // If X-Forwarded-For contains multiple IPs, get the first one
                if (strpos($ip, ',') !== false) {
                    $ips = explode(',', $ip);
                    $ip = trim($ips[0]);
                }

                // Validate IP
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return '0.0.0.0';
    }

    /**
     * Get reset time for a rate limit key
     *
     * @param string $key Transient key
     * @return int Unix timestamp when limit resets
     */
    private function getResetTime(string $key): int
    {
        global $wpdb;

        // Get transient expiration time
        $timeout = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                '_transient_timeout_' . $key
            )
        );

        if ($timeout) {
            return (int) $timeout;
        }

        // Fallback: assume it resets in the full window
        return time() + self::WINDOW;
    }

    /**
     * Clear rate limit for a specific action and identifier
     * Useful for testing or manual resets
     *
     * @param string $action Action type
     * @return bool Success
     */
    public function clearLimit(string $action): bool
    {
        $key = $this->getKey($action);
        return delete_transient($key);
    }

    /**
     * Get current rate limit status without incrementing
     *
     * @param string $action Action type
     * @return array ['count' => int, 'limit' => int, 'remaining' => int]
     */
    public function getStatus(string $action): array
    {
        $limit = self::LIMITS[$action] ?? 10;
        $key = $this->getKey($action);
        $count = (int) get_transient($key);

        return [
            'count' => $count,
            'limit' => $limit,
            'remaining' => max(0, $limit - $count),
        ];
    }
}
