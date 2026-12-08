<?php
/**
 * Health Check REST Endpoints
 *
 * Provides health check endpoints for monitoring plugin status
 *
 * @package WPOS
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use WPOS\Core\HealthCheck;
use WPOS\Chat\Security;

/**
 * Registers REST API endpoints for health checks
 */
class HealthEndpoints {

    /**
     * REST API namespace
     */
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;

    /**
     * Register REST routes
     */
    public function register(): void {
        // Public health check endpoint (can be used for monitoring)
        register_rest_route(self::NAMESPACE, '/health', [
            'methods' => 'GET',
            'callback' => [$this, 'getHealth'],
            'permission_callback' => '__return_true', // Public endpoint
        ]);

        // Detailed health check (admin or MCP API key)
        register_rest_route(self::NAMESPACE, '/health/detailed', [
            'methods' => 'GET',
            'callback' => [$this, 'getDetailedHealth'],
            'permission_callback' => [$this, 'checkAdminOrMcpPermission'],
        ]);

        // Run health check and update cache
        register_rest_route(self::NAMESPACE, '/health/check', [
            'methods' => 'POST',
            'callback' => [$this, 'runHealthCheck'],
            'permission_callback' => [$this, 'checkAdminPermission'],
        ]);

        // Invalidate update cache (called by backend after new release).
        // Self-updater only: the free (WordPress.org) edition updates through
        // wordpress.org and has no wpos_update_check cache to clear.
        if (\WPOS\Core\Edition::allows('self_updater')) {
            register_rest_route(self::NAMESPACE, '/invalidate-update-cache', [
                'methods' => 'POST',
                'callback' => [$this, 'invalidateUpdateCache'],
                'permission_callback' => [$this, 'checkMcpPermission'],
            ]);
        }

        // Rotate the MCP API key (audit C2 / issue #144, step 1).
        // Authenticated with the CURRENT key or by a site admin — proving you
        // already hold the key is what entitles you to replace it.
        register_rest_route(self::NAMESPACE, '/mcp-key/rotate', [
            'methods' => 'POST',
            'callback' => [$this, 'rotateMcpKey'],
            'permission_callback' => [$this, 'checkAdminOrMcpPermission'],
        ]);

        // Revoke it outright — break-glass for a known-leaked key. Admin only:
        // a stolen key must not be usable to lock the real owner out.
        register_rest_route(self::NAMESPACE, '/mcp-key/revoke', [
            'methods' => 'POST',
            'callback' => [$this, 'revokeMcpKey'],
            'permission_callback' => [$this, 'checkAdminPermission'],
        ]);
    }

    /**
     * POST /mcp-key/rotate — issue a new MCP API key.
     *
     * The old key stops working the moment this returns, so the new key is
     * returned in the response body: the caller (the backend) must store it
     * immediately or it will lock itself out of this site. That is also why
     * this is the only endpoint in the plugin that returns a live credential.
     */
    public function rotateMcpKey(\WP_REST_Request $request): \WP_REST_Response {
        // Never through the site MCP bridge: it runs nested requests as an
        // administrator with the MCP key attached, so both permission checks
        // pass on a scoped token's behalf. The bridge's deny list is the first
        // guard; this is the one that does not depend on a route spelling.
        if (\WPOS\SiteMcp\RestBridge::inBridgeCall()) {
            return new \WP_REST_Response(['code' => 'wpos_not_over_mcp', 'message' => 'The MCP key can not be rotated over the site MCP.'], 403);
        }

        $previous = Security::getMcpApiKey();
        $newKey = Security::rotateMcpApiKey();
        if ($newKey instanceof \WP_Error) {
            // PG-001: no usable encryption key. Nothing was written and the
            // backend keeps the key it has; never hand it one we didn't store.
            return new \WP_REST_Response([
                'code' => $newKey->get_error_code(),
                'message' => $newKey->get_error_message(),
                'encryption_key' => Security::encryptionKeyState(),
            ], 409);
        }

        // Hand the new key to the backend straight away. Without this the
        // backend keeps the retired key and every tool call 401s until the
        // next licence activation happens to re-register.
        $reRegistered = \WPOS\Chat\Api::reRegisterMcpKey($newKey);

        return new \WP_REST_Response([
            'success' => true,
            'api_key' => $newKey,
            'fingerprint' => substr(hash('sha256', $newKey), 0, 12),
            'previous_fingerprint' => $previous !== '' ? substr(hash('sha256', $previous), 0, 12) : null,
            'backend_reregistered' => $reRegistered,
            'rotated_at' => gmdate('c'),
            'message' => $reRegistered
                ? 'MCP API key rotated and handed to the backend. The previous key is no longer accepted.'
                : 'MCP API key rotated, but the backend could not be re-registered (no licence/site id, or it was '
                    . 'unreachable). Store this key and re-register, or backend tool calls will fail.',
        ], 200);
    }

