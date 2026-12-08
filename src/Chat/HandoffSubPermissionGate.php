<?php
/**
 * Server enforcement for the handoff sub-permissions.
 *
 * The Handoff tab lets the agency grant a panel and still withhold the changes
 * inside it — "Delete files", "Edit code", "Create & edit skills". Hiding the
 * button is not a permission: the routes behind it are ordinary REST calls the
 * locked client's own session can make from the console with the page's nonce.
 * So every route a sub-permission covers is mapped here and refused (403
 * `wpos_handoff_panel_withheld`) when that sub-permission is withheld.
 *
 * One filter rather than a line in each route's permission callback: the
 * routes live in five classes, and a map in one place is what a reviewer can
 * hold against the switch list in Security::HANDOFF_SUB_PERMISSION_KEYS.
 *
 * WHO it refuses — a signed-in browser session behind the handover. Requests
 * carrying a valid MCP key are the agent's own tool calls: those are steered by
 * the capability note sent with each prompt, and refusing them here would stop
 * page building outright, which none of these switches promise. The key is
 * compared, not just looked for, so a client can't skip the gate by sending
 * any X-MCP-API-Key header. Requests with no signed-in user (the backend's
 * signed-token calls) are not the client's either.
 *
 * NOT covered, because the routes are not this plugin's: playbook edits,
 * ticket replies and chat-workspace file deletes go to the WPOS backend, which
 * does not know the handoff state. The Handoff tab labels those switches as
 * view-only rather than implying more. Core's /wp/v2 routes are out of scope
 * too — a handed-off client is still a WordPress administrator.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

final class HandoffSubPermissionGate
{
    /**
     * [ sub-permission => list of [ methods, route regex ] ].
     *
     * Routes are matched against WP_REST_Request::get_route(), anchored and
     * CASE-INSENSITIVE (`i`) — every one. Core dispatches with
     * `preg_match('@^' . $route . '$@i', $path)` and get_route() keeps the
     * path as sent, so a case-sensitive pattern here let
     * `/wpcursor/v1/MEDIA/bulk-delete` reach the handler ungated.
     *
     * @var array<string, list<array{0: list<string>, 1: string}>>
     */
    private const ROUTES = [
        'library.delete' => [
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/media/bulk-delete$#i'],
            [['DELETE'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/media/\d+$#i'],
            [['DELETE'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/fonts/\d+$#i'],
        ],
        'site-tree.edit' => [
            [['PUT', 'PATCH'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/widgets/\d+/(html|css|js)$#i'],
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/widgets/\d+/(replace|rollback)$#i'],
            [['PUT', 'PATCH'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets/\d+$#i'],
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets/\d+/revisions/\d+/restore$#i'],
            // The file editor already refuses every write under handoff
            // (FileEditorEndpoints::checkPermission); nothing to add for it.
        ],
        'skills.manage' => [
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/skills$#i'],
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/skills-(update|delete)$#i'],
            [['POST'], '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/skills/[a-z0-9][a-z0-9-]{0,63}/(file-write|file-create|file-delete|duplicate)$#i'],
        ],
    ];

    public static function register(): void
    {
        add_filter('rest_request_before_callbacks', [self::class, 'gate'], 10, 3);
    }

    /**
     * @param mixed            $response Result so far; a WP_Error is passed through.
     * @param array            $handler  Matched route handler.
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public static function gate($response, $handler, $request)
    {
        if (is_wp_error($response) || !$request instanceof \WP_REST_Request) {
            return $response;
        }

        $key = self::subPermissionFor($request->get_method(), $request->get_route());
        if ($key === null || !self::isClientSession($request)) {
            return $response;
        }

        if (Security::isHandoffPanelWithheld($key)) {
            return new \WP_Error(
                'wpos_handoff_panel_withheld',
                __('This has been turned off for this site.', 'ai-agent-for-wpos'),
                ['status' => 403, 'permission' => $key]
            );
        }

        return $response;
    }

    /**
     * Which sub-permission covers this method + route, or null.
     */
    public static function subPermissionFor(string $method, string $route): ?string
    {
        $method = strtoupper($method);
        foreach (self::ROUTES as $key => $routes) {
            foreach ($routes as [$methods, $pattern]) {
                if (in_array($method, $methods, true) && preg_match($pattern, $route)) {
                    return $key;
                }
            }
        }

        return null;
    }

    /**
     * A signed-in user's own request, not the agent's. See the class docblock.
     */
    private static function isClientSession(\WP_REST_Request $request): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }

        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        if ($apiKey !== '') {
            $stored = Security::getMcpApiKey();
            if ($stored !== '' && hash_equals($stored, $apiKey)) {
                return false;
            }
        }

        return true;
    }
}
