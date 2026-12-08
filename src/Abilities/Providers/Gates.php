<?php
/**
 * One service for everything that stands between a plugin and its abilities.
 *
 * The page, the site MCP tools and the backend's introspect route all need
 * the same five things: what is gated and why, open a known provider, add or
 * remove a rule for an unknown one, expose an ability its author hid, and
 * re-scan. They get them here so the three doors cannot drift apart.
 *
 * @package WPOS\Abilities\Providers
 */

namespace WPOS\Abilities\Providers;

defined('ABSPATH') || exit;

use WPOS\Abilities\McpExposure;
use WPOS\Abilities\Settings;
use WPOS\Core\Edition;
use WPOS\Introspect\AbilitiesBridge;

final class Gates
{
    /**
     * @return array{providers: list<array<string,mixed>>, dormant: list<array<string,mixed>>, contributing: list<array<string,mixed>>, rules: list<array<string,mixed>>, exposed: list<string>, research_hint: string}
     */
    public static function status(bool $forceScan = false): array
    {
        $scan = Attribution::scanActivePlugins($forceScan);
        $byPlugin = Attribution::abilitiesByPlugin();
        $states = Loader::providerStates();

        $providers = [];
        $knownFiles = [];
        foreach (KnownProviders::all() as $provider) {
            $row = $provider->describe();
            if (!$row['active']) {
                continue;
            }
            $knownFiles[] = $row['active_file'];
            $row['enabled_by_wpos'] = !empty($states[$provider->id]);
            $row['abilities'] = count($byPlugin[$row['active_file']] ?? []);
            $row['callable_now'] = $row['gated'] === false && $row['abilities'] > 0;
            $providers[] = $row;
        }

        $dormant = [];
        $contributing = [];
        foreach ($scan as $plugin) {
            $entry = [
                'file'          => $plugin['file'],
                'name'          => $plugin['name'],
                'version'       => $plugin['version'],
                'ability_files' => array_slice($plugin['ability_files'], 0, 12),
                'abilities'     => count($plugin['abilities']),
            ];
            if ($plugin['dormant']) {
                if (in_array($plugin['file'], $knownFiles, true)) {
                    continue; // already listed as a known provider with its gate
                }
                $entry['plugin_dir'] = 'wp-content/plugins/' . $plugin['dir'];
                $dormant[] = $entry;
            } else {
                $contributing[] = $entry;
            }
        }

        return [
            'providers'     => $providers,
            'dormant'       => $dormant,
            'contributing'  => $contributing,
            // The Rules engine is full edition only (ability_rules); free stores none.
            'rules'         => Edition::allows('ability_rules') ? Rules::all() : [],
            // Only the owner's overrides. Whether a given ability is callable is
            // its own `exposed` flag in wp_list_abilities; nothing here says
            // "none are callable".
            'owner_exposed_overrides' => Settings::read()['exposed'],
            // WPOS's own abilities on WordPress's official MCP adapter (D7: opt-in).
            'official_mcp_adapter' => McpExposure::view(),
            'how_to_call'   => 'Registered abilities are callable now: Elementor through the typed elementor_* tools (or ability_elementor_* on the WPOS agent), everything else as ability_<namespace>_<name> or wp_run_ability. A provider with gated=false is open. Nothing on this page needs to be "exposed" before use unless wp_list_abilities shows exposed=false for that ability.',
            'research_hint' => Edition::allows('ability_rules') ? self::RULES_HINT : self::NO_RULES_HINT,
        ];
    }

    private const RULES_HINT = 'A dormant plugin ships Abilities API code but registers nothing. Read the listed ability_files under its plugin_dir, find what guards the add_action(\'wp_abilities_api_init\') call (an option, a filter that defaults to false, a constant). If it is a plain setting, add a rule that opens it: filter_true/filter_false {hook}, option {option, value}, constant {name, value} or php {code}. If it is gated by a licence, a paid plan or an API key, leave it alone: do not add a rule, and tell the user the plugin needs its own licence or key activated in its settings. Rules run at plugins_loaded priority 0. Verify with the abilities listing; remove the rule if nothing registers.';

    private const NO_RULES_HINT = 'A dormant plugin ships Abilities API code but registers nothing. Read the listed ability_files under its plugin_dir and find what guards the add_action(\'wp_abilities_api_init\') call. This edition cannot open that guard itself. If it is a setting in the plugin\'s own admin screens, tell the user which setting to turn on. If it needs a licence, a paid plan or an API key, leave it alone and tell the user the plugin needs its own licence or key activated.';

    /** @return \WP_Error|null an error when this edition has no Rules engine */
    private static function rulesUnavailable(): ?\WP_Error
    {
        return Edition::allows('ability_rules')
            ? null
            : new \WP_Error('wpos_rules_unavailable', __('Ability rules are not available in this edition.', 'ai-agent-for-wpos'), ['status' => 403]);
    }

    /** @return true|\WP_Error */
    public static function setProvider(string $id, bool $enabled)
    {
        return Loader::setProvider($id, $enabled);
    }

    /**
     * @param array<string,mixed> $rule
     * @return array<string,mixed>|\WP_Error
     */
    public static function addRule(array $rule, string $source)
    {
        $unavailable = self::rulesUnavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }

        return Rules::add($rule, $source);
    }

    /** @return true|\WP_Error */
    public static function deleteRule(string $id)
    {
        $unavailable = self::rulesUnavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }

        return Rules::delete($id)
            ? true
            : new \WP_Error('wpos_rule_not_found', __('No such rule.', 'ai-agent-for-wpos'), ['status' => 404]);
    }

    /** @return true|\WP_Error */
    public static function setRuleEnabled(string $id, bool $enabled)
    {
        $unavailable = self::rulesUnavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }

        return Rules::setEnabled($id, $enabled)
            ? true
            : new \WP_Error('wpos_rule_not_found', __('No such rule.', 'ai-agent-for-wpos'), ['status' => 404]);
    }

    /** Offer (or stop offering) WPOS's own abilities to the official MCP adapter. Admin only; every door audit-logs it. */
    public static function setMcpPublic(bool $public): bool
    {
        McpExposure::set($public);

        return McpExposure::isPublic();
    }

    /** @return true|\WP_Error */
    public static function expose(string $name, bool $exposed)
    {
        if (!AbilitiesBridge::isValidName($name)) {
            return new \WP_Error('wpos_ability_invalid_name', __('Ability names look like "namespace/ability-name".', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        Settings::setExposed($name, $exposed);

        return true;
    }
}
