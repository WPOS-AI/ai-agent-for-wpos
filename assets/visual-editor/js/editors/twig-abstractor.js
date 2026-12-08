/**
 * EWB Twig Abstractor
 *
 * Visualizes Twig loops and conditionals as interactive UI elements.
 * - Loops appear as "Repeat Block" with iteration controls
 * - Conditionals show visibility toggles
 * - Variables display with indicators and edit capabilities
 */

(function(window, document) {
    'use strict';

    /**
     * Twig Abstractor class
     */
    class EWBTwigAbstractor {
        constructor(visualEditor) {
            this.visualEditor = visualEditor;
            this.activeLoopPanel = null;
            this.activeConditionPanel = null;

            this.config = window.ewbVisualEditor || {};
            this.i18n = this.config.i18n || {};
        }

        /**
         * Initialize the abstractor on a container
         *
         * @param {HTMLElement} container Widget container
         */
        init(container) {
            this.container = container;

            // Find and annotate loop elements
            this.annotateLoops();

            // Find and annotate conditional elements
            this.annotateConditionals();

            // Find and annotate variable elements
            this.annotateVariables();

            // Add event listeners
            this.bindEvents();
        }

        /**
         * Annotate loop elements with visual indicators
         */
        annotateLoops() {
            const loopElements = this.container.querySelectorAll('[data-ewb-loop]');

            loopElements.forEach(element => {
                const loopVar = element.dataset.ewbLoop;
                const itemVar = element.dataset.ewbLoopItem || 'item';

                // Add loop indicator badge
                this.addLoopIndicator(element, loopVar, itemVar);

                // Group related loop items
                this.groupLoopItems(element, loopVar);
            });
        }

        /**
         * Add loop indicator to an element
         *
         * @param {HTMLElement} element Loop element
         * @param {string} loopVar Loop variable name
         * @param {string} itemVar Item variable name
         */
        addLoopIndicator(element, loopVar, itemVar) {
            // Only add to first iteration
            const allItems = this.container.querySelectorAll(`[data-ewb-loop="${loopVar}"]`);
            const isFirst = allItems[0] === element;

            if (!isFirst) {
                return;
            }

            const indicator = document.createElement('div');
            indicator.className = 'ewb-loop-indicator';
            indicator.innerHTML = `
                <span class="ewb-loop-icon">⟳</span>
                <span class="ewb-loop-label">${this.i18n.repeatBlock || 'Repeat Block'}</span>
                <span class="ewb-loop-count">${allItems.length} ${this.i18n.items || 'items'}</span>
                <button type="button" class="ewb-loop-edit" title="${this.i18n.editLoop || 'Edit Loop'}">
                    <span class="dashicons dashicons-edit"></span>
                </button>
            `;

            // Add click handler for editing
            indicator.querySelector('.ewb-loop-edit').addEventListener('click', (e) => {
                e.stopPropagation();
                this.showLoopPanel(element, loopVar, itemVar);
            });

            // Position indicator
            element.style.position = 'relative';
            indicator.style.cssText = `
                position: absolute;
                top: -28px;
                left: 0;
                display: flex;
                align-items: center;
                gap: 8px;
                background: linear-gradient(135deg, #f59e0b, #d97706);
                color: white;
                padding: 4px 10px;
                border-radius: 4px 4px 0 0;
                font-size: 11px;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                font-weight: 500;
                z-index: 100;
            `;

            element.appendChild(indicator);
        }

        /**
         * Group related loop items visually
         *
         * @param {HTMLElement} element First loop element
         * @param {string} loopVar Loop variable name
         */
        groupLoopItems(element, loopVar) {
            const allItems = this.container.querySelectorAll(`[data-ewb-loop="${loopVar}"]`);

            if (allItems.length <= 1) {
                return;
            }

            // Create a wrapper to visualize the loop group
            const firstItem = allItems[0];
            const lastItem = allItems[allItems.length - 1];

            // Add visual connection between items
            allItems.forEach((item, index) => {
                if (index > 0) {
                    item.classList.add('ewb-loop-item');
                    item.dataset.ewbLoopIndex = index + 1;
                }
            });
        }

        /**
         * Show loop editing panel
         *
         * @param {HTMLElement} element Loop element
         * @param {string} loopVar Loop variable name
         * @param {string} itemVar Item variable name
         */
        showLoopPanel(element, loopVar, itemVar) {
            this.hideLoopPanel();

            const panel = document.createElement('div');
            panel.className = 'ewb-loop-panel';
            panel.innerHTML = `
                <div class="ewb-loop-panel-header">
                    <h4>${this.i18n.loopSettings || 'Loop Settings'}</h4>
                    <button type="button" class="ewb-loop-panel-close">&times;</button>
                </div>
                <div class="ewb-loop-panel-body">
                    <div class="ewb-loop-field">
                        <label>${this.i18n.dataSource || 'Data Source'}</label>
                        <input type="text" class="ewb-loop-source" value="${loopVar}" readonly>
                        <small>${this.i18n.dataSourceHelp || 'The array being iterated'}</small>
                    </div>
                    <div class="ewb-loop-field">
                        <label>${this.i18n.itemVariable || 'Item Variable'}</label>
                        <input type="text" class="ewb-loop-item-var" value="${itemVar}">
                        <small>${this.i18n.itemVariableHelp || 'Use this to access item properties'}</small>
                    </div>
                    <div class="ewb-loop-info">
                        <p><strong>${this.i18n.twigSyntax || 'Twig Syntax'}:</strong></p>
                        <code>{% for ${itemVar} in ${loopVar} %}</code>
                    </div>
                </div>
                <div class="ewb-loop-panel-footer">
                    <button type="button" class="ewb-loop-panel-cancel">${this.i18n.cancel || 'Cancel'}</button>
                    <button type="button" class="ewb-loop-panel-apply">${this.i18n.apply || 'Apply'}</button>
                </div>
            `;

            // Add styles
            this.addLoopPanelStyles(panel);

            // Position panel
            const rect = element.getBoundingClientRect();
            panel.style.position = 'fixed';
            panel.style.top = (rect.top + window.scrollY) + 'px';
            panel.style.left = (rect.right + 10) + 'px';

            // Event listeners
            panel.querySelector('.ewb-loop-panel-close').addEventListener('click', () => this.hideLoopPanel());
            panel.querySelector('.ewb-loop-panel-cancel').addEventListener('click', () => this.hideLoopPanel());
            panel.querySelector('.ewb-loop-panel-apply').addEventListener('click', () => {
                const newItemVar = panel.querySelector('.ewb-loop-item-var').value;
                this.applyLoopChanges(element, loopVar, newItemVar);
                this.hideLoopPanel();
            });

            document.body.appendChild(panel);
            this.activeLoopPanel = panel;
        }

        /**
         * Hide loop panel
         */
        hideLoopPanel() {
            if (this.activeLoopPanel) {
                this.activeLoopPanel.remove();
                this.activeLoopPanel = null;
            }
        }

        /**
         * Apply loop changes
         *
         * @param {HTMLElement} element Loop element
         * @param {string} loopVar Loop variable
         * @param {string} newItemVar New item variable name
         */
        applyLoopChanges(element, loopVar, newItemVar) {
            // Record the change for saving
            this.visualEditor.pendingChanges.html.push({
                type: 'loop',
                action: 'update',
                loopVar: loopVar,
                itemVar: newItemVar
            });

            // Update UI
            element.dataset.ewbLoopItem = newItemVar;

            this.visualEditor.showToast(this.i18n.loopUpdated || 'Loop updated', 'success');
        }

        /**
         * Annotate conditional elements
         */
        annotateConditionals() {
            const conditionalElements = this.container.querySelectorAll('[data-ewb-condition]');

            conditionalElements.forEach(element => {
                const condition = element.dataset.ewbCondition;
                this.addConditionalIndicator(element, condition);
            });
        }

        /**
         * Add conditional indicator to an element
         *
         * @param {HTMLElement} element Conditional element
         * @param {string} condition Condition expression
         */
        addConditionalIndicator(element, condition) {
            const indicator = document.createElement('div');
            indicator.className = 'ewb-condition-indicator';
            indicator.innerHTML = `
                <span class="ewb-condition-icon">?</span>
                <button type="button" class="ewb-condition-toggle" title="${this.i18n.toggleVisibility || 'Toggle Visibility'}">
                    <span class="dashicons dashicons-visibility"></span>
                </button>
            `;

            // Add click handler
            indicator.querySelector('.ewb-condition-toggle').addEventListener('click', (e) => {
                e.stopPropagation();
                this.showConditionPanel(element, condition);
            });

            // Style indicator
            indicator.style.cssText = `
                position: absolute;
                top: 2px;
                left: 2px;
                display: flex;
                align-items: center;
                gap: 4px;
                z-index: 100;
            `;

            element.style.position = 'relative';
            element.appendChild(indicator);
        }

        /**
         * Show condition editing panel
         *
         * @param {HTMLElement} element Conditional element
         * @param {string} condition Current condition
         */
        showConditionPanel(element, condition) {
            this.hideConditionPanel();

            const panel = document.createElement('div');
            panel.className = 'ewb-condition-panel';
            panel.innerHTML = `
                <div class="ewb-condition-panel-header">
                    <h4>${this.i18n.conditionalSettings || 'Conditional Display'}</h4>
                    <button type="button" class="ewb-condition-panel-close">&times;</button>
                </div>
                <div class="ewb-condition-panel-body">
                    <div class="ewb-condition-field">
                        <label>${this.i18n.condition || 'Condition'}</label>
                        <textarea class="ewb-condition-expr" rows="2">${condition}</textarea>
                        <small>${this.i18n.conditionHelp || 'Element shows when this evaluates to true'}</small>
                    </div>
                    <div class="ewb-condition-info">
                        <p><strong>${this.i18n.twigSyntax || 'Twig Syntax'}:</strong></p>
                        <code>{% if ${condition} %}</code>
                    </div>
                    <div class="ewb-condition-presets">
                        <label>${this.i18n.commonConditions || 'Common Conditions'}:</label>
                        <div class="ewb-condition-preset-list">
                            <button type="button" data-preset="is_logged_in">is_logged_in</button>
                            <button type="button" data-preset="items|length > 0">has items</button>
                            <button type="button" data-preset="current_user">user exists</button>
                        </div>
                    </div>
                </div>
                <div class="ewb-condition-panel-footer">
                    <button type="button" class="ewb-condition-remove">${this.i18n.removeCondition || 'Remove Condition'}</button>
                    <button type="button" class="ewb-condition-panel-cancel">${this.i18n.cancel || 'Cancel'}</button>
                    <button type="button" class="ewb-condition-panel-apply">${this.i18n.apply || 'Apply'}</button>
                </div>
            `;

            // Add styles
            this.addConditionPanelStyles(panel);

            // Position panel
            const rect = element.getBoundingClientRect();
            panel.style.position = 'fixed';
            panel.style.top = (rect.top) + 'px';
            panel.style.left = (rect.right + 10) + 'px';

            // Event listeners
            panel.querySelector('.ewb-condition-panel-close').addEventListener('click', () => this.hideConditionPanel());
            panel.querySelector('.ewb-condition-panel-cancel').addEventListener('click', () => this.hideConditionPanel());
            panel.querySelector('.ewb-condition-panel-apply').addEventListener('click', () => {
                const newCondition = panel.querySelector('.ewb-condition-expr').value;
                this.applyConditionChanges(element, newCondition);
                this.hideConditionPanel();
            });
            panel.querySelector('.ewb-condition-remove').addEventListener('click', () => {
                this.removeCondition(element);
                this.hideConditionPanel();
            });

            // Preset buttons
            panel.querySelectorAll('.ewb-condition-preset-list button').forEach(btn => {
                btn.addEventListener('click', () => {
                    panel.querySelector('.ewb-condition-expr').value = btn.dataset.preset;
                });
            });

            document.body.appendChild(panel);
            this.activeConditionPanel = panel;
        }

        /**
         * Hide condition panel
         */
        hideConditionPanel() {
            if (this.activeConditionPanel) {
                this.activeConditionPanel.remove();
                this.activeConditionPanel = null;
            }
        }

        /**
         * Apply condition changes
         *
         * @param {HTMLElement} element Conditional element
         * @param {string} newCondition New condition expression
         */
        applyConditionChanges(element, newCondition) {
            this.visualEditor.pendingChanges.html.push({
                type: 'condition',
                action: 'update',
                nodeId: element.dataset.ewbNodeId,
                condition: newCondition
            });

            element.dataset.ewbCondition = newCondition;
            this.visualEditor.showToast(this.i18n.conditionUpdated || 'Condition updated', 'success');
        }

        /**
         * Remove condition from element
         *
         * @param {HTMLElement} element Element to remove condition from
         */
        removeCondition(element) {
            this.visualEditor.pendingChanges.html.push({
                type: 'condition',
                action: 'remove',
                nodeId: element.dataset.ewbNodeId
            });

            delete element.dataset.ewbCondition;

            // Remove indicator
            const indicator = element.querySelector('.ewb-condition-indicator');
            if (indicator) {
                indicator.remove();
            }

            this.visualEditor.showToast(this.i18n.conditionRemoved || 'Condition removed', 'success');
        }

        /**
         * Annotate variable placeholders
         */
        annotateVariables() {
            const variableElements = this.container.querySelectorAll('[data-ewb-vars]');

            variableElements.forEach(element => {
                const vars = element.dataset.ewbVars.split(',');
                this.addVariableIndicators(element, vars);
            });
        }

        /**
         * Add variable indicators to an element
         *
         * @param {HTMLElement} element Element with variables
         * @param {string[]} vars Variable names
         */
        addVariableIndicators(element, vars) {
            // Add dashed underline to indicate dynamic content
            if (!element.classList.contains('ewb-has-variables')) {
                element.classList.add('ewb-has-variables');
                element.title = `${this.i18n.dynamicValue || 'Dynamic'}: ${vars.join(', ')}`;
            }
        }

        /**
         * Bind global events
         */
        bindEvents() {
            // Close panels on outside click
            document.addEventListener('click', (e) => {
                if (this.activeLoopPanel && !this.activeLoopPanel.contains(e.target)) {
                    this.hideLoopPanel();
                }
                if (this.activeConditionPanel && !this.activeConditionPanel.contains(e.target)) {
                    this.hideConditionPanel();
                }
            });
        }

        /**
         * Add loop panel styles
         *
         * @param {HTMLElement} panel Panel element
         */
        addLoopPanelStyles(panel) {
            panel.style.cssText = `
                background: white;
                border-radius: 8px;
                box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
                width: 300px;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                z-index: 100001;
            `;

            const header = panel.querySelector('.ewb-loop-panel-header');
            header.style.cssText = `
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 12px 16px;
                border-bottom: 1px solid #e5e7eb;
                background: linear-gradient(135deg, #f59e0b, #d97706);
                border-radius: 8px 8px 0 0;
            `;

            header.querySelector('h4').style.cssText = `
                margin: 0;
                font-size: 14px;
                color: white;
            `;

            header.querySelector('button').style.cssText = `
                background: none;
                border: none;
                color: white;
                font-size: 20px;
                cursor: pointer;
            `;

            const body = panel.querySelector('.ewb-loop-panel-body');
            body.style.cssText = `padding: 16px;`;

            panel.querySelectorAll('.ewb-loop-field').forEach(field => {
                field.style.cssText = `margin-bottom: 12px;`;
                field.querySelector('label').style.cssText = `
                    display: block;
                    font-size: 12px;
                    font-weight: 600;
                    margin-bottom: 4px;
                    color: #374151;
                `;
                field.querySelector('input').style.cssText = `
                    width: 100%;
                    padding: 8px;
                    border: 1px solid #d1d5db;
                    border-radius: 4px;
                    font-size: 13px;
                `;
                field.querySelector('small').style.cssText = `
                    display: block;
                    margin-top: 4px;
                    font-size: 11px;
                    color: #6b7280;
                `;
            });

            const info = panel.querySelector('.ewb-loop-info');
            info.style.cssText = `
                background: #fef3c7;
                padding: 10px;
                border-radius: 4px;
                font-size: 12px;
            `;
            info.querySelector('code').style.cssText = `
                display: block;
                margin-top: 4px;
                font-family: monospace;
                color: #92400e;
            `;

            const footer = panel.querySelector('.ewb-loop-panel-footer');
            footer.style.cssText = `
                display: flex;
                justify-content: flex-end;
                gap: 8px;
                padding: 12px 16px;
                border-top: 1px solid #e5e7eb;
                background: #f9fafb;
                border-radius: 0 0 8px 8px;
            `;

            footer.querySelectorAll('button').forEach((btn, i) => {
                btn.style.cssText = `
                    padding: 8px 16px;
                    border-radius: 4px;
                    font-size: 13px;
                    cursor: pointer;
                    border: 1px solid ${i === 0 ? '#d1d5db' : '#f59e0b'};
                    background: ${i === 0 ? 'white' : '#f59e0b'};
                    color: ${i === 0 ? '#374151' : 'white'};
                `;
            });
        }

        /**
         * Add condition panel styles
         *
         * @param {HTMLElement} panel Panel element
         */
        addConditionPanelStyles(panel) {
            panel.style.cssText = `
                background: white;
                border-radius: 8px;
                box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
                width: 320px;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                z-index: 100001;
            `;

            const header = panel.querySelector('.ewb-condition-panel-header');
            header.style.cssText = `
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 12px 16px;
                border-bottom: 1px solid #e5e7eb;
                background: linear-gradient(135deg, #ef4444, #dc2626);
                border-radius: 8px 8px 0 0;
            `;

            header.querySelector('h4').style.cssText = `
                margin: 0;
                font-size: 14px;
                color: white;
            `;

            header.querySelector('button').style.cssText = `
                background: none;
                border: none;
                color: white;
                font-size: 20px;
                cursor: pointer;
            `;

            const body = panel.querySelector('.ewb-condition-panel-body');
            body.style.cssText = `padding: 16px;`;

            const field = panel.querySelector('.ewb-condition-field');
            field.style.cssText = `margin-bottom: 12px;`;
            field.querySelector('label').style.cssText = `
                display: block;
                font-size: 12px;
                font-weight: 600;
                margin-bottom: 4px;
                color: #374151;
            `;
            field.querySelector('textarea').style.cssText = `
                width: 100%;
                padding: 8px;
                border: 1px solid #d1d5db;
                border-radius: 4px;
                font-size: 13px;
                font-family: monospace;
                resize: vertical;
            `;
            field.querySelector('small').style.cssText = `
                display: block;
                margin-top: 4px;
                font-size: 11px;
                color: #6b7280;
            `;

            const info = panel.querySelector('.ewb-condition-info');
            info.style.cssText = `
                background: #fef2f2;
                padding: 10px;
                border-radius: 4px;
                font-size: 12px;
                margin-bottom: 12px;
            `;
            info.querySelector('code').style.cssText = `
                display: block;
                margin-top: 4px;
                font-family: monospace;
                color: #991b1b;
            `;

            const presets = panel.querySelector('.ewb-condition-presets');
            presets.style.cssText = `margin-bottom: 12px;`;
            presets.querySelector('label').style.cssText = `
                display: block;
                font-size: 12px;
                font-weight: 600;
                margin-bottom: 8px;
                color: #374151;
            `;

            const presetList = panel.querySelector('.ewb-condition-preset-list');
            presetList.style.cssText = `
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
            `;
            presetList.querySelectorAll('button').forEach(btn => {
                btn.style.cssText = `
                    padding: 4px 8px;
                    border: 1px solid #d1d5db;
                    background: white;
                    border-radius: 4px;
                    font-size: 11px;
                    cursor: pointer;
                `;
            });

            const footer = panel.querySelector('.ewb-condition-panel-footer');
            footer.style.cssText = `
                display: flex;
                justify-content: space-between;
                padding: 12px 16px;
                border-top: 1px solid #e5e7eb;
                background: #f9fafb;
                border-radius: 0 0 8px 8px;
            `;

            footer.querySelector('.ewb-condition-remove').style.cssText = `
                padding: 8px 12px;
                border: 1px solid #fecaca;
                background: white;
                color: #dc2626;
                border-radius: 4px;
                font-size: 12px;
                cursor: pointer;
            `;

            footer.querySelector('.ewb-condition-panel-cancel').style.cssText = `
                padding: 8px 16px;
                border: 1px solid #d1d5db;
                background: white;
                color: #374151;
                border-radius: 4px;
                font-size: 13px;
                cursor: pointer;
            `;

            footer.querySelector('.ewb-condition-panel-apply').style.cssText = `
                padding: 8px 16px;
                border: 1px solid #ef4444;
                background: #ef4444;
                color: white;
                border-radius: 4px;
                font-size: 13px;
                cursor: pointer;
            `;
        }

        /**
         * Cleanup
         */
        destroy() {
            this.hideLoopPanel();
            this.hideConditionPanel();
        }
    }

    // Export
    window.EWBTwigAbstractor = EWBTwigAbstractor;

})(window, document);
