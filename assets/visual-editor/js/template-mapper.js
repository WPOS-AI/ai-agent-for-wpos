/**
 * EWB Template Mapper (Client-Side)
 *
 * Handles client-side template mapping and navigation.
 */

(function(window, document) {
    'use strict';

    /**
     * Template Mapper class
     */
    class EWBTemplateMapper {
        constructor(mappingData) {
            this.mapping = mappingData?.mapping || {};
            this.templates = mappingData?.templates || {};
            this.widgetId = mappingData?.widgetId || null;
            this.widgetName = mappingData?.widgetName || null;
        }

        /**
         * Get source info for a DOM element
         *
         * @param {HTMLElement} element
         * @returns {Object|null} Source info
         */
        getSourceInfo(element) {
            const nodeId = element.dataset.ewbNodeId;

            if (!nodeId || !this.mapping[nodeId]) {
                return null;
            }

            return this.mapping[nodeId];
        }

        /**
         * Get variable name if element displays a variable
         *
         * @param {HTMLElement} element
         * @returns {string|null}
         */
        getVariableName(element) {
            const vars = element.dataset.ewbVars;

            if (!vars) {
                return null;
            }

            const varList = vars.split(',');
            return varList.length > 0 ? varList[0] : null;
        }

        /**
         * Get all variables used by element
         *
         * @param {HTMLElement} element
         * @returns {string[]}
         */
        getVariables(element) {
            const vars = element.dataset.ewbVars;
            return vars ? vars.split(',') : [];
        }

        /**
         * Check if element is in a loop
         *
         * @param {HTMLElement} element
         * @returns {boolean}
         */
        isInLoop(element) {
            return !!element.dataset.ewbLoop;
        }

        /**
         * Get loop context for element
         *
         * @param {HTMLElement} element
         * @returns {Object|null}
         */
        getLoopContext(element) {
            const loopVar = element.dataset.ewbLoop;
            const itemVar = element.dataset.ewbLoopItem;

            if (!loopVar) {
                return null;
            }

            return {
                variable: loopVar,
                itemVariable: itemVar || 'item'
            };
        }

        /**
         * Check if element has a conditional
         *
         * @param {HTMLElement} element
         * @returns {boolean}
         */
        hasConditional(element) {
            return !!element.dataset.ewbCondition;
        }

        /**
         * Get conditional context for element
         *
         * @param {HTMLElement} element
         * @returns {Object|null}
         */
        getConditionalContext(element) {
            const condition = element.dataset.ewbCondition;

            if (!condition) {
                return null;
            }

            return {
                condition: condition
            };
        }

        /**
         * Find all elements from the same template node
         * (useful for loop items)
         *
         * @param {HTMLElement} element
         * @returns {HTMLElement[]}
         */
        findRelatedElements(element) {
            const loopVar = element.dataset.ewbLoop;

            if (!loopVar) {
                return [element];
            }

            // Find all elements with same loop variable
            const selector = `[data-ewb-loop="${loopVar}"]`;
            return Array.from(document.querySelectorAll(selector));
        }

        /**
         * Find element by node ID
         *
         * @param {string} nodeId
         * @returns {HTMLElement|null}
         */
        findByNodeId(nodeId) {
            return document.querySelector(`[data-ewb-node-id="${nodeId}"]`);
        }

        /**
         * Get all mapped elements
         *
         * @returns {HTMLElement[]}
         */
        getAllMappedElements() {
            return Array.from(document.querySelectorAll('[data-ewb-node-id]'));
        }

        /**
         * Get HTML template source
         *
         * @returns {string}
         */
        getHtmlTemplate() {
            return this.templates.html || '';
        }

        /**
         * Get CSS template source
         *
         * @returns {string}
         */
        getCssTemplate() {
            return this.templates.css || '';
        }

        /**
         * Get JS template source
         *
         * @returns {string}
         */
        getJsTemplate() {
            return this.templates.js || '';
        }

        /**
         * Generate a unique selector for an element
         *
         * @param {HTMLElement} element
         * @returns {string}
         */
        generateSelector(element) {
            // Start with tag name
            let selector = element.tagName.toLowerCase();

            // Add classes (non-EWB classes only)
            const classes = Array.from(element.classList)
                .filter(c => !c.startsWith('ewb-') && !c.startsWith('elementor-'))
                .slice(0, 2);

            if (classes.length) {
                selector += '.' + classes.join('.');
            }

            // Add ID if present and not dynamic
            const id = element.id;
            if (id && !id.includes('{{') && !id.startsWith('ewb_')) {
                selector = '#' + id;
            }

            return selector;
        }

        /**
         * Build CSS selector with widget scoping
         *
         * @param {HTMLElement} element
         * @returns {string}
         */
        buildScopedSelector(element) {
            const baseSelector = this.generateSelector(element);
            return `#{{ uc_id }} ${baseSelector}`;
        }

        /**
         * Check if element is editable
         *
         * @param {HTMLElement} element
         * @returns {boolean}
         */
        isEditable(element) {
            return element.dataset.ewbEditable === 'true';
        }

        /**
         * Get element type for UI display
         *
         * @param {HTMLElement} element
         * @returns {string}
         */
        getElementType(element) {
            const tag = element.tagName.toLowerCase();

            const types = {
                'h1': 'Heading 1',
                'h2': 'Heading 2',
                'h3': 'Heading 3',
                'h4': 'Heading 4',
                'h5': 'Heading 5',
                'h6': 'Heading 6',
                'p': 'Paragraph',
                'span': 'Text',
                'a': 'Link',
                'button': 'Button',
                'img': 'Image',
                'div': 'Container',
                'section': 'Section',
                'article': 'Article',
                'ul': 'List',
                'ol': 'Ordered List',
                'li': 'List Item',
                'nav': 'Navigation',
                'header': 'Header',
                'footer': 'Footer',
            };

            return types[tag] || tag.toUpperCase();
        }

        /**
         * Serialize element data for saving
         *
         * @param {HTMLElement} element
         * @returns {Object}
         */
        serializeElement(element) {
            return {
                nodeId: element.dataset.ewbNodeId,
                tag: element.tagName.toLowerCase(),
                classes: Array.from(element.classList).filter(c => !c.startsWith('ewb-')),
                id: element.id || null,
                textContent: element.textContent,
                variables: this.getVariables(element),
                loop: this.getLoopContext(element),
                conditional: this.getConditionalContext(element),
                isEditable: this.isEditable(element),
            };
        }
    }

    // Export
    window.EWBTemplateMapper = EWBTemplateMapper;

})(window, document);
