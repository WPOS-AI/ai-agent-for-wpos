<?php
/**
 * Widget Editor Admin Page
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Core\Plugin;
use WPOS\Database\WidgetRepository;
use WPOS\Widget\WidgetDefinition;
use WPOS\Control\ControlTypes;
use WPOS\DataSource\DataSourceRegistry;

/**
 * Renders the widget editor admin page
 */
class WidgetEditor {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Current widget (if editing)
     */
    private ?WidgetDefinition $widget = null;

    /**
     * Is this a new widget?
     */
    private bool $isNew = true;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = Plugin::instance()->get(WidgetRepository::class);

        // Load widget if editing
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only operation, nonce checked on form submission
        $widget_id = isset($_GET['widget_id']) ? absint($_GET['widget_id']) : 0;
        if ($widget_id > 0) {
            $this->widget = $this->repository->find($widget_id);
            if ($this->widget !== null) {
                $this->isNew = false;
            }
        }
    }

    /**
     * Render the widget editor page
     */
    public function render(): void {
        $page_title = $this->isNew
            ? __('New Widget', 'ai-agent-for-wpos')
            : $this->widget->getTitle();
        ?>
        <div class="ewb-editor-wrap">
            <form id="ewb-widget-form" method="post">
                <?php wp_nonce_field('ewb_save_widget', 'ewb_nonce'); ?>
                <input type="hidden" name="widget_id" value="<?php echo esc_attr($this->widget ? $this->widget->getId() : 0); ?>">

                <!-- Header Bar -->
                <?php $this->renderHeader($page_title); ?>

                <!-- Main Editor Body -->
                <div class="ewb-editor-body">
                    <!-- Left Panel: Controls & Data -->
                    <div class="ewb-panel-left">
                        <?php $this->renderLeftPanel(); ?>
                    </div>

                    <!-- Center Panel: Template Editor -->
                    <div class="ewb-panel-center">
                        <?php $this->renderTemplateEditor(); ?>
                    </div>

                    <!-- Right Panel: Preview -->
                    <div class="ewb-panel-right">
                        <?php $this->renderPreviewPanel(); ?>
                    </div>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * Render header bar
     */
    private function renderHeader(string $title): void {
        ?>
        <div class="ewb-header">
            <div class="ewb-header-left">
                <a href="<?php echo esc_url(AdminMenu::getListUrl()); ?>" class="ewb-btn ewb-btn-ghost ewb-btn-icon" title="<?php esc_attr_e('Back to List', 'ai-agent-for-wpos'); ?>">
                    <i class="dashicons dashicons-arrow-left-alt2"></i>
                </a>

                <div class="ewb-header-title">
                    <div class="ewb-widget-icon">
                        <i class="<?php echo esc_attr($this->widget ? $this->widget->getIcon() : 'eicon-code'); ?>"></i>
                    </div>
                    <div>
                        <h1><?php echo esc_html($title); ?></h1>
                        <?php if (!$this->isNew): ?>
                            <code style="font-size:11px;color:var(--ewb-text-muted);"><?php echo esc_html($this->widget->getName()); ?></code>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="ewb-header-actions">
                <label class="ewb-form-checkbox" style="margin-inline-end:16px;">
                    <input type="checkbox" id="widget_active" name="widget_active" value="1"
                           <?php checked($this->widget ? $this->widget->isActive() : true); ?>>
                    <?php esc_html_e('Active', 'ai-agent-for-wpos'); ?>
                </label>

                <button type="button" class="ewb-btn ewb-btn-secondary ewb-btn-sm" id="ewb-preview-widget">
                    <i class="dashicons dashicons-visibility"></i>
                    <?php esc_html_e('Preview', 'ai-agent-for-wpos'); ?>
                </button>

                <button type="submit" class="ewb-btn ewb-btn-primary" id="ewb-save-widget">
                    <i class="dashicons dashicons-saved"></i>
                    <?php echo $this->isNew ? esc_html__('Create Widget', 'ai-agent-for-wpos') : esc_html__('Save Changes', 'ai-agent-for-wpos'); ?>
                </button>
            </div>
        </div>
        <?php
    }

    /**
     * Render left panel with tabs
     */
    private function renderLeftPanel(): void {
        ?>
        <div class="ewb-tabs">
            <button type="button" class="ewb-tab active" data-tab="controls">Controls</button>
            <button type="button" class="ewb-tab" data-tab="data">Data Source</button>
            <button type="button" class="ewb-tab" data-tab="settings">Settings</button>
        </div>

        <!-- Controls Tab -->
        <div class="ewb-tab-content active" data-tab="controls">
            <?php $this->renderControlsPanel(); ?>
        </div>

        <!-- Data Source Tab -->
        <div class="ewb-tab-content" data-tab="data">
            <?php $this->renderDataSourcePanel(); ?>
        </div>

        <!-- Settings Tab -->
        <div class="ewb-tab-content" data-tab="settings">
            <?php $this->renderSettingsPanel(); ?>
        </div>
        <?php
    }

    /**
     * Render controls builder panel
     */
    private function renderControlsPanel(): void {
        $controls = $this->widget ? $this->widget->getControls() : [];
        ?>
        <div class="ewb-controls-builder">
            <div class="ewb-controls-toolbar">
                <div class="ewb-view-toggle">
                    <button type="button" class="active" data-mode="visual">Visual</button>
                    <button type="button" data-mode="json">JSON</button>
                </div>
            </div>

            <!-- Visual Builder -->
            <div class="ewb-controls-visual ewb-panel-content">
                <div class="ewb-controls-list">
                    <!-- Controls will be rendered by JavaScript -->
                </div>
            </div>

            <!-- JSON Editor (hidden by default) -->
            <div class="ewb-controls-json ewb-panel-content" style="display:none;">
                <textarea id="widget_controls" name="widget_controls" class="ewb-form-textarea" style="height:300px;"><?php
                    echo esc_textarea(wp_json_encode($controls, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                ?></textarea>
            </div>

            <!-- Control Editor -->
            <div class="ewb-panel-header" style="border-top:1px solid var(--ewb-border);">
                <h3>Control Properties</h3>
            </div>
            <div class="ewb-control-editor ewb-panel-content">
                <div class="ewb-control-editor-empty">
                    <i class="dashicons dashicons-welcome-widgets-menus" style="font-size:48px;opacity:0.3;margin-bottom:16px;"></i>
                    <p>Select a control to edit its properties</p>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render data source panel
     */
    private function renderDataSourcePanel(): void {
        $data_source_registry = Plugin::instance()->get(DataSourceRegistry::class);
        $sources = $data_source_registry->getAll();
        $current_source = $this->widget ? $this->widget->getDataSourceConfig() : null;
        ?>
        <div class="ewb-datasource-config ewb-panel-content">
            <h4 style="margin:0 0 16px;font-size:12px;font-weight:600;color:var(--ewb-text-muted);text-transform:uppercase;letter-spacing:0.5px;">
                Select Data Source
            </h4>

            <div class="ewb-datasource-selector">
                <div class="ewb-datasource-option<?php echo empty($current_source['type']) ? ' selected' : ''; ?>" data-type="">
                    <i class="dashicons dashicons-minus"></i>
                    <span>None</span>
                </div>
                <?php foreach ($sources as $type => $source): ?>
                    <div class="ewb-datasource-option<?php echo ($current_source['type'] ?? '') === $type ? ' selected' : ''; ?>" data-type="<?php echo esc_attr($type); ?>">
                        <i class="dashicons <?php echo esc_attr($this->getDataSourceIcon($type)); ?>"></i>
                        <span><?php echo esc_html($source->getLabel()); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>

            <input type="hidden" id="data_source_type" name="data_source_type" value="<?php echo esc_attr($current_source['type'] ?? ''); ?>">

            <div class="ewb-datasource-fields">
                <?php if (!empty($current_source['type'])): ?>
                    <p style="color:var(--ewb-text-muted);font-size:13px;">
                        Configure your data source settings below or test it to see sample data.
                    </p>
                <?php else: ?>
                    <p style="color:var(--ewb-text-muted);font-size:13px;">
                        Select a data source to configure it. Data sources provide dynamic content like posts, users, or API data.
                    </p>
                <?php endif; ?>
            </div>

            <textarea id="data_source_config" name="data_source_config" style="display:none;"><?php
                echo esc_textarea(wp_json_encode($current_source['config'] ?? new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            ?></textarea>
        </div>
        <?php
    }

    /**
     * Render settings panel
     */
    private function renderSettingsPanel(): void {
        ?>
        <div class="ewb-panel-content" style="padding:16px;">
            <div class="ewb-form-group">
                <label class="ewb-form-label" for="widget_name"><?php esc_html_e('Widget Name (ID)', 'ai-agent-for-wpos'); ?></label>
                <input type="text" id="widget_name" name="widget_name" class="ewb-form-input"
                       value="<?php echo esc_attr($this->widget ? $this->widget->getName() : ''); ?>"
                       pattern="[a-z0-9_]+"
                       required
                       <?php echo !$this->isNew ? 'readonly' : ''; ?>
                       placeholder="my_widget">
                <span class="ewb-form-hint"><?php esc_html_e('Lowercase letters, numbers, underscores. Use in Elementor: [ewb name="widget_name"]', 'ai-agent-for-wpos'); ?></span>
            </div>

            <div class="ewb-form-group">
                <label class="ewb-form-label" for="widget_title"><?php esc_html_e('Widget Title', 'ai-agent-for-wpos'); ?></label>
                <input type="text" id="widget_title" name="widget_title" class="ewb-form-input"
                       value="<?php echo esc_attr($this->widget ? $this->widget->getTitle() : ''); ?>"
                       required
                       placeholder="My Custom Widget">
                <span class="ewb-form-hint"><?php esc_html_e('Display name shown in Elementor widget panel', 'ai-agent-for-wpos'); ?></span>
            </div>

            <div class="ewb-form-group">
                <label class="ewb-form-label" for="widget_icon"><?php esc_html_e('Icon Class', 'ai-agent-for-wpos'); ?></label>
                <input type="text" id="widget_icon" name="widget_icon" class="ewb-form-input"
                       value="<?php echo esc_attr($this->widget ? $this->widget->getIcon() : 'eicon-code'); ?>"
                       placeholder="eicon-code">
                <span class="ewb-form-hint">
                    <?php esc_html_e('Elementor icon class.', 'ai-agent-for-wpos'); ?>
                    <a href="https://elementor.github.io/elementor-icons/" target="_blank" style="color:var(--ewb-primary);">View icons</a>
                </span>
            </div>

            <hr style="margin:20px 0;border:none;border-top:1px solid var(--ewb-border);">

            <h4 style="margin:0 0 16px;font-size:12px;font-weight:600;color:var(--ewb-text-muted);text-transform:uppercase;letter-spacing:0.5px;">
                Quick Help
            </h4>

            <details style="margin-bottom:12px;">
                <summary style="cursor:pointer;font-weight:500;padding:8px 0;">Template Variables</summary>
                <div style="padding:12px;background:var(--ewb-bg);border-radius:4px;margin-top:8px;font-size:12px;">
                    <code>{{ title }}</code> - Control value<br>
                    <code>{{ items }}</code> - Data source items<br>
                    <code>{{ uc_id }}</code> - Widget unique ID<br>
                    <code>{{ is_editor }}</code> - In Elementor editor<br>
                    <code>{{ current_user.ID }}</code> - Current user
                </div>
            </details>

            <details style="margin-bottom:12px;">
                <summary style="cursor:pointer;font-weight:500;padding:8px 0;">Twig Filters</summary>
                <div style="padding:12px;background:var(--ewb-bg);border-radius:4px;margin-top:8px;font-size:12px;">
                    <code>|truncate(100)</code> - Limit characters<br>
                    <code>|words(20)</code> - Limit words<br>
                    <code>|esc_html</code> - Escape HTML<br>
                    <code>|wpdate('M j, Y')</code> - Format date<br>
                    <code>|time_ago</code> - Relative time
                </div>
            </details>

            <details>
                <summary style="cursor:pointer;font-weight:500;padding:8px 0;">Keyboard Shortcuts</summary>
                <div style="padding:12px;background:var(--ewb-bg);border-radius:4px;margin-top:8px;font-size:12px;">
                    <kbd>Ctrl</kbd> + <kbd>S</kbd> - Save widget<br>
                    <kbd>Ctrl</kbd> + <kbd>Space</kbd> - Autocomplete<br>
                    <kbd>Esc</kbd> - Close modal
                </div>
            </details>
        </div>
        <?php
    }

    /**
     * Render template editor
     */
    private function renderTemplateEditor(): void {
        ?>
        <div class="ewb-template-editor">
            <div class="ewb-template-tabs">
                <button type="button" class="ewb-template-tab active" data-tab="html">
                    <span class="ewb-tab-icon"><i class="dashicons dashicons-editor-code"></i></span>
                    HTML / Twig
                </button>
                <button type="button" class="ewb-template-tab" data-tab="css">
                    <span class="ewb-tab-icon"><i class="dashicons dashicons-art"></i></span>
                    CSS
                </button>
                <button type="button" class="ewb-template-tab" data-tab="js">
                    <span class="ewb-tab-icon"><i class="dashicons dashicons-media-code"></i></span>
                    JavaScript
                </button>

                <!-- Visual/Code Mode Toggle -->
                <div class="ewb-template-mode-toggle">
                    <button type="button" class="active" data-mode="code" title="<?php esc_attr_e('Code Editor', 'ai-agent-for-wpos'); ?>">
                        <span class="dashicons dashicons-editor-code"></span>
                        <?php esc_html_e('Code', 'ai-agent-for-wpos'); ?>
                    </button>
                    <button type="button" data-mode="visual" title="<?php esc_attr_e('Visual Editor', 'ai-agent-for-wpos'); ?>">
                        <span class="dashicons dashicons-visibility"></span>
                        <?php esc_html_e('Visual', 'ai-agent-for-wpos'); ?>
                    </button>
                </div>
            </div>

            <div class="ewb-template-content">
                <div class="ewb-template-pane active" data-tab="html">
                    <textarea id="template_html" name="template_html" class="ewb-code-editor"><?php
                        echo esc_textarea($this->widget ? $this->widget->getHtmlTemplate() : $this->getDefaultHtmlTemplate());
                    ?></textarea>
                </div>

                <div class="ewb-template-pane" data-tab="css">
                    <textarea id="template_css" name="template_css" class="ewb-code-editor"><?php
                        echo esc_textarea($this->widget ? $this->widget->getCssTemplate() : $this->getDefaultCssTemplate());
                    ?></textarea>
                </div>

                <div class="ewb-template-pane" data-tab="js">
                    <textarea id="template_js" name="template_js" class="ewb-code-editor"><?php
                        echo esc_textarea($this->widget ? $this->widget->getJsTemplate() : '');
                    ?></textarea>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render preview panel
     */
    private function renderPreviewPanel(): void {
        ?>
        <div class="ewb-preview-panel">
            <div class="ewb-preview-toolbar">
                <button type="button" class="ewb-preview-device active" data-device="desktop" title="Desktop">
                    <i class="dashicons dashicons-desktop"></i>
                </button>
                <button type="button" class="ewb-preview-device" data-device="tablet" title="Tablet">
                    <i class="dashicons dashicons-tablet"></i>
                </button>
                <button type="button" class="ewb-preview-device" data-device="mobile" title="Mobile">
                    <i class="dashicons dashicons-smartphone"></i>
                </button>

                <span style="flex:1;"></span>

                <button type="button" class="ewb-btn ewb-btn-ghost ewb-btn-sm ewb-preview-refresh" title="Refresh Preview">
                    <i class="dashicons dashicons-update"></i>
                </button>
            </div>

            <div class="ewb-preview-frame-wrapper">
                <div class="ewb-preview-frame desktop">
                    <div class="ewb-preview-content" style="padding:20px;">
                        <div class="ewb-preview-loading">
                            <p style="color:var(--ewb-text-muted);text-align:center;">
                                <i class="dashicons dashicons-visibility" style="font-size:32px;opacity:0.3;display:block;margin-bottom:12px;"></i>
                                Click "Preview" to see your widget
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Get data source icon
     */
    private function getDataSourceIcon(string $type): string {
        $icons = [
            'posts' => 'dashicons-admin-post',
            'users' => 'dashicons-admin-users',
            'terms' => 'dashicons-tag',
            'menu' => 'dashicons-menu',
            'options' => 'dashicons-admin-settings',
            'rest_api' => 'dashicons-rest-api',
            'repeater' => 'dashicons-list-view',
        ];

        return $icons[$type] ?? 'dashicons-database';
    }

    /**
     * Get default HTML template
     *
     * @return string
     */
    private function getDefaultHtmlTemplate(): string {
        return '<div class="wpc-widget">
    <h3>{{ settings.title|default("Hello World") }}</h3>

    {% if settings.content %}
        <div class="content">{{ settings.content }}</div>
    {% endif %}

    {% if items %}
        <ul class="items">
        {% for item in items %}
            <li>{{ item.title }}</li>
        {% endfor %}
        </ul>
    {% endif %}
</div>';
    }

    /**
     * Get default CSS template
     *
     * @return string
     */
    private function getDefaultCssTemplate(): string {
        return '#{{ uc_id }} .wpc-widget {
    padding: 20px;
}

#{{ uc_id }} h3 {
    margin: 0 0 15px;
    font-size: 24px;
}

#{{ uc_id }} .content {
    line-height: 1.6;
}

#{{ uc_id }} .items {
    list-style: none;
    padding: 0;
    margin: 20px 0 0;
}

#{{ uc_id }} .items li {
    padding: 10px 0;
    border-bottom: 1px solid #eee;
}';
    }
}