    /**
     * POST /mcp-key/revoke — delete the MCP API key.
     */
    public function revokeMcpKey(\WP_REST_Request $request): \WP_REST_Response {
        // Never through the site MCP bridge: it runs nested requests as an
        // administrator with the MCP key attached, so both permission checks
        // pass on a scoped token's behalf. The bridge's deny list is the first
        // guard; this is the one that does not depend on a route spelling.
        if (\WPOS\SiteMcp\RestBridge::inBridgeCall()) {
            return new \WP_REST_Response(['code' => 'wpos_not_over_mcp', 'message' => 'The MCP key can not be revoked over the site MCP.'], 403);
        }

        $had = Security::getMcpApiKey() !== '';
        Security::revokeMcpApiKey();

        return new \WP_REST_Response([
            'success' => true,
            'had_key' => $had,
            'revoked_at' => gmdate('c'),
            'message' => 'MCP API key revoked. Every MCP-authenticated route on this site is now closed '
                . 'until a new key is issued from the WPOS admin.',
        ], 200);
    }

    /**
     * Get basic health status
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function getHealth(WP_REST_Request $request): WP_REST_Response {
        $issues = HealthCheck::getStoredResults();
        $hasErrors = !empty($issues);

        // SECURITY: Do not expose version info on public endpoint
        return new WP_REST_Response([
            'status' => $hasErrors ? 'error' : 'ok',
            'plugin' => 'WPOS',
            'timestamp' => time(),
        ], $hasErrors ? 500 : 200);
    }

    /**
     * Get detailed health information
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function getDetailedHealth(WP_REST_Request $request): WP_REST_Response {
        $issues = HealthCheck::getStoredResults();
        $autoloadErrors = get_transient('wpos_autoload_errors');
        // The V4 compiler enabled but unable to write its output is an error:
        // every widget silently stays on the classic path otherwise.
        $atomic = \WPOS\Widget\Atomic::registry()->compilerHealth();
        $encryptionKey = Security::encryptionKeyState();

        return new WP_REST_Response([
            'status' => empty($issues) && empty($autoloadErrors) && $atomic['status'] !== 'output_unwritable' && !$encryptionKey['changed'] ? 'ok' : 'error',
            'plugin' => 'WPOS',
            'version' => WPOS_VERSION,
            // Which BUILD of that version this site is running. Two sites can
            // report the same version and still differ; this is what makes a
            // deployment traceable to a commit, and what a canary check reads
            // to confirm the new build actually landed.
            'build' => [
                'sha' => WPOS_BUILD_SHA,
                'built_at' => WPOS_BUILD_TIME,
                'ref' => WPOS_BUILD_REF,
                // Which backend this package was BUILT to talk to:
                // 'production' for a download from app.wpos.ai, 'dev' for one
                // from the dev app, 'source' for an unpackaged
                // checkout. Provenance, like the three fields above — the URL
                // a site actually ends up on is a setting, and stays in
                // Settings rather than being disclosed here, where a bare
                // machine key can read it.
                'env' => WPOS_BUILD_ENV,
            ],
            'environment' => [
                'php_version' => PHP_VERSION,
                'wordpress_version' => get_bloginfo('version'),
                'gutenberg_active' => function_exists('register_block_type'),
                'elementor_active' => did_action('elementor/loaded'),
                'elementor_version' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
                'elementor_layout_mode' => \WPOS\Elementor\PageHelper::isFlexboxContainerActive() ? 'flexbox_container' : 'section_column',
            ],
            'settings' => [
                'preferred_editor' => \WPOS\Chat\Settings::getPreferredEditor(),
            ],
            'health_check' => [
                'issues' => $issues ?: [],
                'issues_count' => count($issues ?: []),
            ],
            'atomic_compiler' => $atomic,
            // PG-001: the site's encryption key changed under encrypted data
            // (snippet code, MCP/licence keys). `changed` + a message; never
            // the key or its fingerprint.
            'encryption_key' => $encryptionKey,
            'autoloader' => [
                'errors' => $autoloadErrors ?: [],
                'errors_count' => count($autoloadErrors ?: []),
            ],
            'paths' => [
                'plugin_path' => WPOS_PATH,
                'plugin_url' => WPOS_URL,
            ],
            'timestamp' => time(),
        ]);
    }

    /**
     * Run health check and store results
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function runHealthCheck(WP_REST_Request $request): WP_REST_Response {
        // Run the health check
        $issues = HealthCheck::run();

        // Store results
        HealthCheck::storeResults($issues);

        // Clear autoload errors (they'll be re-detected if still present)
        delete_transient('wpos_autoload_errors');

        $hasErrors = !empty($issues);

        return new WP_REST_Response([
            'status' => $hasErrors ? 'error' : 'ok',
            'message' => $hasErrors ? 'Health check found issues' : 'Health check passed',
            'issues' => $issues,
            'issues_count' => count($issues),
            'timestamp' => time(),
        ], $hasErrors ? 200 : 200); // Always 200 for successful check execution
    }

    /**
     * Invalidate the plugin update cache so the site sees a new release immediately.
     * Called by the backend server after publishing a new release.
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function invalidateUpdateCache(WP_REST_Request $request): WP_REST_Response {
        delete_transient('wpos_update_check');
        delete_site_transient('update_plugins');

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Update cache invalidated',
        ], 200);
    }

    /**
     * Check if user has admin permission
     *
     * @return bool True if user can manage options
     */
    public function checkAdminPermission(): bool {
        return current_user_can('manage_options');
    }

