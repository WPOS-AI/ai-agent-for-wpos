/**
 * EWB History Manager - Undo/Redo Support
 *
 * Manages change history for visual editing with full undo/redo capabilities.
 */

(function(window, document) {
    'use strict';

    /**
     * History Manager class
     */
    class EWBHistoryManager {
        constructor(visualEditor) {
            this.editor = visualEditor;

            // History stacks
            this.undoStack = [];
            this.redoStack = [];

            // Maximum history size
            this.maxHistorySize = 50;

            // Debounce for grouping rapid changes
            this.pendingGroup = null;
            this.groupTimeout = null;
            this.groupDelay = 300; // ms

            // Binding
            this.handleKeyDown = this.handleKeyDown.bind(this);
        }

        /**
         * Initialize history manager
         */
        init() {
            // Add keyboard shortcuts
            document.addEventListener('keydown', this.handleKeyDown);
        }

        /**
         * Destroy history manager
         */
        destroy() {
            document.removeEventListener('keydown', this.handleKeyDown);
            this.clear();
        }

        /**
         * Handle keyboard shortcuts
         *
         * @param {KeyboardEvent} e
         */
        handleKeyDown(e) {
            if (!this.editor.isActive) {
                return;
            }

            const isCtrl = e.ctrlKey || e.metaKey;

            // Ctrl+Z - Undo
            if (isCtrl && e.key === 'z' && !e.shiftKey) {
                e.preventDefault();
                this.undo();
                return;
            }

            // Ctrl+Shift+Z or Ctrl+Y - Redo
            if ((isCtrl && e.key === 'z' && e.shiftKey) || (isCtrl && e.key === 'y')) {
                e.preventDefault();
                this.redo();
                return;
            }
        }

        /**
         * Record a change
         *
         * @param {string} type Change type ('text', 'style', 'attribute', 'structure')
         * @param {Object} data Change data
         */
        record(type, data) {
            const entry = {
                type,
                data,
                timestamp: Date.now()
            };

            // Clear redo stack on new change
            if (this.redoStack.length > 0) {
                this.redoStack = [];
            }

            // Check if we should group with pending changes
            if (this.shouldGroupWithPending(entry)) {
                this.addToPendingGroup(entry);
            } else {
                // Flush pending group
                this.flushPendingGroup();

                // Start new group
                this.pendingGroup = {
                    entries: [entry],
                    type: type,
                    target: this.getEntryTarget(entry)
                };
            }

            // Set timeout to flush group
            if (this.groupTimeout) {
                clearTimeout(this.groupTimeout);
            }

            this.groupTimeout = setTimeout(() => {
                this.flushPendingGroup();
            }, this.groupDelay);

            this.updateUI();
        }

        /**
         * Check if an entry should be grouped with pending changes
         *
         * @param {Object} entry New entry
         * @returns {boolean}
         */
        shouldGroupWithPending(entry) {
            if (!this.pendingGroup) {
                return false;
            }

            // Group same type changes on same target
            if (this.pendingGroup.type !== entry.type) {
                return false;
            }

            const target = this.getEntryTarget(entry);
            if (this.pendingGroup.target !== target) {
                return false;
            }

            // For text changes, group rapid typing
            if (entry.type === 'text') {
                return true;
            }

            // For style changes, group same property changes
            if (entry.type === 'style') {
                const lastEntry = this.pendingGroup.entries[this.pendingGroup.entries.length - 1];
                return lastEntry.data.property === entry.data.property;
            }

            return false;
        }

        /**
         * Add entry to pending group
         *
         * @param {Object} entry Entry to add
         */
        addToPendingGroup(entry) {
            if (entry.type === 'text') {
                // For text, update the newValue of the first entry
                this.pendingGroup.entries[0].data.newValue = entry.data.newValue;
            } else if (entry.type === 'style') {
                // For style, update the value
                this.pendingGroup.entries[this.pendingGroup.entries.length - 1].data.newValue = entry.data.newValue;
            } else {
                this.pendingGroup.entries.push(entry);
            }
        }

        /**
         * Flush pending group to undo stack
         */
        flushPendingGroup() {
            if (!this.pendingGroup) {
                return;
            }

            // Create a grouped change
            const grouped = {
                type: 'group',
                entries: this.pendingGroup.entries,
                timestamp: Date.now()
            };

            // If only one entry, don't wrap in group
            const toAdd = this.pendingGroup.entries.length === 1
                ? this.pendingGroup.entries[0]
                : grouped;

            this.undoStack.push(toAdd);

            // Enforce max size
            while (this.undoStack.length > this.maxHistorySize) {
                this.undoStack.shift();
            }

            this.pendingGroup = null;

            if (this.groupTimeout) {
                clearTimeout(this.groupTimeout);
                this.groupTimeout = null;
            }
        }

        /**
         * Get target identifier for an entry
         *
         * @param {Object} entry History entry
         * @returns {string}
         */
        getEntryTarget(entry) {
            switch (entry.type) {
                case 'text':
                    return `text:${entry.data.nodeId}`;
                case 'style':
                    return `style:${entry.data.selector}:${entry.data.property}`;
                case 'attribute':
                    return `attr:${entry.data.nodeId}:${entry.data.attribute}`;
                default:
                    return `${entry.type}:${JSON.stringify(entry.data)}`;
            }
        }

        /**
         * Perform undo
         */
        undo() {
            // Flush any pending group first
            this.flushPendingGroup();

            if (this.undoStack.length === 0) {
                this.editor.showToast(this.editor.i18n.nothingToUndo || 'Nothing to undo', 'info');
                return;
            }

            const entry = this.undoStack.pop();
            this.redoStack.push(entry);

            // Apply reverse of the change
            if (entry.type === 'group') {
                // Undo in reverse order
                for (let i = entry.entries.length - 1; i >= 0; i--) {
                    this.applyReverse(entry.entries[i]);
                }
            } else {
                this.applyReverse(entry);
            }

            this.updateUI();
            this.editor.showToast(this.editor.i18n.undone || 'Undone', 'success');
        }

        /**
         * Perform redo
         */
        redo() {
            if (this.redoStack.length === 0) {
                this.editor.showToast(this.editor.i18n.nothingToRedo || 'Nothing to redo', 'info');
                return;
            }

            const entry = this.redoStack.pop();
            this.undoStack.push(entry);

            // Apply the change
            if (entry.type === 'group') {
                entry.entries.forEach(e => this.applyForward(e));
            } else {
                this.applyForward(entry);
            }

            this.updateUI();
            this.editor.showToast(this.editor.i18n.redone || 'Redone', 'success');
        }

        /**
         * Apply a change (for redo)
         *
         * @param {Object} entry History entry
         */
        applyForward(entry) {
            switch (entry.type) {
                case 'text':
                    this.applyTextChange(entry.data.nodeId, entry.data.newValue);
                    break;

                case 'style':
                    this.applyStyleChange(entry.data.selector, entry.data.property, entry.data.newValue);
                    break;

                case 'attribute':
                    this.applyAttributeChange(entry.data.nodeId, entry.data.attribute, entry.data.newValue);
                    break;
            }

            // Re-add to pending changes
            this.reRecordChange(entry, 'forward');
        }

        /**
         * Apply reverse of a change (for undo)
         *
         * @param {Object} entry History entry
         */
        applyReverse(entry) {
            switch (entry.type) {
                case 'text':
                    this.applyTextChange(entry.data.nodeId, entry.data.oldValue);
                    break;

                case 'style':
                    this.applyStyleChange(entry.data.selector, entry.data.property, entry.data.oldValue);
                    break;

                case 'attribute':
                    this.applyAttributeChange(entry.data.nodeId, entry.data.attribute, entry.data.oldValue);
                    break;
            }

            // Update pending changes
            this.reRecordChange(entry, 'reverse');
        }

        /**
         * Apply a text change to the DOM
         *
         * @param {string} nodeId Node ID
         * @param {string} value New text value
         */
        applyTextChange(nodeId, value) {
            const element = document.querySelector(`[data-ewb-node-id="${nodeId}"]`);
            if (element) {
                // Preserve any Twig variable spans
                const varsHtml = element.querySelectorAll('.ewb-twig-var');

                if (varsHtml.length === 0) {
                    element.textContent = value;
                } else {
                    // Complex case: restore text while preserving variable markers
                    // This is a simplified approach - for full support we'd need to parse the template
                    element.textContent = value;
                }
            }
        }

        /**
         * Apply a style change to the DOM
         *
         * @param {string} selector CSS selector
         * @param {string} property CSS property
         * @param {string} value CSS value
         */
        applyStyleChange(selector, property, value) {
            // Use save manager's live preview if available
            if (this.editor.saveManager) {
                const activeContainer = document.querySelector('.ewb-visual-editing-active');
                const widgetId = activeContainer ? activeContainer.id : '';
                const resolvedSelector = selector.replace(/\{\{\s*uc_id\s*\}\}/g, '#' + widgetId);

                this.editor.saveManager.injectPreviewStyle(resolvedSelector, property, value);
            } else {
                // Direct style application
                const elements = document.querySelectorAll(selector);
                elements.forEach(el => {
                    el.style[property] = value;
                });
            }
        }

        /**
         * Apply an attribute change to the DOM
         *
         * @param {string} nodeId Node ID
         * @param {string} attribute Attribute name
         * @param {string} value New value
         */
        applyAttributeChange(nodeId, attribute, value) {
            const element = document.querySelector(`[data-ewb-node-id="${nodeId}"]`);
            if (element) {
                if (value === null || value === undefined) {
                    element.removeAttribute(attribute);
                } else {
                    element.setAttribute(attribute, value);
                }
            }
        }

        /**
         * Re-record a change in pending changes after undo/redo
         *
         * @param {Object} entry History entry
         * @param {string} direction 'forward' or 'reverse'
         */
        reRecordChange(entry, direction) {
            const value = direction === 'forward' ? entry.data.newValue : entry.data.oldValue;

            switch (entry.type) {
                case 'text':
                    // Find and update existing change or add new
                    this.updatePendingTextChange(entry.data.nodeId, entry.data.oldValue, value);
                    break;

                case 'style':
                    // Update style change
                    this.updatePendingStyleChange(entry.data.selector, entry.data.property, value);
                    break;
            }
        }

        /**
         * Update a pending text change
         */
        updatePendingTextChange(nodeId, oldValue, newValue) {
            const existing = this.editor.pendingChanges.html.find(
                c => c.type === 'text' && c.nodeId === nodeId
            );

            if (oldValue === newValue) {
                // If we're back to original, remove the change
                if (existing) {
                    const idx = this.editor.pendingChanges.html.indexOf(existing);
                    this.editor.pendingChanges.html.splice(idx, 1);
                }
            } else if (existing) {
                existing.newValue = newValue;
            } else {
                this.editor.pendingChanges.html.push({
                    type: 'text',
                    nodeId,
                    oldValue,
                    newValue
                });
            }
        }

        /**
         * Update a pending style change
         */
        updatePendingStyleChange(selector, property, value) {
            const existing = this.editor.pendingChanges.css.find(
                c => c.selector === selector && c.property === property
            );

            if (existing) {
                existing.value = value;
            } else {
                this.editor.pendingChanges.css.push({
                    selector,
                    property,
                    value
                });
            }

            // Update live preview
            if (this.editor.saveManager) {
                const activeContainer = document.querySelector('.ewb-visual-editing-active');
                const widgetId = activeContainer ? activeContainer.id : '';
                const resolvedSelector = selector.replace(/\{\{\s*uc_id\s*\}\}/g, '#' + widgetId);
                this.editor.saveManager.injectPreviewStyle(resolvedSelector, property, value);
            }
        }

        /**
         * Clear all history
         */
        clear() {
            this.undoStack = [];
            this.redoStack = [];
            this.pendingGroup = null;

            if (this.groupTimeout) {
                clearTimeout(this.groupTimeout);
                this.groupTimeout = null;
            }

            this.updateUI();
        }

        /**
         * Check if undo is available
         *
         * @returns {boolean}
         */
        canUndo() {
            return this.undoStack.length > 0 || this.pendingGroup !== null;
        }

        /**
         * Check if redo is available
         *
         * @returns {boolean}
         */
        canRedo() {
            return this.redoStack.length > 0;
        }

        /**
         * Update UI to reflect history state
         */
        updateUI() {
            // Update undo button
            const undoBtn = document.querySelector('.ewb-toolbar-undo');
            if (undoBtn) {
                undoBtn.disabled = !this.canUndo();
                undoBtn.classList.toggle('ewb-disabled', !this.canUndo());
            }

            // Update redo button
            const redoBtn = document.querySelector('.ewb-toolbar-redo');
            if (redoBtn) {
                redoBtn.disabled = !this.canRedo();
                redoBtn.classList.toggle('ewb-disabled', !this.canRedo());
            }

            // Update save button state
            this.editor.updateToolbarSaveState();
        }

        /**
         * Get history statistics
         *
         * @returns {Object}
         */
        getStats() {
            return {
                undoCount: this.undoStack.length,
                redoCount: this.redoStack.length,
                pendingGroup: this.pendingGroup ? this.pendingGroup.entries.length : 0
            };
        }
    }

    // Export
    window.EWBHistoryManager = EWBHistoryManager;

})(window, document);
