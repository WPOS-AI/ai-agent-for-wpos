<?php
/**
 * Routine diagnostics, off unless someone asks for them.
 *
 * WP_DEBUG alone is not a request for WPOS's chatter: plenty of sites leave it
 * on, and lines written on every page load bury the errors that matter. So
 * debug() writes only when
 *  - WPOS_DEBUG is defined and true, or
 *  - WP_DEBUG_LOG is on AND the 'wpos_debug_logging' filter returns true.
 *
 * Real errors and warnings do not go through here; they keep calling
 * error_log() directly.
 *
 * @package WPOS\Support
 */

namespace WPOS\Support;

defined('ABSPATH') || exit;

final class Log
{
    /** Whether routine diagnostics are wanted on this request. */
    public static function enabled(): bool
    {
        if (defined('WPOS_DEBUG') && WPOS_DEBUG) {
            return true;
        }
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG && function_exists('apply_filters')) {
            return (bool) apply_filters('wpos_debug_logging', false);
        }
        return false;
    }

    /**
     * Write one diagnostic line when enabled().
     *
     * @param string $message
     * @param array  $context Appended as JSON when not empty.
     */
    public static function debug(string $message, array $context = []): void
    {
        if (!self::enabled()) {
            return;
        }
        if ($context !== []) {
            $json = function_exists('wp_json_encode') ? wp_json_encode($context) : json_encode($context);
            $message .= ' ' . (is_string($json) ? $json : '');
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- opt-in debug output
        \error_log($message);
    }
}
