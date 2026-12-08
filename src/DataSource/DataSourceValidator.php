<?php
/**
 * Data Source Validator
 *
 * Validates datasource configurations against page context
 *
 * @package WPOS
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

/**
 * Validates datasource configurations for compatibility with current page context
 */
class DataSourceValidator {

    /**
     * Validate datasource type and configuration against current context
     *
     * @param string $type Datasource type
     * @param array $config Datasource configuration
     * @return array Array of validation errors (empty if valid)
     */
    public function validateContext(string $type, array $config): array {
        $errors = [];

        // Validate current_post datasource
        if ($type === 'current_post') {
            $errors = array_merge($errors, $this->validateCurrentPost());
        }

        // Validate menu datasource
        if ($type === 'menu') {
            $errors = array_merge($errors, $this->validateMenu($config));
        }

        // Validate posts datasource
        if ($type === 'posts') {
            $errors = array_merge($errors, $this->validatePosts($config));
        }

        // Validate terms datasource
        if ($type === 'terms') {
            $errors = array_merge($errors, $this->validateTerms($config));
        }

        // Validate rest_api datasource
        if ($type === 'rest_api') {
            $errors = array_merge($errors, $this->validateRestApi($config));
        }

        return $errors;
    }

    /**
     * Validate current_post datasource
     *
     * @return array Validation errors
     */
    private function validateCurrentPost(): array {
        $errors = [];

        // current_post only works on singular pages
        if (!is_singular() && !$this->isPreviewContext()) {
            $errors[] = [
                'type' => 'invalid_context',
                'field' => 'datasource_type',
                'message' => 'current_post datasource requires a singular page (single post, page, or CPT)',
                'suggestion' => 'Use "posts" or "terms" datasource for archive pages, or switch to a singular page context',
            ];
        }

        return $errors;
    }

