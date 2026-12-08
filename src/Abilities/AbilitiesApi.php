<?php
/**
 * The Abilities page's routes — wpcursor/v1/abilities.
 *
 * What WPOS → Abilities talks to: the grouped catalog with the owner's
 * switches, the per-ability detail with schemas, the switches themselves,
 * a "try it" for read-only abilities, and the recent-run log. Same door as
 * the rest of the settings surface (manage_options + nonce + rate limit);
 * switches are refused in handoff mode like every other mutating settings
 * route, and every route is refused to a locked client when the agency has
 * withheld the Abilities panel (Security::isHandoffPanelWithheld).
 *
 *   GET    /abilities                         catalog (add ?schemas=1 for schemas)
 *   PATCH  /abilities                         { ability | group, enabled }
 *   PATCH  /abilities                         { mcp_public: bool } — WPOS abilities on the official MCP adapter
 *   GET    /abilities/{namespace}/{slug}      one ability with schemas and stats
 *   POST   /abilities/{namespace}/{slug}/run  { input } — read-only abilities only
 *   DELETE /abilities/runs                    clear the run log
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Introspect\AbilitiesBridge;

final class AbilitiesApi
{
    public const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;
    private const NAME = '(?P<namespace>[a-z0-9-]+)/(?P<slug>[a-z0-9-]+)';

    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/abilities', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'getCatalog'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
                'args'                => [
                    'schemas' => ['required' => false, 'type' => 'boolean', 'default' => false],
                ],
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE,
                'callback'            => [self::class, 'patchSettings'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
        // Ability rules: full edition only (ability_rules).
        if (\WPOS\Core\Edition::allows('ability_rules')) {
            register_rest_route(self::REST_NAMESPACE, '/abilities/rules', [
                [
                    'methods'             => 'POST',
                    'callback'            => [self::class, 'addRule'],
                    'permission_callback' => [Security::class, 'restPermissionCallback'],
                ],
            ]);
            register_rest_route(self::REST_NAMESPACE, '/abilities/rules/(?P<id>rule_[a-f0-9]{10})', [
                [
                    'methods'             => \WP_REST_Server::EDITABLE,
                    'callback'            => [self::class, 'patchRule'],
                    'permission_callback' => [Security::class, 'restPermissionCallback'],
                ],
                [
                    'methods'             => 'DELETE',
                    'callback'            => [self::class, 'deleteRule'],
                    'permission_callback' => [Security::class, 'restPermissionCallback'],
                ],
            ]);
        }
        register_rest_route(self::REST_NAMESPACE, '/abilities/scan', [
            [
                'methods'             => 'POST',
                'callback'            => [self::class, 'rescan'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/abilities/runs', [
            [
                'methods'             => 'DELETE',
                'callback'            => [self::class, 'clearRuns'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/abilities/' . self::NAME, [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'getOne'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/abilities/' . self::NAME . '/run', [
            [
                'methods'             => 'POST',
                'callback'            => [self::class, 'run'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
    }

    /**
     * The try-it run's own handoff sub-permission, on top of the panel gate.
     *
     * @return true|\WP_Error
     */
    private static function verifyRun(\WP_REST_Request $request)
    {
        $verified = self::verify($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffPanelWithheld('abilities.run')) {
            return new \WP_Error(
                'wpos_handoff_panel_withheld',
                __('Running abilities is not available on this site.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        return $verified;
    }

    /** GET /abilities */
    public static function getCatalog(\WP_REST_Request $request)
    {
        $verified = self::verify($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $withSchemas = filter_var($request->get_param('schemas'), FILTER_VALIDATE_BOOLEAN);

        return new \WP_REST_Response(Catalog::snapshot($withSchemas), 200);
    }

    /** PATCH /abilities — { ability: "ns/name", enabled } or { group: "ns", enabled } */
    public static function patchSettings(\WP_REST_Request $request)
    {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (Security::isHandoffMode()) {
            return self::handoffRefusal();
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_params();
        }
        if (is_array($body) && array_key_exists('mcp_public', $body) && !array_key_exists('enabled', $body)) {
            // D7: WPOS's own abilities on WordPress's official MCP adapter, opt-in.
            // Calls through that adapter skip WPOS credits, scopes and audit.
            $on = filter_var($body['mcp_public'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($on === null) {
                return new \WP_Error('wpos_invalid_body', __('Send { "mcp_public": true|false }.', 'ai-agent-for-wpos'), ['status' => 400]);
            }
            Providers\Gates::setMcpPublic($on);
            Security::logEventAlways($on ? 'abilities_mcp_adapter_enabled' : 'abilities_mcp_adapter_disabled', []);

            return new \WP_REST_Response(Catalog::snapshot(false), 200);
        }
        if (!is_array($body) || !array_key_exists('enabled', $body)) {
            return new \WP_Error('wpos_invalid_body', __('Send { "ability": "ns/name" | "group": "ns", "enabled": true|false }.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $enabled = filter_var($body['enabled'], FILTER_VALIDATE_BOOLEAN);

        if (isset($body['provider']) && is_string($body['provider'])) {
            // Open (or close) a known plugin's own gate.
            $result = Providers\Gates::setProvider($body['provider'], $enabled);
            if (is_wp_error($result)) {
                return $result;
            }
            Security::logEventAlways($enabled ? 'ability_provider_enabled' : 'ability_provider_disabled', ['provider' => $body['provider']]);
        } elseif (isset($body['expose']) && is_string($body['expose'])) {
            // Make an ability its author left unexposed callable by agents.
            $result = Providers\Gates::expose($body['expose'], $enabled);
            if (is_wp_error($result)) {
                return $result;
            }
            Security::logEventAlways($enabled ? 'ability_exposed' : 'ability_unexposed', ['ability' => $body['expose']]);
        } elseif (isset($body['ability']) && is_string($body['ability'])) {
            $name = $body['ability'];
            if (!AbilitiesBridge::isValidName($name)) {
                return new \WP_Error('wpos_ability_invalid_name', __('Ability names look like "namespace/ability-name".', 'ai-agent-for-wpos'), ['status' => 400]);
            }
            Settings::setAbility($name, $enabled);
            Security::logEventAlways($enabled ? 'ability_enabled' : 'ability_disabled', ['ability' => $name]);
        } elseif (isset($body['group']) && is_string($body['group'])) {
            $group = $body['group'];
            if (!preg_match('/^[a-z0-9-]+$/', $group)) {
                return new \WP_Error('wpos_ability_invalid_name', __('Group names are a namespace such as "elementor".', 'ai-agent-for-wpos'), ['status' => 400]);
            }
            Settings::setGroup($group, $enabled);
            Security::logEventAlways($enabled ? 'ability_group_enabled' : 'ability_group_disabled', ['group' => $group]);
        } else {
            return new \WP_Error('wpos_invalid_body', __('Name an "ability", a "group", a "provider" or an ability to "expose".', 'ai-agent-for-wpos'), ['status' => 400]);
        }

        return new \WP_REST_Response(Catalog::snapshot(false), 200);
    }

    /** POST /abilities/rules — { type, label, plugin?, hook|option+value|name+value|code } */
    public static function addRule(\WP_REST_Request $request)
    {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (Security::isHandoffMode()) {
            return self::handoffRefusal();
        }
        $body = $request->get_json_params();
        $rule = Providers\Gates::addRule(is_array($body) ? $body : [], 'owner');
        if (is_wp_error($rule)) {
            return $rule;
        }
        Security::logEventAlways('ability_rule_added', ['rule' => $rule['id'], 'type' => $rule['type']]);

        return new \WP_REST_Response(['rule' => $rule, 'catalog' => Catalog::snapshot(false)], 201);
    }

    /** PATCH /abilities/rules/{id} — { enabled } */
    public static function patchRule(\WP_REST_Request $request)
    {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (Security::isHandoffMode()) {
            return self::handoffRefusal();
        }
        $body = $request->get_json_params();
        if (is_array($body) && array_key_exists('mcp_public', $body) && !array_key_exists('enabled', $body)) {
            // D7: WPOS's own abilities on WordPress's official MCP adapter, opt-in.
            // Calls through that adapter skip WPOS credits, scopes and audit.
            $on = filter_var($body['mcp_public'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($on === null) {
                return new \WP_Error('wpos_invalid_body', __('Send { "mcp_public": true|false }.', 'ai-agent-for-wpos'), ['status' => 400]);
            }
            Providers\Gates::setMcpPublic($on);
            Security::logEventAlways($on ? 'abilities_mcp_adapter_enabled' : 'abilities_mcp_adapter_disabled', []);

            return new \WP_REST_Response(Catalog::snapshot(false), 200);
        }
        if (!is_array($body) || !array_key_exists('enabled', $body)) {
            return new \WP_Error('wpos_invalid_body', __('Send { "enabled": true|false }.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $result = Providers\Gates::setRuleEnabled((string) $request->get_param('id'), filter_var($body['enabled'], FILTER_VALIDATE_BOOLEAN));
        if (is_wp_error($result)) {
            return $result;
        }

        return new \WP_REST_Response(Catalog::snapshot(false), 200);
    }

    /** DELETE /abilities/rules/{id} */
    public static function deleteRule(\WP_REST_Request $request)
    {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (Security::isHandoffMode()) {
            return self::handoffRefusal();
        }
        $result = Providers\Gates::deleteRule((string) $request->get_param('id'));
        if (is_wp_error($result)) {
            return $result;
        }
        Security::logEventAlways('ability_rule_deleted', ['rule' => (string) $request->get_param('id')]);

        return new \WP_REST_Response(Catalog::snapshot(false), 200);
    }

    /** POST /abilities/scan — re-read every active plugin's source for Abilities API code. */
    public static function rescan(\WP_REST_Request $request)
    {
        $verified = self::verify($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        Providers\Gates::status(true);

        return new \WP_REST_Response(Catalog::snapshot(false), 200);
    }

    /** GET /abilities/{namespace}/{slug} */
    public static function getOne(\WP_REST_Request $request)
    {
        $verified = self::verify($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $name = self::nameFrom($request);
        $row = Catalog::one($name);
        if ($row === null) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_ABILITY_NOT_FOUND, sprintf(
                /* translators: %s: ability name. */
                __('No ability named "%s" is registered on this site.', 'ai-agent-for-wpos'),
                $name
            ), ['status' => 404]);
        }

        return new \WP_REST_Response($row, 200);
    }

    /**
     * POST /abilities/{namespace}/{slug}/run — { input }
     *
     * The page's "try it". Read-only abilities only: the page is for seeing
     * what an ability answers, not for editing the site by hand from a JSON
     * box. Runs as the logged-in administrator, not the MCP run user.
     */
    public static function run(\WP_REST_Request $request)
    {
        $verified = self::verifyRun($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $name = self::nameFrom($request);
        $body = $request->get_json_params();
        $input = is_array($body) && array_key_exists('input', $body) ? $body['input'] : null;

        $bridge = new AbilitiesBridge();
        $result = $bridge->run($name, $input, AbilitiesBridge::POLICY_READONLY);
        if (is_wp_error($result)) {
            $data = (array) $result->get_error_data();
            if (($data['reason'] ?? '') === 'not_readonly') {
                return new \WP_Error(
                    'wpos_ability_not_readonly',
                    __('Only read-only abilities can be tried from this page. Mutating abilities run through an agent, with a token scope that allows it.', 'ai-agent-for-wpos'),
                    ['status' => 403, 'reason' => 'not_readonly']
                );
            }

            return $result;
        }

        return new \WP_REST_Response($result, 200);
    }

    /** DELETE /abilities/runs */
    public static function clearRuns(\WP_REST_Request $request)
    {
        $verified = self::verify($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        RunLog::clear();

        return new \WP_REST_Response(['cleared' => true], 200);
    }

    private static function nameFrom(\WP_REST_Request $request): string
    {
        return (string) $request->get_param('namespace') . '/' . (string) $request->get_param('slug');
    }

    /**
     * The shared door, plus the handoff Abilities switch: a client behind a
     * handover the agency withheld Abilities from gets nothing here — not the
     * catalog, not a run. Hiding the panel alone would leave every route one
     * fetch away.
     *
     * NOT used by the switch and rule writes (patchSettings, add/patch/
     * deleteRule): those refuse every locked caller with the documented 409
     * `wpos_handoff_locked` whatever the panel says, so they take the
     * plain door and let that lock answer first.
     *
     * @return true|\WP_Error
     */
    private static function verify(\WP_REST_Request $request)
    {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffPanelWithheld('abilities')) {
            return new \WP_Error(
                'wpos_handoff_panel_withheld',
                __('Abilities are not available on this site.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        return $verified;
    }

    private static function handoffRefusal(): \WP_Error
    {
        return new \WP_Error(
            'wpos_handoff_locked',
            __('This site is in handoff mode; ability switches are managed by the agency.', 'ai-agent-for-wpos'),
            ['status' => 409]
        );
    }
}
