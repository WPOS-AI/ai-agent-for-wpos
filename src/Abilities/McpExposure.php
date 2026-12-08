<?php
/**
 * Whether WPOS's own abilities are offered to WordPress's official MCP adapter.
 *
 * Decision D7: opt-in, off by default. A call through the official adapter
 * (github.com/WordPress/mcp-adapter) runs the ability directly, so it skips
 * WPOS credits, token scopes and the WPOS audit trail; only the ability's own
 * WordPress capability check applies. So every WPOS ability registers with
 * `meta.mcp.public` set to this value instead of a hard-coded true.
 *
 * How the adapter reads the flag (WordPress/mcp-adapter @ 0af3bb9,
 * includes/Abilities/McpAbilityExposure.php::is_meta_public, lines 55-67):
 * an explicit `meta.mcp.public` wins (cast to bool); when it is absent the
 * adapter falls back to the top-level `meta.public === true`; a malformed
 * `meta.mcp` fails closed. The default server lists only abilities that pass
 * (includes/Servers/DefaultServerFactory.php:150) and its execute-ability
 * tool refuses the rest (includes/Abilities/McpAbilityHelperTrait.php:41).
 * WPOS therefore always writes an explicit bool, never leaves it absent, so
 * a `meta.public` set elsewhere cannot expose a WPOS ability by accident.
 *
 * In-site callers do not read this flag for WPOS abilities: WPOS's own MCP
 * server, the WP AI plugin and REST /wp-abilities/v1 go by `show_in_rest`,
 * which stays true (AbilitiesBridge::isExposed accepts either flag).
 *
 * The Gutenberg engine reads the same option and filter and calls isPublic()
 * when this class exists: keep the names.
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

final class McpExposure
{
    /** Admin-only: changed through PATCH wpcursor/v1/abilities or wp_abilities_open_gate, never the generic options writer. */
    public const OPTION = 'wpos_abilities_mcp_public';

    /** (bool $public) => bool. Runs after the option, so code can force either way. */
    public const FILTER = 'wpos_abilities_mcp_public';

    /**
     * Safe before and after `init`: options are loaded before any plugin runs,
     * and the filter is read on every call, not cached.
     */
    public static function isPublic(): bool
    {
        $stored = function_exists('get_option') ? (bool) get_option(self::OPTION, false) : false;

        return function_exists('apply_filters')
            ? (bool) apply_filters(self::FILTER, $stored)
            : $stored;
    }

    /** What the owner stored, before the filter. */
    public static function stored(): bool
    {
        return function_exists('get_option') && (bool) get_option(self::OPTION, false);
    }

    /** Store the owner's choice. Abilities pick it up when they register, i.e. from the next request. */
    public static function set(bool $public): void
    {
        update_option(self::OPTION, $public ? '1' : '0', true);
    }

    /**
     * For the Abilities page and wp_abilities_gates.
     *
     * @return array{public: bool, stored: bool, forced_by_filter: bool, option: string, filter: string, note: string}
     */
    public static function view(): array
    {
        $public = self::isPublic();
        $stored = self::stored();

        return [
            'public'           => $public,
            'stored'           => $stored,
            'forced_by_filter' => $public !== $stored,
            'option'           => self::OPTION,
            'filter'           => self::FILTER,
            'note'             => 'Whether WPOS abilities are listed by WordPress\'s official MCP adapter. Off by default: calls through that adapter skip WPOS credits, scopes and audit; WordPress capability checks still apply. WPOS\'s own MCP server and the WP Abilities REST API are not affected. Takes effect from the next request.',
        ];
    }
}
