<?php
/**
 * Visual Editor Controller
 *
 * Main controller for the visual editor overlay system.
 * Handles WordPress hooks, AJAX endpoints, and asset enqueuing.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;

/**
 * Controller for the Visual Editor functionality
 */
class VisualEditorController {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Template mapper
     */
    private TemplateMapper $templateMapper;

    /**
     * Constructor
     *
     * @param WidgetRepository $repository Widget repository
     * @param TemplateMapper $templateMapper Template mapper
     */
    public function __construct(WidgetRepository $repository, TemplateMapper $templateMapper) {
        $this->repository = $repository;
        $this->templateMapper = $templateMapper;
    }

    /**
     * Initialize the controller and register hooks
     */
    public function init(): void {
        // Enqueue assets in Elementor preview
        add_action('elementor/preview/enqueue_scripts', [$this, 'enqueuePreviewAssets']);
        add_action('elementor/preview/enqueue_styles', [$this, 'enqueuePreviewStyles']);

        // Enqueue assets in Elementor editor (parent frame)
        add_action('elementor/editor/after_enqueue_scripts', [$this, 'enqueueEditorAssets']);

        // Add Visual Edit button to EWB widgets
        add_action('elementor/element/after_section_end', [$this, 'addVisualEditControl'], 10, 3);

        // Register AJAX handlers
        add_action('wp_ajax_ewb_visual_get_mapping', [$this, 'ajaxGetMapping']);
        add_action('wp_ajax_ewb_visual_save_widget', [$this, 'ajaxSaveToWidget']);
        add_action('wp_ajax_ewb_visual_save_instance', [$this, 'ajaxSaveToInstance']);
        add_action('wp_ajax_ewb_visual_preview', [$this, 'ajaxPreviewChanges']);

        // Code panel AJAX handlers
        add_action('wp_ajax_ewb_get_widget_code', [$this, 'ajaxGetWidgetCode']);
        add_action('wp_ajax_ewb_save_widget_code', [$this, 'ajaxSaveWidgetCode']);

        // Filter to inject mapping data into rendered output
        add_filter('wpos/render/output', [$this, 'injectVisualEditorData'], 10, 4);
    }

