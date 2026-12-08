<?php
/**
 * Component REST Endpoints
 *
 * Provides REST API endpoints for component CRUD operations.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Component\ComponentRepository;
use WPOS\Chat\Security;
use WPOS\Security\DomainLock;

/**
 * REST API endpoints for component operations
 */
class ComponentEndpoints {

    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    private ComponentRepository $repository;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = new ComponentRepository();
    }

    /**
     * Register the REST API routes
     */
    public function register(): void {
        $this->registerRoutes();
    }

    /**
     * Register all component routes
     */
    public function registerRoutes(): void {
        // Component CRUD
        register_rest_route(self::NAMESPACE, '/components', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listComponents'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createComponent'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/components/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getComponent'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateComponent'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteComponent'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Checksums for sync
        register_rest_route(self::NAMESPACE, '/components/checksums', [
            'methods' => 'GET',
            'callback' => [$this, 'getChecksums'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Component name check
        register_rest_route(self::NAMESPACE, '/components/name-exists', [
            'methods' => 'GET',
            'callback' => [$this, 'checkNameExists'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Get components by type
        register_rest_route(self::NAMESPACE, '/components/type/(?P<type>[a-z]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getByType'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Component preview (render with sample data)
        register_rest_route(self::NAMESPACE, '/components/(?P<id>\d+)/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'previewComponent'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Check API permission
     *
     * @param \WP_REST_Request $request Request object
     * @return bool|\WP_Error True if authorized, WP_Error if not
     */
    public function checkPermission(\WP_REST_Request $request) {
        $method = $request->get_method();

        // FEATURE-GATING: POST/PUT/DELETE require valid license + domain lock
        if (in_array($method, ['POST', 'PUT', 'DELETE'])) {
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required_ai',
                    'Creating and modifying components requires a valid license.',
                    ['status' => 402]
                );
            }

            $domainCheck = DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_component_modification', [
                    'code'   => $domainCheck['code'],
                    'ip'     => Security::getClientIp(),
                    'method' => $method,
                ]);

                return new \WP_Error(
                    'domain_lock_failed',
                    $domainCheck['message'],
                    ['status' => 403]
                );
            }
        }

        // Check for API key (MCP server requests)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
            return Security::mcpKeyNotProvisioned($request) ?: new \WP_Error(
                'unauthorized',
                'Invalid API key',
                ['status' => 401]
            );
        }

        // Check for WordPress nonce (admin UI requests)
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // WordPress user authentication
        if (current_user_can('manage_options')) {
            return true;
        }

        return new \WP_Error(
            'unauthorized',
            'You must be logged in with admin privileges',
            ['status' => 401]
        );
    }

    /**
     * List all components
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function listComponents(\WP_REST_Request $request): \WP_REST_Response {
        $components = $this->repository->getAll();

        // Return summary without full template content for listing
        $summary = array_map(function ($component) {
            return [
                'id' => $component['id'],
                'name' => $component['name'],
                'title' => $component['title'],
                'description' => $component['description'],
                'type' => $component['type'],
                'is_system' => $component['is_system'],
                'is_active' => $component['is_active'],
                'checksum' => $component['checksum'],
                'created_at' => $component['created_at'],
                'updated_at' => $component['updated_at'],
            ];
        }, $components);

        return new \WP_REST_Response([
            'components' => $summary,
            'total' => count($components),
        ], 200);
    }

    /**
     * Get a single component
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function getComponent(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $component = $this->repository->find($id);

        if (!$component) {
            return new \WP_Error(
                'not_found',
                'Component not found',
                ['status' => 404]
            );
        }

        return new \WP_REST_Response($component, 200);
    }

    /**
     * Create a new component
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function createComponent(\WP_REST_Request $request) {
        $data = $request->get_json_params();

        // Validate required fields
        if (empty($data['name'])) {
            return new \WP_Error(
                'missing_field',
                'Component name is required',
                ['status' => 400]
            );
        }

        if (empty($data['title'])) {
            return new \WP_Error(
                'missing_field',
                'Component title is required',
                ['status' => 400]
            );
        }

        // Validate name format
        if (!preg_match('/^[a-z][a-z0-9_]{2,49}$/', $data['name'])) {
            return new \WP_Error(
                'invalid_name',
                'Component name must be lowercase with underscores, 3-50 characters',
                ['status' => 400]
            );
        }

        // Validate type
        $validTypes = ['primitive', 'molecule', 'organism'];
        if (!empty($data['type']) && !in_array($data['type'], $validTypes, true)) {
            return new \WP_Error(
                'invalid_type',
                'Component type must be: primitive, molecule, or organism',
                ['status' => 400]
            );
        }

        // Check for duplicate name
        if ($this->repository->nameExists($data['name'])) {
            return new \WP_Error(
                'duplicate_name',
                'A component with this name already exists',
                ['status' => 409]
            );
        }

        // Create the component
        $id = $this->repository->create([
            'name' => $data['name'],
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'type' => $data['type'] ?? 'primitive',
            'html_template' => $data['html_template'] ?? '',
            'css_template' => $data['css_template'] ?? '',
            'props' => $data['props'] ?? [],
            'checksum' => $data['checksum'] ?? null,
            'is_system' => $data['is_system'] ?? false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        if ($id === false) {
            return new \WP_Error(
                'create_failed',
                'Failed to create component',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'component_id' => $id,
            'message' => 'Component created successfully',
        ], 201);
    }

    /**
     * Update a component
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function updateComponent(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $data = $request->get_json_params();

        // Check if component exists
        $component = $this->repository->find($id);
        if (!$component) {
            return new \WP_Error(
                'not_found',
                'Component not found',
                ['status' => 404]
            );
        }

        // Cannot modify name of system components
        if ($component['is_system'] && !empty($data['name']) && $data['name'] !== $component['name']) {
            return new \WP_Error(
                'cannot_rename_system',
                'Cannot rename system components',
                ['status' => 400]
            );
        }

        // Whitelist allowed fields
        // The repository (and the sync client) speak title/type/html_template/
        // css_template/props. The legacy names below were the only ones
        // whitelisted here, so a PUT from sync_components returned 200 and
        // silently changed nothing but the description.
        $allowedFields = ['name', 'title', 'type', 'description', 'category', 'html_template', 'css_template', 'props', 'html', 'css', 'js', 'controls', 'preview', 'status', 'version'];
        $data = array_intersect_key($data, array_flip($allowedFields));

        // Same type rule create applies.
        if (isset($data['type']) && !in_array($data['type'], ['primitive', 'molecule', 'organism'], true)) {
            return new \WP_Error(
                'invalid_type',
                'Component type must be: primitive, molecule, or organism',
                ['status' => 400]
            );
        }

        // Update the component
        $result = $this->repository->update($id, $data);

        if (!$result) {
            return new \WP_Error(
                'update_failed',
                'Failed to update component',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Component updated successfully',
        ], 200);
    }

    /**
     * Delete a component
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function deleteComponent(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');

        // Check if component exists
        $component = $this->repository->find($id);
        if (!$component) {
            return new \WP_Error(
                'not_found',
                'Component not found',
                ['status' => 404]
            );
        }

        // Cannot delete system components
        if ($component['is_system']) {
            return new \WP_Error(
                'cannot_delete_system',
                'Cannot delete system components',
                ['status' => 400]
            );
        }

        $result = $this->repository->delete($id);

        if (!$result) {
            return new \WP_Error(
                'delete_failed',
                'Failed to delete component',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Component deleted successfully',
        ], 200);
    }

    /**
     * Get checksums for all components
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getChecksums(\WP_REST_Request $request): \WP_REST_Response {
        $checksums = $this->repository->getAllChecksums();

        return new \WP_REST_Response($checksums, 200);
    }

    /**
     * Check if a component name exists
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function checkNameExists(\WP_REST_Request $request): \WP_REST_Response {
        $name = $request->get_param('name');
        $excludeId = $request->get_param('exclude_id');

        if (empty($name)) {
            return new \WP_REST_Response([
                'error' => 'Name parameter is required',
            ], 400);
        }

        $exists = $this->repository->nameExists(
            $name,
            $excludeId ? (int) $excludeId : null
        );

        return new \WP_REST_Response([
            'exists' => $exists,
        ], 200);
    }

    /**
     * Get components by type
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function getByType(\WP_REST_Request $request) {
        $type = $request->get_param('type');

        $validTypes = ['primitive', 'molecule', 'organism'];
        if (!in_array($type, $validTypes, true)) {
            return new \WP_Error(
                'invalid_type',
                'Type must be: primitive, molecule, or organism',
                ['status' => 400]
            );
        }

        $components = $this->repository->getByType($type);

        return new \WP_REST_Response([
            'components' => $components,
            'type' => $type,
            'total' => count($components),
        ], 200);
    }

    /**
     * Preview a component with sample props
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function previewComponent(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $data = $request->get_json_params();

        $component = $this->repository->find($id);
        if (!$component) {
            return new \WP_Error(
                'not_found',
                'Component not found',
                ['status' => 404]
            );
        }

        // Get props from request or use defaults
        $props = $data['props'] ?? [];

        // Merge with default props from schema
        $defaultProps = $this->extractDefaultProps($component['props']);
        $mergedProps = array_merge($defaultProps, $props);

        try {
            // Render the component using Twig
            $twig = new \WPOS\Template\TwigEngine();
            $html = $twig->render(
                'component_preview',
                $component['html_template'],
                ['props' => $mergedProps]
            );

            return new \WP_REST_Response([
                'success' => true,
                'html' => $html,
                'css' => $component['css_template'],
                'props_used' => $mergedProps,
            ], 200);
        } catch (\Exception $e) {
            return new \WP_Error(
                'render_failed',
                'Failed to render component: ' . $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    /**
     * Extract default values from props schema
     *
     * @param array $propsSchema Props schema
     * @return array Default props
     */
    private function extractDefaultProps(array $propsSchema): array {
        $defaults = [];
        foreach ($propsSchema as $name => $definition) {
            if (isset($definition['default'])) {
                $defaults[$name] = $definition['default'];
            }
        }
        return $defaults;
    }
}
