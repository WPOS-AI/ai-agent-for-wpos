<?php
/**
 * REST door of the Elementor Engine: wpcursor-ewb/v2/el/* (spec/elementor-engine/06 §1).
 *
 * One route per tool contract (Contract\ToolContracts, generated from
 * spec/elementor-engine/contracts/tools/*.json `rest`), each a thin call into
 * Engine::run(). Request bodies are the tool input minus path parameters
 * (JSON for writes, query string for GET); the response is the tool result,
 * or the 07 error envelope with its HTTP status.
 *
 * Authentication and the acting user follow the plugin's rules for
 * wpcursor-ewb/v2 (WpEndpoints::checkPermission): a logged-in user with a
 * nonce; the backend's X-MCP-API-Key with X-WPCursor-Acting-User-Id (a header
 * that does not resolve is refused); the key with no acting user runs as the
 * site-MCP run-as administrator (RestBridge::runUserId), the same user
 * site-MCP tokens act as (01 §4.2). Writes need a valid licence and pass the
 * domain lock, as WpEndpoints' writes do.
 *
 * Capabilities (06 §1) are declared per route with ActionCapabilities::ATTR:
 * reads and document writes edit_posts (edit_post per document is the
 * engine's), /el/kit/ops and /el/abilities/run manage_options.
 * RouteCapabilityGate skips routes that declare their own (see its enforce()).
 *
 * Route patterns and input decoding are the shared core's contract-driven
 * helpers (WPOS\Engine\Doors\ContractRestDoor).
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\ElementorEngine\Contract\ToolContracts;
use WPOS\ElementorEngine\Engine;
use WPOS\ElementorEngine\EngineError;
use WPOS\Engine\Doors\ContractRestDoor;
use WPOS\SiteMcp\RestBridge;

final class ElementorEngineEndpoints
{
    public const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /** Endpoint key carrying the tool name (tests and the route census read it). */
    public const TOOL_ATTR = 'wpos_el_tool';

    /** Request attribute holding the verified acting user id. */
    private const ACTOR_ATTR = '_wpos_el_actor';

    /** Regex of each path parameter used by the contracts. */
    private const PATH_PARAMS = [
        'post_id' => '\d+',
        'type' => '[A-Za-z0-9_-]+',
    ];

    /** Query/body keys that are WordPress transport, never tool input. */
    private const RESERVED = ['rest_route'];

    public function register(): void
    {
        foreach (self::routes() as $route => $endpoints) {
            $args = [];
            foreach ($endpoints as $e) {
                $args[] = [
                    'methods' => $e['method'],
                    'callback' => fn (\WP_REST_Request $request) => $this->handle($e['tool'], $request),
                    'permission_callback' => [$this, 'permission'],
                    ActionCapabilities::ATTR => self::capability($e['tool']),
                    self::TOOL_ATTR => $e['tool'],
                ];
            }
            register_rest_route(self::NAMESPACE, $route, $args);
        }
    }

    /**
     * The routes from the contracts, grouped by WordPress route pattern.
     *
     * @return array<string,list<array{method:string,tool:string,path:string}>> route => endpoints
     */
    public static function routes(): array
    {
        return ContractRestDoor::routes(Engine::TOOLS, [ToolContracts::class, 'tool'], self::NAMESPACE, self::PATH_PARAMS, 'el');
    }

    /** @return array{cap:string,args:array,label:string} */
    public static function capability(string $tool): array
    {
        if ($tool === 'el_kit') {
            return ActionCapabilities::fixed('manage_options', 'change the site design system');
        }
        if ($tool === 'el_ability') {
            return ActionCapabilities::fixed('manage_options', 'run Elementor abilities');
        }
        $kind = ToolContracts::tool($tool)['kind'] ?? 'write';
        return ActionCapabilities::fixed('edit_posts', $kind === 'read' ? 'read Elementor pages' : 'edit Elementor pages');
    }

    /**
     * @return bool|\WP_Error
     */
    public function permission(\WP_REST_Request $request)
    {
        if ($request->get_method() !== 'GET') {
            if (!Security::hasValidLicense()) {
                return new \WP_Error('license_required_ai', 'AI-powered content operations require a valid license.', ['status' => 402]);
            }
            $domain = \WPOS\Security\DomainLock::verifyDomain();
            if (empty($domain['valid'])) {
                return new \WP_Error('domain_lock_failed', (string) ($domain['message'] ?? 'Domain verification failed.'), ['status' => 403]);
            }
        }

        $nonce = $request->get_header('X-WP-Nonce');
        if (!empty($nonce) && wp_verify_nonce($nonce, 'wp_rest') && is_user_logged_in()) {
            return $this->authorize($request, wp_get_current_user());
        }

        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $stored = Security::getMcpApiKey();
            if (!empty($stored) && hash_equals($stored, $apiKey)) {
                $header = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
                if (!empty($header)) {
                    $user = ctype_digit((string) $header) ? get_userdata((int) $header) : false;
                    if (!$user instanceof \WP_User) {
                        return new \WP_Error(
                            \WPOS\Core\LegacyProtocol::ERR_CAPABILITY_DENIED,
                            __("We couldn't verify your WordPress account for this action. Please sign out and back in, or contact your admin if this continues.", 'ai-agent-for-wpos'),
                            ['status' => 403]
                        );
                    }
                    return $this->authorize($request, $user);
                }
                // The key's own session (owner or automation): full trust, acting as the
                // run-as administrator so autosaves and edit_post checks have a user.
                $runAs = get_current_user_id() ?: RestBridge::runUserId();
                $this->recordActor($request, $runAs);
                return true;
            }
        }

        if (is_user_logged_in()) {
            return $this->authorize($request, wp_get_current_user());
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /** @return bool|\WP_Error */
    private function authorize(\WP_REST_Request $request, \WP_User $user)
    {
        $check = ActionCapabilities::authorize($request, $user);
        if (is_wp_error($check)) {
            return $check;
        }
        $this->recordActor($request, (int) $user->ID);
        return true;
    }

    private function recordActor(\WP_REST_Request $request, int $userId): void
    {
        $request->set_attributes(array_merge($request->get_attributes(), [self::ACTOR_ATTR => $userId]));
    }

    public function handle(string $tool, \WP_REST_Request $request): \WP_REST_Response
    {
        $actor = (int) ($request->get_attributes()[self::ACTOR_ATTR] ?? 0);
        $previous = get_current_user_id();
        $switch = $actor > 0 && $actor !== $previous;
        if ($switch) {
            wp_set_current_user($actor);
        }
        try {
            $input = self::input($tool, $request);
            return new \WP_REST_Response((new Engine())->run($tool, $input), 200);
        } catch (EngineError $e) {
            return new \WP_REST_Response($e->envelope(), $e->status());
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The tool input from a request: path parameters, plus the query string
     * (GET) or the JSON/body parameters (others). Query and path values are
     * strings over HTTP and are converted to the property's schema type.
     *
     * @return array<string,mixed>
     * @throws EngineError el_invalid_input when a body value contradicts the URL
     */
    public static function input(string $tool, \WP_REST_Request $request): array
    {
        $props = (array) (ToolContracts::tool($tool)['input_schema']['properties'] ?? []);

        return ContractRestDoor::input($props, [ToolContracts::class, 'commonDefs'], $request, self::RESERVED, EngineError::class);
    }
}
