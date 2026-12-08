/**
 * EWB Editor Integration for Elementor - Enhanced Version
 *
 * A comprehensive visual editor integration with:
 * - Code editor panel with Monaco
 * - Visual editing overlay
 * - Real-time sync between code and visual
 * - Device preview
 * - Advanced operations
 *
 * @package WPOS
 */

(function($) {
    'use strict';

    /**
     * Get Elementor instance safely
     * @returns {Object|null}
     */
    function getElementor() {
        return window.elementor || null;
    }

    /**
     * Debounce utility
     */
    function debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    }

    /**
     * EWB Editor Integration class - Enhanced
     */
    class EWBEditorIntegration {
        constructor() {
            this.config = window.ewbEditorIntegration || {};
            this.i18n = this.config.i18n || {};
            this.activeWidgetId = null;
            this.activeWidgetName = null;
            this.activeWidgetDbId = null;
            this.isVisualEditActive = false;
            this.isCodePanelOpen = false;
            this.isSetup = false;
            this.currentDevice = 'desktop';
            this.pendingChanges = { html: [], css: [], js: [] };
            this.codeEditors = {};
            this.previewFrame = null;
            this.previewWindow = null;

            // State tracking
            this.state = {
                mode: 'visual', // 'visual' | 'code' | 'split'
                selectedElement: null,
                hoveredElement: null,
                history: [],
                historyIndex: -1,
                isDirty: false
            };

            this.init();
        }

        /**
         * Initialize the integration
         */
        init() {
            // Try to setup immediately if Elementor is ready
            if (getElementor()) {
                this.setup();
            }

            // Listen for elementor:init event
            $(window).on('elementor:init', () => {
                setTimeout(() => this.setup(), 100);
            });

            // Fallback: poll for Elementor
            if (!getElementor()) {
                let attempts = 0;
                const pollInterval = setInterval(() => {
                    attempts++;
                    if (getElementor()) {
                        clearInterval(pollInterval);
                        this.setup();
                    } else if (attempts > 50) {
                        console.error('[EWB] Elementor not found after 5 seconds');
                        clearInterval(pollInterval);
                    }
                }, 100);
            }
        }

        /**
         * Setup event listeners and handlers
         */
        setup() {
            const elementor = getElementor();

            if (this.isSetup || !elementor) return;
            this.isSetup = true;

            // Inject custom styles
            this.injectStyles();

            // Setup preview listeners
            this.setupPreviewListeners();

            // Document-level event delegation
            this.setupEventDelegation();

            // Listen for messages from preview
            window.addEventListener('message', (e) => this.handlePreviewMessage(e));

            // Keyboard shortcuts
            this.setupKeyboardShortcuts();

            // Widget edit hook
            if (elementor.hooks) {
                elementor.hooks.addAction('panel/open_editor/widget', (panel, model, view) => {
                    this.handleWidgetEdit(panel, model, view);
                });
            }

            // Device change listener
            if (elementor.channels && elementor.channels.deviceMode) {
                elementor.channels.deviceMode.on('change', () => {
                    this.currentDevice = elementor.channels.deviceMode.request('currentMode');
                    this.onDeviceChange();
                });
            }
        }

        /**
         * Inject custom styles into editor
         */
        injectStyles() {
            if (document.getElementById('ewb-editor-styles')) return;

            const styles = document.createElement('style');
            styles.id = 'ewb-editor-styles';
            styles.textContent = `
                /* EWB Enhanced Editor Styles */

                /* Visual Edit Button */
                .ewb-visual-edit-btn {
                    display: flex !important;
                    align-items: center;
                    justify-content: center;
                    gap: 8px;
                    width: 100%;
                    padding: 12px 16px;
                    margin: 10px 0;
                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                    color: #fff !important;
                    border: none;
                    border-radius: 6px;
                    font-size: 13px;
                    font-weight: 600;
                    cursor: pointer;
                    transition: all 0.2s ease;
                    box-shadow: 0 2px 8px rgba(102, 126, 234, 0.3);
                }

                .ewb-visual-edit-btn:hover {
                    transform: translateY(-1px);
                    box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
                }

                .ewb-visual-edit-btn.active {
                    background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
                }

                .ewb-visual-edit-btn i {
                    font-size: 16px;
                }

                /* Mode Toggle Buttons */
                .ewb-mode-toggle {
                    display: flex;
                    gap: 4px;
                    padding: 4px;
                    background: #f0f0f1;
                    border-radius: 6px;
                    margin: 10px 0;
                }

                .ewb-mode-btn {
                    flex: 1;
                    padding: 8px 12px;
                    border: none;
                    border-radius: 4px;
                    background: transparent;
                    color: #50575e;
                    font-size: 12px;
                    font-weight: 500;
                    cursor: pointer;
                    transition: all 0.2s ease;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    gap: 6px;
                }

                .ewb-mode-btn:hover {
                    background: rgba(255,255,255,0.5);
                }

                .ewb-mode-btn.active {
                    background: #fff;
                    color: #1e1e1e;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
                }

                /* Code Panel */
                .ewb-code-panel {
                    position: fixed;
                    top: 0;
                    right: 0;
                    width: 500px;
                    height: 100vh;
                    background: #1e1e1e;
                    z-index: 100000;
                    display: flex;
                    flex-direction: column;
                    transform: translateX(100%);
                    transition: transform 0.3s ease;
                    box-shadow: -4px 0 20px rgba(0,0,0,0.3);
                }

                .ewb-code-panel.open {
                    transform: translateX(0);
                }

                .ewb-code-panel-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 12px 16px;
                    background: #252526;
                    border-bottom: 1px solid #3c3c3c;
                }

                .ewb-code-panel-title {
                    color: #fff;
                    font-size: 14px;
                    font-weight: 600;
                    display: flex;
                    align-items: center;
                    gap: 8px;
                }

                .ewb-code-panel-close {
                    background: none;
                    border: none;
                    color: #858585;
                    font-size: 20px;
                    cursor: pointer;
                    padding: 4px 8px;
                    border-radius: 4px;
                    transition: all 0.2s;
                }

                .ewb-code-panel-close:hover {
                    background: #3c3c3c;
                    color: #fff;
                }

                /* Code Tabs */
                .ewb-code-tabs {
                    display: flex;
                    background: #252526;
                    border-bottom: 1px solid #3c3c3c;
                }

                .ewb-code-tab {
                    padding: 10px 20px;
                    background: none;
                    border: none;
                    color: #858585;
                    font-size: 13px;
                    cursor: pointer;
                    border-bottom: 2px solid transparent;
                    transition: all 0.2s;
                }

                .ewb-code-tab:hover {
                    color: #fff;
                    background: rgba(255,255,255,0.05);
                }

                .ewb-code-tab.active {
                    color: #fff;
                    border-bottom-color: #667eea;
                    background: #1e1e1e;
                }

                .ewb-code-tab .ewb-tab-dot {
                    display: inline-block;
                    width: 8px;
                    height: 8px;
                    border-radius: 50%;
                    margin-left: 6px;
                    background: #f5576c;
                    opacity: 0;
                    transition: opacity 0.2s;
                }

                .ewb-code-tab.modified .ewb-tab-dot {
                    opacity: 1;
                }

                /* Code Editor Container */
                .ewb-code-editor-container {
                    flex: 1;
                    overflow: hidden;
                    position: relative;
                }

                .ewb-code-editor {
                    width: 100%;
                    height: 100%;
                    display: none;
                }

                .ewb-code-editor.active {
                    display: block;
                }

                /* Code Panel Footer */
                .ewb-code-panel-footer {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 12px 16px;
                    background: #252526;
                    border-top: 1px solid #3c3c3c;
                }

                .ewb-code-actions {
                    display: flex;
                    gap: 8px;
                }

                .ewb-code-btn {
                    padding: 8px 16px;
                    border: none;
                    border-radius: 4px;
                    font-size: 12px;
                    font-weight: 500;
                    cursor: pointer;
                    transition: all 0.2s;
                }

                .ewb-code-btn-secondary {
                    background: #3c3c3c;
                    color: #fff;
                }

                .ewb-code-btn-secondary:hover {
                    background: #4c4c4c;
                }

                .ewb-code-btn-primary {
                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                    color: #fff;
                }

                .ewb-code-btn-primary:hover {
                    opacity: 0.9;
                }

                .ewb-code-status {
                    color: #858585;
                    font-size: 12px;
                    display: flex;
                    align-items: center;
                    gap: 6px;
                }

                .ewb-code-status.modified {
                    color: #f5576c;
                }

                .ewb-code-status.saved {
                    color: #4caf50;
                }

                /* Device Preview Toggle */
                .ewb-device-toggle {
                    display: flex;
                    gap: 4px;
                    padding: 4px;
                    background: #f0f0f1;
                    border-radius: 6px;
                    margin: 10px 0;
                }

                .ewb-device-btn {
                    padding: 6px 10px;
                    border: none;
                    border-radius: 4px;
                    background: transparent;
                    color: #50575e;
                    cursor: pointer;
                    transition: all 0.2s;
                }

                .ewb-device-btn:hover {
                    background: rgba(255,255,255,0.5);
                }

                .ewb-device-btn.active {
                    background: #fff;
                    color: #667eea;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
                }

                /* Quick Actions */
                .ewb-quick-actions {
                    display: grid;
                    grid-template-columns: repeat(3, 1fr);
                    gap: 8px;
                    margin: 10px 0;
                }

                .ewb-quick-action {
                    display: flex;
                    flex-direction: column;
                    align-items: center;
                    gap: 4px;
                    padding: 12px 8px;
                    background: #f0f0f1;
                    border: none;
                    border-radius: 6px;
                    color: #50575e;
                    font-size: 11px;
                    cursor: pointer;
                    transition: all 0.2s;
                }

                .ewb-quick-action:hover {
                    background: #e0e0e0;
                    color: #1e1e1e;
                }

                .ewb-quick-action i {
                    font-size: 18px;
                }

                /* Toast Notifications */
                .ewb-toast-container {
                    position: fixed;
                    bottom: 20px;
                    right: 20px;
                    z-index: 100001;
                    display: flex;
                    flex-direction: column;
                    gap: 10px;
                }

                .ewb-toast {
                    padding: 12px 20px;
                    background: #1e1e1e;
                    color: #fff;
                    border-radius: 8px;
                    font-size: 13px;
                    box-shadow: 0 4px 12px rgba(0,0,0,0.3);
                    display: flex;
                    align-items: center;
                    gap: 10px;
                    animation: ewb-toast-in 0.3s ease;
                    max-width: 350px;
                }

                .ewb-toast.success {
                    border-left: 4px solid #4caf50;
                }

                .ewb-toast.error {
                    border-left: 4px solid #f44336;
                }

                .ewb-toast.warning {
                    border-left: 4px solid #ff9800;
                }

                .ewb-toast.info {
                    border-left: 4px solid #2196f3;
                }

                @keyframes ewb-toast-in {
                    from {
                        opacity: 0;
                        transform: translateX(100px);
                    }
                    to {
                        opacity: 1;
                        transform: translateX(0);
                    }
                }

                /* Element Info Badge */
                .ewb-element-info {
                    padding: 8px 12px;
                    background: #f8f9fa;
                    border: 1px solid #e0e0e0;
                    border-radius: 6px;
                    margin: 10px 0;
                    font-size: 12px;
                }

                .ewb-element-info-label {
                    color: #666;
                    margin-bottom: 4px;
                }

                .ewb-element-info-value {
                    color: #1e1e1e;
                    font-family: monospace;
                    font-weight: 500;
                }

                /* Split View */
                .ewb-split-view #elementor-preview {
                    width: calc(100% - 500px) !important;
                }

                /* Visual Edit Active State */
                #elementor-editor-wrapper.ewb-visual-edit-active .elementor-panel {
                    border-left: 3px solid #667eea;
                }
            `;
            document.head.appendChild(styles);
        }

        /**
         * Setup preview listeners
         */
        setupPreviewListeners() {
            const elementor = getElementor();
            if (!elementor) return;

            const attachListeners = () => {
                this.findPreviewFrame();
                if (this.previewFrame) {
                    // Listen for iframe load events to detect reloads
                    this.previewFrame.addEventListener('load', () => {
                        this.findPreviewFrame();

                        // Re-activate if we were in visual edit mode
                        if (this.isVisualEditActive && this._pendingWidgetName) {
                            setTimeout(() => {
                                if (this.previewWindow) {
                                    this.previewWindow.postMessage({
                                        type: 'ewb:visual:activate',
                                        widgetName: this._pendingWidgetName
                                    }, '*');
                                }
                            }, 500);
                        }
                    });
                }
            };

            if (elementor.$previewContents && elementor.$previewContents.length) {
                attachListeners();
            }

            if (elementor.channels && elementor.channels.editor) {
                elementor.channels.editor.on('preview:loaded', () => {
                    setTimeout(attachListeners, 500);

                    // Re-activate visual editor if it was active
                    if (this.isVisualEditActive && this._pendingWidgetName) {
                        setTimeout(() => {
                            if (this.previewWindow) {
                                this.previewWindow.postMessage({
                                    type: 'ewb:visual:activate',
                                    widgetName: this._pendingWidgetName
                                }, '*');
                            }
                        }, 800);
                    }
                });
            }

            $(window).on('elementor/frontend/init', () => {
                setTimeout(attachListeners, 500);
            });
        }

        /**
         * Find preview iframe
         */
        findPreviewFrame() {
            const elementor = getElementor();

            // Try multiple methods
            if (elementor && elementor.$preview && elementor.$preview[0]) {
                this.previewFrame = elementor.$preview[0];
            } else {
                this.previewFrame = document.getElementById('elementor-preview-iframe') ||
                    document.querySelector('iframe[name="elementor-preview-iframe"]');
            }

            if (this.previewFrame) {
                this.previewWindow = this.previewFrame.contentWindow;
            }
        }

        /**
         * Setup event delegation
         */
        setupEventDelegation() {
            // Visual Edit button
            $(document).on('click', '.ewb-visual-edit-btn', (e) => {
                e.preventDefault();
                e.stopPropagation();
                this.toggleVisualEdit(e.currentTarget);
            });

            // Mode toggle buttons
            $(document).on('click', '.ewb-mode-btn', (e) => {
                const mode = $(e.currentTarget).data('mode');
                this.setMode(mode);
            });

            // Code panel close
            $(document).on('click', '.ewb-code-panel-close', () => {
                this.closeCodePanel();
            });

            // Code tabs
            $(document).on('click', '.ewb-code-tab', (e) => {
                this.switchCodeTab($(e.currentTarget).data('tab'));
            });

            // Device toggle
            $(document).on('click', '.ewb-device-btn', (e) => {
                const device = $(e.currentTarget).data('device');
                this.setDevice(device);
            });

            // Quick actions
            $(document).on('click', '.ewb-quick-action', (e) => {
                const action = $(e.currentTarget).data('action');
                this.executeQuickAction(action);
            });

            // Save button
            $(document).on('click', '.ewb-save-code', () => {
                this.saveCodeChanges();
            });

            // Preview button
            $(document).on('click', '.ewb-preview-code', () => {
                this.previewCodeChanges();
            });
        }

        /**
         * Setup keyboard shortcuts
         */
        setupKeyboardShortcuts() {
            $(document).on('keydown', (e) => {
                // Only when visual edit is active
                if (!this.isVisualEditActive) return;

                // Ctrl/Cmd + S - Save
                if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                    e.preventDefault();
                    this.saveChanges();
                }

                // Ctrl/Cmd + Z - Undo
                if ((e.ctrlKey || e.metaKey) && e.key === 'z' && !e.shiftKey) {
                    e.preventDefault();
                    this.undo();
                }

                // Ctrl/Cmd + Shift + Z or Ctrl/Cmd + Y - Redo
                if ((e.ctrlKey || e.metaKey) && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) {
                    e.preventDefault();
                    this.redo();
                }

                // Escape - Exit visual edit
                if (e.key === 'Escape') {
                    e.preventDefault();
                    this.deactivateVisualEdit();
                }

                // Ctrl/Cmd + E - Toggle code panel
                if ((e.ctrlKey || e.metaKey) && e.key === 'e') {
                    e.preventDefault();
                    this.toggleCodePanel();
                }
            });
        }

        /**
         * Handle widget edit in panel
         */
        handleWidgetEdit(panel, model, view) {
            const widgetType = model.get('widgetType');

            if (!widgetType || !widgetType.startsWith('ewb_')) {
                return;
            }

            this.activeWidgetId = model.get('id');
            this.activeWidgetName = widgetType;

            // Enhance the panel with our controls
            setTimeout(() => {
                this.enhanceWidgetPanel();
            }, 100);
        }

        /**
         * Enhance widget panel with EWB controls
         */
        enhanceWidgetPanel() {
            const $panel = $('#elementor-panel');
            const $section = $panel.find('.elementor-control-ewb_visual_edit_button').closest('.elementor-control');

            if (!$section.length) return;

            // Check if already enhanced
            if ($section.find('.ewb-enhanced-controls').length) return;

            // Create enhanced controls
            const controlsHtml = `
                <div class="ewb-enhanced-controls">
                    <!-- Mode Toggle -->
                    <div class="ewb-mode-toggle">
                        <button class="ewb-mode-btn active" data-mode="visual">
                            <i class="eicon-preview-medium"></i>
                            Visual
                        </button>
                        <button class="ewb-mode-btn" data-mode="code">
                            <i class="eicon-code"></i>
                            Code
                        </button>
                        <button class="ewb-mode-btn" data-mode="split">
                            <i class="eicon-h-align-stretch"></i>
                            Split
                        </button>
                    </div>

                    <!-- Device Preview -->
                    <div class="ewb-device-toggle">
                        <button class="ewb-device-btn active" data-device="desktop" title="Desktop">
                            <i class="eicon-device-desktop"></i>
                        </button>
                        <button class="ewb-device-btn" data-device="tablet" title="Tablet">
                            <i class="eicon-device-tablet"></i>
                        </button>
                        <button class="ewb-device-btn" data-device="mobile" title="Mobile">
                            <i class="eicon-device-mobile"></i>
                        </button>
                    </div>

                    <!-- Quick Actions -->
                    <div class="ewb-quick-actions">
                        <button class="ewb-quick-action" data-action="undo" title="Undo (Ctrl+Z)">
                            <i class="eicon-undo"></i>
                            Undo
                        </button>
                        <button class="ewb-quick-action" data-action="redo" title="Redo (Ctrl+Y)">
                            <i class="eicon-redo"></i>
                            Redo
                        </button>
                        <button class="ewb-quick-action" data-action="save" title="Save (Ctrl+S)">
                            <i class="eicon-save"></i>
                            Save
                        </button>
                        <button class="ewb-quick-action" data-action="refresh" title="Refresh Preview">
                            <i class="eicon-sync"></i>
                            Refresh
                        </button>
                        <button class="ewb-quick-action" data-action="fullscreen" title="Fullscreen">
                            <i class="eicon-frame-expand"></i>
                            Expand
                        </button>
                        <button class="ewb-quick-action" data-action="help" title="Help">
                            <i class="eicon-help"></i>
                            Help
                        </button>
                    </div>

                    <!-- Element Info (shown when element selected) -->
                    <div class="ewb-element-info" style="display: none;">
                        <div class="ewb-element-info-label">Selected Element</div>
                        <div class="ewb-element-info-value"></div>
                    </div>
                </div>
            `;

            $section.after(controlsHtml);
        }

        /**
         * Toggle visual edit mode
         */
        toggleVisualEdit(button) {
            const $button = $(button).closest('.ewb-visual-edit-btn');
            const widgetName = $button.data('widgetName') ||
                $button.data('widget-name') ||
                $button.attr('data-widget-name') ||
                button.dataset?.widgetName;

            if (!widgetName) {
                this.showToast('Widget name not found', 'error');
                return;
            }

            if (this.isVisualEditActive) {
                this.deactivateVisualEdit();
            } else {
                this.activateVisualEdit(widgetName);
            }
        }

        /**
         * Activate visual edit mode
         */
        activateVisualEdit(widgetName) {
            this.findPreviewFrame();

            if (!this.previewWindow) {
                console.warn('[EWB] Preview window not found, retrying in 1s...');
                this.showToast('Preview not ready. Retrying...', 'warning');

                // Retry after delay
                setTimeout(() => {
                    this.findPreviewFrame();
                    if (this.previewWindow) {
                        this.activateVisualEdit(widgetName);
                    } else {
                        this.showToast('Preview still not ready. Try refreshing the page.', 'error');
                    }
                }, 1000);
                return;
            }

            // Set state BEFORE sending message
            this.isVisualEditActive = true;
            this.activeWidgetName = widgetName;
            this._activationPending = true;
            this._lastActivationTime = Date.now();

            // Send activation message
            this.previewWindow.postMessage({
                type: 'ewb:visual:activate',
                widgetName: widgetName
            }, '*');

            // Update UI
            this.updateVisualEditUI(true);

            // Load widget code for code panel
            this.loadWidgetCode(widgetName);

            // Add active class
            $('#elementor-editor-wrapper').addClass('ewb-visual-edit-active');

            this.showToast('Visual editing activated', 'success');

            // Store for re-activation after preview reload
            this._pendingWidgetName = widgetName;
        }

        /**
         * Deactivate visual edit mode
         */
        deactivateVisualEdit() {
            if (!this.isVisualEditActive) return;

            // Check for unsaved changes
            if (this.state.isDirty) {
                if (!confirm('You have unsaved changes. Discard them?')) {
                    return;
                }
            }

            this.isVisualEditActive = false;

            // Send deactivation message
            if (this.previewWindow) {
                this.previewWindow.postMessage({
                    type: 'ewb:visual:deactivate'
                }, '*');
            }

            // Update UI
            this.updateVisualEditUI(false);

            // Close code panel
            this.closeCodePanel();

            // Remove active class
            $('#elementor-editor-wrapper').removeClass('ewb-visual-edit-active');

            this.showToast('Visual editing deactivated', 'info');
        }

        /**
         * Update visual edit UI state
         */
        updateVisualEditUI(isActive) {
            const $button = $('#elementor-panel .ewb-visual-edit-btn');

            if (isActive) {
                $button.addClass('active');
                $button.find('span').text(this.i18n.exitVisualEdit || 'Exit Visual Edit');
            } else {
                $button.removeClass('active');
                $button.find('span').text(this.i18n.visualEdit || 'Open Visual Editor');
            }
        }

        /**
         * Set editing mode
         */
        setMode(mode) {
            this.state.mode = mode;

            // Update buttons
            $('.ewb-mode-btn').removeClass('active');
            $(`.ewb-mode-btn[data-mode="${mode}"]`).addClass('active');

            // Handle mode-specific UI
            if (mode === 'code' || mode === 'split') {
                this.openCodePanel();
            } else {
                this.closeCodePanel();
            }

            // Handle split view
            if (mode === 'split') {
                $('body').addClass('ewb-split-view');
            } else {
                $('body').removeClass('ewb-split-view');
            }
        }

        /**
         * Open code panel
         */
        openCodePanel() {
            if (this.isCodePanelOpen) return;

            // Create panel if doesn't exist
            if (!document.getElementById('ewb-code-panel')) {
                this.createCodePanel();
            }

            $('#ewb-code-panel').addClass('open');
            this.isCodePanelOpen = true;

            // Initialize Monaco editors
            this.initMonacoEditors();
        }

        /**
         * Close code panel
         */
        closeCodePanel() {
            $('#ewb-code-panel').removeClass('open');
            this.isCodePanelOpen = false;
        }

        /**
         * Toggle code panel
         */
        toggleCodePanel() {
            if (this.isCodePanelOpen) {
                this.closeCodePanel();
            } else {
                this.openCodePanel();
            }
        }

        /**
         * Create code panel
         */
        createCodePanel() {
            const panelHtml = `
                <div id="ewb-code-panel" class="ewb-code-panel">
                    <div class="ewb-code-panel-header">
                        <div class="ewb-code-panel-title">
                            <i class="eicon-code"></i>
                            <span>Widget Code Editor</span>
                        </div>
                        <button class="ewb-code-panel-close">&times;</button>
                    </div>

                    <div class="ewb-code-tabs">
                        <button class="ewb-code-tab active" data-tab="html">
                            HTML/Twig
                            <span class="ewb-tab-dot"></span>
                        </button>
                        <button class="ewb-code-tab" data-tab="css">
                            CSS
                            <span class="ewb-tab-dot"></span>
                        </button>
                        <button class="ewb-code-tab" data-tab="js">
                            JavaScript
                            <span class="ewb-tab-dot"></span>
                        </button>
                    </div>

                    <div class="ewb-code-editor-container">
                        <div id="ewb-code-editor-html" class="ewb-code-editor active"></div>
                        <div id="ewb-code-editor-css" class="ewb-code-editor"></div>
                        <div id="ewb-code-editor-js" class="ewb-code-editor"></div>
                    </div>

                    <div class="ewb-code-panel-footer">
                        <div class="ewb-code-status">
                            <i class="eicon-check-circle"></i>
                            <span>Ready</span>
                        </div>
                        <div class="ewb-code-actions">
                            <button class="ewb-code-btn ewb-code-btn-secondary ewb-preview-code">
                                <i class="eicon-preview-medium"></i>
                                Preview
                            </button>
                            <button class="ewb-code-btn ewb-code-btn-primary ewb-save-code">
                                <i class="eicon-save"></i>
                                Save Changes
                            </button>
                        </div>
                    </div>
                </div>
            `;

            $('body').append(panelHtml);
        }

        /**
         * Initialize Monaco editors
         */
        initMonacoEditors() {
            // Check if Monaco is available
            if (typeof monaco === 'undefined') {
                this.loadMonaco()
                    .then(() => this.createEditors())
                    .catch(() => this.createTextareaEditors());
            } else {
                this.createEditors();
            }
        }

        /**
         * Load Monaco editor
         */
        loadMonaco() {
            return new Promise((resolve, reject) => {
                // Check if already loading
                if (window.ewbMonacoLoading) {
                    const checkLoaded = setInterval(() => {
                        if (typeof monaco !== 'undefined') {
                            clearInterval(checkLoaded);
                            resolve();
                        }
                    }, 100);
                    return;
                }

                // Monaco ships with the plugin; PHP passes its URL. No CDN fallback:
                // without it the caller falls back to plain textareas.
                const monacoBase = this.config.monacoBase || '';
                if (!monacoBase) {
                    reject(new Error('monacoBase missing'));
                    return;
                }

                window.ewbMonacoLoading = true;

                // Load Monaco loader
                const script = document.createElement('script');
                script.src = `${monacoBase}/vs/loader.js`;
                script.onload = () => {
                    require.config({ paths: { vs: `${monacoBase}/vs` } });
                    require(['vs/editor/editor.main'], () => {
                        resolve();
                    });
                };
                script.onerror = (e) => { window.ewbMonacoLoading = false; reject(e); };
                document.head.appendChild(script);
            });
        }

        /**
         * Plain-textarea editors, used when the bundled Monaco is unavailable.
         * Same surface the rest of this class uses on a Monaco editor.
         */
        createTextareaEditors() {
            const make = (type) => {
                if (this.codeEditors[type]) return;
                const host = document.getElementById('ewb-code-editor-' + type);
                if (!host) return;
                const ta = document.createElement('textarea');
                ta.value = this.widgetCode?.[type] || '';
                ta.spellcheck = false;
                ta.style.cssText = 'width:100%;height:100%;min-height:200px;box-sizing:border-box;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px;background:#1e1e1e;color:#d4d4d4;border:0;padding:8px;resize:none;';
                host.innerHTML = '';
                host.appendChild(ta);
                this.codeEditors[type] = {
                    getValue: () => ta.value,
                    setValue: (v) => { ta.value = v; },
                    onDidChangeModelContent: (cb) => ta.addEventListener('input', cb),
                    revealLineInCenter: () => {},
                    setSelection: () => {},
                    layout: () => {},
                    dispose: () => { ta.remove(); },
                };
                this.codeEditors[type].onDidChangeModelContent(debounce(() => this.onCodeChange(type), 500));
            };
            make('html');
            make('css');
            make('js');
        }

        /**
         * Create Monaco editors
         */
        createEditors() {
            // HTML/Twig editor
            if (!this.codeEditors.html) {
                this.codeEditors.html = monaco.editor.create(
                    document.getElementById('ewb-code-editor-html'),
                    {
                        value: this.widgetCode?.html || '',
                        language: 'html',
                        theme: 'vs-dark',
                        minimap: { enabled: false },
                        automaticLayout: true,
                        fontSize: 13,
                        lineNumbers: 'on',
                        scrollBeyondLastLine: false,
                        wordWrap: 'on'
                    }
                );

                this.codeEditors.html.onDidChangeModelContent(
                    debounce(() => this.onCodeChange('html'), 500)
                );
            }

            // CSS editor
            if (!this.codeEditors.css) {
                this.codeEditors.css = monaco.editor.create(
                    document.getElementById('ewb-code-editor-css'),
                    {
                        value: this.widgetCode?.css || '',
                        language: 'css',
                        theme: 'vs-dark',
                        minimap: { enabled: false },
                        automaticLayout: true,
                        fontSize: 13,
                        lineNumbers: 'on',
                        scrollBeyondLastLine: false,
                        wordWrap: 'on'
                    }
                );

                this.codeEditors.css.onDidChangeModelContent(
                    debounce(() => this.onCodeChange('css'), 500)
                );
            }

            // JS editor
            if (!this.codeEditors.js) {
                this.codeEditors.js = monaco.editor.create(
                    document.getElementById('ewb-code-editor-js'),
                    {
                        value: this.widgetCode?.js || '',
                        language: 'javascript',
                        theme: 'vs-dark',
                        minimap: { enabled: false },
                        automaticLayout: true,
                        fontSize: 13,
                        lineNumbers: 'on',
                        scrollBeyondLastLine: false,
                        wordWrap: 'on'
                    }
                );

                this.codeEditors.js.onDidChangeModelContent(
                    debounce(() => this.onCodeChange('js'), 500)
                );
            }
        }

        /**
         * Switch code tab
         */
        switchCodeTab(tab) {
            // Update tabs
            $('.ewb-code-tab').removeClass('active');
            $(`.ewb-code-tab[data-tab="${tab}"]`).addClass('active');

            // Update editors
            $('.ewb-code-editor').removeClass('active');
            $(`#ewb-code-editor-${tab}`).addClass('active');

            // Trigger layout update for Monaco
            if (this.codeEditors[tab]) {
                this.codeEditors[tab].layout();
            }
        }

        /**
         * Load widget code
         */
        loadWidgetCode(widgetName) {
            $.ajax({
                url: this.config.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'ewb_get_widget_code',
                    widget_name: widgetName,
                    nonce: this.config.nonce
                },
                success: (response) => {
                    if (response.success) {
                        this.widgetCode = response.data;
                        this.activeWidgetDbId = response.data.widget_id;
                        this.updateEditors();
                    }
                },
                error: () => {
                    this.showToast('Failed to load widget code', 'error');
                }
            });
        }

        /**
         * Update editors with widget code
         */
        updateEditors() {
            if (this.codeEditors.html && this.widgetCode?.html) {
                this.codeEditors.html.setValue(this.widgetCode.html);
            }
            if (this.codeEditors.css && this.widgetCode?.css) {
                this.codeEditors.css.setValue(this.widgetCode.css);
            }
            if (this.codeEditors.js && this.widgetCode?.js) {
                this.codeEditors.js.setValue(this.widgetCode.js);
            }
        }

        /**
         * Handle code change
         */
        onCodeChange(type) {
            this.state.isDirty = true;

            // Update tab indicator
            $(`.ewb-code-tab[data-tab="${type}"]`).addClass('modified');

            // Update status
            this.updateCodeStatus('modified');

            // Send to preview for live update
            this.sendCodeToPreview(type);
        }

        /**
         * Send code to preview for live update
         */
        sendCodeToPreview(type) {
            if (!this.previewWindow) return;

            const code = this.codeEditors[type]?.getValue() || '';

            this.previewWindow.postMessage({
                type: 'ewb:code:update',
                codeType: type,
                code: code,
                widgetName: this.activeWidgetName
            }, '*');
        }

        /**
         * Update code status
         */
        updateCodeStatus(status) {
            const $status = $('.ewb-code-status');
            $status.removeClass('modified saved');

            if (status === 'modified') {
                $status.addClass('modified');
                $status.find('i').attr('class', 'eicon-loading eicon-animation-spin');
                $status.find('span').text('Modified');
            } else if (status === 'saved') {
                $status.addClass('saved');
                $status.find('i').attr('class', 'eicon-check-circle');
                $status.find('span').text('Saved');
            } else {
                $status.find('i').attr('class', 'eicon-check-circle');
                $status.find('span').text('Ready');
            }
        }

        /**
         * Preview code changes
         */
        previewCodeChanges() {
            this.sendCodeToPreview('html');
            this.sendCodeToPreview('css');
            this.sendCodeToPreview('js');
            this.showToast('Preview updated', 'info');
        }

        /**
         * Save code changes
         */
        saveCodeChanges() {
            if (!this.activeWidgetDbId) {
                this.showToast('No widget selected', 'error');
                return;
            }

            const data = {
                action: 'ewb_save_widget_code',
                widget_id: this.activeWidgetDbId,
                html: this.codeEditors.html?.getValue() || '',
                css: this.codeEditors.css?.getValue() || '',
                js: this.codeEditors.js?.getValue() || '',
                nonce: this.config.nonce
            };

            this.showToast('Saving...', 'info');

            $.ajax({
                url: this.config.ajaxUrl,
                type: 'POST',
                data: data,
                success: (response) => {
                    if (response.success) {
                        this.state.isDirty = false;
                        $('.ewb-code-tab').removeClass('modified');
                        this.updateCodeStatus('saved');
                        this.showToast('Widget saved successfully!', 'success');
                        this.refreshPreview();
                    } else {
                        this.showToast(response.data?.message || 'Save failed', 'error');
                    }
                },
                error: () => {
                    this.showToast('Failed to save widget', 'error');
                }
            });
        }

        /**
         * Save changes (from visual editor)
         */
        saveChanges() {
            if (this.previewWindow) {
                this.previewWindow.postMessage({
                    type: 'ewb:visual:save'
                }, '*');
            }
        }

        /**
         * Set device preview
         */
        setDevice(device) {
            this.currentDevice = device;

            // Update buttons
            $('.ewb-device-btn').removeClass('active');
            $(`.ewb-device-btn[data-device="${device}"]`).addClass('active');

            // Send to Elementor
            const elementor = getElementor();
            if (elementor && elementor.changeDeviceMode) {
                elementor.changeDeviceMode(device);
            }

            // Send to preview
            if (this.previewWindow) {
                this.previewWindow.postMessage({
                    type: 'ewb:device:change',
                    device: device
                }, '*');
            }
        }

        /**
         * On device change from Elementor
         */
        onDeviceChange() {
            $('.ewb-device-btn').removeClass('active');
            $(`.ewb-device-btn[data-device="${this.currentDevice}"]`).addClass('active');
        }

        /**
         * Execute quick action
         */
        executeQuickAction(action) {
            switch (action) {
                case 'undo':
                    this.undo();
                    break;
                case 'redo':
                    this.redo();
                    break;
                case 'save':
                    this.saveChanges();
                    break;
                case 'refresh':
                    this.refreshPreview();
                    break;
                case 'fullscreen':
                    this.toggleFullscreen();
                    break;
                case 'help':
                    this.showHelp();
                    break;
            }
        }

        /**
         * Undo
         */
        undo() {
            if (this.previewWindow) {
                this.previewWindow.postMessage({ type: 'ewb:undo' }, '*');
            }
        }

        /**
         * Redo
         */
        redo() {
            if (this.previewWindow) {
                this.previewWindow.postMessage({ type: 'ewb:redo' }, '*');
            }
        }

        /**
         * Refresh preview
         */
        refreshPreview() {
            const elementor = getElementor();
            if (elementor && elementor.reloadPreview) {
                elementor.reloadPreview();
                this.showToast('Preview refreshed', 'info');
            }
        }

        /**
         * Toggle fullscreen
         */
        toggleFullscreen() {
            const panel = document.getElementById('elementor-panel');
            if (panel) {
                panel.classList.toggle('elementor-panel-collapsed');
            }
        }

        /**
         * Show help
         */
        showHelp() {
            const helpHtml = `
                <div class="ewb-help-modal">
                    <h3>Keyboard Shortcuts</h3>
                    <ul>
                        <li><kbd>Ctrl</kbd> + <kbd>S</kbd> - Save changes</li>
                        <li><kbd>Ctrl</kbd> + <kbd>Z</kbd> - Undo</li>
                        <li><kbd>Ctrl</kbd> + <kbd>Y</kbd> - Redo</li>
                        <li><kbd>Ctrl</kbd> + <kbd>E</kbd> - Toggle code panel</li>
                        <li><kbd>Esc</kbd> - Exit visual editing</li>
                        <li><kbd>Double-click</kbd> - Edit text</li>
                    </ul>
                </div>
            `;

            const elementor = getElementor();
            if (elementor && elementor.dialogsManager) {
                elementor.dialogsManager.createWidget('alert', {
                    headerMessage: 'EWB Visual Editor Help',
                    message: helpHtml
                }).show();
            } else {
                alert('Keyboard Shortcuts:\n\nCtrl+S - Save\nCtrl+Z - Undo\nCtrl+Y - Redo\nCtrl+E - Toggle Code\nEsc - Exit\nDouble-click - Edit Text');
            }
        }

        /**
         * Handle messages from preview
         */
        handlePreviewMessage(event) {
            const data = event.data;
            if (!data || typeof data !== 'object' || !data.type?.startsWith('ewb:')) return;

            switch (data.type) {
                case 'ewb:visual:ready':
                    // If we were waiting to activate, send activation now
                    if (this._pendingWidgetName && this.isVisualEditActive) {
                        setTimeout(() => {
                            this.findPreviewFrame();
                            if (this.previewWindow) {
                                this.previewWindow.postMessage({
                                    type: 'ewb:visual:activate',
                                    widgetName: this._pendingWidgetName
                                }, '*');
                            }
                        }, 200);
                    }
                    break;

                case 'ewb:visual:activated':
                    this._activationPending = false;
                    break;

                case 'ewb:visual:deactivated':
                    // Ignore deactivation if we just activated (within 2 seconds)
                    // This prevents race conditions with preview reloads
                    const timeSinceActivation = Date.now() - (this._lastActivationTime || 0);
                    if (this._activationPending || timeSinceActivation < 2000) {
                        // Re-send activation
                        if (this._pendingWidgetName && this.previewWindow) {
                            setTimeout(() => {
                                this.previewWindow.postMessage({
                                    type: 'ewb:visual:activate',
                                    widgetName: this._pendingWidgetName
                                }, '*');
                            }, 300);
                        }
                        return;
                    }
                    this.isVisualEditActive = false;
                    this._pendingWidgetName = null;
                    this.updateVisualEditUI(false);
                    break;

                case 'ewb:visual:element:selected':
                    this.onElementSelected(data.element);
                    break;

                case 'ewb:visual:saved':
                    this.handleSaved(data);
                    break;

                case 'ewb:visual:refresh':
                    this.refreshPreview();
                    break;

                case 'ewb:visual:dirty':
                    this.state.isDirty = data.isDirty;
                    break;

                case 'ewb:toast':
                    this.showToast(data.message, data.toastType || 'info');
                    break;
            }
        }

        /**
         * On element selected in preview
         */
        onElementSelected(elementData) {
            if (!elementData) return;

            this.state.selectedElement = elementData;

            // Update element info
            const $info = $('.ewb-element-info');
            if (elementData.tag) {
                let info = `<${elementData.tag}>`;
                if (elementData.classes?.length) {
                    info += `.${elementData.classes.slice(0, 2).join('.')}`;
                }
                $info.find('.ewb-element-info-value').text(info);
                $info.show();
            } else {
                $info.hide();
            }

            // Highlight in code editor
            if (this.isCodePanelOpen && elementData.sourcePosition) {
                this.highlightCodePosition(elementData.sourcePosition);
            }
        }

        /**
         * Highlight position in code editor
         */
        highlightCodePosition(position) {
            if (!this.codeEditors.html || !position) return;

            this.codeEditors.html.revealLineInCenter(position.line);
            this.codeEditors.html.setSelection({
                startLineNumber: position.line,
                startColumn: position.column,
                endLineNumber: position.endLine || position.line,
                endColumn: position.endColumn || position.column + 10
            });
        }

        /**
         * Handle saved notification
         */
        handleSaved(data) {
            if (data.success) {
                this.state.isDirty = false;
                this.showToast(data.message || 'Changes saved!', 'success');
                if (data.mode === 'widget') {
                    this.refreshPreview();
                }
            } else {
                this.showToast(data.message || 'Save failed', 'error');
            }
        }

        /**
         * Show toast notification
         */
        showToast(message, type = 'info') {
            // Create container if needed
            let $container = $('.ewb-toast-container');
            if (!$container.length) {
                $container = $('<div class="ewb-toast-container"></div>');
                $('body').append($container);
            }

            // Create toast
            const $toast = $(`
                <div class="ewb-toast ${type}">
                    <i class="eicon-${this.getToastIcon(type)}"></i>
                    <span>${message}</span>
                </div>
            `);

            $container.append($toast);

            // Auto remove
            setTimeout(() => {
                $toast.css('opacity', '0');
                setTimeout(() => $toast.remove(), 300);
            }, 3000);
        }

        /**
         * Get toast icon
         */
        getToastIcon(type) {
            const icons = {
                success: 'check-circle',
                error: 'close-circle',
                warning: 'warning',
                info: 'info-circle'
            };
            return icons[type] || 'info-circle';
        }
    }

    // Initialize when jQuery is ready
    $(function() {
        window.EWBEditorIntegration = new EWBEditorIntegration();
    });

})(jQuery);
