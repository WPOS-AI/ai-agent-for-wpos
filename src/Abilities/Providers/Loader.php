<?php
/**
 * Opens the gates the owner asked for, early enough to matter.
 *
 * Hooked at `plugins_loaded` priority 0: every plugin has loaded, none has
 * reached `init`, which is where they read their switches and register
 * abilities. Applies the enabled known providers and the stored rules, and
 * installs the exposure override (an owner may make an ability its author
 * left unexposed callable by agents; core runs every registration through
 * `wp_register_ability_args`, so the flip happens at registration time).
 *
 * @package WPOS\Abilities\Providers
 */

namespace WPOS\Abilities\Providers;

defined('ABSPATH') || exit;

use WPOS\Abilities\McpExposure;
use WPOS\Abilities\Settings;

final class Loader
{
    public const OPTION_PROVIDERS = 'wpos_ability_providers';

    private static bool $hooked = false;

    public static function init(): void
    {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;

        if (did_action('plugins_loaded')) {
            self::applyAll();
        } else {
            add_action('plugins_loaded', [self::class, 'applyAll'], 0);
        }
        add_filter('wp_register_ability_args', [self::class, 'exposeOverride'], 20, 2);
    }

    public static function applyAll(): void
    {
        foreach (KnownProviders::all() as $provider) {
            if (self::providerEnabled($provider->id) && $provider->active()) {
                try {
                    $provider->apply();
                } catch (\Throwable $e) {
                    // A provider that throws must not take every request down.
                    error_log(sprintf('[WPOS abilities] provider %s failed to apply: %s', $provider->id, $e->getMessage())); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
            }
        }
        // The Rules engine is full edition only (ability_rules); free ships no Rules class.
        if (\WPOS\Core\Edition::allows('ability_rules')) {
            Rules::apply();
        }
    }

    /**
     * Abilities the owner chose to expose despite their author's flags.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function exposeOverride($args, $name)
    {
        if (!is_array($args) || !is_string($name)) {
            return $args;
        }
        if (!in_array($name, Settings::read()['exposed'], true)) {
            return $args;
        }
        $args['meta'] = is_array($args['meta'] ?? null) ? $args['meta'] : [];
        $args['meta']['show_in_rest'] = true;
        // show_in_rest is what WPOS's own callers need. The official MCP adapter
        // reads mcp.public (see McpExposure); the override only opens that door
        // when the owner opted in to the adapter (D7). Otherwise the author's
        // own mcp.public stands: an override never hides what the author exposed.
        if (McpExposure::isPublic()) {
            $args['meta']['mcp'] = is_array($args['meta']['mcp'] ?? null) ? $args['meta']['mcp'] : [];
            $args['meta']['mcp']['public'] = true;
        }

        return $args;
    }

    // -------------------------------------------------- provider switches

    /** @return array<string,bool> */
    public static function providerStates(): array
    {
        $raw = get_option(self::OPTION_PROVIDERS, []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $id => $on) {
            if (is_string($id)) {
                $out[$id] = (bool) $on;
            }
        }

        return $out;
    }

    public static function providerEnabled(string $id): bool
    {
        return !empty(self::providerStates()[$id]);
    }

    /**
     * Flip a provider. Persists what the plugin itself reads (an option, an
     * experiment) right away and records the choice so `apply` runs on the
     * next request.
     *
     * @return true|\WP_Error
     */
    public static function setProvider(string $id, bool $enabled)
    {
        $provider = KnownProviders::get($id);
        if ($provider === null) {
            /* translators: %s: provider id. */
            return new \WP_Error('wpos_provider_unknown', sprintf(__('No ability provider named "%s".', 'ai-agent-for-wpos'), $id), ['status' => 404]);
        }
        if ($enabled && !$provider->active()) {
            /* translators: %s: plugin name. */
            return new \WP_Error('wpos_provider_inactive', sprintf(__('%s is not installed or not active.', 'ai-agent-for-wpos'), $provider->label), ['status' => 409]);
        }
        if ($enabled && !$provider->openable()) {
            /* translators: 1: ability provider name, 2: reason it cannot be opened. */
            return new \WP_Error('wpos_provider_not_openable', sprintf(__('%1$s: %2$s', 'ai-agent-for-wpos'), $provider->label, $provider->gate), ['status' => 409]);
        }

        $states = self::providerStates();
        $states[$id] = $enabled;
        update_option(self::OPTION_PROVIDERS, $states, false);

        $error = $provider->persist($enabled);
        if ($error !== null) {
            return $error;
        }
        if ($enabled) {
            try {
                $provider->apply();
            } catch (\Throwable $e) {
                return new \WP_Error('wpos_provider_failed', $e->getMessage(), ['status' => 500]);
            }
        }

        return true;
    }

    public static function reset(): void
    {
        delete_option(self::OPTION_PROVIDERS);
    }
}
