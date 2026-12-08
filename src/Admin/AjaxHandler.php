<?php
/**
 * AJAX Handler
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;

/**
 * Handles AJAX requests for the admin interface
 */
class AjaxHandler {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Constructor
     *
     * @param WidgetRepository $repository Widget repository
     */
    public function __construct(WidgetRepository $repository) {
        $this->repository = $repository;
    }

    /**
     * Initialize AJAX hooks
     */
    public function init(): void {
        add_action('wp_ajax_ewb_save_widget', [$this, 'handleSaveWidget']);
        add_action('wp_ajax_ewb_delete_widget', [$this, 'handleDeleteWidget']);
        add_action('wp_ajax_ewb_duplicate_widget', [$this, 'handleDuplicateWidget']);
        add_action('wp_ajax_ewb_toggle_widget', [$this, 'handleToggleWidget']);
        add_action('wp_ajax_ewb_preview_widget', [$this, 'handlePreviewWidget']);
        add_action('wp_ajax_ewb_export_widget', [$this, 'handleExportWidget']);
        add_action('wp_ajax_ewb_import_widget', [$this, 'handleImportWidget']);
        add_action('wp_ajax_ewb_test_datasource', [$this, 'handleTestDataSource']);
        add_action('wp_ajax_ewb_seed_widgets', [$this, 'handleSeedWidgets']);
        add_action('wp_ajax_ewb_admin_visual_preview', [$this, 'handleAdminVisualPreview']);
        add_action('wp_ajax_ewb_chat_widget_preview', [$this, 'handleChatWidgetPreview']);
    }

