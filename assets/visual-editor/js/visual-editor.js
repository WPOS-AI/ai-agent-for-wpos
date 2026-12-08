/**
 * EWB Visual Editor - Main Orchestrator
 *
 * This is the main entry point for the visual editor overlay system.
 * It coordinates selection, editing, and saving of visual changes.
 */

(function(window, document, $) {
    'use strict';

    /**
     * Main Visual Editor class
     */
    class EWBVisualEditor {
        constructor() {
            this.isActive = false;
            this.activeWidget = null;
            this.selectionManager = null;
            this.textEditor = null;
            this.styleEditor = null;
            this.saveManager = null;
            this.twigAbstractor = null;
            this.historyManager = null;
            this.mappingData = {};
            this.pendingChanges = {
                html: [],
                css: []
            };

            this.config = window.ewbVisualEditor || {};
            this.i18n = this.config.i18n || {};

            this.init();
        }

        /**
         * Initialize the visual editor
         */
        init() {
            // Wait for DOM ready
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => this.setup());
            } else {
                this.setup();
            }
        }

        /**
         * Setup event listeners and components
         */
        setup() {
            // Initialize selection manager
            this.selectionManager = new EWBSelectionManager(this);

            // Initialize save manager (if available)
            if (typeof EWBSaveManager !== 'undefined') {
                this.saveManager = new EWBSaveManager(this);
                this.saveManager.init();
            }

            // Initialize history manager (if available)
            if (typeof EWBHistoryManager !== 'undefined') {
                this.historyManager = new EWBHistoryManager(this);
                this.historyManager.init();
            }

            // Listen for messages from parent frame (Elementor editor)
            window.addEventListener('message', (e) => this.handleParentMessage(e));

            // Listen for escape key to deactivate
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && this.isActive) {
                    this.deactivate();
                }
            });

            // Listen for Ctrl/Cmd+S to save
            document.addEventListener('keydown', (e) => {
                if ((e.ctrlKey || e.metaKey) && e.key === 's' && this.isActive) {
                    e.preventDefault();
                    this.promptSave();
                }
            });

            // Load mapping data from embedded JSON
            this.loadMappingData();

            // Notify parent that visual editor is ready
            this.sendToParent({ type: 'ewb:visual:ready' });
        }

        /**
         * Load mapping data from embedded script tags
         */
        loadMappingData() {
            const mappingScripts = document.querySelectorAll('.ewb-visual-mapping');

            mappingScripts.forEach(script => {
                try {
                    const data = JSON.parse(script.textContent);
                    const widgetName = script.dataset.widget;

                    if (widgetName && data) {
                        this.mappingData[widgetName] = data;
                    }
                } catch (e) {
                    console.error('[EWB] Failed to parse mapping data:', e);
                }
            });
        }

        /**
         * Activate visual editing for a widget
         *
         * @param {string} widgetName Widget name/ID
         * @param {HTMLElement} widgetElement Widget DOM element
         */
        activate(widgetName, widgetElement) {
            if (this.isActive && this.activeWidget === widgetName) {
                return;
            }

            // Deactivate previous if a DIFFERENT widget was active
            // But don't send deactivation message - just clean up locally
            if (this.isActive && this.activeWidget && this.activeWidget !== widgetName) {
                this._cleanupWithoutNotify();
            }

            this.isActive = true;
            this.activeWidget = widgetName;

            // Add visual editing class to body
            document.body.classList.add('ewb-visual-editing');

            // Find widget container - try multiple selectors for Elementor compatibility
            let container = widgetElement;
            let elementorWrapper = null;

            if (!container) {
                // Strategy 1: Find by our custom data attribute (most reliable)
                container = document.querySelector(`[data-ewb-widget-name="${widgetName}"]`);
            }

            if (!container) {
                // Strategy 2: Find Elementor wrapper first, then our inner widget
                elementorWrapper = document.querySelector(`[data-widget_type="${widgetName}.default"]`) ||
                                   document.querySelector(`[data-widget_type^="${widgetName}"]`) ||
                                   document.querySelector(`.elementor-widget-${widgetName}`);

                if (elementorWrapper) {
                    // Look for our widget inside the Elementor wrapper
                    container = elementorWrapper.querySelector('.ewb-widget') ||
                                elementorWrapper.querySelector(`[data-ewb-widget-name="${widgetName}"]`);
                }
            }

            if (!container) {
                // Strategy 3: Direct class match (our rendered wrapper class)
                container = document.querySelector(`.ewb-widget-${widgetName}`);
            }

            if (!container) {
                // Strategy 4: Find any EWB widget and match by class substring
                const allEwbWidgets = document.querySelectorAll('.ewb-widget');
                for (const widget of allEwbWidgets) {
                    if (widget.classList.contains(`ewb-widget-${widgetName}`) ||
                        widget.dataset.ewbWidgetName === widgetName) {
                        container = widget;
                        break;
                    }
                }
            }

            if (!container) {
                // Strategy 5: If widgetName starts with ewb_, try without the prefix too
                if (widgetName.startsWith('ewb_')) {
                    const shortName = widgetName.substring(4);
                    container = document.querySelector(`.ewb-widget-${shortName}`) ||
                                document.querySelector(`[data-ewb-widget-name="${shortName}"]`);
                }
            }

            if (!container) {
                console.error(`[EWB] Widget container not found for: ${widgetName}`);
                console.log('[EWB] Available Elementor widgets:',
                    Array.from(document.querySelectorAll('[data-widget_type]')).map(el => ({
                        type: el.dataset.widget_type,
                        classes: el.className
                    }))
                );
                console.log('[EWB] Available EWB widgets:',
                    Array.from(document.querySelectorAll('.ewb-widget')).map(el => ({
                        id: el.id,
                        classes: el.className,
                        dataName: el.dataset.ewbWidgetName
                    }))
                );
                this.showToast(`Widget not found: ${widgetName}`, 'error');
                this.isActive = false;
                return;
            }

            container.classList.add('ewb-visual-editing-active');

            // Enable selection on this widget
            this.selectionManager.enable(container);

            // Initialize Twig abstractor (if available)
            if (typeof EWBTwigAbstractor !== 'undefined') {
                this.twigAbstractor = new EWBTwigAbstractor(this);
                this.twigAbstractor.init(container);
            }

            // Create toolbar
            this.createToolbar(container);

            // Notify parent
            this.sendToParent({
                type: 'ewb:visual:activated',
                widgetName: widgetName
            });
        }

        /**
         * Internal cleanup without notifying parent
         * Used when switching widgets
         */
        _cleanupWithoutNotify() {
            // Remove visual editing classes
            document.body.classList.remove('ewb-visual-editing');

            const activeContainer = document.querySelector('.ewb-visual-editing-active');
            if (activeContainer) {
                activeContainer.classList.remove('ewb-visual-editing-active');
            }

            // Disable selection
            if (this.selectionManager) {
                this.selectionManager.disable();
            }

            // Destroy Twig abstractor
            if (this.twigAbstractor) {
                this.twigAbstractor.destroy();
                this.twigAbstractor = null;
            }

            // Remove toolbar
            this.removeToolbar();

            // Clear pending changes
            this.pendingChanges = { html: [], css: [] };

            // Clear preview styles
            if (this.saveManager) {
                this.saveManager.clearPreviewStyles();
            }

            // Clear history
            if (this.historyManager) {
                this.historyManager.clear();
            }

            this.isActive = false;
            this.activeWidget = null;
        }

        /**
         * Deactivate visual editing
         */
        deactivate() {
            if (!this.isActive) {
                return;
            }

            // Check for unsaved changes
            if (this.hasUnsavedChanges()) {
                if (!confirm(this.i18n.unsavedChanges || 'You have unsaved changes. Discard them?')) {
                    return;
                }
            }

            const previousWidget = this.activeWidget;

            // Clean up
            this._cleanupWithoutNotify();

            // Notify parent
            this.sendToParent({
                type: 'ewb:visual:deactivated',
                widgetName: previousWidget
            });
        }

        /**
         * Handle element selection
         *
         * @param {HTMLElement} element Selected element
         */
        onElementSelected(element) {
            const nodeId = element.dataset.ewbNodeId;
            const isEditable = element.dataset.ewbEditable === 'true';
            const vars = element.dataset.ewbVars ? element.dataset.ewbVars.split(',') : [];
            const loopVar = element.dataset.ewbLoop;
            const condition = element.dataset.ewbCondition;

            // Update toolbar context
            this.updateToolbarContext({
                nodeId,
                isEditable,
                vars,
                loopVar,
                condition,
                element
            });

            // Show style panel
            if (this.styleEditor) {
                this.styleEditor.show(element);
            }

            // Get source position from mapping data
            const widgetMapping = this.mappingData[this.activeWidget];
            const sourcePosition = widgetMapping?.mapping?.[nodeId]?.source?.start || null;

            // Notify parent frame about selection
            this.sendToParent({
                type: 'ewb:visual:element:selected',
                element: {
                    nodeId,
                    tag: element.tagName.toLowerCase(),
                    classes: Array.from(element.classList),
                    id: element.id,
                    isEditable,
                    vars,
                    loopVar,
                    condition,
                    sourcePosition
                }
            });
        }

        /**
         * Handle element double-click (enter text edit mode)
         *
         * @param {HTMLElement} element Double-clicked element
         */
        onElementDoubleClick(element) {
            const isEditable = element.dataset.ewbEditable === 'true';

            if (!isEditable) {
                return;
            }

            // Check if it's a text-containing element
            const textElements = ['P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'SPAN', 'A', 'LI', 'BUTTON', 'LABEL'];

            if (textElements.includes(element.tagName)) {
                this.enterTextEditMode(element);
            }
        }

        /**
         * Enter text edit mode for an element
         *
         * @param {HTMLElement} element Element to edit
         */
        enterTextEditMode(element) {
            if (!this.textEditor) {
                this.textEditor = new EWBTextEditor(this);
            }

            this.textEditor.enable(element);
        }

        /**
         * Record a text change
         *
         * @param {string} nodeId Node ID
         * @param {string} oldValue Original value
         * @param {string} newValue New value
         */
        recordTextChange(nodeId, oldValue, newValue) {
            this.pendingChanges.html.push({
                type: 'text',
                nodeId,
                oldValue,
                newValue
            });

            // Record in history for undo/redo
            if (this.historyManager) {
                this.historyManager.record('text', {
                    nodeId,
                    oldValue,
                    newValue
                });
            }

            // Update toolbar to show unsaved state
            this.updateToolbarSaveState();
        }

        /**
         * Record a style change
         *
         * @param {string} selector CSS selector
         * @param {string} property CSS property
         * @param {string} value CSS value
         * @param {string} oldValue Previous value (for undo)
         */
        recordStyleChange(selector, property, value, oldValue = null) {
            // Check if we already have a change for this selector+property
            const existing = this.pendingChanges.css.find(
                c => c.selector === selector && c.property === property
            );

            // Store the original old value for history
            const historyOldValue = existing ? existing.originalValue : oldValue;

            if (existing) {
                existing.value = value;
            } else {
                this.pendingChanges.css.push({
                    selector,
                    property,
                    value,
                    originalValue: oldValue // Keep track of original value for undo
                });
            }

            // Record in history for undo/redo
            if (this.historyManager && oldValue !== null) {
                this.historyManager.record('style', {
                    selector,
                    property,
                    oldValue: historyOldValue || oldValue,
                    newValue: value
                });
            }

            // Inject live preview style
            if (this.saveManager) {
                // Resolve the actual selector (replace uc_id placeholder)
                const activeContainer = document.querySelector('.ewb-visual-editing-active');
                const widgetId = activeContainer ? activeContainer.id : '';
                const resolvedSelector = selector.replace(/\{\{\s*uc_id\s*\}\}/g, '#' + widgetId);

                this.saveManager.injectPreviewStyle(resolvedSelector, property, value);
            }

            // Update toolbar to show unsaved state
            this.updateToolbarSaveState();
        }

        /**
         * Check if there are unsaved changes
         *
         * @returns {boolean}
         */
        hasUnsavedChanges() {
            return this.pendingChanges.html.length > 0 || this.pendingChanges.css.length > 0;
        }

        /**
         * Alias for hasUnsavedChanges (for SaveManager compatibility)
         *
         * @returns {boolean}
         */
        hasChanges() {
            return this.hasUnsavedChanges();
        }

        /**
         * Prompt user to save with modal
         */
        promptSave() {
            if (!this.hasUnsavedChanges()) {
                this.showToast(this.i18n.noChanges || 'No changes to save', 'info');
                return;
            }

            if (this.saveManager) {
                this.saveManager.showModal();
            } else {
                // Fallback: save directly to widget
                this.save('widget');
            }
        }

        /**
         * Update toolbar to reflect save state
         */
        updateToolbarSaveState() {
            const saveBtn = document.querySelector('.ewb-toolbar-save');
            if (saveBtn) {
                if (this.hasUnsavedChanges()) {
                    saveBtn.classList.add('ewb-has-changes');
                } else {
                    saveBtn.classList.remove('ewb-has-changes');
                }
            }
        }

        /**
         * Save changes
         *
         * @param {string} mode 'widget' or 'instance'
         */
        async save(mode = 'widget') {
            if (!this.hasUnsavedChanges()) {
                this.showToast(this.i18n.noChanges || 'No changes to save', 'info');
                return;
            }

            const widgetData = this.mappingData[this.activeWidget];

            if (!widgetData) {
                this.showToast(this.i18n.error || 'Error: Widget data not found', 'error');
                return;
            }

            this.showToast(this.i18n.saving || 'Saving...', 'info');

            try {
                const response = await this.sendAjax(
                    mode === 'instance' ? 'ewb_visual_save_instance' : 'ewb_visual_save_widget',
                    {
                        widget_id: widgetData.widgetId,
                        changes: JSON.stringify(this.pendingChanges),
                        post_id: this.getPostId(),
                        element_id: this.getElementId()
                    }
                );

                if (response.success) {
                    this.showToast(this.i18n.saved || 'Saved!', 'success');
                    this.pendingChanges = { html: [], css: [] };

                    // Clear history since changes are now saved
                    if (this.historyManager) {
                        this.historyManager.clear();
                    }

                    // Trigger Elementor refresh if available
                    this.triggerElementorRefresh();
                } else {
                    this.showToast(response.data?.message || this.i18n.error, 'error');
                }
            } catch (e) {
                console.error('[EWB] Save failed:', e);
                this.showToast(this.i18n.error || 'Error saving changes', 'error');
            }
        }

        /**
         * Create the floating toolbar
         *
         * @param {HTMLElement} container Widget container
         */
        createToolbar(container) {
            this.removeToolbar();

            const toolbar = document.createElement('div');
            toolbar.className = 'ewb-visual-toolbar';
            toolbar.innerHTML = `
                <div class="ewb-toolbar-group">
                    <span class="ewb-toolbar-label">${this.i18n.selectElement || 'Select an element'}</span>
                </div>
                <div class="ewb-toolbar-group ewb-toolbar-history">
                    <button type="button" class="ewb-toolbar-btn ewb-toolbar-undo ewb-disabled" title="${this.i18n.undo || 'Undo'} (Ctrl+Z)" disabled>
                        <span class="dashicons dashicons-undo"></span>
                    </button>
                    <button type="button" class="ewb-toolbar-btn ewb-toolbar-redo ewb-disabled" title="${this.i18n.redo || 'Redo'} (Ctrl+Shift+Z)" disabled>
                        <span class="dashicons dashicons-redo"></span>
                    </button>
                </div>
                <div class="ewb-toolbar-group ewb-toolbar-actions">
                    <button type="button" class="ewb-toolbar-btn ewb-toolbar-save" title="${this.i18n.saveChanges || 'Save Changes'} (Ctrl+S)">
                        <span class="dashicons dashicons-saved"></span>
                        <span>${this.i18n.save || 'Save'}</span>
                    </button>
                </div>
                <div class="ewb-toolbar-group">
                    <button type="button" class="ewb-toolbar-btn ewb-toolbar-close" title="Close">
                        <span class="dashicons dashicons-no-alt"></span>
                    </button>
                </div>
            `;

            // Add event listeners
            toolbar.querySelector('.ewb-toolbar-undo').addEventListener('click', () => {
                if (this.historyManager) this.historyManager.undo();
            });
            toolbar.querySelector('.ewb-toolbar-redo').addEventListener('click', () => {
                if (this.historyManager) this.historyManager.redo();
            });
            toolbar.querySelector('.ewb-toolbar-save').addEventListener('click', () => this.promptSave());
            toolbar.querySelector('.ewb-toolbar-close').addEventListener('click', () => this.deactivate());

            document.body.appendChild(toolbar);

            // Update undo/redo button states
            if (this.historyManager) {
                this.historyManager.updateUI();
            }
        }

        /**
         * Update toolbar based on selection context
         *
         * @param {Object} context Selection context
         */
        updateToolbarContext(context) {
            const toolbar = document.querySelector('.ewb-visual-toolbar');
            if (!toolbar) return;

            const label = toolbar.querySelector('.ewb-toolbar-label');
            const actions = toolbar.querySelector('.ewb-toolbar-actions');

            if (context.element) {
                let info = context.element.tagName.toLowerCase();

                if (context.vars.length) {
                    info += ` (${this.i18n.dynamicValue || 'Dynamic'}: ${context.vars.join(', ')})`;
                }

                if (context.loopVar) {
                    info += ` [${this.i18n.loopItem || 'Loop'}: ${context.loopVar}]`;
                }

                label.textContent = info;
                actions.style.display = 'flex';
            } else {
                label.textContent = this.i18n.selectElement || 'Select an element';
                actions.style.display = 'none';
            }
        }

        /**
         * Remove the toolbar
         */
        removeToolbar() {
            const existing = document.querySelector('.ewb-visual-toolbar');
            if (existing) {
                existing.remove();
            }
        }

        /**
         * Show a toast notification
         *
         * @param {string} message Message to show
         * @param {string} type Toast type (success, error, info)
         */
        showToast(message, type = 'info') {
            // Remove existing toast
            const existing = document.querySelector('.ewb-toast');
            if (existing) {
                existing.remove();
            }

            const toast = document.createElement('div');
            toast.className = `ewb-toast ewb-toast-${type}`;
            toast.textContent = message;

            document.body.appendChild(toast);

            // Auto-remove after 3 seconds
            setTimeout(() => {
                toast.classList.add('ewb-toast-fadeout');
                setTimeout(() => toast.remove(), 300);
            }, 3000);
        }

        /**
         * Handle messages from parent frame
         *
         * @param {MessageEvent} event
         */
        handleParentMessage(event) {
            const data = event.data;

            if (!data || typeof data !== 'object') {
                return;
            }

            // Only handle EWB messages
            if (!data.type || !data.type.startsWith('ewb:')) {
                return;
            }

            switch (data.type) {
                case 'ewb:visual:activate':
                    // Prevent duplicate activations in quick succession
                    if (this._activationInProgress) {
                        this._pendingActivation = data.widgetName;
                        return;
                    }
                    this._activationInProgress = true;
                    try {
                        this.activate(data.widgetName, data.widgetElement);
                    } finally {
                        this._activationInProgress = false;
                        // Handle queued activation
                        if (this._pendingActivation && this._pendingActivation !== data.widgetName) {
                            const pending = this._pendingActivation;
                            this._pendingActivation = null;
                            this.activate(pending, null);
                        }
                    }
                    break;

                case 'ewb:visual:deactivate':
                    this.deactivate();
                    break;

                case 'ewb:visual:save':
                    this.promptSave();
                    break;

                case 'ewb:code:update':
                    this.handleCodeUpdate(data.codeType, data.code, data.widgetName);
                    break;

                case 'ewb:device:change':
                    this.handleDeviceChange(data.device);
                    break;

                case 'ewb:undo':
                    this.undo();
                    break;

                case 'ewb:redo':
                    this.redo();
                    break;
            }
        }

        /**
         * Handle live code update from code panel
         *
         * @param {string} type Code type (html, css, js)
         * @param {string} code Code content
         * @param {string} widgetName Widget name
         */
        handleCodeUpdate(type, code, widgetName) {
            if (!this.isActive || widgetName !== this.activeWidget) {
                return;
            }

            switch (type) {
                case 'css':
                    this.injectLiveCSS(code);
                    break;

                case 'html':
                    // HTML updates require a full preview refresh
                    // We'll show a toast instead of trying to hot-swap
                    this.showToast('HTML changes will appear after saving', 'info');
                    break;

                case 'js':
                    // JS updates are tricky - show info message
                    this.showToast('JS changes will appear after saving', 'info');
                    break;
            }
        }

        /**
         * Inject live CSS for preview
         *
         * @param {string} css CSS content
         */
        injectLiveCSS(css) {
            // Remove existing live CSS
            let styleTag = document.getElementById('ewb-live-preview-css');

            if (!styleTag) {
                styleTag = document.createElement('style');
                styleTag.id = 'ewb-live-preview-css';
                document.head.appendChild(styleTag);
            }

            // Replace uc_id placeholder with the widget's unique ID
            const container = document.querySelector('.ewb-visual-editing-active');
            if (container) {
                const widgetId = container.id || container.closest('[id^="ewb_"]')?.id || '';
                if (widgetId) {
                    css = css.replace(/\{\{\s*uc_id\s*\}\}/g, widgetId);
                }
            }

            styleTag.textContent = css;
            this.showToast('CSS preview updated', 'info');
        }

        /**
         * Handle device change
         *
         * @param {string} device Device type (desktop, tablet, mobile)
         */
        handleDeviceChange(device) {
            this.currentDevice = device;

            // Update any device-specific UI or behavior
            document.body.dataset.ewbDevice = device;
        }

        /**
         * Undo last change
         */
        undo() {
            if (this.historyManager) {
                this.historyManager.undo();
                this.showToast(this.i18n.undone || 'Undone', 'info');
            }
        }

        /**
         * Redo last undone change
         */
        redo() {
            if (this.historyManager) {
                this.historyManager.redo();
                this.showToast(this.i18n.redone || 'Redone', 'info');
            }
        }

        /**
         * Send message to parent frame
         *
         * @param {Object} data Message data
         */
        sendToParent(data) {
            if (window.parent && window.parent !== window) {
                window.parent.postMessage(data, '*');
            }
        }

        /**
         * Send AJAX request
         *
         * @param {string} action AJAX action
         * @param {Object} data Request data
         * @returns {Promise<Object>}
         */
        async sendAjax(action, data) {
            const formData = new FormData();
            formData.append('action', action);
            formData.append('nonce', this.config.nonce);

            for (const [key, value] of Object.entries(data)) {
                formData.append(key, value);
            }

            const response = await fetch(this.config.ajaxUrl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            });

            return response.json();
        }

        /**
         * Get current post ID from Elementor
         *
         * @returns {number}
         */
        getPostId() {
            // Try to get from Elementor config
            if (window.elementorFrontendConfig?.post?.id) {
                return window.elementorFrontendConfig.post.id;
            }

            // Fallback to URL parameter
            const params = new URLSearchParams(window.location.search);
            return parseInt(params.get('elementor-preview') || params.get('p') || 0);
        }

        /**
         * Get current element ID
         *
         * @returns {string}
         */
        getElementId() {
            const activeContainer = document.querySelector('.ewb-visual-editing-active');
            if (activeContainer) {
                return activeContainer.dataset.elementorId || activeContainer.dataset.id || '';
            }
            return '';
        }

        /**
         * Trigger Elementor to refresh the preview
         */
        triggerElementorRefresh() {
            this.sendToParent({ type: 'ewb:visual:refresh' });
        }
    }

    // Initialize
    window.EWBVisualEditor = new EWBVisualEditor();

})(window, document, window.jQuery);
