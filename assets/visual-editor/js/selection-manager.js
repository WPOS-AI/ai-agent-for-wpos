/**
 * EWB Selection Manager
 *
 * Handles element selection and highlighting in the visual editor.
 */

(function(window, document) {
    'use strict';

    /**
     * Selection Manager class
     */
    class EWBSelectionManager {
        constructor(visualEditor) {
            this.visualEditor = visualEditor;
            this.container = null;
            this.selectedElement = null;
            this.hoveredElement = null;
            this.isEnabled = false;

            // Bound event handlers
            this.onMouseOver = this.handleMouseOver.bind(this);
            this.onMouseOut = this.handleMouseOut.bind(this);
            this.onClick = this.handleClick.bind(this);
            this.onDoubleClick = this.handleDoubleClick.bind(this);
        }

        /**
         * Enable selection on a container
         *
         * @param {HTMLElement} container Container element
         */
        enable(container) {
            this.container = container;
            this.isEnabled = true;

            // Add event listeners
            container.addEventListener('mouseover', this.onMouseOver, true);
            container.addEventListener('mouseout', this.onMouseOut, true);
            container.addEventListener('click', this.onClick, true);
            container.addEventListener('dblclick', this.onDoubleClick, true);

            // Create highlight overlay
            this.createOverlays();
        }

        /**
         * Disable selection
         */
        disable() {
            if (this.container) {
                this.container.removeEventListener('mouseover', this.onMouseOver, true);
                this.container.removeEventListener('mouseout', this.onMouseOut, true);
                this.container.removeEventListener('click', this.onClick, true);
                this.container.removeEventListener('dblclick', this.onDoubleClick, true);
            }

            this.clearSelection();
            this.clearHover();
            this.removeOverlays();

            this.container = null;
            this.isEnabled = false;
        }

        /**
         * Create highlight overlay elements
         */
        createOverlays() {
            // Hover overlay
            if (!document.getElementById('ewb-hover-overlay')) {
                const hoverOverlay = document.createElement('div');
                hoverOverlay.id = 'ewb-hover-overlay';
                hoverOverlay.className = 'ewb-overlay ewb-hover-overlay';
                document.body.appendChild(hoverOverlay);
            }

            // Selection overlay
            if (!document.getElementById('ewb-selection-overlay')) {
                const selectionOverlay = document.createElement('div');
                selectionOverlay.id = 'ewb-selection-overlay';
                selectionOverlay.className = 'ewb-overlay ewb-selection-overlay';

                // Add resize handles
                const handles = ['nw', 'ne', 'sw', 'se', 'n', 's', 'e', 'w'];
                handles.forEach(pos => {
                    const handle = document.createElement('div');
                    handle.className = `ewb-resize-handle ewb-handle-${pos}`;
                    selectionOverlay.appendChild(handle);
                });

                // Add label
                const label = document.createElement('div');
                label.className = 'ewb-selection-label';
                selectionOverlay.appendChild(label);

                document.body.appendChild(selectionOverlay);
            }
        }

        /**
         * Remove overlay elements
         */
        removeOverlays() {
            const hoverOverlay = document.getElementById('ewb-hover-overlay');
            const selectionOverlay = document.getElementById('ewb-selection-overlay');

            if (hoverOverlay) hoverOverlay.remove();
            if (selectionOverlay) selectionOverlay.remove();
        }

        /**
         * Handle mouse over event
         *
         * @param {MouseEvent} e
         */
        handleMouseOver(e) {
            if (!this.isEnabled) return;

            const element = this.findSelectableElement(e.target);

            if (element && element !== this.selectedElement) {
                this.highlightElement(element);
            }
        }

        /**
         * Handle mouse out event
         *
         * @param {MouseEvent} e
         */
        handleMouseOut(e) {
            if (!this.isEnabled) return;

            // Only clear if we're leaving the container
            if (!this.container.contains(e.relatedTarget)) {
                this.clearHover();
            }
        }

        /**
         * Handle click event
         *
         * @param {MouseEvent} e
         */
        handleClick(e) {
            if (!this.isEnabled) return;

            const element = this.findSelectableElement(e.target);

            if (element) {
                e.preventDefault();
                e.stopPropagation();

                this.selectElement(element);
            }
        }

        /**
         * Handle double-click event
         *
         * @param {MouseEvent} e
         */
        handleDoubleClick(e) {
            if (!this.isEnabled) return;

            const element = this.findSelectableElement(e.target);

            if (element) {
                e.preventDefault();
                e.stopPropagation();

                this.visualEditor.onElementDoubleClick(element);
            }
        }

        /**
         * Find the nearest selectable element
         *
         * @param {HTMLElement} target Event target
         * @returns {HTMLElement|null}
         */
        findSelectableElement(target) {
            let current = target;

            while (current && current !== this.container) {
                if (this.isSelectable(current)) {
                    return current;
                }
                current = current.parentElement;
            }

            return null;
        }

        /**
         * Check if an element is selectable
         *
         * @param {HTMLElement} element
         * @returns {boolean}
         */
        isSelectable(element) {
            // Must have EWB mapping data
            if (!element.hasAttribute('data-ewb-node-id')) {
                return false;
            }

            // Skip overlay elements
            if (element.classList.contains('ewb-overlay')) {
                return false;
            }

            return true;
        }

        /**
         * Highlight an element on hover
         *
         * @param {HTMLElement} element
         */
        highlightElement(element) {
            this.hoveredElement = element;

            const overlay = document.getElementById('ewb-hover-overlay');
            if (!overlay) return;

            const rect = element.getBoundingClientRect();

            overlay.style.display = 'block';
            overlay.style.top = (rect.top + window.scrollY) + 'px';
            overlay.style.left = (rect.left + window.scrollX) + 'px';
            overlay.style.width = rect.width + 'px';
            overlay.style.height = rect.height + 'px';
        }

        /**
         * Clear hover highlight
         */
        clearHover() {
            this.hoveredElement = null;

            const overlay = document.getElementById('ewb-hover-overlay');
            if (overlay) {
                overlay.style.display = 'none';
            }
        }

        /**
         * Select an element
         *
         * @param {HTMLElement} element
         */
        selectElement(element) {
            // Clear previous selection
            if (this.selectedElement) {
                this.selectedElement.classList.remove('ewb-selected');
            }

            this.selectedElement = element;
            element.classList.add('ewb-selected');

            // Update selection overlay
            this.updateSelectionOverlay(element);

            // Clear hover (selection takes priority)
            this.clearHover();

            // Notify visual editor
            this.visualEditor.onElementSelected(element);
        }

        /**
         * Update selection overlay position and size
         *
         * @param {HTMLElement} element
         */
        updateSelectionOverlay(element) {
            const overlay = document.getElementById('ewb-selection-overlay');
            if (!overlay) return;

            const rect = element.getBoundingClientRect();

            overlay.style.display = 'block';
            overlay.style.top = (rect.top + window.scrollY) + 'px';
            overlay.style.left = (rect.left + window.scrollX) + 'px';
            overlay.style.width = rect.width + 'px';
            overlay.style.height = rect.height + 'px';

            // Update label
            const label = overlay.querySelector('.ewb-selection-label');
            if (label) {
                let labelText = element.tagName.toLowerCase();

                const id = element.id;
                const classes = Array.from(element.classList)
                    .filter(c => !c.startsWith('ewb-'))
                    .slice(0, 2)
                    .join('.');

                if (id) {
                    labelText += `#${id}`;
                } else if (classes) {
                    labelText += `.${classes}`;
                }

                // Add dynamic indicator
                const vars = element.dataset.ewbVars;
                if (vars) {
                    labelText += ' [dynamic]';
                }

                label.textContent = labelText;
            }
        }

        /**
         * Clear selection
         */
        clearSelection() {
            if (this.selectedElement) {
                this.selectedElement.classList.remove('ewb-selected');
                this.selectedElement = null;
            }

            const overlay = document.getElementById('ewb-selection-overlay');
            if (overlay) {
                overlay.style.display = 'none';
            }
        }

        /**
         * Get currently selected element
         *
         * @returns {HTMLElement|null}
         */
        getSelected() {
            return this.selectedElement;
        }

        /**
         * Refresh overlay positions (call after DOM changes)
         */
        refresh() {
            if (this.selectedElement) {
                this.updateSelectionOverlay(this.selectedElement);
            }

            if (this.hoveredElement) {
                this.highlightElement(this.hoveredElement);
            }
        }
    }

    // Export
    window.EWBSelectionManager = EWBSelectionManager;

})(window, document);
