/**
 * EWB Style Editor
 *
 * Visual style panel for editing CSS properties with responsive breakpoint support.
 */

(function(window, document) {
    'use strict';

    /**
     * Style Editor class
     */
    class EWBStyleEditor {
        constructor(visualEditor) {
            this.visualEditor = visualEditor;
            this.activeElement = null;
            this.panel = null;
            this.originalStyles = {};
            this.currentBreakpoint = 'desktop';

            // Responsive breakpoints matching Elementor
            this.breakpoints = {
                desktop: { label: 'Desktop', icon: 'dashicons-desktop', mediaQuery: null },
                tablet: { label: 'Tablet', icon: 'dashicons-tablet', mediaQuery: '@media (max-width: 1024px)' },
                mobile: { label: 'Mobile', icon: 'dashicons-smartphone', mediaQuery: '@media (max-width: 767px)' }
            };

            // Common CSS properties organized by category
            this.properties = {
                typography: [
                    { name: 'font-size', label: 'Font Size', type: 'size', unit: 'px' },
                    { name: 'font-weight', label: 'Font Weight', type: 'select', options: ['normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900'] },
                    { name: 'line-height', label: 'Line Height', type: 'size', unit: '' },
                    { name: 'letter-spacing', label: 'Letter Spacing', type: 'size', unit: 'px' },
                    { name: 'text-align', label: 'Text Align', type: 'select', options: ['left', 'center', 'right', 'justify'] },
                    { name: 'text-transform', label: 'Transform', type: 'select', options: ['none', 'uppercase', 'lowercase', 'capitalize'] },
                ],
                colors: [
                    { name: 'color', label: 'Text Color', type: 'color' },
                    { name: 'background-color', label: 'Background', type: 'color' },
                ],
                spacing: [
                    { name: 'padding', label: 'Padding', type: 'size', unit: 'px' },
                    { name: 'margin', label: 'Margin', type: 'size', unit: 'px' },
                    { name: 'gap', label: 'Gap', type: 'size', unit: 'px' },
                ],
                dimensions: [
                    { name: 'width', label: 'Width', type: 'size', unit: 'px' },
                    { name: 'max-width', label: 'Max Width', type: 'size', unit: 'px' },
                    { name: 'height', label: 'Height', type: 'size', unit: 'px' },
                ],
                border: [
                    { name: 'border-width', label: 'Border Width', type: 'size', unit: 'px' },
                    { name: 'border-style', label: 'Border Style', type: 'select', options: ['none', 'solid', 'dashed', 'dotted', 'double'] },
                    { name: 'border-color', label: 'Border Color', type: 'color' },
                    { name: 'border-radius', label: 'Border Radius', type: 'size', unit: 'px' },
                ],
                layout: [
                    { name: 'display', label: 'Display', type: 'select', options: ['block', 'flex', 'inline', 'inline-block', 'grid', 'none'] },
                    { name: 'flex-direction', label: 'Flex Direction', type: 'select', options: ['row', 'column', 'row-reverse', 'column-reverse'] },
                    { name: 'justify-content', label: 'Justify', type: 'select', options: ['flex-start', 'center', 'flex-end', 'space-between', 'space-around', 'space-evenly'] },
                    { name: 'align-items', label: 'Align Items', type: 'select', options: ['flex-start', 'center', 'flex-end', 'stretch', 'baseline'] },
                ],
            };

            // Store changes per breakpoint
            this.breakpointChanges = {
                desktop: {},
                tablet: {},
                mobile: {}
            };
        }

        /**
         * Show style panel for an element
         *
         * @param {HTMLElement} element
         */
        show(element) {
            this.activeElement = element;
            this.originalStyles = this.getComputedStyles(element);
            this.breakpointChanges = { desktop: {}, tablet: {}, mobile: {} };

            // Create or update panel
            this.createPanel();
            this.updatePanelValues();

            // Position panel
            this.positionPanel();

            this.panel.classList.add('ewb-style-panel-visible');
        }

        /**
         * Hide style panel
         */
        hide() {
            if (this.panel) {
                this.panel.classList.remove('ewb-style-panel-visible');
            }
            this.activeElement = null;
        }

        /**
         * Create the style panel
         */
        createPanel() {
            // Remove existing panel
            if (this.panel) {
                this.panel.remove();
            }

            this.panel = document.createElement('div');
            this.panel.className = 'ewb-style-panel';
            this.panel.innerHTML = `
                <div class="ewb-style-panel-header">
                    <span class="ewb-style-panel-title">Style Editor</span>
                    <button type="button" class="ewb-style-panel-close">&times;</button>
                </div>
                <div class="ewb-style-panel-breakpoints">
                    ${this.renderBreakpointTabs()}
                </div>
                <div class="ewb-style-panel-body">
                    ${this.renderPropertyGroups()}
                </div>
            `;

            // Add event listeners
            this.panel.querySelector('.ewb-style-panel-close').addEventListener('click', () => this.hide());

            // Breakpoint tab listeners
            this.panel.querySelectorAll('.ewb-breakpoint-tab').forEach(tab => {
                tab.addEventListener('click', (e) => {
                    this.switchBreakpoint(e.currentTarget.dataset.breakpoint);
                });
            });

            // Property change listeners
            this.panel.querySelectorAll('.ewb-style-input').forEach(input => {
                input.addEventListener('input', (e) => this.handlePropertyChange(e));
                input.addEventListener('change', (e) => this.handlePropertyChange(e));
            });

            // Add breakpoint styles
            this.addBreakpointStyles();

            document.body.appendChild(this.panel);
        }

        /**
         * Render breakpoint tabs
         *
         * @returns {string}
         */
        renderBreakpointTabs() {
            return Object.entries(this.breakpoints).map(([key, bp]) => `
                <button type="button"
                        class="ewb-breakpoint-tab ${key === this.currentBreakpoint ? 'ewb-breakpoint-active' : ''}"
                        data-breakpoint="${key}"
                        title="${bp.label}">
                    <span class="dashicons ${bp.icon}"></span>
                </button>
            `).join('');
        }

        /**
         * Switch to a different breakpoint
         *
         * @param {string} breakpoint
         */
        switchBreakpoint(breakpoint) {
            if (breakpoint === this.currentBreakpoint) return;

            // Update active tab
            this.panel.querySelectorAll('.ewb-breakpoint-tab').forEach(tab => {
                tab.classList.toggle('ewb-breakpoint-active', tab.dataset.breakpoint === breakpoint);
            });

            this.currentBreakpoint = breakpoint;

            // Update panel values for this breakpoint
            this.updatePanelValues();

            // Update panel header to show current breakpoint
            const title = this.panel.querySelector('.ewb-style-panel-title');
            const bp = this.breakpoints[breakpoint];
            title.textContent = `Style Editor (${bp.label})`;
        }

        /**
         * Add breakpoint-specific styles
         */
        addBreakpointStyles() {
            if (document.getElementById('ewb-breakpoint-styles')) return;

            const style = document.createElement('style');
            style.id = 'ewb-breakpoint-styles';
            style.textContent = `
                .ewb-style-panel-breakpoints {
                    display: flex;
                    gap: 4px;
                    padding: 8px 12px;
                    border-bottom: 1px solid var(--ewb-border, #c3c4c7);
                    background: var(--ewb-bg-alt, #f0f0f1);
                }

                .ewb-breakpoint-tab {
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 36px;
                    height: 32px;
                    border: 1px solid var(--ewb-border, #c3c4c7);
                    border-radius: 4px;
                    background: var(--ewb-bg, #fff);
                    cursor: pointer;
                    transition: all 0.15s ease;
                    color: var(--ewb-text-muted, #646970);
                }

                .ewb-breakpoint-tab:hover {
                    border-color: var(--ewb-primary, #2271b1);
                    color: var(--ewb-primary, #2271b1);
                }

                .ewb-breakpoint-tab.ewb-breakpoint-active {
                    background: var(--ewb-primary, #2271b1);
                    border-color: var(--ewb-primary, #2271b1);
                    color: #fff;
                }

                .ewb-breakpoint-tab .dashicons {
                    font-size: 18px;
                    width: 18px;
                    height: 18px;
                }

                .ewb-breakpoint-indicator {
                    position: absolute;
                    top: 2px;
                    right: 2px;
                    width: 6px;
                    height: 6px;
                    background: var(--ewb-warning, #dba617);
                    border-radius: 50%;
                }

                .ewb-style-property.ewb-has-breakpoint-value::after {
                    content: '';
                    position: absolute;
                    top: 50%;
                    right: 4px;
                    transform: translateY(-50%);
                    width: 6px;
                    height: 6px;
                    background: var(--ewb-primary, #2271b1);
                    border-radius: 50%;
                }

                .ewb-style-property {
                    position: relative;
                }
            `;
            document.head.appendChild(style);
        }

        /**
         * Render property groups HTML
         *
         * @returns {string}
         */
        renderPropertyGroups() {
            let html = '';

            for (const [groupName, properties] of Object.entries(this.properties)) {
                html += `
                    <details class="ewb-style-group" open>
                        <summary class="ewb-style-group-title">${this.formatLabel(groupName)}</summary>
                        <div class="ewb-style-group-content">
                            ${properties.map(prop => this.renderPropertyInput(prop)).join('')}
                        </div>
                    </details>
                `;
            }

            return html;
        }

        /**
         * Render a single property input
         *
         * @param {Object} prop Property config
         * @returns {string}
         */
        renderPropertyInput(prop) {
            let inputHtml = '';

            switch (prop.type) {
                case 'color':
                    inputHtml = `
                        <input type="color"
                               class="ewb-style-input ewb-color-input"
                               data-property="${prop.name}">
                        <input type="text"
                               class="ewb-style-input ewb-color-text"
                               data-property="${prop.name}"
                               placeholder="#000000">
                    `;
                    break;

                case 'size':
                    inputHtml = `
                        <input type="number"
                               class="ewb-style-input ewb-size-input"
                               data-property="${prop.name}"
                               data-unit="${prop.unit}">
                        <span class="ewb-unit">${prop.unit}</span>
                    `;
                    break;

                case 'select':
                    inputHtml = `
                        <select class="ewb-style-input ewb-select-input" data-property="${prop.name}">
                            <option value="">—</option>
                            ${prop.options.map(opt => `<option value="${opt}">${opt}</option>`).join('')}
                        </select>
                    `;
                    break;

                default:
                    inputHtml = `
                        <input type="text"
                               class="ewb-style-input ewb-text-input"
                               data-property="${prop.name}">
                    `;
            }

            return `
                <div class="ewb-style-property" data-property="${prop.name}">
                    <label class="ewb-style-label">${prop.label}</label>
                    <div class="ewb-style-input-wrapper">
                        ${inputHtml}
                    </div>
                </div>
            `;
        }

        /**
         * Update panel with current element values
         */
        updatePanelValues() {
            if (!this.panel || !this.activeElement) {
                return;
            }

            const computed = window.getComputedStyle(this.activeElement);
            const breakpointValues = this.breakpointChanges[this.currentBreakpoint];

            this.panel.querySelectorAll('.ewb-style-input').forEach(input => {
                const property = input.dataset.property;

                // Check if we have a saved value for this breakpoint
                let value;
                if (breakpointValues[property] !== undefined) {
                    value = breakpointValues[property];
                } else {
                    value = computed.getPropertyValue(property).trim();
                }

                if (input.type === 'color') {
                    // Convert RGB to hex for color inputs
                    value = this.rgbToHex(value);
                } else if (input.type === 'number') {
                    // Extract numeric value
                    value = parseFloat(value) || '';
                }

                input.value = value;

                // Mark properties that have breakpoint-specific values
                const propDiv = input.closest('.ewb-style-property');
                if (propDiv) {
                    const hasBreakpointValue = breakpointValues[property] !== undefined;
                    propDiv.classList.toggle('ewb-has-breakpoint-value', hasBreakpointValue);
                }
            });
        }

        /**
         * Handle property value change
         *
         * @param {Event} e
         */
        handlePropertyChange(e) {
            const input = e.target;
            const property = input.dataset.property;
            let value = input.value;

            // Add unit if needed
            if (input.type === 'number' && input.dataset.unit && value) {
                value = value + input.dataset.unit;
            }

            // Get the old value for undo support
            const oldValue = this.originalStyles[property] || '';

            // Store change for current breakpoint
            this.breakpointChanges[this.currentBreakpoint][property] = value;

            // Mark property as having breakpoint value
            const propDiv = input.closest('.ewb-style-property');
            if (propDiv) {
                propDiv.classList.add('ewb-has-breakpoint-value');
            }

            // Apply live preview
            this.previewStyle(property, value);

            // Record change with old value for undo support
            const selector = this.generateSelector(this.activeElement);
            const mediaQuery = this.breakpoints[this.currentBreakpoint].mediaQuery;

            // Pass the old value for history tracking
            // The selector includes media query info if not desktop
            const fullSelector = mediaQuery ? `${mediaQuery} { ${selector}` : selector;
            this.visualEditor.recordStyleChange(fullSelector, property, value, oldValue);

            // Sync color inputs
            if (input.classList.contains('ewb-color-input')) {
                const textInput = input.parentElement.querySelector('.ewb-color-text');
                if (textInput) textInput.value = value;
            } else if (input.classList.contains('ewb-color-text')) {
                const colorInput = input.parentElement.querySelector('.ewb-color-input');
                if (colorInput && this.isValidColor(value)) {
                    colorInput.value = value;
                }
            }
        }

        /**
         * Apply style preview to element
         *
         * @param {string} property CSS property
         * @param {string} value CSS value
         */
        previewStyle(property, value) {
            if (this.activeElement) {
                this.activeElement.style.setProperty(property, value);
            }
        }

        /**
         * Generate CSS selector for element
         *
         * @param {HTMLElement} element
         * @returns {string}
         */
        generateSelector(element) {
            // Build selector from classes
            const classes = Array.from(element.classList)
                .filter(c => !c.startsWith('ewb-'))
                .slice(0, 2);

            if (classes.length) {
                return `#{{ uc_id }} .${classes.join('.')}`;
            }

            // Fall back to tag name with container prefix
            return `#{{ uc_id }} ${element.tagName.toLowerCase()}`;
        }

        /**
         * Position panel near the selected element
         */
        positionPanel() {
            if (!this.panel || !this.activeElement) {
                return;
            }

            const elementRect = this.activeElement.getBoundingClientRect();
            const panelRect = this.panel.getBoundingClientRect();
            const viewportWidth = window.innerWidth;
            const viewportHeight = window.innerHeight;

            // Try to position to the right of the element
            let left = elementRect.right + 10;
            let top = elementRect.top;

            // If not enough space on right, try left
            if (left + panelRect.width > viewportWidth - 20) {
                left = elementRect.left - panelRect.width - 10;
            }

            // If still doesn't fit, position below
            if (left < 20) {
                left = 20;
                top = elementRect.bottom + 10;
            }

            // Ensure panel stays in viewport vertically
            if (top + panelRect.height > viewportHeight - 20) {
                top = viewportHeight - panelRect.height - 20;
            }

            if (top < 20) {
                top = 20;
            }

            this.panel.style.left = left + 'px';
            this.panel.style.top = top + 'px';
        }

        /**
         * Get computed styles for common properties
         *
         * @param {HTMLElement} element
         * @returns {Object}
         */
        getComputedStyles(element) {
            const computed = window.getComputedStyle(element);
            const styles = {};

            for (const group of Object.values(this.properties)) {
                for (const prop of group) {
                    styles[prop.name] = computed.getPropertyValue(prop.name);
                }
            }

            return styles;
        }

        /**
         * Convert RGB color to hex
         *
         * @param {string} rgb RGB string
         * @returns {string} Hex color
         */
        rgbToHex(rgb) {
            if (!rgb || rgb === 'transparent') return '#000000';

            if (rgb.startsWith('#')) return rgb;

            const match = rgb.match(/^rgba?\((\d+),\s*(\d+),\s*(\d+)/);
            if (!match) return '#000000';

            const hex = (n) => parseInt(n).toString(16).padStart(2, '0');
            return `#${hex(match[1])}${hex(match[2])}${hex(match[3])}`;
        }

        /**
         * Check if value is a valid color
         *
         * @param {string} value
         * @returns {boolean}
         */
        isValidColor(value) {
            const s = new Option().style;
            s.color = value;
            return s.color !== '';
        }

        /**
         * Format label (capitalize, space words)
         *
         * @param {string} str
         * @returns {string}
         */
        formatLabel(str) {
            return str.charAt(0).toUpperCase() + str.slice(1).replace(/([A-Z])/g, ' $1');
        }

        /**
         * Get all changes organized by breakpoint
         *
         * @returns {Object}
         */
        getAllChanges() {
            return this.breakpointChanges;
        }

        /**
         * Clear all breakpoint changes
         */
        clearChanges() {
            this.breakpointChanges = { desktop: {}, tablet: {}, mobile: {} };
        }
    }

    // Export
    window.EWBStyleEditor = EWBStyleEditor;

})(window, document);
