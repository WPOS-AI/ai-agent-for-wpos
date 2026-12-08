<?php
/**
 * Bundle Export/Import REST Endpoints
 *
 * Provides REST API endpoints for exporting and importing bundles
 * of widgets, themes, and snippets across WordPress sites.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;
use WPOS\Theme\ThemeRepository;
use WPOS\Database\SnippetRepository;
use WPOS\Chat\Security;
use WPOS\Validation\WidgetValidator;

/**
 * REST API endpoints for bundle export/import operations
 */
class BundleEndpoints {

    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;
    private const BUNDLE_VERSION = '1.0';

    private WidgetRepository $widgetRepo;
    private ThemeRepository $themeRepo;
    private SnippetRepository $snippetRepo;

    public function __construct() {
        $this->widgetRepo = new WidgetRepository();
        $this->themeRepo = new ThemeRepository();
        $this->snippetRepo = new SnippetRepository();
    }

    /**
     * Register the REST API routes
     */
    public function register(): void {
        $this->registerRoutes();
    }

    /**
     * Register all bundle routes
     */
    public function registerRoutes(): void {
        // Export bundle (read-only, no license required)
        register_rest_route(self::NAMESPACE, '/bundles/export', [
            'methods' => 'POST',
            'callback' => [$this, 'exportBundle'],
            'permission_callback' => [$this, 'checkReadPermission'],
        ]);

        // Import bundle (requires license)
        register_rest_route(self::NAMESPACE, '/bundles/import', [
            'methods' => 'POST',
            'callback' => [$this, 'importBundle'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Preview import (read-only, no license required)
        register_rest_route(self::NAMESPACE, '/bundles/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'previewImport'],
            'permission_callback' => [$this, 'checkReadPermission'],
        ]);
    }

    /**
     * Check read-only permission (no license required — just auth)
     */
    public function checkReadPermission(\WP_REST_Request $request) {
        // Check for API key (MCP server requests)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
            return Security::mcpKeyNotProvisioned($request)
                ?: new \WP_Error('unauthorized', 'Invalid API key', ['status' => 401]);
        }

        // WordPress admin
        if (current_user_can('manage_options')) {
            return true;
        }

        return new \WP_Error('unauthorized', 'You must be logged in with admin privileges', ['status' => 401]);
    }

    /**
     * Check API permission. Export, preview and import run locally, so they are
     * not licence-gated (WordPress.org guideline 5); auth is still required.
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
     * Export a bundle of widgets, themes, and snippets.
     *
     * POST /v2/bundles/export
     * Body: {
     *   "widget_ids": [1, 2, 3],       // optional - specific widget IDs
     *   "widget_names": ["hero", ...],  // optional - specific widget names
     *   "theme_ids": [1],               // optional - specific theme IDs
     *   "theme_names": ["modern"],      // optional - specific theme names
     *   "snippet_ids": [1, 2],          // optional - specific snippet IDs
     *   "snippet_names": ["custom_js"], // optional - specific snippet names
     *   "all_widgets": false,           // optional - export all widgets
     *   "all_themes": false,            // optional - export all themes
     *   "all_snippets": false,          // optional - export all snippets
     *   "include_active_only": false    // optional - only export active items
     * }
     */
    public function exportBundle(\WP_REST_Request $request): \WP_REST_Response {
        $body = $request->get_json_params();

        $widgets = [];
        $themes = [];
        $snippets = [];

        // --- Collect widgets ---
        if (!empty($body['all_widgets'])) {
            $allWidgets = $this->widgetRepo->getAll();
            foreach ($allWidgets as $widget) {
                if (!empty($body['include_active_only']) && !$widget->isActive()) {
                    continue;
                }
                $widgets[] = $this->exportWidgetData($widget);
            }
        } else {
            // By IDs
            if (!empty($body['widget_ids'])) {
                foreach ((array) $body['widget_ids'] as $id) {
                    $widget = $this->widgetRepo->getById((int) $id);
                    if ($widget) {
                        $widgets[] = $this->exportWidgetData($widget);
                    }
                }
            }
            // By names
            if (!empty($body['widget_names'])) {
                foreach ((array) $body['widget_names'] as $name) {
                    $widget = $this->widgetRepo->findByName(sanitize_key($name));
                    if ($widget) {
                        $widgets[] = $this->exportWidgetData($widget);
                    }
                }
            }
        }

        // --- Collect themes ---
        if (!empty($body['all_themes'])) {
            $allThemes = $this->themeRepo->getAll();
            foreach ($allThemes as $theme) {
                if (!empty($body['include_active_only']) && empty($theme['is_active'])) {
                    continue;
                }
                $themes[] = $this->exportThemeData($theme);
            }
        } else {
            if (!empty($body['theme_ids'])) {
                foreach ((array) $body['theme_ids'] as $id) {
                    $theme = $this->themeRepo->getById((int) $id);
                    if ($theme) {
                        $themes[] = $this->exportThemeData($theme);
                    }
                }
            }
            if (!empty($body['theme_names'])) {
                foreach ((array) $body['theme_names'] as $name) {
                    $theme = $this->themeRepo->findByName(sanitize_key($name));
                    if ($theme) {
                        $themes[] = $this->exportThemeData($theme);
                    }
                }
            }
        }

        // --- Collect snippets ---
        if (!empty($body['all_snippets'])) {
            $allSnippets = $this->snippetRepo->getAll();
            foreach ($allSnippets as $snippet) {
                if (!empty($body['include_active_only']) && empty($snippet['is_active'])) {
                    continue;
                }
                $snippets[] = $this->exportSnippetData($snippet);
            }
        } else {
            if (!empty($body['snippet_ids'])) {
                foreach ((array) $body['snippet_ids'] as $id) {
                    $snippet = $this->snippetRepo->getById((int) $id);
                    if ($snippet) {
                        $snippets[] = $this->exportSnippetData($snippet);
                    }
                }
            }
            if (!empty($body['snippet_names'])) {
                foreach ((array) $body['snippet_names'] as $name) {
                    $snippet = $this->snippetRepo->findByName(sanitize_key($name));
                    if ($snippet) {
                        $snippets[] = $this->exportSnippetData($snippet);
                    }
                }
            }
        }

        // Deduplicate by name
        $widgets = $this->deduplicateByName($widgets);
        $themes = $this->deduplicateByName($themes);
        $snippets = $this->deduplicateByName($snippets);

        $totalItems = count($widgets) + count($themes) + count($snippets);

        if ($totalItems === 0) {
            return new \WP_REST_Response([
                'error' => 'No items found to export. Specify IDs, names, or use all_widgets/all_themes/all_snippets flags.',
            ], 400);
        }

        $bundle = [
            'bundle_version' => self::BUNDLE_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'source_site' => home_url(),
            'summary' => [
                'widgets' => count($widgets),
                'themes' => count($themes),
                'snippets' => count($snippets),
                'total' => $totalItems,
            ],
            'widgets' => $widgets,
            'themes' => $themes,
            'snippets' => $snippets,
        ];

        return new \WP_REST_Response([
            'success' => true,
            'bundle' => $bundle,
        ]);
    }

    /**
     * Import a bundle of widgets, themes, and snippets.
     *
     * POST /v2/bundles/import
     * Body: {
     *   "bundle": { ... },           // the bundle object from export
     *   "conflict_strategy": "skip", // "skip" | "overwrite" | "rename"
     *   "import_widgets": true,      // optional, default true
     *   "import_themes": true,       // optional, default true
     *   "import_snippets": true      // optional, default true
     * }
     */
    public function importBundle(\WP_REST_Request $request): \WP_REST_Response {
        $body = $request->get_json_params();

        if (empty($body['bundle'])) {
            return new \WP_REST_Response([
                'error' => 'bundle is required',
            ], 400);
        }

        $bundle = $body['bundle'];
        $strategy = $body['conflict_strategy'] ?? 'skip';

        if (!in_array($strategy, ['skip', 'overwrite', 'rename'])) {
            return new \WP_REST_Response([
                'error' => 'conflict_strategy must be one of: skip, overwrite, rename',
            ], 400);
        }

        $importWidgets = $body['import_widgets'] ?? true;
        $importThemes = $body['import_themes'] ?? true;
        $importSnippets = $body['import_snippets'] ?? true;

        $results = [
            'widgets' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'details' => []],
            'themes' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'details' => []],
            'snippets' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'details' => []],
        ];

        // --- Import widgets ---
        if ($importWidgets && !empty($bundle['widgets'])) {
            foreach ($bundle['widgets'] as $widgetData) {
                $result = $this->importSingleWidget($widgetData, $strategy);
                $results['widgets'][$result['action']]++;
                $results['widgets']['details'][] = $result;
            }
        }

        // --- Import themes ---
        if ($importThemes && !empty($bundle['themes'])) {
            foreach ($bundle['themes'] as $themeData) {
                $result = $this->importSingleTheme($themeData, $strategy);
                $results['themes'][$result['action']]++;
                $results['themes']['details'][] = $result;
            }
        }

        // --- Import snippets ---
        if ($importSnippets && !empty($bundle['snippets'])) {
            foreach ($bundle['snippets'] as $snippetData) {
                $result = $this->importSingleSnippet($snippetData, $strategy);
                $results['snippets'][$result['action']]++;
                $results['snippets']['details'][] = $result;
            }
        }

        $totalCreated = $results['widgets']['created'] + $results['themes']['created'] + $results['snippets']['created'];
        $totalUpdated = $results['widgets']['updated'] + $results['themes']['updated'] + $results['snippets']['updated'];
        $totalSkipped = $results['widgets']['skipped'] + $results['themes']['skipped'] + $results['snippets']['skipped'];
        $totalFailed = $results['widgets']['failed'] + $results['themes']['failed'] + $results['snippets']['failed'];

        return new \WP_REST_Response([
            'success' => true,
            'summary' => [
                'created' => $totalCreated,
                'updated' => $totalUpdated,
                'skipped' => $totalSkipped,
                'failed' => $totalFailed,
            ],
            'results' => $results,
        ]);
    }

    /**
     * Preview an import (dry run).
     *
     * Same body as importBundle, but doesn't actually create/update anything.
     * Returns what WOULD happen.
     */
    public function previewImport(\WP_REST_Request $request): \WP_REST_Response {
        $body = $request->get_json_params();

        if (empty($body['bundle'])) {
            return new \WP_REST_Response([
                'error' => 'bundle is required',
            ], 400);
        }

        $bundle = $body['bundle'];
        $strategy = $body['conflict_strategy'] ?? 'skip';
        $importWidgets = $body['import_widgets'] ?? true;
        $importThemes = $body['import_themes'] ?? true;
        $importSnippets = $body['import_snippets'] ?? true;

        $preview = [
            'widgets' => [],
            'themes' => [],
            'snippets' => [],
        ];

        if ($importWidgets && !empty($bundle['widgets'])) {
            foreach ($bundle['widgets'] as $widgetData) {
                $name = $widgetData['name'] ?? 'unknown';
                $existing = $this->widgetRepo->findByName($name);
                $preview['widgets'][] = [
                    'name' => $name,
                    'title' => $widgetData['title'] ?? $name,
                    'exists' => $existing !== null,
                    'action' => $this->predictAction($existing !== null, $strategy),
                ];
            }
        }

        if ($importThemes && !empty($bundle['themes'])) {
            foreach ($bundle['themes'] as $themeData) {
                $name = $themeData['name'] ?? 'unknown';
                $existing = $this->themeRepo->findByName($name);
                $preview['themes'][] = [
                    'name' => $name,
                    'title' => $themeData['title'] ?? $name,
                    'exists' => $existing !== null,
                    'action' => $this->predictAction($existing !== null, $strategy),
                ];
            }
        }

        if ($importSnippets && !empty($bundle['snippets'])) {
            foreach ($bundle['snippets'] as $snippetData) {
                $name = $snippetData['name'] ?? 'unknown';
                $existing = $this->snippetRepo->findByName($name);
                $preview['snippets'][] = [
                    'name' => $name,
                    'title' => $snippetData['title'] ?? $name,
                    'exists' => $existing !== null,
                    'action' => $this->predictAction($existing !== null, $strategy),
                ];
            }
        }

        return new \WP_REST_Response([
            'success' => true,
            'preview' => $preview,
        ]);
    }

    // ========================================
    // Private: Export helpers
    // ========================================

    /**
     * Export a single widget's data (strip internal fields)
     */
    private function exportWidgetData($widget): array {
        $data = $widget->toArray();
        if (isset($data['config'])) {
            $data['config'] = \WPOS\DataSource\CredentialRedactor::forCurrentCaller($data['config']);
        }
        unset($data['id'], $data['created_at'], $data['updated_at']);
        return $data;
    }

    /**
     * Export a single theme's data (strip internal fields)
     */
    private function exportThemeData(array $theme): array {
        unset($theme['id'], $theme['created_at'], $theme['updated_at']);
        return $theme;
    }

    /**
     * Export a single snippet's data (strip internal fields, decrypt if needed)
     */
    private function exportSnippetData(array $snippet): array {
        unset($snippet['id'], $snippet['created_at'], $snippet['updated_at']);
        unset($snippet['code_hash'], $snippet['is_encrypted']);
        return $snippet;
    }

    // ========================================
    // Private: Import helpers
    // ========================================

    /**
     * Import a single widget with conflict resolution
     */
    private function importSingleWidget(array $widgetData, string $strategy): array {
        $name = $widgetData['name'] ?? null;
        if (!$name || !isset($widgetData['title'])) {
            return ['name' => $name ?? 'unknown', 'action' => 'failed', 'reason' => 'Missing name or title'];
        }

        $existing = $this->widgetRepo->findByName($name);

        if ($existing) {
            return $this->handleWidgetConflict($widgetData, $existing, $strategy);
        }

        // No conflict — create new
        return $this->createWidget($widgetData);
    }

    /**
     * Handle widget name conflict
     */
    private function handleWidgetConflict(array $widgetData, $existing, string $strategy): array {
        $name = $widgetData['name'];

        switch ($strategy) {
            case 'skip':
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Already exists'];

            case 'overwrite':
                $existingId = $existing->getId();
                $updateData = [
                    'title' => sanitize_text_field($widgetData['title']),
                    'icon' => sanitize_key($widgetData['icon'] ?? 'eicon-code'),
                    'templates' => $widgetData['templates'] ?? ['html' => '', 'css' => '', 'js' => ''],
                    'config' => $widgetData['config'] ?? ['controls' => [], 'data_source' => null, 'options' => []],
                ];
                $result = $this->widgetRepo->update($existingId, $updateData);
                if ($result) {
                    return ['name' => $name, 'action' => 'updated', 'id' => $existingId];
                }
                return ['name' => $name, 'action' => 'failed', 'reason' => 'Update failed'];

            case 'rename':
                $newName = $this->generateUniqueName($name, 'widget');
                $widgetData['name'] = $newName;
                $result = $this->createWidget($widgetData);
                $result['original_name'] = $name;
                $result['renamed_to'] = $newName;
                return $result;

            default:
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Unknown strategy'];
        }
    }

    /**
     * Create a new widget from import data
     */
    private function createWidget(array $widgetData): array {
        $name = sanitize_key($widgetData['name']);

        $data = [
            'name' => $name,
            'title' => sanitize_text_field($widgetData['title']),
            'icon' => sanitize_key($widgetData['icon'] ?? 'eicon-code'),
            'templates' => $widgetData['templates'] ?? ['html' => '', 'css' => '', 'js' => ''],
            'config' => $widgetData['config'] ?? ['controls' => [], 'data_source' => null, 'options' => []],
            'is_active' => 0, // Imported widgets start as draft
        ];

        $widgetId = $this->widgetRepo->create($data);
        if ($widgetId === false) {
            return ['name' => $name, 'action' => 'failed', 'reason' => 'Database insert failed'];
        }

        return ['name' => $name, 'action' => 'created', 'id' => $widgetId];
    }

    /**
     * Import a single theme with conflict resolution
     */
    private function importSingleTheme(array $themeData, string $strategy): array {
        $name = $themeData['name'] ?? null;
        if (!$name || !isset($themeData['title'])) {
            return ['name' => $name ?? 'unknown', 'action' => 'failed', 'reason' => 'Missing name or title'];
        }

        $existing = $this->themeRepo->findByName($name);

        if ($existing) {
            return $this->handleThemeConflict($themeData, $existing, $strategy);
        }

        return $this->createTheme($themeData);
    }

    /**
     * Handle theme name conflict
     */
    private function handleThemeConflict(array $themeData, array $existing, string $strategy): array {
        $name = $themeData['name'];

        switch ($strategy) {
            case 'skip':
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Already exists'];

            case 'overwrite':
                $existingId = (int) $existing['id'];
                $updateData = [];
                if (isset($themeData['title'])) $updateData['title'] = $themeData['title'];
                if (isset($themeData['description'])) $updateData['description'] = $themeData['description'];
                if (isset($themeData['preset'])) $updateData['preset'] = $themeData['preset'];
                if (isset($themeData['tokens_css'])) $updateData['tokens_css'] = $themeData['tokens_css'];
                if (isset($themeData['custom_css'])) $updateData['custom_css'] = $themeData['custom_css'];
                if (isset($themeData['tokens_json'])) $updateData['tokens'] = $themeData['tokens_json'];

                $result = $this->themeRepo->update($existingId, $updateData);
                if ($result) {
                    return ['name' => $name, 'action' => 'updated', 'id' => $existingId];
                }
                return ['name' => $name, 'action' => 'failed', 'reason' => 'Update failed'];

            case 'rename':
                $newName = $this->generateUniqueName($name, 'theme');
                $themeData['name'] = $newName;
                $result = $this->createTheme($themeData);
                $result['original_name'] = $name;
                $result['renamed_to'] = $newName;
                return $result;

            default:
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Unknown strategy'];
        }
    }

    /**
     * Create a new theme from import data
     */
    private function createTheme(array $themeData): array {
        $name = sanitize_key($themeData['name']);

        $data = [
            'name' => $name,
            'title' => sanitize_text_field($themeData['title']),
            'description' => sanitize_textarea_field($themeData['description'] ?? ''),
            'preset' => $themeData['preset'] ?? 'minimal',
            'tokens_css' => $themeData['tokens_css'] ?? '',
            'custom_css' => $themeData['custom_css'] ?? '',
            'tokens' => isset($themeData['tokens_json']) ? (is_string($themeData['tokens_json']) ? json_decode($themeData['tokens_json'], true) : $themeData['tokens_json']) : [],
            'is_active' => 0, // Imported themes start inactive
        ];

        $themeId = $this->themeRepo->create($data);
        if ($themeId === false) {
            return ['name' => $name, 'action' => 'failed', 'reason' => 'Database insert failed'];
        }

        return ['name' => $name, 'action' => 'created', 'id' => $themeId];
    }

    /**
     * Import a single snippet with conflict resolution
     */
    private function importSingleSnippet(array $snippetData, string $strategy): array {
        $name = $snippetData['name'] ?? null;
        if (!$name || !isset($snippetData['title']) || !isset($snippetData['code'])) {
            return ['name' => $name ?? 'unknown', 'action' => 'failed', 'reason' => 'Missing name, title, or code'];
        }

        $existing = $this->snippetRepo->findByName($name);

        if ($existing) {
            return $this->handleSnippetConflict($snippetData, $existing, $strategy);
        }

        return $this->createSnippet($snippetData);
    }

    /**
     * Handle snippet name conflict
     */
    private function handleSnippetConflict(array $snippetData, array $existing, string $strategy): array {
        $name = $snippetData['name'];

        switch ($strategy) {
            case 'skip':
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Already exists'];

            case 'overwrite':
                $existingId = (int) $existing['id'];
                $updateData = [];
                if (isset($snippetData['title'])) $updateData['title'] = $snippetData['title'];
                if (isset($snippetData['description'])) $updateData['description'] = $snippetData['description'];
                if (isset($snippetData['code'])) $updateData['code'] = $snippetData['code'];
                if (isset($snippetData['language'])) $updateData['language'] = $snippetData['language'];
                if (isset($snippetData['execution_type'])) $updateData['execution_type'] = $snippetData['execution_type'];

                $result = $this->snippetRepo->update($existingId, $updateData);
                if ($result !== false) {
                    return ['name' => $name, 'action' => 'updated', 'id' => $existingId];
                }
                return ['name' => $name, 'action' => 'failed', 'reason' => 'Update failed'];

            case 'rename':
                $newName = $this->generateUniqueName($name, 'snippet');
                $snippetData['name'] = $newName;
                $result = $this->createSnippet($snippetData);
                $result['original_name'] = $name;
                $result['renamed_to'] = $newName;
                return $result;

            default:
                return ['name' => $name, 'action' => 'skipped', 'reason' => 'Unknown strategy'];
        }
    }

    /**
     * Create a new snippet from import data
     */
    private function createSnippet(array $snippetData): array {
        $name = sanitize_key($snippetData['name']);

        $data = [
            'name' => $name,
            'title' => sanitize_text_field($snippetData['title']),
            'description' => sanitize_textarea_field($snippetData['description'] ?? ''),
            'language' => $snippetData['language'] ?? 'php',
            'code' => $snippetData['code'],
            'execution_type' => $snippetData['execution_type'] ?? 'shortcode',
            'hook_name' => $snippetData['hook_name'] ?? '',
            'hook_priority' => (int) ($snippetData['hook_priority'] ?? 10),
            'is_active' => 0, // Imported snippets start inactive
        ];

        $snippetId = $this->snippetRepo->create($data);
        if ($snippetId === false) {
            return ['name' => $name, 'action' => 'failed', 'reason' => 'Database insert failed'];
        }

        return ['name' => $name, 'action' => 'created', 'id' => $snippetId];
    }

    // ========================================
    // Private: Utilities
    // ========================================

    /**
     * Generate a unique name by appending _copy_N suffix
     */
    private function generateUniqueName(string $baseName, string $type): string {
        $counter = 1;
        $newName = $baseName . '_copy';

        while (true) {
            $testName = $counter === 1 ? $newName : $newName . '_' . $counter;
            $exists = false;

            switch ($type) {
                case 'widget':
                    $exists = $this->widgetRepo->nameExists($testName);
                    break;
                case 'theme':
                    $exists = $this->themeRepo->findByName($testName) !== null;
                    break;
                case 'snippet':
                    $exists = $this->snippetRepo->nameExists($testName);
                    break;
            }

            if (!$exists) {
                return $testName;
            }

            $counter++;
            if ($counter > 100) {
                return $baseName . '_copy_' . time();
            }
        }
    }

    /**
     * Deduplicate array of items by 'name' key
     */
    private function deduplicateByName(array $items): array {
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            $name = $item['name'] ?? null;
            if ($name && !isset($seen[$name])) {
                $seen[$name] = true;
                $result[] = $item;
            }
        }
        return $result;
    }

    /**
     * Predict what action would be taken (for preview)
     */
    private function predictAction(bool $exists, string $strategy): string {
        if (!$exists) {
            return 'create';
        }

        switch ($strategy) {
            case 'skip': return 'skip';
            case 'overwrite': return 'overwrite';
            case 'rename': return 'create_renamed';
            default: return 'skip';
        }
    }
}