    /**
     * Validate menu datasource configuration
     *
     * @param array $config Configuration
     * @return array Validation errors
     */
    private function validateMenu(array $config): array {
        $errors = [];

        // Menu requires either menu_id or location
        if (empty($config['menu_id']) && empty($config['location'])) {
            $errors[] = [
                'type' => 'missing_required',
                'field' => 'menu_id',
                'message' => 'menu datasource requires either "menu_id" or "location"',
                'suggestion' => 'Add "menu_id" with menu slug or ID, or "location" with theme menu location',
            ];
        }

        // Validate menu exists if menu_id provided
        if (!empty($config['menu_id'])) {
            $menu = wp_get_nav_menu_object($config['menu_id']);
            if (!$menu) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'menu_id',
                    'message' => sprintf('Menu "%s" not found', $config['menu_id']),
                    'suggestion' => 'Check that the menu exists in WordPress admin',
                ];
            }
        }

        // Validate theme location exists if location provided
        if (!empty($config['location'])) {
            $locations = get_registered_nav_menus();
            if (!isset($locations[$config['location']])) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'location',
                    'message' => sprintf('Menu location "%s" is not registered', $config['location']),
                    'suggestion' => 'Use one of: ' . implode(', ', array_keys($locations)),
                ];
            }
        }

        return $errors;
    }

    /**
     * Validate posts datasource configuration
     *
     * @param array $config Configuration
     * @return array Validation errors
     */
    private function validatePosts(array $config): array {
        $errors = [];

        // Validate post_type exists
        if (!empty($config['post_type'])) {
            $post_type = $config['post_type'];
            if (!post_type_exists($post_type)) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'post_type',
                    'message' => sprintf('Post type "%s" does not exist', $post_type),
                    'suggestion' => 'Use one of: ' . implode(', ', get_post_types(['public' => true])),
                ];
            }
        }

        // Validate taxonomy exists if specified
        if (!empty($config['taxonomy'])) {
            if (!taxonomy_exists($config['taxonomy'])) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'taxonomy',
                    'message' => sprintf('Taxonomy "%s" does not exist', $config['taxonomy']),
                    'suggestion' => 'Use one of: ' . implode(', ', get_taxonomies(['public' => true])),
                ];
            }
        }

        // Validate posts_per_page is reasonable
        if (isset($config['posts_per_page'])) {
            $limit = (int) $config['posts_per_page'];
            if ($limit < 1) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'posts_per_page',
                    'message' => 'posts_per_page must be at least 1',
                    'suggestion' => 'Set posts_per_page to a positive number',
                ];
            }
            if ($limit > 100) {
                $errors[] = [
                    'type' => 'performance_warning',
                    'field' => 'posts_per_page',
                    'message' => 'posts_per_page > 100 may cause performance issues',
                    'suggestion' => 'Consider using pagination or reducing the limit',
                ];
            }
        }

        return $errors;
    }

    /**
     * Validate terms datasource configuration
     *
     * @param array $config Configuration
     * @return array Validation errors
     */
    private function validateTerms(array $config): array {
        $errors = [];

        // Validate taxonomy is provided
        if (empty($config['taxonomy'])) {
            $errors[] = [
                'type' => 'missing_required',
                'field' => 'taxonomy',
                'message' => 'terms datasource requires "taxonomy" field',
                'suggestion' => 'Add "taxonomy" with value like "category", "post_tag", or custom taxonomy',
            ];
        }

        // Validate taxonomy exists
        if (!empty($config['taxonomy']) && !taxonomy_exists($config['taxonomy'])) {
            $errors[] = [
                'type' => 'invalid_value',
                'field' => 'taxonomy',
                'message' => sprintf('Taxonomy "%s" does not exist', $config['taxonomy']),
                'suggestion' => 'Use one of: ' . implode(', ', get_taxonomies(['public' => true])),
            ];
        }

        // Validate number is reasonable
        if (isset($config['number'])) {
            $limit = (int) $config['number'];
            if ($limit < 1) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'number',
                    'message' => 'number must be at least 1',
                    'suggestion' => 'Set number to a positive value',
                ];
            }
            if ($limit > 100) {
                $errors[] = [
                    'type' => 'performance_warning',
                    'field' => 'number',
                    'message' => 'number > 100 may cause performance issues',
                    'suggestion' => 'Consider reducing the limit',
                ];
            }
        }

        return $errors;
    }

    /**
     * Validate rest_api datasource configuration
     *
     * @param array $config Configuration
     * @return array Validation errors
     */
    private function validateRestApi(array $config): array {
        $errors = [];

        // Validate endpoint is provided
        if (empty($config['endpoint'])) {
            $errors[] = [
                'type' => 'missing_required',
                'field' => 'endpoint',
                'message' => 'rest_api datasource requires "endpoint" URL',
                'suggestion' => 'Add "endpoint" with full API URL (e.g., https://api.example.com/data)',
            ];
            return $errors; // Can't validate further without endpoint
        }

        // Validate endpoint is a valid URL
        $endpoint = $config['endpoint'];
        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            $errors[] = [
                'type' => 'invalid_value',
                'field' => 'endpoint',
                'message' => 'endpoint must be a valid URL',
                'suggestion' => 'Ensure endpoint starts with http:// or https://',
            ];
        }

        // Validate HTTP method
        if (!empty($config['method'])) {
            $valid_methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
            $method = strtoupper($config['method']);
            if (!in_array($method, $valid_methods, true)) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'method',
                    'message' => sprintf('Invalid HTTP method "%s"', $config['method']),
                    'suggestion' => 'Use one of: ' . implode(', ', $valid_methods),
                ];
            }
        }

        // Validate timeout is reasonable
        if (isset($config['timeout'])) {
            $timeout = (int) $config['timeout'];
            if ($timeout < 1) {
                $errors[] = [
                    'type' => 'invalid_value',
                    'field' => 'timeout',
                    'message' => 'timeout must be at least 1 second',
                    'suggestion' => 'Set timeout to a positive number',
                ];
            }
            if ($timeout > 60) {
                $errors[] = [
                    'type' => 'performance_warning',
                    'field' => 'timeout',
                    'message' => 'timeout > 60 seconds may cause long page loads',
                    'suggestion' => 'Consider reducing timeout or using caching',
                ];
            }
        }

        return $errors;
    }

    /**
     * Check if we're in a preview context (Elementor, block editor, etc.)
     *
     * @return bool
     */
    private function isPreviewContext(): bool {
        // Elementor preview
        if (isset($_GET['elementor-preview'])) {
            return true;
        }

        // Block editor
        if (is_admin() && function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && $screen->is_block_editor()) {
                return true;
            }
        }

        // REST API request (often used for previews)
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        return false;
    }
}
