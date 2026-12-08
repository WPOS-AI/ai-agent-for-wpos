<?php
/**
 * Which edition of the plugin is running, and which features it may load.
 *
 * One source tree builds two packages:
 *  - "full": today's direct-download plugin (every feature). This is the default
 *            for a git checkout, the dev stack, tests and the direct build.
 *  - "free": the WordPress.org package "AI Agent for WPOS". build-plugin.sh stamps
 *            define('WPOS_EDITION', 'free') into build-info.php, and the files of
 *            every FULL_ONLY feature are physically left out of that zip.
 *
 * Rule for callers: code that loads, registers or references a FULL_ONLY
 * feature must sit behind Edition::allows('<feature>'). In the free package the
 * feature's classes do not exist, so an unguarded reference is a fatal error.
 *
 * Later, the WPOS Pro add-on turns features back on through the
 * 'wpos_features' filter (see spec/wporg-free/V1.md section 3).
 *
 * @package WPOS\Core
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class Edition
{
    public const FREE = 'free';
    public const FULL = 'full';

    /**
     * Features that exist only in the full (direct / future Pro) edition.
     * Keep in sync with build/free-exclude.d/*.txt and spec/wporg-free/V1.md.
     */
    public const FULL_ONLY = [
        'php_exec',              // one-shot PHP, wp_run_php, persistent PHP snippet runtime
        'ability_rules',         // Abilities "rules" engine (php/filter/constant/option rules)
        'introspect_sql',        // introspect db-query / db-write
        'file_editor',           // plugin self file editor
        'self_updater',          // UpdateChecker + /plugin-update route
        'transfer_code_install', // transfer installs plugin/theme zips
        'clone_code_files',      // clone copies plugins/themes/mu-plugins/drop-ins
        'atomic_widgets',        // compiled Elementor V4 widgets (generated PHP)
        'site_mcp',              // metered Site MCP server for third-party AI clients
        'acf_mcp',               // metered ACF MCP server
    ];

    /** @var string|null */
    private static $cache = null;

    /** The running edition: 'free' or 'full'. */
    public static function current(): string
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        if (defined('WPOS_EDITION')) {
            // A stamped package can never be re-labelled at runtime.
            $edition = WPOS_EDITION === self::FREE ? self::FREE : self::FULL;
        } else {
            // Unstamped (git checkout, tests): full unless a test flips it.
            $edition = function_exists('apply_filters')
                ? (string) apply_filters('wpos_edition', self::FULL)
                : self::FULL;
            $edition = $edition === self::FREE ? self::FREE : self::FULL;
        }
        return self::$cache = $edition;
    }

    public static function isFree(): bool
    {
        return self::current() === self::FREE;
    }

    /**
     * Whether a feature may load. Features not in FULL_ONLY are always allowed.
     * In the free edition, FULL_ONLY features are off unless an add-on (Pro)
     * enables them through 'wpos_features' AND has shipped the code.
     */
    public static function allows(string $feature): bool
    {
        if (!in_array($feature, self::FULL_ONLY, true)) {
            return true;
        }
        if (!self::isFree()) {
            return true;
        }
        $enabled = function_exists('apply_filters')
            ? (array) apply_filters('wpos_features', [])
            : [];
        return !empty($enabled[$feature]);
    }

    /** Map of every FULL_ONLY feature to its state, for the React config and the backend. */
    public static function features(): array
    {
        $out = [];
        foreach (self::FULL_ONLY as $feature) {
            $out[$feature] = self::allows($feature);
        }
        return $out;
    }

    /** Test seam: forget the cached edition. */
    public static function reset(): void
    {
        self::$cache = null;
    }
}