    /**
     * Check if user has admin permission OR valid MCP API key
     *
     * @param WP_REST_Request $request Request object
     * @return bool|WP_Error
     */
    public function checkAdminOrMcpPermission(WP_REST_Request $request) {
        // Allow admin access
        if (current_user_can('manage_options')) {
            return true;
        }

        // Fall back to MCP API key check
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        return Security::mcpKeyNotProvisioned($request)
            ?: new WP_Error('unauthorized', 'Admin access or valid API key required', ['status' => 401]);
    }

    /**
     * Check MCP API key permission (for backend server requests)
     *
     * @param WP_REST_Request $request Request object
     * @return bool|WP_Error
     */
    public function checkMcpPermission(WP_REST_Request $request) {
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (empty($apiKey)) {
            return new WP_Error('missing_key', 'API key required', ['status' => 401]);
        }

        $storedKey = Security::getMcpApiKey();
        if (empty($storedKey) || !hash_equals($storedKey, $apiKey)) {
            // Deliberately NOT Security::mcpKeyNotProvisioned() here, unlike
            // every other copy. This branch's 403 is a contract with the
            // backend, which retries on 401 and gives up on 403 — pinned by
            // HealthOptimizationTest (e). Handing it the actionable 401 would
            // quietly turn "stop asking" into "keep retrying" against a site
            // that cannot recover until an admin opens the chat page. Worth
            // doing, probably, but it is a backend-behaviour change and does
            // not belong in a diagnostics fix.
            return new WP_Error('invalid_key', 'Invalid API key', ['status' => 403]);
        }

        return true;
    }
}
