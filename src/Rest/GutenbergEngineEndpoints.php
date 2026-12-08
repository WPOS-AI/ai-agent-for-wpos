<?php
/**
 * REST door of the Gutenberg Engine: wpcursor-ewb/v2/gb/* (spec/gutenberg-engine/06 §1).
 *
 * One route per tool contract (GutenbergEngine\Contract\ToolContracts,
 * generated from spec/gutenberg-engine/contracts/tools/*.json `rest`), each a
 * thin call into Engine::run(). The document reference travels as `doc` in
 * the query string (GET) or the JSON body, never in the path (template ids
 * contain //, decision A). The response is the tool result, or the 07 error
 * envelope with its HTTP status.
 *
 * Every route is registered on every site. While the engine flag
 * wpos_gb_engine is off, every route but /gb/status answers gb_disabled (the
 * engine's gate, 03 §1.1), so the route census sees one stable surface.
 *
 * Authentication and the acting user follow the plugin's rules for
 * wpcursor-ewb/v2, exactly as ElementorEngineEndpoints does: a logged-in user
 * with a nonce; the backend's X-MCP-API-Key with X-WPCursor-Acting-User-Id (a
 * header that does not resolve is refused); the key with no acting user runs
 * as the site-MCP run-as administrator (RestBridge::runUserId). Writes (tools
 * whose contract kind is not "read") need a valid licence and pass the domain
 * lock; gb_validate is a POST but a read (06 §1), so it needs neither.
 *
 * Capabilities (06 §1) are declared per route with ActionCapabilities::ATTR:
 * reads and document writes edit_posts (per-document checks are the
 * engine's, 01 §1.2); /gb/kit/ops, /gb/site, /gb/theme and /gb/abilities/run
 * edit_theme_options (gb_theme writes add edit_themes / switch_themes in the engine). RouteCapabilityGate skips routes that declare their own.
 *
 * Route patterns and input decoding are the shared core's contract-driven
 * helpers (WPOS\Engine\Doors\ContractRestDoor).
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Engine\Doors\ContractRestDoor;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\GutenbergEngine\Engine;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Validate\RuntimeHost;
use WPOS\SiteMcp\RestBridge;

final class GutenbergEngineEndpoints
{
    public const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /** Endpoint key carrying the tool name (tests, the route census and ApiGateway read it). */
    public const TOOL_ATTR = 'wpos_gb_tool';

    /** Tools whose routes need edit_theme_options (06 §1). */
    public const THEME_TOOLS = ['gb_kit', 'gb_site', 'gb_theme', 'gb_ability'];

    /** Request attribute holding the verified acting user id. */
    private const ACTOR_ATTR = '_wpos_gb_actor';

    /** Query/body keys that are WordPress transport, never tool input. */
    private const RESERVED = ['rest_route'];

    public function register(): void
    {
        foreach (self::routes() as $route => $endpoints) {
            $args = [];
            foreach ($endpoints as $e) {
                $tool = $e['tool'];
                $args[] = [
                    'methods' => $e['method'],
                    'callback' => fn (\WP_REST_Request $request) => $this->handle($tool, $request),
                    'permission_callback' => fn (\WP_REST_Request $request) => $this->permission($request, $tool),
                    ActionCapabilities::ATTR => self::capability($tool),
                    self::TOOL_ATTR => $tool,
                ];
            }
            register_rest_route(self::NAMESPACE, $route, $args);
        }
    }

    /**
     * The routes from the contracts, grouped by WordPress route pattern. The
     * gb contracts have no path parameters (06 §1).
     *
     * @return array<string,list<array{method:string,tool:string,path:string}>> route => endpoints
     */
    public static function routes(): array
    {
        return ContractRestDoor::routes(Engine::TOOLS, [ToolContracts::class, 'tool'], self::NAMESPACE, [], 'gb');
    }

    /** @return array{cap:string,args:array,label:string} */
    public static function capability(string $tool): array
    {
        if ($tool === 'gb_kit') {
            return ActionCapabilities::fixed('edit_theme_options', 'change the site\'s global styles');
        }
        if ($tool === 'gb_site') {
            return ActionCapabilities::fixed('edit_theme_options', 'build the whole site');
        }
        if ($tool === 'gb_theme') {
            // The writes need edit_themes (+ switch_themes to activate), checked by the engine (01 §9.3).
            return ActionCapabilities::fixed('edit_theme_options', 'manage the theme\'s files');
        }
        if ($tool === 'gb_ability') {
            return ActionCapabilities::fixed('edit_theme_options', 'run WordPress abilities');
        }
        $kind = ToolContracts::tool($tool)['kind'] ?? 'write';
        return ActionCapabilities::fixed('edit_posts', $kind === 'read' ? 'read block content' : 'edit block content');
    }

    /** Whether a tool writes (licence and domain lock apply): its contract kind is not "read". */
    public static function writes(string $tool): bool
    {
        return (ToolContracts::tool($tool)['kind'] ?? 'write') !== 'read';
    }

    /**
     * @return bool|\WP_Error
     */
    public function permission(\WP_REST_Request $request, ?string $tool = null)
    {
        $tool ??= (string) ($request->get_attributes()[self::TOOL_ATTR] ?? '');
        if (self::writes($tool)) {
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
                // run-as administrator so autosaves and capability checks have a user.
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
            // A cookie + REST nonce caller is the chat SPA's runtime host (gb_status runtime.last_used_via).
            $nonce = (string) $request->get_header('X-WP-Nonce');
            $via = $nonce !== '' && is_user_logged_in() && wp_verify_nonce($nonce, 'wp_rest') ? 'spa' : 'server_browser';
            return new \WP_REST_Response(RuntimeHost::as($via, static fn (): array => (new Engine())->run($tool, $input)), 200);
        } catch (EngineError $e) {
            return new \WP_REST_Response($e->envelope(), $e->status());
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The tool input from a request: the query string (GET) or the JSON/body
     * parameters (others). Query values are strings over HTTP and are
     * converted to the property's schema type.
     *
     * @return array<string,mixed>
     */
    public static function input(string $tool, \WP_REST_Request $request): array
    {
        $props = (array) (ToolContracts::tool($tool)['input_schema']['properties'] ?? []);

        return ContractRestDoor::input($props, [ToolContracts::class, 'commonDefs'], $request, self::RESERVED, EngineError::class);
    }
}
