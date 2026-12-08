<?php
/**
 * Template REST Endpoints
 *
 * Provides REST API endpoints for template CRUD operations.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Template\TemplateRepository;
use WPOS\Chat\Security;
use WPOS\Security\DomainLock;

/**
 * REST API endpoints for template operations
 */
class TemplateEndpoints {

    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    private TemplateRepository $repository;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = new TemplateRepository();
    }

    /**
     * Register the REST API routes
     */
    public function register(): void {
        $this->registerRoutes();
    }

    /**
     * Register all template routes
     */
    public function registerRoutes(): void {
        // Template CRUD
        register_rest_route(self::NAMESPACE, '/templates', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listTemplates'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/templates/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Template operations
        register_rest_route(self::NAMESPACE, '/templates/(?P<id>\d+)/activate', [
            'methods' => 'POST',
            'callback' => [$this, 'activateTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Checksums for sync
        register_rest_route(self::NAMESPACE, '/templates/checksums', [
            'methods' => 'GET',
            'callback' => [$this, 'getChecksums'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Template name check
        register_rest_route(self::NAMESPACE, '/templates/name-exists', [
            'methods' => 'GET',
            'callback' => [$this, 'checkNameExists'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Get templates by type
        register_rest_route(self::NAMESPACE, '/templates/type/(?P<type>[a-z]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getByType'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Active template by type (public for frontend)
        register_rest_route(self::NAMESPACE, '/templates/active/(?P<type>[a-z]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getActiveByType'],
            'permission_callback' => '__return_true',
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
                    'Creating and modifying templates requires a valid license.',
                    ['status' => 402]
                );
            }

            $domainCheck = DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_template_modification', [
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
     * List all templates
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function listTemplates(\WP_REST_Request $request): \WP_REST_Response {
        $templates = $this->repository->getAll();

        // Return summary without full template content for listing
        $summary = array_map(function ($template) {
            return [
                'id' => $template['id'],
                'name' => $template['name'],
                'title' => $template['title'],
                'description' => $template['description'],
                'type' => $template['type'],
                'page_id' => $template['page_id'],
                'is_active' => $template['is_active'],
                'checksum' => $template['checksum'],
                'created_at' => $template['created_at'],
                'updated_at' => $template['updated_at'],
            ];
        }, $templates);

        return new \WP_REST_Response([
            'templates' => $summary,
            'total' => count($templates),
        ], 200);
    }

    /**
     * Get a single template
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function getTemplate(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $template = $this->repository->find($id);

        if (!$template) {
            return new \WP_Error(
                'not_found',
                'Template not found',
                ['status' => 404]
            );
        }

        return new \WP_REST_Response($template, 200);
    }

    /**
     * Create a new template
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function createTemplate(\WP_REST_Request $request) {
        $data = $request->get_json_params();

        // Validate required fields
        if (empty($data['name'])) {
            return new \WP_Error(
                'missing_field',
                'Template name is required',
                ['status' => 400]
            );
        }

        if (empty($data['title'])) {
            return new \WP_Error(
                'missing_field',
                'Template title is required',
                ['status' => 400]
            );
        }

        // Validate name format
        if (!preg_match('/^[a-z][a-z0-9_]{2,49}$/', $data['name'])) {
            return new \WP_Error(
                'invalid_name',
                'Template name must be lowercase with underscores, 3-50 characters',
                ['status' => 400]
            );
        }

        // Validate type
        $validTypes = ['header', 'footer', 'single', 'archive'];
        if (!empty($data['type']) && !in_array($data['type'], $validTypes, true)) {
            return new \WP_Error(
                'invalid_type',
                'Template type must be: header, footer, single, or archive',
                ['status' => 400]
            );
        }

        // Check for duplicate name
        if ($this->repository->nameExists($data['name'])) {
            return new \WP_Error(
                'duplicate_name',
                'A template with this name already exists',
                ['status' => 409]
            );
        }

        // Create the template
        $id = $this->repository->create([
            'name' => $data['name'],
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'type' => $data['type'] ?? 'header',
            'html_template' => $data['html_template'] ?? '',
            'css_template' => $data['css_template'] ?? '',
            'display' => $data['display'] ?? [],
            'options' => $data['options'] ?? [],
            'checksum' => $data['checksum'] ?? null,
            'is_active' => $data['is_active'] ?? false,
        ]);

        if ($id === false) {
            return new \WP_Error(
                'create_failed',
                'Failed to create template',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'template_id' => $id,
            'message' => 'Template created successfully',
        ], 201);
    }

    /**
     * Update a template
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function updateTemplate(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $data = $request->get_json_params();

        // Check if template exists
        $template = $this->repository->find($id);
        if (!$template) {
            return new \WP_Error(
                'not_found',
                'Template not found',
                ['status' => 404]
            );
        }

        // Update the template
        $result = $this->repository->update($id, $data);

        if (!$result) {
            return new \WP_Error(
                'update_failed',
                'Failed to update template',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Template updated successfully',
        ], 200);
    }

    /**
     * Delete a template
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function deleteTemplate(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');

        // Check if template exists
        $template = $this->repository->find($id);
        if (!$template) {
            return new \WP_Error(
                'not_found',
                'Template not found',
                ['status' => 404]
            );
        }

        // Cannot delete active template
        if ($template['is_active']) {
            return new \WP_Error(
                'cannot_delete_active',
                'Cannot delete an active template. Deactivate it first.',
                ['status' => 400]
            );
        }

        $result = $this->repository->delete($id);

        if (!$result) {
            return new \WP_Error(
                'delete_failed',
                'Failed to delete template',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Template deleted successfully',
        ], 200);
    }

    /**
     * Activate a template
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function activateTemplate(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');

        // Check if template exists
        $template = $this->repository->find($id);
        if (!$template) {
            return new \WP_Error(
                'not_found',
                'Template not found',
                ['status' => 404]
            );
        }

        $result = $this->repository->activate($id);

        if (!$result) {
            return new \WP_Error(
                'activate_failed',
                'Failed to activate template',
                ['status' => 500]
            );
        }

        // Nothing renders the templates table on the front end (PG-040): the flag is stored, but
        // say so, so no client reports a live header/footer/single/archive that visitors never see.
        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Template marked active. Note: site templates are not rendered on the front end yet.',
            'page_id' => $template['page_id'],
            'rendered' => false,
            'warning' => 'Site templates (header, footer, single, archive) are stored but not rendered on the front end. '
                . 'Use the CPT single/archive template mapping (cpt-templates) or the site header/footer instead.',
        ], 200);
    }

    /**
     * Get checksums for all templates
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getChecksums(\WP_REST_Request $request): \WP_REST_Response {
        $checksums = $this->repository->getAllChecksums();

        return new \WP_REST_Response($checksums, 200);
    }

    /**
     * Check if a template name exists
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
     * Get templates by type
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function getByType(\WP_REST_Request $request) {
        $type = $request->get_param('type');

        $validTypes = ['header', 'footer', 'single', 'archive'];
        if (!in_array($type, $validTypes, true)) {
            return new \WP_Error(
                'invalid_type',
                'Type must be: header, footer, single, or archive',
                ['status' => 400]
            );
        }

        $templates = $this->repository->getByType($type);

        return new \WP_REST_Response([
            'templates' => $templates,
            'type' => $type,
            'total' => count($templates),
        ], 200);
    }

    /**
     * Get active template by type (public endpoint)
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getActiveByType(\WP_REST_Request $request): \WP_REST_Response {
        $type = $request->get_param('type');

        $validTypes = ['header', 'footer', 'single', 'archive'];
        if (!in_array($type, $validTypes, true)) {
            return new \WP_REST_Response([
                'active' => false,
                'template' => null,
                'error' => 'Invalid type',
            ], 400);
        }

        $template = $this->repository->getActiveByType($type);

        if (!$template) {
            return new \WP_REST_Response([
                'active' => false,
                'template' => null,
            ], 200);
        }

        // Return template content for rendering
        return new \WP_REST_Response([
            'active' => true,
            'template' => [
                'id' => $template['id'],
                'name' => $template['name'],
                'title' => $template['title'],
                'type' => $template['type'],
                'html_template' => $template['html_template'],
                'css_template' => $template['css_template'],
                'options' => $template['options'],
            ],
        ], 200);
    }
}
