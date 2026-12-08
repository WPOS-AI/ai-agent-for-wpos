/**
 * EWB Text Editor
 *
 * Handles inline text editing for the visual editor.
 * Preserves Twig variables as non-editable chips.
 */

(function(window, document) {
    'use strict';

    /**
     * Text Editor class
     */
    class EWBTextEditor {
        constructor(visualEditor) {
            this.visualEditor = visualEditor;
            this.activeElement = null;
            this.originalContent = '';
            this.isEditing = false;

            // Twig variable pattern
            this.twigPattern = /\{\{\s*([a-zA-Z_][a-zA-Z0-9_\.]*)\s*(?:\|[^}]+)?\s*\}\}/g;

            // Bound event handlers
            this.onBlur = this.handleBlur.bind(this);
            this.onKeyDown = this.handleKeyDown.bind(this);
            this.onInput = this.handleInput.bind(this);
        }

        /**
         * Enable text editing on an element
         *
         * @param {HTMLElement} element Element to edit
         */
        enable(element) {
            if (this.isEditing) {
                this.disable();
            }

            this.activeElement = element;
            this.originalContent = element.innerHTML;
            this.isEditing = true;

            // Convert Twig variables to visual chips
            this.convertVariablesToChips(element);

            // Make editable
            element.contentEditable = 'true';
            element.classList.add('ewb-text-editing');

            // Add event listeners
            element.addEventListener('blur', this.onBlur);
            element.addEventListener('keydown', this.onKeyDown);
            element.addEventListener('input', this.onInput);

            // Focus and select all
            element.focus();
            this.selectAll(element);
        }

        /**
         * Disable text editing
         */
        disable() {
            if (!this.isEditing || !this.activeElement) {
                return;
            }

            const element = this.activeElement;

            // Remove event listeners
            element.removeEventListener('blur', this.onBlur);
            element.removeEventListener('keydown', this.onKeyDown);
            element.removeEventListener('input', this.onInput);

            // Disable editing
            element.contentEditable = 'false';
            element.classList.remove('ewb-text-editing');

            // Get new content with chips converted back to Twig
            const newContent = this.convertChipsToVariables(element);

            // Check if content changed
            if (newContent !== this.getOriginalAsPlain()) {
                // Record the change
                const nodeId = element.dataset.ewbNodeId;
                if (nodeId) {
                    this.visualEditor.recordTextChange(
                        nodeId,
                        this.getOriginalAsPlain(),
                        newContent
                    );
                }
            }

            this.activeElement = null;
            this.originalContent = '';
            this.isEditing = false;
        }

        /**
         * Convert Twig variables to visual chips
         *
         * @param {HTMLElement} element
         */
        convertVariablesToChips(element) {
            const html = element.innerHTML;

            const converted = html.replace(this.twigPattern, (match, varName) => {
                return `<span class="ewb-twig-chip" contenteditable="false" data-twig-var="${varName}" data-twig-original="${this.escapeHtml(match)}">${varName}</span>`;
            });

            element.innerHTML = converted;
        }

        /**
         * Convert chips back to Twig variables
         *
         * @param {HTMLElement} element
         * @returns {string} Content with Twig variables
         */
        convertChipsToVariables(element) {
            // Clone to avoid modifying the actual element
            const clone = element.cloneNode(true);

            // Replace chips with original Twig syntax
            const chips = clone.querySelectorAll('.ewb-twig-chip');
            chips.forEach(chip => {
                const original = chip.dataset.twigOriginal;
                const textNode = document.createTextNode(original);
                chip.parentNode.replaceChild(textNode, chip);
            });

            return clone.textContent;
        }

        /**
         * Get original content as plain text (with Twig intact)
         *
         * @returns {string}
         */
        getOriginalAsPlain() {
            const temp = document.createElement('div');
            temp.innerHTML = this.originalContent;
            return temp.textContent;
        }

        /**
         * Handle blur event
         */
        handleBlur() {
            // Small delay to allow click events to process
            setTimeout(() => {
                if (this.isEditing) {
                    this.disable();
                }
            }, 100);
        }

        /**
         * Handle keydown event
         *
         * @param {KeyboardEvent} e
         */
        handleKeyDown(e) {
            // Enter key - save and exit
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                this.disable();
            }

            // Escape key - cancel and restore
            if (e.key === 'Escape') {
                e.preventDefault();
                this.cancel();
            }

            // Prevent deleting chips with backspace/delete
            if (e.key === 'Backspace' || e.key === 'Delete') {
                const selection = window.getSelection();
                if (selection.rangeCount > 0) {
                    const range = selection.getRangeAt(0);
                    const node = e.key === 'Backspace'
                        ? this.getNodeBefore(range)
                        : this.getNodeAfter(range);

                    if (node && node.classList && node.classList.contains('ewb-twig-chip')) {
                        e.preventDefault();
                    }
                }
            }
        }

        /**
         * Handle input event
         *
         * @param {InputEvent} e
         */
        handleInput(e) {
            // Refresh selection overlay position
            if (this.visualEditor.selectionManager) {
                this.visualEditor.selectionManager.refresh();
            }
        }

        /**
         * Cancel editing and restore original content
         */
        cancel() {
            if (!this.activeElement) {
                return;
            }

            this.activeElement.innerHTML = this.originalContent;
            this.disable();
        }

        /**
         * Select all content in element
         *
         * @param {HTMLElement} element
         */
        selectAll(element) {
            const range = document.createRange();
            range.selectNodeContents(element);

            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }

        /**
         * Get node before cursor position
         *
         * @param {Range} range
         * @returns {Node|null}
         */
        getNodeBefore(range) {
            if (range.startOffset === 0) {
                return range.startContainer.previousSibling;
            }
            return null;
        }

        /**
         * Get node after cursor position
         *
         * @param {Range} range
         * @returns {Node|null}
         */
        getNodeAfter(range) {
            const container = range.endContainer;
            const offset = range.endOffset;

            if (container.nodeType === Node.TEXT_NODE && offset === container.length) {
                return container.nextSibling;
            }

            return null;
        }

        /**
         * Escape HTML special characters
         *
         * @param {string} text
         * @returns {string}
         */
        escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        /**
         * Insert a Twig variable at cursor position
         *
         * @param {string} varName Variable name
         */
        insertVariable(varName) {
            if (!this.isEditing || !this.activeElement) {
                return;
            }

            const chip = document.createElement('span');
            chip.className = 'ewb-twig-chip';
            chip.contentEditable = 'false';
            chip.dataset.twigVar = varName;
            chip.dataset.twigOriginal = `{{ ${varName} }}`;
            chip.textContent = varName;

            const selection = window.getSelection();
            if (selection.rangeCount > 0) {
                const range = selection.getRangeAt(0);
                range.deleteContents();
                range.insertNode(chip);

                // Move cursor after chip
                range.setStartAfter(chip);
                range.collapse(true);
                selection.removeAllRanges();
                selection.addRange(range);
            }
        }
    }

    // Export
    window.EWBTextEditor = EWBTextEditor;

})(window, document);
