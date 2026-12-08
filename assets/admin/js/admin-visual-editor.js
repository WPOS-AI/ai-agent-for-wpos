/**
 * EWB Admin Visual Editor
 *
 * Visual editor for the EWB widget editor admin page.
 * Renders widget preview in an iframe and allows visual editing.
 */

(function(window, document, $) {
    'use strict';

    class EWBAdminVisualEditor {
        constructor() {
            this.isActive = false;
            this.previewFrame = null;
            this.previewWindow = null;
            this.currentMode = 'code'; // 'code' or 'visual'
            this.pendingChanges = { html: [], css: [] };
            this.debounceTimer = null;
            this.widgetId = 0;
            this.widgetName = '';

            this.init();
        }

        init() {
            // Get widget info from form
            const widgetIdInput = document.querySelector('input[name="widget_id"]');
            const widgetNameInput = document.querySelector('#widget_name');

            this.widgetId = widgetIdInput ? parseInt(widgetIdInput.value) : 0;
            this.widgetName = widgetNameInput ? widgetNameInput.value : '';

            // Setup mode toggle
            this.setupModeToggle();

            // Setup preview panel
            this.setupPreviewPanel();

            // Listen for code changes
            this.setupCodeSync();

            // Listen for messages from preview iframe
            window.addEventListener('message', (e) => this.handlePreviewMessage(e));
        }

        /**
         * Setup the Visual/Code mode toggle
         */
        setupModeToggle() {
            const toggleBtns = document.querySelectorAll('.ewb-template-mode-toggle button');

            toggleBtns.forEach(btn => {
                btn.addEventListener('click', () => {
                    const mode = btn.dataset.mode;
                    this.setMode(mode);

                    // Update active state
                    toggleBtns.forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                });
            });
        }

        /**
         * Set editor mode
         */
        setMode(mode) {
            this.currentMode = mode;

            const templateEditor = document.querySelector('.ewb-template-editor');
            const previewPanel = document.querySelector('.ewb-panel-right');

            if (mode === 'visual') {
                // Activate visual mode
                templateEditor.classList.add('ewb-visual-mode-active');
                previewPanel.classList.add('ewb-visual-mode-active');

                // Load preview in iframe
                this.activateVisualEditor();
            } else {
                // Deactivate visual mode
                templateEditor.classList.remove('ewb-visual-mode-active');
                previewPanel.classList.remove('ewb-visual-mode-active');

                this.deactivateVisualEditor();
            }
        }

        /**
         * Setup the preview panel with iframe
         */
        setupPreviewPanel() {
            const previewContent = document.querySelector('.ewb-preview-content');
            if (!previewContent) return;

            // Create iframe container
            const iframeContainer = document.createElement('div');
            iframeContainer.className = 'ewb-visual-preview-container';
            iframeContainer.style.display = 'none';
            iframeContainer.innerHTML = `
                <div class="ewb-visual-toolbar-admin">
                    <div class="ewb-toolbar-info">
                        <span class="ewb-toolbar-status">Click elements to edit</span>
                    </div>
                    <div class="ewb-toolbar-actions">
                        <button type="button" class="ewb-btn ewb-btn-sm ewb-toolbar-undo" disabled>
                            <span class="dashicons dashicons-undo"></span>
                        </button>
                        <button type="button" class="ewb-btn ewb-btn-sm ewb-toolbar-redo" disabled>
                            <span class="dashicons dashicons-redo"></span>
                        </button>
                        <button type="button" class="ewb-btn ewb-btn-sm ewb-btn-primary ewb-toolbar-apply">
                            Apply to Code
                        </button>
                    </div>
                </div>
                <iframe id="ewb-visual-preview-iframe" class="ewb-visual-preview-iframe"></iframe>
            `;

            previewContent.appendChild(iframeContainer);

            // Setup toolbar actions
            const applyBtn = iframeContainer.querySelector('.ewb-toolbar-apply');
            applyBtn.addEventListener('click', () => this.applyChangesToCode());

            const undoBtn = iframeContainer.querySelector('.ewb-toolbar-undo');
            undoBtn.addEventListener('click', () => this.undo());

            const redoBtn = iframeContainer.querySelector('.ewb-toolbar-redo');
            redoBtn.addEventListener('click', () => this.redo());
        }

        /**
         * Activate visual editor
         */
        activateVisualEditor() {
            this.isActive = true;

            const previewContent = document.querySelector('.ewb-preview-content');
            const iframeContainer = document.querySelector('.ewb-visual-preview-container');
            const previewLoading = document.querySelector('.ewb-preview-loading');

            if (previewLoading) previewLoading.style.display = 'none';
            if (iframeContainer) iframeContainer.style.display = 'flex';

            // Load preview
            this.loadPreview();
        }

        /**
         * Deactivate visual editor
         */
        deactivateVisualEditor() {
            this.isActive = false;

            const iframeContainer = document.querySelector('.ewb-visual-preview-container');
            const previewLoading = document.querySelector('.ewb-preview-loading');

            if (iframeContainer) iframeContainer.style.display = 'none';
            if (previewLoading) previewLoading.style.display = 'block';

            // Send deactivate to iframe
            if (this.previewWindow) {
                this.previewWindow.postMessage({ type: 'ewb:visual:deactivate' }, '*');
            }
        }

        /**
         * Load preview in iframe
         */
        loadPreview() {
            const iframe = document.getElementById('ewb-visual-preview-iframe');
            if (!iframe) return;

            // Get current template values
            const html = this.getEditorContent('html');
            const css = this.getEditorContent('css');
            const js = this.getEditorContent('js');
            const controls = document.getElementById('widget_controls')?.value || '[]';

            // Build preview URL
            const previewUrl = new URL(ewbAdmin.ajaxUrl);
            previewUrl.searchParams.set('action', 'ewb_admin_visual_preview');
            previewUrl.searchParams.set('nonce', ewbAdmin.nonce);
            previewUrl.searchParams.set('widget_id', this.widgetId);

            // Create form to POST data to iframe
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = previewUrl.toString();
            form.target = 'ewb-visual-preview-iframe';
            form.style.display = 'none';

            const fields = {
                action: 'ewb_admin_visual_preview',
                nonce: ewbAdmin.nonce,
                widget_id: this.widgetId,
                widget_name: this.widgetName || 'preview_widget',
                html: html,
                css: css,
                js: js,
                controls: controls,
                visual_mode: '1'
            };

            for (const [key, value] of Object.entries(fields)) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = key;
                input.value = value;
                form.appendChild(input);
            }

            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);

            // Store reference to iframe window
            iframe.onload = () => {
                this.previewWindow = iframe.contentWindow;

                // Wait a moment for scripts to initialize, then activate visual editing
                setTimeout(() => {
                    this.previewWindow.postMessage({
                        type: 'ewb:visual:activate',
                        widgetName: 'ewb_preview_widget'
                    }, '*');
                }, 500);
            };
        }

        /**
         * Get content from code editor
         */
        getEditorContent(type) {
            const textarea = document.getElementById(`template_${type}`);
            if (!textarea) return '';

            // Check if Monaco Editor is attached (via window.ewbMonacoEditors)
            if (window.ewbMonacoEditors && window.ewbMonacoEditors[type]) {
                return window.ewbMonacoEditors[type].getValue();
            }

            // Fallback to textarea value
            return textarea.value;
        }

        /**
         * Set content in code editor
         */
        setEditorContent(type, content) {
            const textarea = document.getElementById(`template_${type}`);
            if (!textarea) return;

            // Check if Monaco Editor is attached (via window.ewbMonacoEditors)
            if (window.ewbMonacoEditors && window.ewbMonacoEditors[type]) {
                window.ewbMonacoEditors[type].setValue(content);
            } else {
                textarea.value = content;
            }
        }

        /**
         * Setup code sync - update preview on code changes
         */
        setupCodeSync() {
            // Debounced preview update
            const updatePreview = () => {
                if (!this.isActive) return;

                clearTimeout(this.debounceTimer);
                this.debounceTimer = setTimeout(() => {
                    this.syncCodeToPreview();
                }, 500);
            };

            // Listen to textareas
            ['html', 'css', 'js'].forEach(type => {
                const textarea = document.getElementById(`template_${type}`);
                if (textarea) {
                    textarea.addEventListener('input', updatePreview);
                }
            });

            // Listen for Monaco Editor changes (if available)
            // Monaco editors are initialized asynchronously, so we need to wait for them
            const waitForMonaco = setInterval(() => {
                if (window.ewbMonacoEditors) {
                    clearInterval(waitForMonaco);
                    ['html', 'css', 'js'].forEach(type => {
                        const editor = window.ewbMonacoEditors[type];
                        if (editor) {
                            editor.onDidChangeModelContent(() => {
                                updatePreview();
                            });
                        }
                    });
                }
            }, 500);

            // Stop waiting after 10 seconds
            setTimeout(() => clearInterval(waitForMonaco), 10000);
        }

        /**
         * Sync code changes to preview
         */
        syncCodeToPreview() {
            if (!this.previewWindow) return;

            const css = this.getEditorContent('css');

            // For CSS, we can do live updates
            this.previewWindow.postMessage({
                type: 'ewb:code:update',
                codeType: 'css',
                code: css,
                widgetName: 'ewb_preview_widget'
            }, '*');

            // For HTML/JS changes, we need to reload the preview
            // This is handled by the refresh button or on save
        }

        /**
         * Handle messages from preview iframe
         */
        handlePreviewMessage(event) {
            const data = event.data;
            if (!data || typeof data !== 'object') return;
            if (!data.type || !data.type.startsWith('ewb:')) return;

            switch (data.type) {
                case 'ewb:visual:ready':
                    break;

                case 'ewb:visual:activated':
                    this.updateToolbarStatus('Visual editing active');
                    break;

                case 'ewb:visual:deactivated':
                    this.updateToolbarStatus('Visual editing inactive');
                    break;

                case 'ewb:visual:element:selected':
                    this.onElementSelected(data.element);
                    break;

                case 'ewb:visual:text:changed':
                    this.recordTextChange(data);
                    break;

                case 'ewb:visual:style:changed':
                    this.recordStyleChange(data);
                    break;

                case 'ewb:visual:refresh':
                    this.loadPreview();
                    break;
            }
        }

        /**
         * Handle element selection in preview
         */
        onElementSelected(element) {
            const status = `Selected: <${element.tag}>${element.isEditable ? ' (editable)' : ''}`;
            this.updateToolbarStatus(status);

            // Highlight source in code editor
            if (element.sourcePosition) {
                this.highlightSourcePosition(element.sourcePosition);
            }
        }

        /**
         * Highlight source position in code editor
         */
        highlightSourcePosition(position) {
            // Try Monaco Editor first
            if (window.ewbMonacoEditors && window.ewbMonacoEditors.html) {
                const editor = window.ewbMonacoEditors.html;
                const line = position.line; // Monaco is 1-indexed

                // Clear previous decorations
                if (this._highlightDecorations) {
                    editor.deltaDecorations(this._highlightDecorations, []);
                }

                // Add highlight decoration
                this._highlightDecorations = editor.deltaDecorations([], [
                    {
                        range: new monaco.Range(line, 1, line, 1),
                        options: {
                            isWholeLine: true,
                            className: 'ewb-source-highlight',
                            linesDecorationsClassName: 'ewb-source-highlight-gutter'
                        }
                    }
                ]);

                // Scroll to line
                editor.revealLineInCenter(line);

                // Remove highlight after 2 seconds
                setTimeout(() => {
                    if (this._highlightDecorations) {
                        editor.deltaDecorations(this._highlightDecorations, []);
                        this._highlightDecorations = null;
                    }
                }, 2000);
            }
        }

        /**
         * Record text change from visual editor
         */
        recordTextChange(data) {
            this.pendingChanges.html.push({
                type: 'text',
                nodeId: data.nodeId,
                oldValue: data.oldValue,
                newValue: data.newValue
            });

            this.updateApplyButton();
        }

        /**
         * Record style change from visual editor
         */
        recordStyleChange(data) {
            this.pendingChanges.css.push({
                selector: data.selector,
                property: data.property,
                value: data.value
            });

            this.updateApplyButton();
        }

        /**
         * Update apply button state
         */
        updateApplyButton() {
            const applyBtn = document.querySelector('.ewb-toolbar-apply');
            if (!applyBtn) return;

            const hasChanges = this.pendingChanges.html.length > 0 || this.pendingChanges.css.length > 0;
            applyBtn.disabled = !hasChanges;

            if (hasChanges) {
                applyBtn.classList.add('ewb-has-changes');
            } else {
                applyBtn.classList.remove('ewb-has-changes');
            }
        }

        /**
         * Apply visual changes back to code editors
         */
        applyChangesToCode() {
            // Apply HTML changes
            if (this.pendingChanges.html.length > 0) {
                let html = this.getEditorContent('html');

                this.pendingChanges.html.forEach(change => {
                    if (change.type === 'text') {
                        // Apply text change
                        html = this.applyTextChange(html, change);
                    }
                });

                this.setEditorContent('html', html);
            }

            // Apply CSS changes
            if (this.pendingChanges.css.length > 0) {
                let css = this.getEditorContent('css');

                this.pendingChanges.css.forEach(change => {
                    css = this.applyCssChange(css, change);
                });

                this.setEditorContent('css', css);
            }

            // Clear pending changes
            this.pendingChanges = { html: [], css: [] };
            this.updateApplyButton();

            // Show success message
            this.showNotice('Changes applied to code', 'success');
        }

        /**
         * Apply text change to HTML template
         */
        applyTextChange(html, change) {
            // This is a simplified version - in production, we'd use proper AST parsing
            // For now, we'll use the mapping data to find and replace

            // Try to find the old value and replace with new
            if (change.oldValue && change.newValue) {
                // Escape regex special characters
                const escapedOld = change.oldValue.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                const regex = new RegExp(escapedOld, 'g');
                html = html.replace(regex, change.newValue);
            }

            return html;
        }

        /**
         * Apply CSS change to stylesheet
         */
        applyCssChange(css, change) {
            const { selector, property, value } = change;

            // Check if selector already exists
            const selectorRegex = new RegExp(
                selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\{([^}]*)\\}',
                'g'
            );

            const match = selectorRegex.exec(css);

            if (match) {
                // Selector exists, update or add property
                let rules = match[1];
                const propRegex = new RegExp(property + '\\s*:\\s*[^;]+;?', 'i');

                if (propRegex.test(rules)) {
                    // Property exists, update it
                    rules = rules.replace(propRegex, `${property}: ${value};`);
                } else {
                    // Add property
                    rules = rules.trim();
                    if (!rules.endsWith(';') && rules.length > 0) {
                        rules += ';';
                    }
                    rules += `\n    ${property}: ${value};`;
                }

                css = css.replace(match[0], `${selector} {${rules}\n}`);
            } else {
                // Selector doesn't exist, add new rule
                css += `\n\n${selector} {\n    ${property}: ${value};\n}`;
            }

            return css;
        }

        /**
         * Undo last change
         */
        undo() {
            if (this.previewWindow) {
                this.previewWindow.postMessage({ type: 'ewb:undo' }, '*');
            }
        }

        /**
         * Redo last undone change
         */
        redo() {
            if (this.previewWindow) {
                this.previewWindow.postMessage({ type: 'ewb:redo' }, '*');
            }
        }

        /**
         * Update toolbar status
         */
        updateToolbarStatus(message) {
            const status = document.querySelector('.ewb-toolbar-status');
            if (status) {
                status.textContent = message;
            }
        }

        /**
         * Show notice
         */
        showNotice(message, type = 'info') {
            const notice = document.createElement('div');
            notice.className = `ewb-notice ewb-notice-${type}`;
            notice.textContent = message;

            const container = document.querySelector('.ewb-editor-wrap');
            if (container) {
                container.insertBefore(notice, container.firstChild);

                setTimeout(() => {
                    notice.classList.add('ewb-notice-fadeout');
                    setTimeout(() => notice.remove(), 300);
                }, 3000);
            }
        }
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            window.EWBAdminVisualEditor = new EWBAdminVisualEditor();
        });
    } else {
        window.EWBAdminVisualEditor = new EWBAdminVisualEditor();
    }

})(window, document, window.jQuery);
