<?php
/**
 * Responses to machine-credentialed calls must not be cacheable by an edge.
 *
 * WordPress sends no-cache headers on a REST response only when a user is logged
 * in. A call authenticated by the site-MCP credential (X-MCP-API-Key or a signed
 * request token) has no user, so its GET looks like any anonymous GET and a host
 * cache (WP Engine's, a CDN) may answer the next identical GET from memory: the
 * agent writes, reads back the same URL, and is told the old value although the
 * site already has the new one. Public routes that set their own Cache-Control
 * (llms.txt, sitemaps) keep it.
 *
 * @package WPOS
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Core\LegacyProtocol;

final class NoStoreHeaders
{
    /** Route prefixes of the plugin's REST namespaces (wire names: LegacyProtocol). */
    private const NAMESPACES = ['/' . LegacyProtocol::ROOT_EWB . '/', '/' . LegacyProtocol::ROOT_V1 . '/'];

    public static function init(): void
    {
        add_filter('rest_post_dispatch', [self::class, 'onPostDispatch'], 20, 3);
    }

    /**
     * @param mixed $response
     * @return mixed
     */
    public static function onPostDispatch($response, $server = null, $request = null)
    {
        if (!$response instanceof \WP_REST_Response || !$request instanceof \WP_REST_Request) {
            return $response;
        }
        if (!in_array($request->get_method(), ['GET', 'HEAD'], true) || !self::isOurRoute((string) $request->get_route())) {
            return $response;
        }
        if (!self::isCredentialed($request)) {
            return $response;
        }
        // A route that chose its own caching keeps it.
        foreach (array_keys($response->get_headers()) as $name) {
            if (strcasecmp((string) $name, 'Cache-Control') === 0) {
                return $response;
            }
        }

        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->header('Pragma', 'no-cache');
        // Host page caches that honour the WordPress convention.
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        return $response;
    }

    private static function isOurRoute(string $route): bool
    {
        $route = strtolower($route . '/');
        foreach (self::NAMESPACES as $ns) {
            if (strpos($route, $ns) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function isCredentialed(\WP_REST_Request $request): bool
    {
        return (string) $request->get_header('X-MCP-API-Key') !== ''
            || (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN) !== ''
            || (function_exists('is_user_logged_in') && is_user_logged_in());
    }
}
