<?php
/**
 * Widget List Admin Page
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Core\Plugin;
use WPOS\Database\WidgetRepository;
use WPOS\Theme\ThemeRepository;

/**
 * Renders the widget list admin page
 */
class WidgetList {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = Plugin::instance()->get(WidgetRepository::class);
    }

    /**
     * Render the widget list page
     */
    public function render(): void {
        $widgets = $this->repository->getAll();
        ?>
        <div class="wrap ewb-admin-wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e('Widgets', 'ai-agent-for-wpos'); ?></h1>
            <a href="<?php echo esc_url(AdminMenu::getNewUrl()); ?>" class="page-title-action">
                <?php esc_html_e('Add New', 'ai-agent-for-wpos'); ?>
            </a>
            <hr class="wp-header-end">

            <?php $this->renderNotices(); ?>

            <div class="ewb-widgets-list">
                <?php if (empty($widgets)): ?>
                    <div class="ewb-no-widgets">
                        <p><?php esc_html_e('No widgets found. Create your first widget or install sample widgets!', 'ai-agent-for-wpos'); ?></p>
                        <p style="margin-bottom: 20px;">
                            <a href="<?php echo esc_url(AdminMenu::getNewUrl()); ?>" class="button button-primary button-hero">
                                <?php esc_html_e('Create Widget', 'ai-agent-for-wpos'); ?>
                            </a>
                        </p>
                        <p>
                            <button type="button" class="button button-secondary ewb-seed-widgets">
                                <?php esc_html_e('Install 10 Sample Widgets', 'ai-agent-for-wpos'); ?>
                            </button>
                        </p>
                        <p style="margin-top: 20px;">
                            <button type="button" class="button button-secondary" id="ewb-import-bundle-btn">
                                <?php esc_html_e('Import Bundle', 'ai-agent-for-wpos'); ?>
                            </button>
                        </p>
                    </div>
                <?php else: ?>
                    <!-- Toolbar -->
                    <div class="ewb-bundle-toolbar">
                        <div class="ewb-toolbar-left">
                            <button type="button" class="button button-primary" id="ewb-export-selected-btn" disabled>
                                <?php esc_html_e('Export Selected', 'ai-agent-for-wpos'); ?>
                            </button>
                            <button type="button" class="button" id="ewb-export-all-btn">
                                <?php esc_html_e('Export All', 'ai-agent-for-wpos'); ?>
                            </button>
                            <label class="ewb-toolbar-checkbox">
                                <input type="checkbox" id="ewb-include-themes">
                                <?php esc_html_e('Include themes', 'ai-agent-for-wpos'); ?>
                            </label>
                            <label class="ewb-toolbar-checkbox">
                                <input type="checkbox" id="ewb-include-snippets">
                                <?php esc_html_e('Include snippets', 'ai-agent-for-wpos'); ?>
                            </label>
                        </div>
                        <div class="ewb-toolbar-right">
                            <button type="button" class="button" id="ewb-import-bundle-btn">
                                <?php esc_html_e('Import Bundle', 'ai-agent-for-wpos'); ?>
                            </button>
                        </div>
                    </div>

                    <table class="wp-list-table widefat fixed striped ewb-widgets-table">
                        <thead>
                            <tr>
                                <th class="column-cb check-column"><input type="checkbox" id="ewb-select-all"></th>
                                <th class="column-icon"><?php esc_html_e('Icon', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-title"><?php esc_html_e('Title', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-name"><?php esc_html_e('Name', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-status"><?php esc_html_e('Status', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-actions"><?php esc_html_e('Actions', 'ai-agent-for-wpos'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($widgets as $widget): ?>
                                <tr data-widget-id="<?php echo esc_attr($widget->getId()); ?>">
                                    <td class="column-cb check-column">
                                        <input type="checkbox" class="ewb-widget-cb" value="<?php echo esc_attr($widget->getId()); ?>">
                                    </td>
                                    <td class="column-icon">
                                        <i class="<?php echo esc_attr($widget->getIcon()); ?>"></i>
                                    </td>
                                    <td class="column-title">
                                        <strong>
                                            <a href="<?php echo esc_url(AdminMenu::getEditUrl($widget->getId())); ?>">
                                                <?php echo esc_html($widget->getTitle()); ?>
                                            </a>
                                        </strong>
                                    </td>
                                    <td class="column-name">
                                        <code>ewb_<?php echo esc_html($widget->getName()); ?></code>
                                    </td>
                                    <td class="column-status">
                                        <?php if ($widget->isActive()): ?>
                                            <span class="ewb-status ewb-status-active"><?php esc_html_e('Active', 'ai-agent-for-wpos'); ?></span>
                                        <?php else: ?>
                                            <span class="ewb-status ewb-status-inactive"><?php esc_html_e('Inactive', 'ai-agent-for-wpos'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="column-actions">
                                        <a href="<?php echo esc_url(AdminMenu::getEditUrl($widget->getId())); ?>" class="button button-small">
                                            <?php esc_html_e('Edit', 'ai-agent-for-wpos'); ?>
                                        </a>
                                        <button type="button" class="button button-small ewb-duplicate-widget" data-id="<?php echo esc_attr($widget->getId()); ?>">
                                            <?php esc_html_e('Duplicate', 'ai-agent-for-wpos'); ?>
                                        </button>
                                        <button type="button" class="button button-small ewb-toggle-widget" data-id="<?php echo esc_attr($widget->getId()); ?>" data-active="<?php echo $widget->isActive() ? '1' : '0'; ?>">
                                            <?php echo $widget->isActive() ? esc_html__('Deactivate', 'ai-agent-for-wpos') : esc_html__('Activate', 'ai-agent-for-wpos'); ?>
                                        </button>
                                        <button type="button" class="button button-small button-link-delete ewb-delete-widget" data-id="<?php echo esc_attr($widget->getId()); ?>">
                                            <?php esc_html_e('Delete', 'ai-agent-for-wpos'); ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- Import Modal -->
            <div id="ewb-import-modal" class="ewb-modal" style="display:none;">
                <div class="ewb-modal-backdrop"></div>
                <div class="ewb-modal-content">
                    <div class="ewb-modal-header">
                        <h2><?php esc_html_e('Import Bundle', 'ai-agent-for-wpos'); ?></h2>
                        <button type="button" class="ewb-modal-close">&times;</button>
                    </div>
                    <div class="ewb-modal-body">
                        <!-- Step 1: Upload -->
                        <div id="ewb-import-step-upload" class="ewb-import-step">
                            <p><?php esc_html_e('Select a .json bundle file exported from another WPOS site.', 'ai-agent-for-wpos'); ?></p>
                            <div class="ewb-file-drop" id="ewb-file-drop">
                                <input type="file" id="ewb-import-file" accept=".json" style="display:none;">
                                <p><strong><?php esc_html_e('Drop file here or click to browse', 'ai-agent-for-wpos'); ?></strong></p>
                                <p class="description"><?php esc_html_e('.json bundle files only', 'ai-agent-for-wpos'); ?></p>
                            </div>
                        </div>

                        <!-- Step 2: Preview -->
                        <div id="ewb-import-step-preview" class="ewb-import-step" style="display:none;">
                            <div id="ewb-import-summary"></div>
                            <div class="ewb-conflict-strategy">
                                <label><strong><?php esc_html_e('When names conflict:', 'ai-agent-for-wpos'); ?></strong></label>
                                <select id="ewb-conflict-strategy">
                                    <option value="skip"><?php esc_html_e('Skip — keep existing', 'ai-agent-for-wpos'); ?></option>
                                    <option value="overwrite"><?php esc_html_e('Overwrite — replace with imported', 'ai-agent-for-wpos'); ?></option>
                                    <option value="rename"><?php esc_html_e('Rename — import as copy', 'ai-agent-for-wpos'); ?></option>
                                </select>
                            </div>
                            <div id="ewb-import-preview-list"></div>
                        </div>

                        <!-- Step 3: Result -->
                        <div id="ewb-import-step-result" class="ewb-import-step" style="display:none;">
                            <div id="ewb-import-result"></div>
                        </div>
                    </div>
                    <div class="ewb-modal-footer">
                        <button type="button" class="button" id="ewb-import-cancel"><?php esc_html_e('Cancel', 'ai-agent-for-wpos'); ?></button>
                        <button type="button" class="button button-primary" id="ewb-import-confirm" style="display:none;"><?php esc_html_e('Import', 'ai-agent-for-wpos'); ?></button>
                    </div>
                </div>
            </div>

            <div class="ewb-quick-start">
                <h3><?php esc_html_e('Quick Start: Register Widgets Programmatically', 'ai-agent-for-wpos'); ?></h3>
                <p><?php esc_html_e('Add this code to your theme\'s functions.php or a custom plugin:', 'ai-agent-for-wpos'); ?></p>
                <pre><code>add_action('wpos/widgets/register', function($registry) {
    $registry->register([
        'name' => 'my_widget',
        'title' => 'My Custom Widget',
        'icon' => 'eicon-code',
        'templates' => [
            'html' => '&lt;div class="my-widget"&gt;{{ title }}&lt;/div&gt;',
            'css' => '.my-widget { padding: 20px; }',
            'js' => ''
        ],
        'controls' => [
            ['type' => 'section', 'name' => 'content', 'label' => 'Content', 'controls' => [
                ['type' => 'text', 'name' => 'title', 'label' => 'Title', 'default' => 'Hello']
            ]]
        ]
    ]);
});</code></pre>
            </div>
        </div>

        <?php $this->renderBundleScript(); ?>
        <?php
    }

    /**
     * Render admin notices
     */
    private function renderNotices(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $deleted = isset($_GET['deleted']) ? sanitize_text_field(wp_unslash($_GET['deleted'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $duplicated = isset($_GET['duplicated']) ? sanitize_text_field(wp_unslash($_GET['duplicated'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $imported = isset($_GET['imported']) ? sanitize_text_field(wp_unslash($_GET['imported'])) : '';

        if ($deleted === '1') {
            ?>
            <div class="notice notice-success is-dismissible">
                <p><?php esc_html_e('Widget deleted successfully.', 'ai-agent-for-wpos'); ?></p>
            </div>
            <?php
        }

        if ($duplicated === '1') {
            ?>
            <div class="notice notice-success is-dismissible">
                <p><?php esc_html_e('Widget duplicated successfully.', 'ai-agent-for-wpos'); ?></p>
            </div>
            <?php
        }

        if (!empty($imported)) {
            ?>
            <div class="notice notice-success is-dismissible">
                <?php /* translators: %s: number of items imported. */ ?>
                <p><?php echo esc_html(sprintf(__('%s items imported successfully.', 'ai-agent-for-wpos'), $imported)); ?></p>
            </div>
            <?php
        }
    }

    /**
     * Render bundle export/import JavaScript
     */
    private function renderBundleScript(): void {
        $nonce = wp_create_nonce('wpos_nonce');
        $rest_nonce = wp_create_nonce('wp_rest');
        $rest_url = untrailingslashit(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2));
        ?>
        <style>
            /* Bundle toolbar */
            .ewb-bundle-toolbar {
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 12px;
                gap: 12px;
            }
            .ewb-toolbar-left {
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .ewb-toolbar-checkbox {
                display: inline-flex;
                align-items: center;
                gap: 4px;
                font-size: 13px;
                color: #50575e;
                cursor: pointer;
                margin-inline-start: 4px;
            }
            .ewb-toolbar-checkbox input[type="checkbox"] {
                margin: 0;
            }
            /* Checkbox column */
            .ewb-widgets-table .column-cb { width: 30px; }
            .ewb-widgets-table .column-cb input { margin: 0; }

            /* Modal — fixed fullscreen overlay, must escape WP admin layout */
            .ewb-modal {
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                right: 0 !important;
                bottom: 0 !important;
                width: 100vw !important;
                height: 100vh !important;
                margin: 0 !important;
                padding: 0 !important;
                z-index: 100100;
                /* No display here — controlled by jQuery show/hide */
                align-items: center;
                justify-content: center;
                box-sizing: border-box !important;
            }
            .ewb-modal[style*="display: flex"],
            .ewb-modal[style*="display:flex"] {
                display: flex !important;
                align-items: center !important;
                justify-content: center !important;
            }
            .ewb-modal-backdrop {
                position: fixed;
                top: 0;
                left: 0;
                width: 100vw;
                height: 100vh;
                background: rgba(0, 0, 0, 0.6);
                z-index: 1;
            }
            .ewb-modal-content {
                position: relative;
                z-index: 2;
                background: #fff;
                border-radius: 12px;
                width: 560px;
                max-width: calc(100vw - 40px);
                max-height: calc(100vh - 80px);
                display: flex;
                flex-direction: column;
                box-shadow: 0 12px 48px rgba(0, 0, 0, 0.2);
                margin: 0 auto;
                overflow: hidden;
            }
            .ewb-modal-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding: 20px 24px;
                border-bottom: 1px solid #e0dfdc;
                flex-shrink: 0;
            }
            .ewb-modal-header h2 {
                margin: 0;
                padding: 0;
                font-size: 18px;
                font-weight: 600;
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                color: #1d2327;
                line-height: 1.3;
            }
            .ewb-modal-close {
                background: none;
                border: none;
                font-size: 28px;
                cursor: pointer;
                color: #7f878c;
                padding: 0 4px;
                line-height: 1;
                transition: color 0.15s;
            }
            .ewb-modal-close:hover { color: #1d2327; }
            .ewb-modal-body {
                padding: 24px;
                overflow-y: auto;
                flex: 1;
                font-size: 13px;
                color: #1d2327;
                line-height: 1.5;
            }
            .ewb-modal-body p {
                margin: 0 0 12px;
                font-size: 13px;
            }
            .ewb-modal-footer {
                display: flex;
                justify-content: flex-end;
                gap: 8px;
                padding: 16px 24px;
                border-top: 1px solid #e0dfdc;
                flex-shrink: 0;
                background: #fafafa;
            }

            /* File drop zone */
            .ewb-file-drop {
                border: 2px dashed #c3c4c7;
                border-radius: 12px;
                padding: 48px 24px;
                text-align: center;
                cursor: pointer;
                transition: border-color 0.2s, background 0.2s;
                background: #fafafa;
            }
            .ewb-file-drop:hover,
            .ewb-file-drop.dragover {
                border-color: #2271b1;
                background: rgba(34, 113, 177, 0.05);
            }
            .ewb-file-drop p {
                margin: 6px 0;
            }
            .ewb-file-drop .description {
                color: #7f878c;
                font-size: 12px;
            }

            /* Conflict strategy */
            .ewb-conflict-strategy {
                margin: 20px 0;
                padding: 16px;
                background: #f6f7f7;
                border-radius: 8px;
            }
            .ewb-conflict-strategy label {
                display: block;
                margin-bottom: 8px;
                font-size: 13px;
            }
            .ewb-conflict-strategy select {
                width: 100%;
                max-width: 320px;
                height: 36px;
                padding: 4px 8px;
                border: 1px solid #c3c4c7;
                border-radius: 6px;
                font-size: 13px;
                background: #fff;
            }

            /* Import summary */
            #ewb-import-summary {
                background: #f0f6fc;
                border-radius: 8px;
                padding: 14px 16px;
                border-inline-start: 4px solid #2271b1;
            }
            #ewb-import-summary p {
                margin: 4px 0;
                font-size: 13px;
            }

            /* Preview list */
            .ewb-preview-section {
                margin-top: 20px;
            }
            .ewb-preview-section h4 {
                margin: 0 0 8px;
                font-size: 13px;
                font-weight: 600;
                color: #1d2327;
            }
            .ewb-preview-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 13px;
            }
            .ewb-preview-table th {
                text-align: start;
                padding: 8px 10px;
                border-bottom: 2px solid #e0dfdc;
                color: #7f878c;
                font-weight: 500;
                font-size: 12px;
                text-transform: uppercase;
                letter-spacing: 0.3px;
            }
            .ewb-preview-table td {
                padding: 8px 10px;
                border-bottom: 1px solid #f0f0f1;
            }
            .ewb-preview-table code {
                background: #f0f0f1;
                padding: 2px 6px;
                border-radius: 3px;
                font-size: 12px;
            }
            .ewb-preview-action-create { color: #00a32a; font-weight: 600; }
            .ewb-preview-action-skip { color: #7f878c; }
            .ewb-preview-action-overwrite { color: #dba617; font-weight: 600; }
            .ewb-preview-action-create_renamed { color: #2271b1; font-weight: 600; }

            /* Result */
            .ewb-result-summary {
                background: #f0f6fc;
                border-radius: 8px;
                padding: 20px;
                margin-bottom: 20px;
                border-inline-start: 4px solid #00a32a;
            }
            .ewb-result-summary p {
                margin: 6px 0;
                font-size: 14px;
                color: #1d2327;
            }
            .ewb-result-summary .count {
                font-weight: 700;
                font-size: 16px;
            }

            /* Loading state */
            .ewb-loading {
                text-align: center;
                padding: 24px;
                color: #7f878c;
                font-size: 13px;
            }
        </style>
        <script>
        (function($) {
            // Move modal to <body> so it's outside WP admin layout (avoids sidebar margin issues)
            $('#ewb-import-modal').appendTo('body');

            var bundleData = null;
            var restUrl = <?php echo wp_json_encode($rest_url); ?>;
            var restNonce = <?php echo wp_json_encode($rest_nonce); ?>;

            // ── Select All / Export Selected ──

            $('#ewb-select-all').on('change', function() {
                $('.ewb-widget-cb').prop('checked', this.checked);
                updateExportBtn();
            });

            $(document).on('change', '.ewb-widget-cb', function() {
                updateExportBtn();
                // Update select-all state
                var total = $('.ewb-widget-cb').length;
                var checked = $('.ewb-widget-cb:checked').length;
                $('#ewb-select-all').prop('checked', checked === total);
            });

            function updateExportBtn() {
                var checked = $('.ewb-widget-cb:checked').length;
                $('#ewb-export-selected-btn').prop('disabled', checked === 0)
                    .text(checked > 0 ? 'Export Selected (' + checked + ')' : 'Export Selected');
            }

            // ── Export ──

            $('#ewb-export-selected-btn').on('click', function() {
                var ids = [];
                $('.ewb-widget-cb:checked').each(function() { ids.push(parseInt(this.value)); });
                if (ids.length === 0) return;
                doExport({ widget_ids: ids });
            });

            $('#ewb-export-all-btn').on('click', function() {
                doExport({ all_widgets: true });
            });

            function doExport(params) {
                if ($('#ewb-include-themes').is(':checked')) params.all_themes = true;
                if ($('#ewb-include-snippets').is(':checked')) params.all_snippets = true;

                var $btn = $(event.target);
                $btn.prop('disabled', true).text('Exporting...');

                $.ajax({
                    url: restUrl + '/bundles/export',
                    method: 'POST',
                    contentType: 'application/json',
                    headers: { 'X-WP-Nonce': restNonce },
                    data: JSON.stringify(params),
                    success: function(resp) {
                        if (resp.success && resp.bundle) {
                            downloadBundle(resp.bundle);
                        } else if (resp.error) {
                            alert('Export failed: ' + resp.error);
                        }
                    },
                    error: function(xhr) {
                        var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Export failed';
                        alert(msg);
                    },
                    complete: function() {
                        $btn.prop('disabled', false);
                        updateExportBtn();
                        if ($btn.attr('id') === 'ewb-export-all-btn') $btn.text('Export All');
                    }
                });
            }

            function downloadBundle(bundle) {
                var filename = 'wpos-bundle-' + new Date().toISOString().slice(0,10) + '.json';
                var json = JSON.stringify(bundle, null, 2);
                var blob = new Blob([json], { type: 'application/json' });
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            }

            // ── Import Modal ──

            $(document).on('click', '#ewb-import-bundle-btn', function() {
                bundleData = null;
                showStep('upload');
                $('#ewb-import-modal').css('display', 'flex');
            });

            $('.ewb-modal-close, .ewb-modal-backdrop, #ewb-import-cancel').on('click', function() {
                $('#ewb-import-modal').hide();
            });

            // File drop zone
            var $drop = $('#ewb-file-drop');
            var $fileInput = $('#ewb-import-file');

            $drop.on('click', function() { $fileInput.trigger('click'); });
            $drop.on('dragover', function(e) { e.preventDefault(); $drop.addClass('dragover'); });
            $drop.on('dragleave drop', function() { $drop.removeClass('dragover'); });
            $drop.on('drop', function(e) {
                e.preventDefault();
                var file = e.originalEvent.dataTransfer.files[0];
                if (file) handleFile(file);
            });
            $fileInput.on('change', function() {
                if (this.files[0]) handleFile(this.files[0]);
            });

            function handleFile(file) {
                if (!file.name.endsWith('.json')) {
                    alert('Please select a .json file');
                    return;
                }
                var reader = new FileReader();
                reader.onload = function(e) {
                    try {
                        bundleData = JSON.parse(e.target.result);
                        if (!bundleData.bundle_version || (!bundleData.widgets && !bundleData.themes && !bundleData.snippets)) {
                            alert('Invalid bundle file. Make sure this was exported from WPOS.');
                            return;
                        }
                        showPreview();
                    } catch (err) {
                        alert('Invalid JSON file: ' + err.message);
                    }
                };
                reader.readAsText(file);
            }

            function showStep(step) {
                $('.ewb-import-step').hide();
                $('#ewb-import-step-' + step).show();
                $('#ewb-import-confirm').toggle(step === 'preview');
                $('#ewb-import-cancel').text(step === 'result' ? 'Close' : 'Cancel');
            }

            function showPreview() {
                var s = bundleData;
                var wc = (s.widgets || []).length;
                var tc = (s.themes || []).length;
                var sc = (s.snippets || []).length;

                var html = '<p><strong>Bundle from:</strong> ' + escHtml(s.source_site || 'Unknown') + '</p>';
                html += '<p><strong>Contains:</strong> ';
                var parts = [];
                if (wc) parts.push(wc + ' widget' + (wc > 1 ? 's' : ''));
                if (tc) parts.push(tc + ' theme' + (tc > 1 ? 's' : ''));
                if (sc) parts.push(sc + ' snippet' + (sc > 1 ? 's' : ''));
                html += parts.join(', ') + '</p>';
                $('#ewb-import-summary').html(html);

                // Preview via REST
                $('#ewb-import-preview-list').html('<div class="ewb-loading">Loading preview...</div>');
                showStep('preview');

                fetchPreview();
            }

            function fetchPreview() {
                var strategy = $('#ewb-conflict-strategy').val();
                $.ajax({
                    url: restUrl + '/bundles/preview',
                    method: 'POST',
                    contentType: 'application/json',
                    headers: { 'X-WP-Nonce': restNonce },
                    data: JSON.stringify({ bundle: bundleData, conflict_strategy: strategy }),
                    success: function(resp) {
                        if (resp.success && resp.preview) {
                            renderPreview(resp.preview);
                        }
                    },
                    error: function() {
                        // Fallback: show items without exist-check
                        renderPreviewFallback();
                    }
                });
            }

            $('#ewb-conflict-strategy').on('change', function() {
                if (bundleData) fetchPreview();
            });

            function renderPreview(preview) {
                var html = '';
                if (preview.widgets && preview.widgets.length) {
                    html += renderPreviewSection('Widgets', preview.widgets);
                }
                if (preview.themes && preview.themes.length) {
                    html += renderPreviewSection('Themes', preview.themes);
                }
                if (preview.snippets && preview.snippets.length) {
                    html += renderPreviewSection('Snippets', preview.snippets);
                }
                $('#ewb-import-preview-list').html(html || '<p>Nothing to import.</p>');
            }

            function renderPreviewSection(title, items) {
                var html = '<div class="ewb-preview-section"><h4>' + title + ' (' + items.length + ')</h4>';
                html += '<table class="ewb-preview-table"><thead><tr><th>Name</th><th>Title</th><th>Action</th></tr></thead><tbody>';
                for (var i = 0; i < items.length; i++) {
                    var item = items[i];
                    var actionLabel = {
                        'create': 'Create',
                        'skip': 'Skip (exists)',
                        'overwrite': 'Overwrite',
                        'create_renamed': 'Create as copy'
                    }[item.action] || item.action;
                    html += '<tr>';
                    html += '<td><code>' + escHtml(item.name) + '</code></td>';
                    html += '<td>' + escHtml(item.title) + '</td>';
                    html += '<td><span class="ewb-preview-action-' + item.action + '">' + actionLabel + '</span></td>';
                    html += '</tr>';
                }
                html += '</tbody></table></div>';
                return html;
            }

            function renderPreviewFallback() {
                var html = '';
                if (bundleData.widgets && bundleData.widgets.length) {
                    html += '<div class="ewb-preview-section"><h4>Widgets (' + bundleData.widgets.length + ')</h4><ul>';
                    for (var i = 0; i < bundleData.widgets.length; i++) {
                        html += '<li><code>' + escHtml(bundleData.widgets[i].name) + '</code> — ' + escHtml(bundleData.widgets[i].title) + '</li>';
                    }
                    html += '</ul></div>';
                }
                if (bundleData.themes && bundleData.themes.length) {
                    html += '<div class="ewb-preview-section"><h4>Themes (' + bundleData.themes.length + ')</h4><ul>';
                    for (var i = 0; i < bundleData.themes.length; i++) {
                        html += '<li><code>' + escHtml(bundleData.themes[i].name) + '</code> — ' + escHtml(bundleData.themes[i].title) + '</li>';
                    }
                    html += '</ul></div>';
                }
                $('#ewb-import-preview-list').html(html || '<p>Nothing to import.</p>');
            }

            // ── Do Import ──

            $('#ewb-import-confirm').on('click', function() {
                var $btn = $(this);
                $btn.prop('disabled', true).text('Importing...');

                $.ajax({
                    url: restUrl + '/bundles/import',
                    method: 'POST',
                    contentType: 'application/json',
                    headers: { 'X-WP-Nonce': restNonce },
                    data: JSON.stringify({
                        bundle: bundleData,
                        conflict_strategy: $('#ewb-conflict-strategy').val()
                    }),
                    success: function(resp) {
                        if (resp.success) {
                            showResult(resp);
                        } else {
                            alert('Import failed: ' + (resp.error || 'Unknown error'));
                        }
                    },
                    error: function(xhr) {
                        var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Import failed';
                        alert(msg);
                    },
                    complete: function() {
                        $btn.prop('disabled', false).text('Import');
                    }
                });
            });

            function showResult(resp) {
                var s = resp.summary;
                var html = '<div class="ewb-result-summary">';
                html += '<p><span class="count">' + s.created + '</span> created</p>';
                if (s.updated > 0) html += '<p><span class="count">' + s.updated + '</span> updated</p>';
                if (s.skipped > 0) html += '<p><span class="count">' + s.skipped + '</span> skipped</p>';
                if (s.failed > 0) html += '<p style="color:#d63638"><span class="count">' + s.failed + '</span> failed</p>';
                html += '</div>';

                // Show per-item details
                ['widgets', 'themes', 'snippets'].forEach(function(type) {
                    var r = resp.results[type];
                    if (r && r.details && r.details.length) {
                        html += '<div class="ewb-preview-section"><h4>' + type.charAt(0).toUpperCase() + type.slice(1) + '</h4>';
                        html += '<table class="ewb-preview-table"><thead><tr><th>Name</th><th>Result</th></tr></thead><tbody>';
                        r.details.forEach(function(d) {
                            var cls = d.action === 'created' ? 'create' : d.action === 'updated' ? 'overwrite' : d.action === 'skipped' ? 'skip' : 'skip';
                            html += '<tr><td><code>' + escHtml(d.name) + '</code></td>';
                            html += '<td><span class="ewb-preview-action-' + cls + '">' + escHtml(d.action) + (d.reason ? ' — ' + escHtml(d.reason) : '') + '</span></td></tr>';
                        });
                        html += '</tbody></table></div>';
                    }
                });

                $('#ewb-import-result').html(html);
                showStep('result');

                // Reload page on close
                $('#ewb-import-cancel').off('click').on('click', function() {
                    window.location.reload();
                });
            }

            function escHtml(str) {
                if (!str) return '';
                return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            }
        })(jQuery);
        </script>
        <?php
    }
}
