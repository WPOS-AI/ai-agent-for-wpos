<?php

declare(strict_types=1);

namespace WPOS\Rest;

defined('ABSPATH') || exit;

/**
 * Single-use nonce guard for signed request tokens (security audit M5).
 *
 * The signed request token carries a `nonce`, but nothing recorded that a nonce
 * had been used — so any captured valid token could be replayed for the full
 * 300s acceptance window against every privileged endpoint. This records each
 * accepted nonce in a short-lived store (TTL = the token window) and rejects a
 * second use. Call claim() only AFTER the token signature has been verified, so
 * an attacker can't burn a legitimate nonce with a forged (already-rejected) one.
 */
final class RequestNonceGuard
{
    /** Acceptance window in seconds — must match verifyRequestToken()'s age check. */
    public const WINDOW = 300;

    /**
     * Atomically claim a nonce. Returns true on the FIRST use, false if the
     * nonce was already claimed within the window (i.e. a replay).
     */
    public static function claim(string $nonce): bool
    {
        if ($nonce === '') {
            return false;
        }
        // Hash bounds the key length and neutralizes attacker-supplied characters
        // before the value becomes a transient/option name.
        $key = 'ewb_rt_' . hash('sha256', $nonce);

        // On an external object cache (Redis/Memcached) wp_cache_add is atomic,
        // so it doubles as the race-safe claim: add fails if the key exists.
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            return (bool) wp_cache_add($key, 1, 'ewb_request_nonce', self::WINDOW);
        }

        // DB-backed transient fallback: read-then-write. Narrow race remains under
        // concurrent replays, but this still bounds what was previously an
        // unbounded 300s replay window.
        if (get_transient($key) !== false) {
            return false; // already seen → replay
        }
        set_transient($key, 1, self::WINDOW);

        return true;
    }
}
