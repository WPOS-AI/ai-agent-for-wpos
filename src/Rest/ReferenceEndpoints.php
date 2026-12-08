<?php
/**
 * REST Endpoints for Reference Data
 *
 * Exposes dynamic reference data (datasources, control types, etc.)
 * to the backend MCP servers.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Core\Plugin;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\Chat\Security;

/**
 * Reference data REST endpoints
 */
class ReferenceEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;

    /**
     * Register the REST API routes.
     * Note: This should be called during rest_api_init action.
     */
    public function register(): void
    {
        // Call registerRoutes directly since we're already inside rest_api_init
        $this->registerRoutes();
    }

    /**
     * Register all reference routes.
     */
    public function registerRoutes(): void
    {
        // Get all datasource types with their full schemas
        register_rest_route(self::NAMESPACE, '/reference/datasource-types', [
            'methods' => 'GET',
            'callback' => [$this, 'getDatasourceTypes'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Get all registered post types
        register_rest_route(self::NAMESPACE, '/reference/post-types', [
            'methods' => 'GET',
            'callback' => [$this, 'getPostTypes'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Get all taxonomies
        register_rest_route(self::NAMESPACE, '/reference/taxonomies', [
            'methods' => 'GET',
            'callback' => [$this, 'getTaxonomies'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Get all navigation menus
        register_rest_route(self::NAMESPACE, '/reference/menus', [
            'methods' => 'GET',
            'callback' => [$this, 'getMenus'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Check if the request is authorized.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // SECURITY: AI reference features require valid license
        if (!Security::hasValidLicense()) {
            return new \WP_Error(
                'license_required',
                'This AI-powered feature requires a valid WPOS license.',
                ['status' => 402]
            );
        }

        // SECURITY: Verify domain lock
        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']) {
            Security::logEvent('domain_lock_blocked_reference', [
                'code' => $domainCheck['code'],
                'ip' => Security::getClientIp(),
            ]);

            return new \WP_Error(
                'domain_lock_failed',
                $domainCheck['message'],
                ['status' => 403]
            );
        }

        // Check for API key
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Check for signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /**
     * Verify a signed request token from the backend
     */
    private function verifyRequestToken(string $token): bool
    {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded || !isset($decoded['timestamp'], $decoded['nonce'], $decoded['signature'])) {
                return false;
            }

            // Check token age (max 5 minutes)
            $age = time() - (int)$decoded['timestamp'];
            if ($age < 0 || $age > 300) {
                return false;
            }

            // Verify signature
            $siteId = get_option('wpos_site_id', '');
            $mcpApiKey = Security::getMcpApiKey();

            if (empty($mcpApiKey)) {
                return false;
            }

            $expectedSignature = hash_hmac(
                'sha256',
                $decoded['timestamp'] . $decoded['nonce'] . $siteId,
                $mcpApiKey
            );

            if (!hash_equals($expectedSignature, (string) $decoded['signature'])) {
                return false;
            }

            // Replay defense: a nonce is accepted only once per window (audit M5).
            return \WPOS\Rest\RequestNonceGuard::claim((string) $decoded['nonce']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get all registered datasource types with their full schemas.
     */
    public function getDatasourceTypes(\WP_REST_Request $request): \WP_REST_Response
    {
        $registry = Plugin::instance()->get(DataSourceRegistry::class);
        $sources = $registry->getAll();

        $result = [];
        foreach ($sources as $type => $source) {
            $result[$type] = [
                'type' => $source->getType(),
                'label' => $source->getLabel(),
                'description' => $source->getDescription(),
                'available_fields' => $source->getAvailableFields(),
                'config_schema' => $source->getConfigSchema(),
            ];
        }

        return new \WP_REST_Response([
            'data_sources' => $result,
        ]);
    }

    /**
     * Get all registered post types.
     */
    public function getPostTypes(\WP_REST_Request $request): \WP_REST_Response
    {
        $postTypes = get_post_types(['public' => true], 'objects');

        $result = [];
        foreach ($postTypes as $postType) {
            $result[$postType->name] = [
                'name' => $postType->name,
                'label' => $postType->labels->name,
                'singular_label' => $postType->labels->singular_name,
                'hierarchical' => $postType->hierarchical,
                'has_archive' => $postType->has_archive,
                'supports' => get_all_post_type_supports($postType->name),
                'taxonomies' => get_object_taxonomies($postType->name),
            ];
        }

        return new \WP_REST_Response([
            'post_types' => $result,
        ]);
    }

    /**
     * Get all taxonomies.
     */
    public function getTaxonomies(\WP_REST_Request $request): \WP_REST_Response
    {
        $taxonomies = get_taxonomies(['public' => true], 'objects');

        $result = [];
        foreach ($taxonomies as $taxonomy) {
            $result[$taxonomy->name] = [
                'name' => $taxonomy->name,
                'label' => $taxonomy->labels->name,
                'singular_label' => $taxonomy->labels->singular_name,
                'hierarchical' => $taxonomy->hierarchical,
                'object_types' => $taxonomy->object_type,
            ];
        }

        return new \WP_REST_Response([
            'taxonomies' => $result,
        ]);
    }

    /**
     * Get all navigation menus.
     */
    public function getMenus(\WP_REST_Request $request): \WP_REST_Response
    {
        $menus = wp_get_nav_menus();

        $result = [];
        foreach ($menus as $menu) {
            $result[$menu->slug] = [
                'id' => $menu->term_id,
                'name' => $menu->name,
                'slug' => $menu->slug,
                'count' => $menu->count,
            ];
        }

        // Also get menu locations
        $locations = get_registered_nav_menus();
        $assignedLocations = get_nav_menu_locations();

        return new \WP_REST_Response([
            'menus' => $result,
            'locations' => $locations,
            'assigned_locations' => $assignedLocations,
        ]);
    }
}
