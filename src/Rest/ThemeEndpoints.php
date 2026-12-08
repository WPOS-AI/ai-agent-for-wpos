<?php
/**
 * Theme REST Endpoints
 *
 * Provides REST API endpoints for theme CRUD operations.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Fonts\GoogleFontsSelfHost;
use WPOS\Theme\DesignSystemCollector;
use WPOS\Theme\ThemeProvider;
use WPOS\Theme\ThemeRepository;
use WPOS\Chat\Security;

/**
 * REST API endpoints for theme operations
 */
class ThemeEndpoints {

    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    private ThemeRepository $repository;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = new ThemeRepository();
    }

    /**
     * Register the REST API routes
     */
    public function register(): void {
        $this->registerRoutes();
    }

    /**
     * Register all theme routes
     */
    public function registerRoutes(): void {
        // Theme CRUD
        register_rest_route(self::NAMESPACE, '/themes', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listThemes'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createTheme'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/themes/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getTheme'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateTheme'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteTheme'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Theme operations
        register_rest_route(self::NAMESPACE, '/themes/(?P<id>\d+)/activate', [
            'methods' => 'POST',
            'callback' => [$this, 'activateTheme'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Checksums for sync
        register_rest_route(self::NAMESPACE, '/themes/checksums', [
            'methods' => 'GET',
            'callback' => [$this, 'getChecksums'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Active theme (public endpoint)
        register_rest_route(self::NAMESPACE, '/themes/active', [
            'methods' => 'GET',
            'callback' => [$this, 'getActiveTheme'],
            'permission_callback' => '__return_true', // Public access for frontend
        ]);

        // The site's branding as one object, for the Command Center's Design System
        register_rest_route(self::NAMESPACE, '/design-system', [
            'methods' => 'GET',
            'callback' => [$this, 'getDesignSystem'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Theme name check
        register_rest_route(self::NAMESPACE, '/themes/name-exists', [
            'methods' => 'GET',
            'callback' => [$this, 'checkNameExists'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Sync build from workspace container
        register_rest_route(self::NAMESPACE, '/themes/sync-build', [
            'methods' => 'POST',
            'callback' => [$this, 'syncBuild'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Self-host the theme's Google Fonts in the WordPress Fonts Library (PG-049).
        // Dry run unless dry_run: false.
        register_rest_route(self::NAMESPACE, '/themes/self-host-fonts', [
            'methods' => 'POST',
            'callback' => [$this, 'selfHostFonts'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Check API permission. Every theme route (CRUD, activate, sync-build,
     * self-host-fonts) runs locally and never calls the WPOS service, so none
     * is licence-gated (WordPress.org guideline 5); auth is still required.
     *
     * @param \WP_REST_Request $request Request object
     * @return bool|\WP_Error True if authorized, WP_Error if not
     */
    public function checkPermission(\WP_REST_Request $request) {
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
     * List all themes
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function listThemes(\WP_REST_Request $request): \WP_REST_Response {
        $themes = $this->repository->getAll();

        // Return summary without full CSS content for listing
        $summary = array_map(function ($theme) {
            return [
                'id' => $theme['id'],
                'name' => $theme['name'],
                'title' => $theme['title'],
                'description' => $theme['description'],
                'preset' => $theme['preset'],
                'is_active' => $theme['is_active'],
                'checksum' => $theme['checksum'],
                'created_at' => $theme['created_at'],
                'updated_at' => $theme['updated_at'],
            ];
        }, $themes);

        return new \WP_REST_Response([
            'themes' => $summary,
            'total' => count($themes),
        ], 200);
    }

    /**
     * Get a single theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function getTheme(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $theme = $this->repository->find($id);

        if (!$theme) {
            return new \WP_Error(
                'not_found',
                'Theme not found',
                ['status' => 404]
            );
        }

        return new \WP_REST_Response($theme, 200);
    }

    /**
     * Create a new theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function createTheme(\WP_REST_Request $request) {
        $data = $request->get_json_params();

        // Validate required fields
        if (empty($data['name'])) {
            return new \WP_Error(
                'missing_field',
                'Theme name is required',
                ['status' => 400]
            );
        }

        if (empty($data['title'])) {
            return new \WP_Error(
                'missing_field',
                'Theme title is required',
                ['status' => 400]
            );
        }

        // Validate name format
        if (!preg_match('/^[a-z][a-z0-9_]{2,49}$/', $data['name'])) {
            return new \WP_Error(
                'invalid_name',
                'Theme name must be lowercase with underscores, 3-50 characters',
                ['status' => 400]
            );
        }

        // Check for duplicate name
        if ($this->repository->nameExists($data['name'])) {
            return new \WP_Error(
                'duplicate_name',
                'A theme with this name already exists',
                ['status' => 409]
            );
        }

        // Create the theme
        $id = $this->repository->create([
            'name' => $data['name'],
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'preset' => $data['preset'] ?? 'minimal',
            'tokens_css' => $data['tokens_css'] ?? '',
            'custom_css' => $data['custom_css'] ?? '',
            'tokens' => $data['tokens'] ?? [],
            'checksum' => $data['checksum'] ?? null,
            'is_active' => $data['is_active'] ?? false,
        ]);

        if ($id === false) {
            return new \WP_Error(
                'create_failed',
                'Failed to create theme',
                ['status' => 500]
            );
        }

        $response = [
            'success' => true,
            'theme_id' => $id,
            'message' => 'Theme created successfully',
        ];
        $warnings = ThemeProvider::fontImportWarnings($data['tokens_css'] ?? '', $data['custom_css'] ?? '');
        if ($warnings) {
            $response['warnings'] = $warnings;
        }

        return new \WP_REST_Response($response, 201);
    }

    /**
     * POST /themes/self-host-fonts — download the Google Fonts the theme names
     * (or `families`) into the WordPress Fonts Library and, with
     * remove_imports, drop the theme's fonts.googleapis.com @import once every
     * family it loads is self-hosted. Dry run by default.
     *
     * Body: theme_id?, families?, weights?, styles?, subsets?, dry_run? (true),
     * remove_imports? (false).
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function selfHostFonts(\WP_REST_Request $request) {
        $args = $request->get_json_params();
        if (!is_array($args) || !$args) {
            $args = $request->get_params();
        }
        unset($args['id']);

        $themeId = (int) ($args['theme_id'] ?? 0);
        $theme = $themeId > 0 ? $this->repository->find($themeId) : $this->repository->getActive();
        if ($themeId > 0 && !$theme) {
            return new \WP_Error('not_found', 'Theme not found', ['status' => 404]);
        }

        $result = (new GoogleFontsSelfHost())->run($args, $theme);
        if ($theme) {
            $result['theme'] = ['id' => (int) $theme['id'], 'name' => (string) $theme['name']];
        }

        if (!empty($result['theme_update']) && $theme) {
            if ($this->repository->update((int) $theme['id'], $result['theme_update'])) {
                $result['theme_css_updated'] = true;
            } else {
                $result['theme_css_updated'] = false;
                $result['warnings'][] = 'The fonts are self-hosted, but the theme CSS could not be saved, so its Google Fonts @import is still there.';
            }
        }
        unset($result['theme_update']);

        return new \WP_REST_Response($result, isset($result['code']) ? 400 : 200);
    }

    /**
     * Update a theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function updateTheme(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');
        $data = $request->get_json_params();

        // Check if theme exists
        $theme = $this->repository->find($id);
        if (!$theme) {
            return new \WP_Error(
                'not_found',
                'Theme not found',
                ['status' => 404]
            );
        }

        // Whitelist allowed fields
        $allowedFields = ['title', 'description', 'tokens_css', 'custom_css', 'tokens', 'preset', 'checksum', 'status'];
        $data = array_intersect_key($data, array_flip($allowedFields));

        // Update the theme
        $result = $this->repository->update($id, $data);

        if (!$result) {
            return new \WP_Error(
                'update_failed',
                'Failed to update theme',
                ['status' => 500]
            );
        }

        $response = [
            'success' => true,
            'message' => 'Theme updated successfully',
        ];
        $warnings = ThemeProvider::fontImportWarnings($data['tokens_css'] ?? '', $data['custom_css'] ?? '');
        if ($warnings) {
            $response['warnings'] = $warnings;
        }

        return new \WP_REST_Response($response, 200);
    }

    /**
     * Delete a theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function deleteTheme(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');

        // Check if theme exists
        $theme = $this->repository->find($id);
        if (!$theme) {
            return new \WP_Error(
                'not_found',
                'Theme not found',
                ['status' => 404]
            );
        }

        // Cannot delete active theme
        if ($theme['is_active']) {
            return new \WP_Error(
                'cannot_delete_active',
                'Cannot delete the active theme. Deactivate it first.',
                ['status' => 400]
            );
        }

        $result = $this->repository->delete($id);

        if (!$result) {
            return new \WP_Error(
                'delete_failed',
                'Failed to delete theme',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Theme deleted successfully',
        ], 200);
    }

    /**
     * Activate a theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function activateTheme(\WP_REST_Request $request) {
        $id = (int) $request->get_param('id');

        // Check if theme exists
        $theme = $this->repository->find($id);
        if (!$theme) {
            return new \WP_Error(
                'not_found',
                'Theme not found',
                ['status' => 404]
            );
        }

        $result = $this->repository->activate($id);

        if (!$result) {
            return new \WP_Error(
                'activate_failed',
                'Failed to activate theme',
                ['status' => 500]
            );
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Theme activated successfully',
        ], 200);
    }

    /**
     * Get checksums for all themes
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getChecksums(\WP_REST_Request $request): \WP_REST_Response {
        $checksums = $this->repository->getAllChecksums();

        return new \WP_REST_Response($checksums, 200);
    }

    /**
     * Get the active theme
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getActiveTheme(\WP_REST_Request $request): \WP_REST_Response {
        $theme = $this->repository->getActive();

        if (!$theme) {
            return new \WP_REST_Response([
                'active' => false,
                'theme' => null,
            ], 200);
        }

        // Return CSS variables and metadata only (not full tokens)
        return new \WP_REST_Response([
            'active' => true,
            'theme' => [
                'id' => $theme['id'],
                'name' => $theme['name'],
                'title' => $theme['title'],
                'css_variables' => $theme['css_variables'],
                'tokens_css' => $theme['tokens_css'],
                'custom_css' => $theme['custom_css'],
            ],
        ], 200);
    }

    /**
     * The site's branding: theme.json / Global Styles, the Elementor kit, the
     * theme's editor palette and the plugin's design tokens, folded into the
     * shape the Design System renders. Read-only.
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response Response object
     */
    public function getDesignSystem(\WP_REST_Request $request): \WP_REST_Response {
        return new \WP_REST_Response(DesignSystemCollector::collect(), 200);
    }

    /**
     * Check if a theme name exists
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
     * Sync build from workspace container
     *
     * Receives compiled CSS from the Tailwind build process
     * and updates the active theme (or creates one if none exists).
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error Response object
     */
    public function syncBuild(\WP_REST_Request $request) {
        $data = $request->get_json_params();

        // Validate required fields
        if (empty($data['tokens_css']) && empty($data['css_variables'])) {
            return new \WP_Error(
                'missing_field',
                'Either tokens_css or css_variables is required',
                ['status' => 400]
            );
        }

        // Get or create theme for syncing
        $theme = $this->repository->getActive();
        $themeId = null;

        if ($theme) {
            // Update existing active theme
            $themeId = $theme['id'];

            $updateData = [];
            if (!empty($data['tokens_css'])) {
                $updateData['tokens_css'] = $data['tokens_css'];
            }
            if (!empty($data['css_variables'])) {
                $updateData['css_variables'] = $data['css_variables'];
            }
            if (!empty($data['checksum'])) {
                $updateData['checksum'] = $data['checksum'];
            }

            $result = $this->repository->update($themeId, $updateData);

            if (!$result) {
                return new \WP_Error(
                    'update_failed',
                    'Failed to update theme with build',
                    ['status' => 500]
                );
            }
        } else {
            // Create default theme if none exists
            $themeId = $this->repository->create([
                'name' => 'workspace_theme',
                'title' => 'Workspace Theme',
                'description' => 'Theme synced from workspace build',
                'preset' => 'custom',
                'tokens_css' => $data['tokens_css'] ?? '',
                'css_variables' => $data['css_variables'] ?? '',
                'custom_css' => '',
                'checksum' => $data['checksum'] ?? null,
                'is_active' => true,
            ]);

            if ($themeId === false) {
                return new \WP_Error(
                    'create_failed',
                    'Failed to create theme from build',
                    ['status' => 500]
                );
            }

            // Activate it
            $this->repository->activate($themeId);
        }

        // Clear theme cache
        $themeProvider = new \WPOS\Theme\ThemeProvider();
        $themeProvider->clearCache();

        return new \WP_REST_Response([
            'success' => true,
            'theme_id' => $themeId,
            'is_active' => true,
            'built_at' => $data['built_at'] ?? null,
            'message' => 'Theme build synced successfully',
        ], 200);
    }
}