    /**
     * Verify nonce and capability
     *
     * @param bool $writesCode True when the handler persists template code
     *                         (HTML/CSS/JS). That also needs unfiltered_html:
     *                         the code is stored as written and may carry
     *                         <script>, so a user WordPress itself would kses-
     *                         filter (multisite site admin, or DISALLOW_UNFILTERED_HTML)
     *                         must not be able to store it (decision D3, #389).
     * @return bool
     */
    private function verifyRequest(bool $writesCode = false): bool {
        if (!check_ajax_referer('wpos_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Invalid security token.', 'ai-agent-for-wpos')], 403);
            return false;
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'ai-agent-for-wpos')], 403);
            return false;
        }

        if ($writesCode && !current_user_can('unfiltered_html')) {
            wp_send_json_error([
                'message' => __('Permission denied: changing widget code requires the unfiltered_html capability.', 'ai-agent-for-wpos'),
            ], 403);
            return false;
        }

        return true;
    }

    /**
     * Handle save widget AJAX request
     */
    public function handleSaveWidget(): void {
        if (!$this->verifyRequest(true)) {
            return;
        }

        $widget_id = isset($_POST['widget_id']) ? (int) $_POST['widget_id'] : 0;
        $is_new = $widget_id === 0;

        // Validate required fields
        $name = isset($_POST['widget_name']) ? sanitize_key($_POST['widget_name']) : '';
        $title = isset($_POST['widget_title']) ? sanitize_text_field($_POST['widget_title']) : '';

        if (empty($name) || empty($title)) {
            wp_send_json_error(['message' => __('Name and title are required.', 'ai-agent-for-wpos')]);
            return;
        }

        // Check for duplicate name (only for new widgets)
        if ($is_new && $this->repository->nameExists($name)) {
            wp_send_json_error(['message' => __('A widget with this name already exists.', 'ai-agent-for-wpos')]);
            return;
        }

        // Parse JSON fields
        $controls = $this->parseJson($_POST['widget_controls'] ?? '[]');
        $data_source_config = $this->parseJson($_POST['data_source_config'] ?? '{}');

        if ($controls === null) {
            wp_send_json_error(['message' => __('Invalid controls JSON.', 'ai-agent-for-wpos')]);
            return;
        }

        // Build data source
        $data_source = null;
        $source_type = sanitize_text_field($_POST['data_source_type'] ?? '');
        if (!empty($source_type)) {
            $data_source = [
                'type' => $source_type,
                'config' => $data_source_config ?: [],
            ];
        }

        // Build widget data
        $data = [
            'name' => $name,
            'title' => $title,
            'icon' => sanitize_text_field($_POST['widget_icon'] ?? 'eicon-code'),
            'templates' => [
                'html' => wp_unslash($_POST['template_html'] ?? ''),
                'css' => wp_unslash($_POST['template_css'] ?? ''),
                'js' => wp_unslash($_POST['template_js'] ?? ''),
            ],
            'config' => [
                'controls' => $controls,
                'data_source' => $data_source,
                'options' => [],
            ],
            'is_active' => isset($_POST['widget_active']) ? 1 : 0,
        ];

        // Save widget
        if ($is_new) {
            $result = $this->repository->create($data);
            if ($result === false) {
                wp_send_json_error(['message' => __('Failed to create widget.', 'ai-agent-for-wpos')]);
                return;
            }
            $widget_id = $result;
        } else {
            $result = $this->repository->update($widget_id, $data);
            if (!$result) {
                // A refused rename says why (the widget is placed on pages).
                $reason = $this->repository->getLastUpdateError();
                wp_send_json_error(['message' => $reason !== '' ? $reason : __('Failed to update widget.', 'ai-agent-for-wpos')]);
                return;
            }
        }

        wp_send_json_success([
            'message' => $is_new ? __('Widget created successfully.', 'ai-agent-for-wpos') : __('Widget saved successfully.', 'ai-agent-for-wpos'),
            'widget_id' => $widget_id,
            'redirect' => AdminMenu::getEditUrl($widget_id),
        ]);
    }

    /**
     * Handle delete widget AJAX request
     */
    public function handleDeleteWidget(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $widget_id = isset($_POST['widget_id']) ? (int) $_POST['widget_id'] : 0;

        if ($widget_id <= 0) {
            wp_send_json_error(['message' => __('Invalid widget ID.', 'ai-agent-for-wpos')]);
            return;
        }

        $result = $this->repository->delete($widget_id);

        if (!$result) {
            wp_send_json_error(['message' => __('Failed to delete widget.', 'ai-agent-for-wpos')]);
            return;
        }

        wp_send_json_success([
            'message' => __('Widget deleted successfully.', 'ai-agent-for-wpos'),
        ]);
    }

    /**
     * Handle duplicate widget AJAX request
     */
    public function handleDuplicateWidget(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $widget_id = isset($_POST['widget_id']) ? (int) $_POST['widget_id'] : 0;

        if ($widget_id <= 0) {
            wp_send_json_error(['message' => __('Invalid widget ID.', 'ai-agent-for-wpos')]);
            return;
        }

        $new_id = $this->repository->duplicate($widget_id);

        if ($new_id === false) {
            wp_send_json_error(['message' => __('Failed to duplicate widget.', 'ai-agent-for-wpos')]);
            return;
        }

        wp_send_json_success([
            'message' => __('Widget duplicated successfully.', 'ai-agent-for-wpos'),
            'widget_id' => $new_id,
            'redirect' => AdminMenu::getEditUrl($new_id),
        ]);
    }

    /**
     * Handle toggle widget active status AJAX request
     */
    public function handleToggleWidget(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $widget_id = isset($_POST['widget_id']) ? (int) $_POST['widget_id'] : 0;
        $active = isset($_POST['active']) ? (bool) $_POST['active'] : false;

        if ($widget_id <= 0) {
            wp_send_json_error(['message' => __('Invalid widget ID.', 'ai-agent-for-wpos')]);
            return;
        }

        $result = $this->repository->toggleActive($widget_id, $active);

        if (!$result) {
            wp_send_json_error(['message' => __('Failed to update widget status.', 'ai-agent-for-wpos')]);
            return;
        }

        wp_send_json_success([
            'message' => $active ? __('Widget activated.', 'ai-agent-for-wpos') : __('Widget deactivated.', 'ai-agent-for-wpos'),
            'active' => $active,
        ]);
    }

    /**
     * Handle preview widget AJAX request
     */
    public function handlePreviewWidget(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $html = wp_unslash($_POST['template_html'] ?? '');
        $css = wp_unslash($_POST['template_css'] ?? '');
        $js = wp_unslash($_POST['template_js'] ?? '');
        $params = $this->parseJson($_POST['params'] ?? '{}') ?: [];

        try {
            $twig = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TwigEngine::class);
            $data_source_registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);

            $renderer = new \WPOS\Template\TemplateRenderer($twig, $data_source_registry);
            $output = $renderer->preview($html, $css, $js, $params);

            wp_send_json_success([
                'html' => $output,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle export widget AJAX request
     */
    public function handleExportWidget(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $widget_id = isset($_POST['widget_id']) ? (int) $_POST['widget_id'] : 0;

        if ($widget_id <= 0) {
            wp_send_json_error(['message' => __('Invalid widget ID.', 'ai-agent-for-wpos')]);
            return;
        }

        $export = $this->repository->export($widget_id);

        if ($export === null) {
            wp_send_json_error(['message' => __('Widget not found.', 'ai-agent-for-wpos')]);
            return;
        }

        wp_send_json_success([
            'data' => $export,
            'filename' => 'ewb-widget-' . $export['name'] . '.json',
        ]);
    }

    /**
     * Handle import widget AJAX request
     */
    public function handleImportWidget(): void {
        if (!$this->verifyRequest(true)) {
            return;
        }

        $data = $this->parseJson($_POST['widget_data'] ?? '');

        if ($data === null || empty($data['name'])) {
            wp_send_json_error(['message' => __('Invalid widget data.', 'ai-agent-for-wpos')]);
            return;
        }

        $widget_id = $this->repository->import($data);

        if ($widget_id === false) {
            wp_send_json_error(['message' => __('Failed to import widget.', 'ai-agent-for-wpos')]);
            return;
        }

        wp_send_json_success([
            'message' => __('Widget imported successfully.', 'ai-agent-for-wpos'),
            'widget_id' => $widget_id,
            'redirect' => AdminMenu::getEditUrl($widget_id),
        ]);
    }

    /**
     * Handle seed sample widgets AJAX request
     */
    public function handleSeedWidgets(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        try {
            $seeder = \WPOS\Core\Plugin::instance()->get(\WPOS\Database\WidgetSeeder::class);
            $results = $seeder->seed();

            $created = count(array_filter($results, function($v) { return $v === 'created'; }));
            $exists = count(array_filter($results, function($v) { return $v === 'exists'; }));

            wp_send_json_success([
                /* translators: 1: widgets created, 2: widgets that already existed. */
                'message' => sprintf(__('%1$d widgets created, %2$d already existed.', 'ai-agent-for-wpos'), $created, $exists),
                'results' => $results,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle test data source AJAX request
     */
    public function handleTestDataSource(): void {
        if (!$this->verifyRequest()) {
            return;
        }

        $type = sanitize_text_field($_POST['type'] ?? '');
        $config = $this->parseJson($_POST['config'] ?? '{}') ?: [];

        if (empty($type)) {
            wp_send_json_error(['message' => __('Data source type is required.', 'ai-agent-for-wpos')]);
            return;
        }

        try {
            $registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);
            $source = $registry->get($type);

            if ($source === null) {
                /* translators: %s: data source type. */
                wp_send_json_error(['message' => sprintf(__('Unknown data source type: %s', 'ai-agent-for-wpos'), $type)]);
                return;
            }

            // Fetch test data with a limit for preview
            $test_config = array_merge($config, ['limit' => 5]);
            $items = $source->fetch([], $test_config);

            // Get available fields for this source
            $fields = $source->getAvailableFields();

            wp_send_json_success([
                'items' => $items,
                'total' => count($items),
                'fields' => $fields,
                'type' => $type,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle admin visual preview AJAX request
     * Renders a widget preview in an iframe for the visual editor
     */
    public function handleAdminVisualPreview(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- POST nonce checked below
        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'wpos_nonce')) {
            wp_die(esc_html__('Invalid security token.', 'ai-agent-for-wpos'), '', ['response' => 403]);
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'ai-agent-for-wpos'), '', ['response' => 403]);
        }

        // Get template data from POST
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $html = wp_unslash($_POST['html'] ?? '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $css = wp_unslash($_POST['css'] ?? '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $js = wp_unslash($_POST['js'] ?? '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $controls = $this->parseJson($_POST['controls'] ?? '[]') ?: [];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $widget_name = sanitize_key($_POST['widget_name'] ?? 'preview_widget');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $visual_mode = isset($_POST['visual_mode']) && $_POST['visual_mode'] === '1';

        try {
            $twig = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TwigEngine::class);
            $data_source_registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);

            $renderer = new \WPOS\Template\TemplateRenderer($twig, $data_source_registry);

            // Build default settings from controls
            $settings = [];
            foreach ($controls as $control) {
                if (isset($control['name'])) {
                    $settings[$control['name']] = $control['default'] ?? '';
                }
            }

            // Generate a unique ID for the widget
            $unique_id = 'ewb_preview_' . substr(md5(uniqid()), 0, 8);

            // Render the widget
            $rendered_html = $renderer->render($html, array_merge($settings, [
                'uc_id' => $unique_id,
                'is_editor' => true,
            ]), null);

            $rendered_css = $renderer->renderCss($css, array_merge($settings, [
                'uc_id' => $unique_id,
            ]));

            // Output as a complete HTML page for the iframe
            $this->outputVisualPreviewPage($rendered_html, $rendered_css, $js, $unique_id, $widget_name, $visual_mode);
        } catch (\Exception $e) {
            $this->outputVisualPreviewError($e->getMessage());
        }

        exit;
    }

    /**
     * Output visual preview page HTML
     */
    private function outputVisualPreviewPage(string $html, string $css, string $js, string $unique_id, string $widget_name, bool $visual_mode): void {
        // Get visual editor assets URL
        $visual_editor_js = WPOS_URL . 'assets/visual-editor/js/visual-editor.js';
        $visual_editor_css = WPOS_URL . 'assets/visual-editor/css/visual-editor.css';

        header('Content-Type: text/html; charset=utf-8');
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php esc_html_e('Widget Preview', 'ai-agent-for-wpos'); ?></title>
    <?php wp_head(); ?>
    <style id="ewb-preview-styles">
        body {
            margin: 0;
            padding: 20px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            background: #fff;
        }
        <?php echo $css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </style>
    <?php if ($visual_mode): ?>
    <link rel="stylesheet" href="<?php echo esc_url($visual_editor_css); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone visual-editor document rendered outside the WP admin page lifecycle; URL is esc_url()-escaped. ?>">
    <?php endif; ?>
</head>
<body>
    <div id="<?php echo esc_attr($unique_id); ?>" class="wpc-widget-container" data-wpc-widget="<?php echo esc_attr($widget_name); ?>">
        <?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </div>

    <?php if (!empty($js)): ?>
    <script>
    (function() {
        <?php echo $js; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    })();
    </script>
    <?php endif; ?>

    <?php if ($visual_mode): ?>
    <script>
        // Visual editor configuration
        window.ewbVisualConfig = {
            widgetName: <?php echo wp_json_encode($widget_name); ?>,
            widgetId: <?php echo wp_json_encode($unique_id); ?>,
            isVisualMode: true
        };
    </script>
    <script src="<?php echo esc_url($visual_editor_js); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Standalone visual-editor document rendered outside the WP admin page lifecycle; URL is esc_url()-escaped. ?>"></script>
    <script>
        // Initialize visual editor when ready
        document.addEventListener('DOMContentLoaded', function() {
            // Notify parent that preview is ready
            window.parent.postMessage({
                type: 'ewb:visual:ready',
                widgetName: <?php echo wp_json_encode($widget_name); ?>,
                widgetId: <?php echo wp_json_encode($unique_id); ?>
            }, '*');
        });
    </script>
    <?php endif; ?>

    <?php wp_footer(); ?>
</body>
</html>
        <?php
    }

    /**
     * Output visual preview error page
     */
    private function outputVisualPreviewError(string $message): void {
        header('Content-Type: text/html; charset=utf-8');
        ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title><?php esc_html_e('Preview Error', 'ai-agent-for-wpos'); ?></title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            padding: 40px;
            background: #fcf0f1;
            color: #d63638;
        }
        .error-box {
            background: #fff;
            border: 1px solid #d63638;
            border-radius: 4px;
            padding: 20px;
        }
        h2 { margin: 0 0 10px; }
        pre {
            background: #f6f7f7;
            padding: 10px;
            border-radius: 4px;
            overflow: auto;
            font-size: 12px;
        }
    </style>
</head>
<body>
    <div class="error-box">
        <h2><?php esc_html_e('Template Error', 'ai-agent-for-wpos'); ?></h2>
        <pre><?php echo esc_html($message); ?></pre>
    </div>
</body>
</html>
        <?php
    }

    /**
     * Parse JSON string safely
     *
     * @param string $json JSON string
     * @return mixed|null
     */
    private function parseJson(string $json) {
        if (empty($json)) {
            return null;
        }

        $data = json_decode(stripslashes($json), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        return $data;
    }

    /**
     * Handle chat widget preview (GET-based, for iframe src in the chat UI).
     * Renders a widget inside a full WordPress page shell with theme styles.
     */
    public function handleChatWidgetPreview(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'ai-agent-for-wpos'), '', ['response' => 403]);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview, admin-authenticated
        $widget_id = (int) ($_GET['widget_id'] ?? 0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $compact = isset($_GET['compact']);

        if ($widget_id <= 0) {
            wp_die(esc_html__('Invalid widget ID.', 'ai-agent-for-wpos'));
        }

        $widget = $this->repository->getById($widget_id);
        if (!$widget) {
            wp_die(esc_html__('Widget not found.', 'ai-agent-for-wpos'));
        }

        try {
            $twig = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TwigEngine::class);
            $data_source_registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);
            $renderer = new \WPOS\Template\TemplateRenderer($twig, $data_source_registry);

            // Build default settings from controls (recurse into sections)
            $settings = [];
            $extractDefaults = function (array $controls) use (&$settings, &$extractDefaults) {
                foreach ($controls as $control) {
                    if (isset($control['name']) && $control['type'] !== 'section') {
                        $settings[$control['name']] = $control['default'] ?? '';
                    }
                    if (!empty($control['controls']) && is_array($control['controls'])) {
                        $extractDefaults($control['controls']);
                    }
                }
            };
            $extractDefaults($widget->getControls());

            // Fetch data source items if the widget has one configured
            $items = [];
            if ($widget->hasDataSource()) {
                try {
                    $dsConfig = $widget->getDataSourceConfig();
                    $source = $data_source_registry->get($dsConfig['type'] ?? '');
                    if ($source) {
                        $items = $source->fetch($settings, $dsConfig['config'] ?? []);
                    }
                } catch (\Exception $e) {
                    // Silently continue with empty items if data source fails
                }
            }

            $unique_id = 'ewb_chat_preview_' . $widget_id;

            // Render the widget with controls defaults + data source
            $output = $renderer->render($widget, $settings, $items, $unique_id);

            // Output as a complete HTML page for the iframe
            $this->outputChatPreviewPage($output, $widget, $unique_id, $compact);
        } catch (\Exception $e) {
            $this->outputVisualPreviewError($e->getMessage());
        }

        exit;
    }

    /**
     * Output chat preview page HTML (for iframe embedding in the chat UI).
     */
    private function outputChatPreviewPage(string $html, \WPOS\Widget\WidgetDefinition $widget, string $unique_id, bool $compact): void {
        // Cache-busted with the file's own mtime — this script is loaded as a
        // plain <script src>, not via wp_enqueue_script, so without a version
        // query string the browser can keep serving a stale cached copy of
        // the inspector across edits even when the preview iframe reloads.
        $inspector_js_path = WPOS_PATH . 'assets/preview-inspector/inspector-bridge.js';
        $inspector_js = WPOS_URL . 'assets/preview-inspector/inspector-bridge.js'
            . '?v=' . (file_exists($inspector_js_path) ? filemtime($inspector_js_path) : WPOS_VERSION);

        // Hide admin bar in preview
        add_filter('show_admin_bar', '__return_false');

        header('Content-Type: text/html; charset=utf-8');
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html($widget->getTitle()); ?> — Preview</title>
    <?php wp_head(); ?>
    <style id="ewb-chat-preview-styles">
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            overflow: auto;
            <?php if ($compact): ?>
            /* Compact dropdown thumbnail — small inset, light surface (unchanged). */
            padding: 8px;
            background: #fff;
            <?php else: ?>
            /* Full-bleed preview — no padding so a full-width widget still
               renders edge-to-edge. Surrounding empty space is the dark theme
               color (#171717) rather than white (kanban #147). The component is
               centered BOTH ways within the preview area:
                 - justify-content:center → vertical centering (was pinned to
                   the top with a big dark gap below).
                 - align-items:stretch    → the widget fills the full width so
                   there's no side gap (a full-width hero reads edge-to-edge). */
            padding: 0;
            background: #171717;
            min-height: 100vh;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: stretch;
            <?php endif; ?>
        }
        #wpadminbar { display: none !important; }
        html { margin-top: 0 !important; }
    </style>
</head>
<body class="ewb-chat-preview <?php echo $compact ? 'ewb-compact' : ''; ?>">
    <div id="<?php echo esc_attr($unique_id); ?>" class="wpc-widget-container" data-wpc-widget="<?php echo esc_attr($widget->getName()); ?>" data-wpc-widget-id="<?php echo esc_attr($widget->getId()); ?>">
        <?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </div>

    <?php wp_footer(); ?>

    <script src="<?php echo esc_url($inspector_js); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Standalone inspector document rendered outside the WP admin page lifecycle; URL is esc_url()-escaped. ?>"></script>
    <script>
        // Notify parent that preview is ready
        document.addEventListener('DOMContentLoaded', function() {
            window.parent.postMessage({
                type: 'ewb-preview-ready',
                widgetId: <?php echo (int) $widget->getId(); ?>,
                widgetName: <?php echo wp_json_encode($widget->getName()); ?>
            }, '*');
        });
    </script>
</body>
</html>
        <?php
    }
}