    /**
     * Enqueue scripts in Elementor preview iframe
     */
    public function enqueuePreviewAssets(): void {
        $version = WPOS_VERSION ?? '1.0.0';

        // Main visual editor script
        wp_enqueue_script(
            'ewb-visual-editor',
            WPOS_URL . 'assets/visual-editor/js/visual-editor.js',
            ['jquery'],
            $version,
            true
        );

        // Selection manager
        wp_enqueue_script(
            'ewb-selection-manager',
            WPOS_URL . 'assets/visual-editor/js/selection-manager.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Template mapper (client-side)
        wp_enqueue_script(
            'ewb-template-mapper',
            WPOS_URL . 'assets/visual-editor/js/template-mapper.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Text editor
        wp_enqueue_script(
            'ewb-text-editor',
            WPOS_URL . 'assets/visual-editor/js/editors/text-editor.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Style editor
        wp_enqueue_script(
            'ewb-style-editor',
            WPOS_URL . 'assets/visual-editor/js/editors/style-editor.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Save manager
        wp_enqueue_script(
            'ewb-save-manager',
            WPOS_URL . 'assets/visual-editor/js/save-manager.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Twig abstractor (loops, conditionals, variables visualization)
        wp_enqueue_script(
            'ewb-twig-abstractor',
            WPOS_URL . 'assets/visual-editor/js/editors/twig-abstractor.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // History manager (undo/redo)
        wp_enqueue_script(
            'ewb-history-manager',
            WPOS_URL . 'assets/visual-editor/js/history-manager.js',
            ['ewb-visual-editor'],
            $version,
            true
        );

        // Localize script with configuration
        wp_localize_script('ewb-visual-editor', 'ewbVisualEditor', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ewb_visual_editor'),
            'isEditor' => true,
            'i18n' => [
                'selectElement' => __('Click to select element', 'ai-agent-for-wpos'),
                'editText' => __('Double-click to edit text', 'ai-agent-for-wpos'),
                'save' => __('Save', 'ai-agent-for-wpos'),
                'saveToWidget' => __('Save to Widget', 'ai-agent-for-wpos'),
                'saveToWidgetDesc' => __('Update the widget template. All instances will be affected.', 'ai-agent-for-wpos'),
                'saveToInstance' => __('Save to This Instance', 'ai-agent-for-wpos'),
                'saveToInstanceDesc' => __('Only this widget instance will be affected.', 'ai-agent-for-wpos'),
                'saveChanges' => __('Save Changes', 'ai-agent-for-wpos'),
                'saveDescription' => __('Choose where to save your changes:', 'ai-agent-for-wpos'),
                'noChanges' => __('No changes to save', 'ai-agent-for-wpos'),
                'unsavedChanges' => __('You have unsaved changes. Discard them?', 'ai-agent-for-wpos'),
                'applyToAll' => __('Apply to all items', 'ai-agent-for-wpos'),
                'applyToThis' => __('Apply to this item only', 'ai-agent-for-wpos'),
                'dynamicValue' => __('Dynamic value from:', 'ai-agent-for-wpos'),
                'loopItem' => __('Loop item', 'ai-agent-for-wpos'),
                'conditional' => __('Conditional', 'ai-agent-for-wpos'),
                'saving' => __('Saving...', 'ai-agent-for-wpos'),
                'saved' => __('Changes saved successfully!', 'ai-agent-for-wpos'),
                'error' => __('Error saving changes', 'ai-agent-for-wpos'),
                'cancel' => __('Cancel', 'ai-agent-for-wpos'),
                'apply' => __('Apply', 'ai-agent-for-wpos'),
                'repeatBlock' => __('Repeat Block', 'ai-agent-for-wpos'),
                'items' => __('items', 'ai-agent-for-wpos'),
                'editLoop' => __('Edit Loop', 'ai-agent-for-wpos'),
                'loopSettings' => __('Loop Settings', 'ai-agent-for-wpos'),
                'dataSource' => __('Data Source', 'ai-agent-for-wpos'),
                'dataSourceHelp' => __('The array being iterated', 'ai-agent-for-wpos'),
                'itemVariable' => __('Item Variable', 'ai-agent-for-wpos'),
                'itemVariableHelp' => __('Use this to access item properties', 'ai-agent-for-wpos'),
                'twigSyntax' => __('Twig Syntax', 'ai-agent-for-wpos'),
                'loopUpdated' => __('Loop updated', 'ai-agent-for-wpos'),
                'toggleVisibility' => __('Toggle Visibility', 'ai-agent-for-wpos'),
                'conditionalSettings' => __('Conditional Display', 'ai-agent-for-wpos'),
                'condition' => __('Condition', 'ai-agent-for-wpos'),
                'conditionHelp' => __('Element shows when this evaluates to true', 'ai-agent-for-wpos'),
                'commonConditions' => __('Common Conditions', 'ai-agent-for-wpos'),
                'removeCondition' => __('Remove Condition', 'ai-agent-for-wpos'),
                'conditionUpdated' => __('Condition updated', 'ai-agent-for-wpos'),
                'conditionRemoved' => __('Condition removed', 'ai-agent-for-wpos'),
                'undo' => __('Undo', 'ai-agent-for-wpos'),
                'redo' => __('Redo', 'ai-agent-for-wpos'),
                'undone' => __('Undone', 'ai-agent-for-wpos'),
                'redone' => __('Redone', 'ai-agent-for-wpos'),
                'nothingToUndo' => __('Nothing to undo', 'ai-agent-for-wpos'),
                'nothingToRedo' => __('Nothing to redo', 'ai-agent-for-wpos'),
            ],
        ]);
    }

    /**
     * Enqueue styles in Elementor preview iframe
     */
    public function enqueuePreviewStyles(): void {
        $version = WPOS_VERSION ?? '1.0.0';

        wp_enqueue_style(
            'ewb-visual-editor',
            WPOS_URL . 'assets/visual-editor/css/visual-editor.css',
            [],
            $version
        );
    }

    /**
     * Enqueue scripts in Elementor editor (parent frame)
     */
    public function enqueueEditorAssets(): void {
        $version = WPOS_VERSION ?? '1.0.0';

        wp_enqueue_script(
            'ewb-editor-integration',
            WPOS_URL . 'assets/elementor/js/ewb-editor-integration.js',
            ['elementor-editor'],
            $version,
            true
        );

        wp_localize_script('ewb-editor-integration', 'ewbEditorIntegration', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ewb_visual_editor'),
            // Bundled Monaco (same path as Plugin.php); the script never uses a CDN.
            'monacoBase' => WPOS_URL . 'assets/monaco-editor-0.55.1/package/min',
            'i18n' => [
                'visualEdit' => __('Visual Edit', 'ai-agent-for-wpos'),
                'exitVisualEdit' => __('Exit Visual Edit', 'ai-agent-for-wpos'),
            ],
        ]);
    }

    /**
     * Add Visual Edit button to EWB widget controls
     *
     * @param \Elementor\Controls_Stack $element The element
     * @param string $section_id Section ID
     * @param array $args Section arguments
     */
    public function addVisualEditControl($element, string $section_id, array $args): void {
        // Only add to EWB widgets
        $widget_name = $element->get_name();
        if (strpos($widget_name, 'ewb_') !== 0) {
            return;
        }

        // Add after the first content section
        if ($section_id !== 'section_content' && $section_id !== 'content_section') {
            return;
        }

        $element->start_controls_section(
            'ewb_visual_editor_section',
            [
                'label' => __('Visual Editor', 'ai-agent-for-wpos'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ]
        );

        $element->add_control(
            'ewb_visual_edit_button',
            [
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => sprintf(
                    '<button type="button" class="elementor-button ewb-visual-edit-btn" data-widget-name="%s" onclick="console.log(\'Button clicked!\', this.dataset.widgetName); if(window.EWBEditorIntegration) { window.EWBEditorIntegration.activateVisualEdit(this.dataset.widgetName); } else { alert(\'EWB Integration not loaded\'); }">
                        <i class="eicon-edit"></i>
                        <span>%s</span>
                    </button>
                    <p class="elementor-control-field-description">%s</p>',
                    esc_attr($widget_name),
                    __('Open Visual Editor', 'ai-agent-for-wpos'),
                    __('Edit this widget visually - click elements to change text, styles, and structure.', 'ai-agent-for-wpos')
                ),
                'content_classes' => 'ewb-visual-edit-control',
            ]
        );

        $element->end_controls_section();
    }

    /**
     * Inject visual editor data attributes into rendered output
     *
     * @param string $output The rendered output
     * @param string $widget_name Widget name
     * @param array $settings Widget settings
     * @param array $items Data source items
     * @return string Modified output
     */
    public function injectVisualEditorData(string $output, string $widget_name, array $settings, array $items): string {
        // Only inject in Elementor editor mode
        if (!$this->isElementorEditor()) {
            return $output;
        }

        // Get the widget from database
        $widget = $this->repository->findByName($widget_name);
        if (!$widget) {
            return $output;
        }

        // Generate mapping from the HTML template
        $htmlTemplate = $widget->getHtmlTemplate();
        $mapping = $this->templateMapper->generateMapping($htmlTemplate);

        // Inject data attributes into the rendered output
        $output = $this->templateMapper->injectMappingAttributes($output, $mapping, 'ewb_' . $widget->getId());

        // Add mapping data as a JSON script tag for client-side use
        $mappingJson = wp_json_encode([
            'widgetId' => $widget->getId(),
            'widgetName' => $widget_name,
            'mapping' => $mapping,
            'templates' => [
                'html' => $htmlTemplate,
                'css' => $widget->getCssTemplate(),
                'js' => $widget->getJsTemplate(),
            ],
        ]);

        $output .= sprintf(
            '<script type="application/json" class="ewb-visual-mapping" data-widget="%s">%s</script>',
            esc_attr($widget_name),
            $mappingJson
        );

        return $output;
    }

    /**
     * Gate for every handler that reads or rewrites a widget template.
     *
     * A widget template renders on every page that uses it, so these handlers
     * need the same standing as the REST widget routes (manage_options), not
     * the edit_posts a Contributor holds. Handlers that WRITE template code
     * additionally need unfiltered_html: the code is stored as-is and may carry
     * <script>, so a user WordPress itself would run through kses (a multisite
     * site admin, or anyone under DISALLOW_UNFILTERED_HTML) must not be able to
     * persist it (decision D3, tracker #389).
     *
     * Ends the request on refusal (wp_send_json_error never returns).
     *
     * @param bool $writesCode True when the handler persists template code.
     */
    private function requireWidgetAccess(bool $writesCode = false): void {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'ai-agent-for-wpos')]);
        }

        if ($writesCode && !current_user_can('unfiltered_html')) {
            wp_send_json_error([
                'message' => __('Permission denied: changing widget code requires the unfiltered_html capability.', 'ai-agent-for-wpos'),
            ]);
        }
    }

    /**
     * AJAX: Get mapping data for a widget
     */
    public function ajaxGetMapping(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        $this->requireWidgetAccess();

        $widget_id = isset($_POST['widget_id']) ? intval($_POST['widget_id']) : 0;

        if (!$widget_id) {
            wp_send_json_error(['message' => __('Widget ID required', 'ai-agent-for-wpos')]);
        }

        $widget = $this->repository->getById($widget_id);
        if (!$widget) {
            wp_send_json_error(['message' => __('Widget not found', 'ai-agent-for-wpos')]);
        }

        $mapping = $this->templateMapper->generateMapping($widget->getHtmlTemplate());

        wp_send_json_success([
            'widgetId' => $widget->getId(),
            'widgetName' => $widget->getName(),
            'mapping' => $mapping,
            'templates' => [
                'html' => $widget->getHtmlTemplate(),
                'css' => $widget->getCssTemplate(),
                'js' => $widget->getJsTemplate(),
            ],
        ]);
    }

    /**
     * AJAX: Save visual changes to widget template
     */
    public function ajaxSaveToWidget(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        $this->requireWidgetAccess(true);

        $widget_id = isset($_POST['widget_id']) ? intval($_POST['widget_id']) : 0;
        $changes = isset($_POST['changes']) ? json_decode(wp_unslash($_POST['changes']), true) : [];

        if (!$widget_id) {
            wp_send_json_error(['message' => __('Widget ID required', 'ai-agent-for-wpos')]);
        }

        if (empty($changes)) {
            wp_send_json_error(['message' => __('No changes provided', 'ai-agent-for-wpos')]);
        }

        $widget = $this->repository->getById($widget_id);
        if (!$widget) {
            wp_send_json_error(['message' => __('Widget not found', 'ai-agent-for-wpos')]);
        }

        try {
            $updater = new TemplateUpdater();

            // Apply HTML changes
            $htmlTemplate = $widget->getHtmlTemplate();
            if (!empty($changes['html'])) {
                $htmlTemplate = $updater->applyHtmlChanges($htmlTemplate, $changes['html']);
            }

            // Apply CSS changes
            $cssTemplate = $widget->getCssTemplate();
            if (!empty($changes['css'])) {
                $cssTemplate = $updater->applyCssChanges($cssTemplate, $changes['css']);
            }

            // Update the widget
            $this->repository->update($widget_id, [
                'templates' => wp_json_encode([
                    'html' => $htmlTemplate,
                    'css' => $cssTemplate,
                    'js' => $widget->getJsTemplate(),
                ]),
            ]);

            wp_send_json_success([
                'message' => __('Widget updated successfully', 'ai-agent-for-wpos'),
                'widgetId' => $widget_id,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Save visual changes as instance override
     */
    public function ajaxSaveToInstance(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => __('Permission denied', 'ai-agent-for-wpos')]);
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        $element_id = isset($_POST['element_id']) ? sanitize_text_field($_POST['element_id']) : '';
        $overrides = isset($_POST['overrides']) ? json_decode(wp_unslash($_POST['overrides']), true) : [];

        if (!$post_id || !$element_id) {
            wp_send_json_error(['message' => __('Post ID and Element ID required', 'ai-agent-for-wpos')]);
        }

        // edit_posts says the user can edit SOME post; this writes ONE post's
        // _elementor_data, so it needs edit_post on that post (a Contributor
        // must not be able to rewrite another author's page).
        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => __('Permission denied', 'ai-agent-for-wpos')]);
        }

        try {
            $handler = new InstanceOverrideHandler();
            $result = $handler->saveOverride($post_id, $element_id, $overrides);

            if ($result) {
                wp_send_json_success([
                    'message' => __('Instance override saved', 'ai-agent-for-wpos'),
                ]);
            } else {
                wp_send_json_error(['message' => __('Failed to save override', 'ai-agent-for-wpos')]);
            }
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Preview changes without saving
     */
    public function ajaxPreviewChanges(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        $this->requireWidgetAccess();

        $widget_id = isset($_POST['widget_id']) ? intval($_POST['widget_id']) : 0;
        $changes = isset($_POST['changes']) ? json_decode(wp_unslash($_POST['changes']), true) : [];
        $settings = isset($_POST['settings']) ? json_decode(wp_unslash($_POST['settings']), true) : [];

        if (!$widget_id) {
            wp_send_json_error(['message' => __('Widget ID required', 'ai-agent-for-wpos')]);
        }

        $widget = $this->repository->getById($widget_id);
        if (!$widget) {
            wp_send_json_error(['message' => __('Widget not found', 'ai-agent-for-wpos')]);
        }

        try {
            $updater = new TemplateUpdater();

            // Apply changes temporarily
            $htmlTemplate = $widget->getHtmlTemplate();
            if (!empty($changes['html'])) {
                $htmlTemplate = $updater->applyHtmlChanges($htmlTemplate, $changes['html']);
            }

            $cssTemplate = $widget->getCssTemplate();
            if (!empty($changes['css'])) {
                $cssTemplate = $updater->applyCssChanges($cssTemplate, $changes['css']);
            }

            // Render the preview
            $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);
            $output = $renderer->preview($htmlTemplate, $cssTemplate, $widget->getJsTemplate(), $settings);

            wp_send_json_success([
                'html' => $output,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Get widget code by name
     */
    public function ajaxGetWidgetCode(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        $this->requireWidgetAccess();

        $widget_name = isset($_POST['widget_name']) ? sanitize_text_field($_POST['widget_name']) : '';

        if (empty($widget_name)) {
            wp_send_json_error(['message' => __('Widget name required', 'ai-agent-for-wpos')]);
        }

        // Find widget by name
        $widget = $this->repository->findByName($widget_name);

        if (!$widget) {
            wp_send_json_error(['message' => __('Widget not found', 'ai-agent-for-wpos')]);
        }

        wp_send_json_success([
            'widget_id' => $widget->getId(),
            'widget_name' => $widget->getName(),
            'title' => $widget->getTitle(),
            'html' => $widget->getHtmlTemplate(),
            'css' => $widget->getCssTemplate(),
            'js' => $widget->getJsTemplate(),
        ]);
    }

    /**
     * AJAX: Save widget code from code panel
     */
    public function ajaxSaveWidgetCode(): void {
        check_ajax_referer('ewb_visual_editor', 'nonce');

        $this->requireWidgetAccess(true);

        $widget_id = isset($_POST['widget_id']) ? intval($_POST['widget_id']) : 0;
        $html = isset($_POST['html']) ? wp_unslash($_POST['html']) : '';
        $css = isset($_POST['css']) ? wp_unslash($_POST['css']) : '';
        $js = isset($_POST['js']) ? wp_unslash($_POST['js']) : '';

        if (!$widget_id) {
            wp_send_json_error(['message' => __('Widget ID required', 'ai-agent-for-wpos')]);
        }

        $widget = $this->repository->getById($widget_id);
        if (!$widget) {
            wp_send_json_error(['message' => __('Widget not found', 'ai-agent-for-wpos')]);
        }

        try {
            // Update the widget templates
            $this->repository->update($widget_id, [
                'templates' => wp_json_encode([
                    'html' => $html,
                    'css' => $css,
                    'js' => $js,
                ]),
            ]);

            wp_send_json_success([
                'message' => __('Widget saved successfully', 'ai-agent-for-wpos'),
                'widget_id' => $widget_id,
            ]);
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * Check if we're in Elementor editor/preview mode
     * This returns true in BOTH the editor frame AND the preview iframe
     *
     * @return bool
     */
    private function isElementorEditor(): bool {
        if (!class_exists('\Elementor\Plugin') || !\Elementor\Plugin::$instance) {
            return false;
        }

        $plugin = \Elementor\Plugin::$instance;

        // Check if we're in the editor frame (edit mode)
        if ($plugin->editor && $plugin->editor->is_edit_mode()) {
            return true;
        }

        // Check if we're in the preview iframe (preview mode)
        // This is critical - the preview iframe is NOT in edit mode but IS in preview mode
        if ($plugin->preview && $plugin->preview->is_preview_mode()) {
            return true;
        }

        // Fallback: check for elementor-preview query parameter
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['elementor-preview']) || isset($_GET['elementor_preview'])) {
            return true;
        }

        return false;
    }
}
