<?php
namespace WPOS\BuilderBridge\Auth;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

/**
 * Authenticates Builder Bridge REST requests.
 *
 * Mirrors the auth pattern used by WidgetEndpoints / WpEndpoints / SnippetEndpoints:
 * - API key match (via Security::getMcpApiKey() — single source of truth) OR
 *   a wp_rest nonce + manage_options.
 * - Mutating methods (POST/PUT/PATCH/DELETE) additionally require a valid
 *   license and a passing domain-lock check, since these are AI-driven
 *   operations gated to licensed users.
 *
 * No re-implementation of decrypt logic — delegates to Chat\Security so the
 * encryption fallback key, legacy IV, and migration paths stay in one place.
 */
class ApiKeyAuth {

    /**
     * Verify an incoming REST request.
     * Returns true on success, WP_Error on failure.
     */
    public static function verify( \WP_REST_Request $request ): bool|\WP_Error {
        $method = $request->get_method();
        $isMutating = \in_array( $method, [ 'POST', 'PUT', 'PATCH', 'DELETE' ], true );

        // Auth: API key (production path) OR wp_rest nonce + admin (manual testing).
        $authed = false;

        // The site MCP bridge injects the MCP key into every nested request, so
        // a key-authenticated bridge write would be reachable from any scoped
        // token. RestBridge also lists this namespace as forbidden; this refusal
        // does not depend on how the route was spelled to get here.
        if ( \WPOS\SiteMcp\RestBridge::inBridgeCall() ) {
            return new \WP_Error(
                'wpcbridge_forbidden',
                'The builder bridge is not reachable over MCP.',
                [ 'status' => 403 ]
            );
        }

        $provided = $request->get_header( 'X-MCP-API-Key' );
        if ( ! empty( $provided ) ) {
            $stored = Security::getMcpApiKey();
            if ( ! empty( $stored ) && \hash_equals( $stored, $provided ) ) {
                $authed = true;
            }
        }

        if ( ! $authed ) {
            $nonce = $request->get_header( 'X-WP-Nonce' );
            if ( $nonce && \wp_verify_nonce( $nonce, 'wp_rest' ) && \current_user_can( 'manage_options' ) ) {
                $authed = true;
            }
        }

        if ( ! $authed ) {
            return new \WP_Error(
                'wpcbridge_unauthorized',
                'Invalid or missing MCP API key.',
                [ 'status' => 401 ]
            );
        }

        // Mutating methods carry the same license + domain-lock gate that
        // WidgetEndpoints applies — Builder Bridge edits are AI-driven and
        // shouldn't run on unlicensed or unlocked sites.
        if ( $isMutating ) {
            if ( ! Security::hasValidLicense() ) {
                return new \WP_Error(
                    'wpcbridge_license_required',
                    'Builder Bridge editing requires a valid WPOS license.',
                    [ 'status' => 402 ]
                );
            }

            if ( \class_exists( '\\WPOS\\Security\\DomainLock' ) ) {
                $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
                if ( ! $domainCheck['valid'] ) {
                    return new \WP_Error(
                        'wpcbridge_domain_locked',
                        $domainCheck['message'] ?? 'Domain lock check failed.',
                        [ 'status' => 403 ]
                    );
                }
            }
        }

        return true;
    }

    /**
     * Permission callback for register_rest_route().
     */
    public static function permissionCallback( \WP_REST_Request $request ): bool|\WP_Error {
        return self::verify( $request );
    }
}
