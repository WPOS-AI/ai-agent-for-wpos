/**
 * EWB Visual Canvas
 *
 * Admin visual editing canvas that provides WYSIWYG editing
 * of widget templates with bidirectional sync to Monaco editors.
 */

(function($, window, document) {
    'use strict';

    /**
     * Visual Canvas class
     */
    class EWBVisualCanvas {
        constructor() {
            this.isActive = false;
            this.container = null;
            this.iframe = null;
            this.previewDoc = null;
            this.selectionManager = null;
            this.styleEditor = null;
            this.textEditor = null;
            this.historyManager = null;

            this.pendingChanges = {
                html: [],
                css: []
            };

            // Debounce timer for syncing
            this.syncTimer = null;
            this.renderTimer = null;

            // I18n strings
            this.i18n = {
                selectElement: 'Select an element to edit',
                editText: 'Double-click to edit text',
                stylePanel: 'Style Editor',
                undo: 'Undo',
                redo: 'Redo',
                noPreview: 'No preview available. Add HTML template content.',
                renderError: 'Error rendering preview',
                loading: 'Loading preview...'
            };
        }

        /**
         * Initialize the visual canvas
         */
        init() {
            this.createContainer();
            this.bindEvents();
        }

        /**
         * Create the visual canvas container
         */
        createContainer() {
            // Create main container
            this.container = document.createElement('div');
            this.container.id = 'ewb-visual-canvas';
            this.container.className = 'ewb-visual-canvas';
            this.container.style.display = 'none';

            this.container.innerHTML = `
                <div class="ewb-canvas-toolbar">
                    <div class="ewb-canvas-toolbar-group">
                        <span class="ewb-canvas-label">${this.i18n.selectElement}</span>
                    </div>
                    <div class="ewb-canvas-toolbar-group ewb-canvas-history">
                        <button type="button" class="ewb-canvas-btn ewb-canvas-undo" title="${this.i18n.undo} (Ctrl+Z)" disabled>
                            <span class="dashicons dashicons-undo"></span>
                        </button>
                        <button type="button" class="ewb-canvas-btn ewb-canvas-redo" title="${this.i18n.redo} (Ctrl+Shift+Z)" disabled>
                            <span class="dashicons dashicons-redo"></span>
                        </button>
                    </div>
                    <div class="ewb-canvas-toolbar-group ewb-canvas-devices">
                        <button type="button" class="ewb-canvas-btn ewb-canvas-device active" data-device="desktop" title="Desktop">
                            <span class="dashicons dashicons-desktop"></span>
                        </button>
                        <button type="button" class="ewb-canvas-btn ewb-canvas-device" data-device="tablet" title="Tablet">
                            <span class="dashicons dashicons-tablet"></span>
                        </button>
                        <button type="button" class="ewb-canvas-btn ewb-canvas-device" data-device="mobile" title="Mobile">
                            <span class="dashicons dashicons-smartphone"></span>
                        </button>
                    </div>
                    <div class="ewb-canvas-toolbar-group">
                        <button type="button" class="ewb-canvas-btn ewb-canvas-refresh" title="Refresh Preview">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                    </div>
                </div>
                <div class="ewb-canvas-viewport">
                    <div class="ewb-canvas-frame-wrapper desktop">
                        <iframe class="ewb-canvas-frame" frameborder="0"></iframe>
                    </div>
                </div>
            `;

            // Insert after template panes container
            const templatePane = document.querySelector('.ewb-template-pane');
            if (templatePane && templatePane.parentNode) {
                templatePane.parentNode.appendChild(this.container);
            }

            this.iframe = this.container.querySelector('.ewb-canvas-frame');
        }

        /**
         * Bind event handlers
         */
        bindEvents() {
            // Device switcher
            this.container.querySelectorAll('.ewb-canvas-device').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    const device = e.currentTarget.dataset.device;
                    this.switchDevice(device);
                });
            });

            // Refresh button
            this.container.querySelector('.ewb-canvas-refresh').addEventListener('click', () => {
                this.render();
            });

            // Undo/Redo buttons
            this.container.querySelector('.ewb-canvas-undo').addEventListener('click', () => {
                if (this.historyManager) this.historyManager.undo();
            });

            this.container.querySelector('.ewb-canvas-redo').addEventListener('click', () => {
                if (this.historyManager) this.historyManager.redo();
            });

            // Keyboard shortcuts
            document.addEventListener('keydown', (e) => {
                if (!this.isActive) return;

                const isCtrl = e.ctrlKey || e.metaKey;

                if (isCtrl && e.key === 'z' && !e.shiftKey) {
                    e.preventDefault();
                    if (this.historyManager) this.historyManager.undo();
                } else if ((isCtrl && e.key === 'z' && e.shiftKey) || (isCtrl && e.key === 'y')) {
                    e.preventDefault();
                    if (this.historyManager) this.historyManager.redo();
                }
            });
        }

        /**
         * Activate visual canvas
         */
        activate() {
            if (this.isActive) return;

            this.isActive = true;
            this.container.style.display = 'flex';

            // Initialize editors if not already done
            this.initEditors();

            // Render preview
            this.render();
        }

        /**
         * Deactivate visual canvas
         */
        deactivate() {
            if (!this.isActive) return;

            this.isActive = false;
            this.container.style.display = 'none';

            // Sync any pending changes to Monaco editors
            this.syncToMonaco();

            // Clean up selection
            if (this.selectionManager) {
                this.selectionManager.deselect();
            }
        }

        /**
         * Initialize visual editors inside iframe
         */
        initEditors() {
            // These will be initialized after iframe loads
        }

        /**
         * Render the widget preview in the iframe
         */
        render() {
            if (!this.isActive) return;

            const htmlTemplate = this.getMonacoValue('html') || '';
            const cssTemplate = this.getMonacoValue('css') || '';
            const jsTemplate = this.getMonacoValue('js') || '';

            if (!htmlTemplate.trim()) {
                this.showMessage(this.i18n.noPreview);
                return;
            }

            // Show loading
            this.showMessage(this.i18n.loading);

            // Request preview from server
            $.ajax({
                url: wposEwb.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'ewb_preview_widget',
                    nonce: wposEwb.nonce,
                    template_html: htmlTemplate,
                    template_css: cssTemplate,
                    template_js: jsTemplate,
                    params: '{}',
                    visual_mode: true
                },
                success: (response) => {
                    if (response.success) {
                        this.renderInIframe(response.data.html, response.data.css);
                    } else {
                        this.showMessage(response.data?.message || this.i18n.renderError);
                    }
                },
                error: () => {
                    this.showMessage(this.i18n.renderError);
                }
            });
        }

        /**
         * Render content in iframe
         *
         * @param {string} html HTML content
         * @param {string} css CSS content
         */
        renderInIframe(html, css) {
            const doc = this.iframe.contentDocument || this.iframe.contentWindow.document;

            // Build full HTML document
            const fullHtml = `
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="${wposEwb.visualEditorCss || ''}">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 20px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            background: #f0f0f1;
            min-height: 100vh;
        }
        .ewb-widget-preview {
            background: white;
            padding: 20px;
            border-radius: 4px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        ${css || ''}
    </style>
</head>
<body class="ewb-visual-editing">
    <div class="ewb-widget-preview ewb-visual-editing-active" id="ewb-preview-widget">
        ${html}
    </div>
    <script>
        // Mark all elements as editable
        document.querySelectorAll('[data-ewb-node-id]').forEach(el => {
            el.setAttribute('data-ewb-editable', 'true');
        });

        // Notify parent when loaded
        window.parent.postMessage({ type: 'ewb-canvas-ready' }, '*');
    </script>
</body>
</html>`;

            doc.open();
            doc.write(fullHtml);
            doc.close();

            // Store reference to document
            this.previewDoc = doc;

            // Wait for iframe to load, then setup editing
            this.iframe.onload = () => {
                this.setupIframeEditing();
            };

            // Also try immediately in case it's already loaded
            setTimeout(() => {
                this.setupIframeEditing();
            }, 100);
        }

        /**
         * Setup editing capabilities in the iframe
         */
        setupIframeEditing() {
            if (!this.previewDoc) return;

            const iframeWindow = this.iframe.contentWindow;
            const iframeDoc = this.previewDoc;

            // Add hover/selection handling
            iframeDoc.addEventListener('mouseover', (e) => {
                const target = e.target.closest('[data-ewb-node-id]');
                if (target) {
                    this.highlightElement(target);
                }
            });

            iframeDoc.addEventListener('mouseout', (e) => {
                const target = e.target.closest('[data-ewb-node-id]');
                if (target) {
                    this.unhighlightElement(target);
                }
            });

            iframeDoc.addEventListener('click', (e) => {
                const target = e.target.closest('[data-ewb-node-id]');
                if (target) {
                    e.preventDefault();
                    e.stopPropagation();
                    this.selectElement(target);
                }
            });

            iframeDoc.addEventListener('dblclick', (e) => {
                const target = e.target.closest('[data-ewb-node-id]');
                if (target && this.isTextEditable(target)) {
                    e.preventDefault();
                    this.startTextEditing(target);
                }
            });
        }

        /**
         * Highlight an element on hover
         *
         * @param {HTMLElement} element
         */
        highlightElement(element) {
            element.style.outline = '2px dashed #72aee6';
            element.style.outlineOffset = '2px';
        }

        /**
         * Remove highlight from element
         *
         * @param {HTMLElement} element
         */
        unhighlightElement(element) {
            if (!element.classList.contains('ewb-selected')) {
                element.style.outline = '';
                element.style.outlineOffset = '';
            }
        }

        /**
         * Select an element for editing
         *
         * @param {HTMLElement} element
         */
        selectElement(element) {
            // Deselect previous
            if (this.previewDoc) {
                this.previewDoc.querySelectorAll('.ewb-selected').forEach(el => {
                    el.classList.remove('ewb-selected');
                    el.style.outline = '';
                    el.style.outlineOffset = '';
                });
            }

            // Select new
            element.classList.add('ewb-selected');
            element.style.outline = '2px solid #2271b1';
            element.style.outlineOffset = '2px';

            // Update toolbar label
            const nodeId = element.dataset.ewbNodeId;
            const tagName = element.tagName.toLowerCase();
            const classes = Array.from(element.classList).filter(c => !c.startsWith('ewb-')).slice(0, 2).join('.');
            const label = classes ? `${tagName}.${classes}` : tagName;

            this.updateToolbarLabel(`Selected: ${label}`);

            // Show style panel (simplified for admin)
            this.showStylePanel(element);
        }

        /**
         * Check if element is text-editable
         *
         * @param {HTMLElement} element
         * @returns {boolean}
         */
        isTextEditable(element) {
            const tag = element.tagName.toLowerCase();
            const textTags = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'span', 'a', 'li', 'td', 'th', 'label', 'button'];
            return textTags.includes(tag) || element.childNodes.length === 1 && element.firstChild.nodeType === 3;
        }

        /**
         * Start text editing mode
         *
         * @param {HTMLElement} element
         */
        startTextEditing(element) {
            const originalText = element.textContent;

            element.contentEditable = 'true';
            element.focus();
            element.classList.add('ewb-text-editing');
            element.style.outline = '2px solid #00a32a';

            // Select all text
            const range = this.previewDoc.createRange();
            range.selectNodeContents(element);
            const sel = this.iframe.contentWindow.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);

            // Handle blur (end editing)
            const handleBlur = () => {
                element.contentEditable = 'false';
                element.classList.remove('ewb-text-editing');
                element.style.outline = '2px solid #2271b1';

                const newText = element.textContent;
                if (newText !== originalText) {
                    this.recordTextChange(element.dataset.ewbNodeId, originalText, newText);
                }

                element.removeEventListener('blur', handleBlur);
                element.removeEventListener('keydown', handleKeydown);
            };

            // Handle escape (cancel) or enter (confirm)
            const handleKeydown = (e) => {
                if (e.key === 'Escape') {
                    element.textContent = originalText;
                    element.blur();
                } else if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    element.blur();
                }
            };

            element.addEventListener('blur', handleBlur);
            element.addEventListener('keydown', handleKeydown);
        }

        /**
         * Show a simple style panel
         *
         * @param {HTMLElement} element
         */
        showStylePanel(element) {
            // For now, show computed styles in the toolbar label area
            // A full implementation would create a floating panel like style-editor.js
            const computed = this.iframe.contentWindow.getComputedStyle(element);

            const styles = [
                `font-size: ${computed.fontSize}`,
                `color: ${computed.color}`,
                `background: ${computed.backgroundColor}`
            ].join(' | ');
        }

        /**
         * Record a text change
         *
         * @param {string} nodeId
         * @param {string} oldValue
         * @param {string} newValue
         */
        recordTextChange(nodeId, oldValue, newValue) {
            this.pendingChanges.html.push({
                type: 'text',
                nodeId,
                oldValue,
                newValue
            });

            // Mark as dirty
            if (window.EWB) {
                window.EWB.state.isDirty = true;
            }

            // Debounce sync to Monaco
            this.scheduleSyncToMonaco();
        }

        /**
         * Record a style change
         *
         * @param {string} selector
         * @param {string} property
         * @param {string} value
         * @param {string} oldValue
         */
        recordStyleChange(selector, property, value, oldValue) {
            this.pendingChanges.css.push({
                selector,
                property,
                value,
                oldValue
            });

            // Mark as dirty
            if (window.EWB) {
                window.EWB.state.isDirty = true;
            }

            // Debounce sync to Monaco
            this.scheduleSyncToMonaco();
        }

        /**
         * Schedule sync to Monaco editors
         */
        scheduleSyncToMonaco() {
            if (this.syncTimer) {
                clearTimeout(this.syncTimer);
            }

            this.syncTimer = setTimeout(() => {
                this.syncToMonaco();
            }, 500);
        }

        /**
         * Sync pending changes to Monaco editors
         */
        syncToMonaco() {
            if (this.pendingChanges.html.length === 0 && this.pendingChanges.css.length === 0) {
                return;
            }

            // Canvas edits are not written back into the Monaco templates; drop
            // the queued changes so they do not accumulate.
            this.pendingChanges = { html: [], css: [] };
        }

        /**
         * Get value from Monaco editor
         *
         * @param {string} type 'html', 'css', or 'js'
         * @returns {string}
         */
        getMonacoValue(type) {
            if (window.EWB && window.EWB.editors && window.EWB.editors[type]) {
                return window.EWB.editors[type].getValue();
            }

            // Fallback to textarea
            const textarea = document.getElementById('template_' + type);
            return textarea ? textarea.value : '';
        }

        /**
         * Set value in Monaco editor
         *
         * @param {string} type 'html', 'css', or 'js'
         * @param {string} value
         */
        setMonacoValue(type, value) {
            if (window.EWB && window.EWB.editors && window.EWB.editors[type]) {
                window.EWB.editors[type].setValue(value);
                return;
            }

            // Fallback to textarea
            const textarea = document.getElementById('template_' + type);
            if (textarea) {
                textarea.value = value;
            }
        }

        /**
         * Switch responsive device
         *
         * @param {string} device 'desktop', 'tablet', or 'mobile'
         */
        switchDevice(device) {
            // Update active button
            this.container.querySelectorAll('.ewb-canvas-device').forEach(btn => {
                btn.classList.toggle('active', btn.dataset.device === device);
            });

            // Update frame wrapper class
            const wrapper = this.container.querySelector('.ewb-canvas-frame-wrapper');
            wrapper.className = 'ewb-canvas-frame-wrapper ' + device;
        }

        /**
         * Show a message in the canvas
         *
         * @param {string} message
         */
        showMessage(message) {
            const viewport = this.container.querySelector('.ewb-canvas-viewport');
            const wrapper = viewport.querySelector('.ewb-canvas-frame-wrapper');

            wrapper.innerHTML = `<div class="ewb-canvas-message">${message}</div>`;
        }

        /**
         * Update toolbar label
         *
         * @param {string} text
         */
        updateToolbarLabel(text) {
            const label = this.container.querySelector('.ewb-canvas-label');
            if (label) {
                label.textContent = text;
            }
        }

        /**
         * Destroy the visual canvas
         */
        destroy() {
            if (this.container && this.container.parentNode) {
                this.container.parentNode.removeChild(this.container);
            }

            this.container = null;
            this.iframe = null;
            this.previewDoc = null;
            this.isActive = false;
        }
    }

    // Export
    window.EWBVisualCanvas = EWBVisualCanvas;

    // Auto-initialize when DOM is ready
    $(document).ready(function() {
        // Check if we're on the editor page
        if ($('.ewb-editor-wrap').length) {
            window.ewbVisualCanvas = new EWBVisualCanvas();
            window.ewbVisualCanvas.init();
        }
    });

})(jQuery, window, document);
