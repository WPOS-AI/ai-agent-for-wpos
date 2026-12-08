/**
 * EWB Save Manager
 *
 * Handles the save workflow including mode selection modal.
 */

(function(window, document) {
    'use strict';

    /**
     * Save Manager class
     */
    class EWBSaveManager {
        constructor(visualEditor) {
            this.visualEditor = visualEditor;
            this.modal = null;
            this.previewStyleTag = null;

            this.config = window.ewbVisualEditor || {};
            this.i18n = this.config.i18n || {};
        }

        /**
         * Initialize the save manager
         */
        init() {
            this.createPreviewStyleTag();
            this.createModal();
        }

        /**
         * Create a style tag for live preview
         */
        createPreviewStyleTag() {
            this.previewStyleTag = document.createElement('style');
            this.previewStyleTag.id = 'ewb-visual-preview-styles';
            this.previewStyleTag.setAttribute('data-ewb-preview', 'true');
            document.head.appendChild(this.previewStyleTag);
        }

        /**
         * Inject live preview CSS
         *
         * @param {string} selector CSS selector
         * @param {string} property CSS property
         * @param {string} value CSS value
         */
        injectPreviewStyle(selector, property, value) {
            if (!this.previewStyleTag) {
                this.createPreviewStyleTag();
            }

            // Get current styles
            let css = this.previewStyleTag.textContent || '';

            // Check if selector already exists
            const selectorRegex = new RegExp(
                selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\{[^}]*\\}',
                'g'
            );

            if (selectorRegex.test(css)) {
                // Update existing selector
                css = css.replace(selectorRegex, (match) => {
                    const propRegex = new RegExp(
                        property.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*:[^;]+;?',
                        'g'
                    );

                    if (propRegex.test(match)) {
                        return match.replace(propRegex, `${property}: ${value};`);
                    } else {
                        return match.replace(/\}$/, `${property}: ${value}; }`);
                    }
                });
            } else {
                // Add new selector
                css += `\n${selector} { ${property}: ${value}; }`;
            }

            this.previewStyleTag.textContent = css;
        }

        /**
         * Clear all preview styles
         */
        clearPreviewStyles() {
            if (this.previewStyleTag) {
                this.previewStyleTag.textContent = '';
            }
        }

        /**
         * Create the save mode selection modal
         */
        createModal() {
            this.modal = document.createElement('div');
            this.modal.className = 'ewb-save-modal';
            this.modal.innerHTML = `
                <div class="ewb-save-modal-overlay"></div>
                <div class="ewb-save-modal-content">
                    <div class="ewb-save-modal-header">
                        <h3>${this.i18n.saveChanges || 'Save Changes'}</h3>
                        <button type="button" class="ewb-save-modal-close">&times;</button>
                    </div>
                    <div class="ewb-save-modal-body">
                        <p class="ewb-save-modal-description">
                            ${this.i18n.saveDescription || 'Choose where to save your changes:'}
                        </p>
                        <div class="ewb-save-options">
                            <button type="button" class="ewb-save-option" data-mode="widget">
                                <div class="ewb-save-option-icon">
                                    <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="3" width="18" height="18" rx="2"/>
                                        <path d="M9 3v18M3 9h18"/>
                                    </svg>
                                </div>
                                <div class="ewb-save-option-content">
                                    <strong>${this.i18n.saveToWidget || 'Save to Widget'}</strong>
                                    <span>${this.i18n.saveToWidgetDesc || 'Update the widget template. All instances will be affected.'}</span>
                                </div>
                            </button>
                            <button type="button" class="ewb-save-option" data-mode="instance">
                                <div class="ewb-save-option-icon">
                                    <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="3" width="18" height="18" rx="2"/>
                                        <circle cx="12" cy="12" r="4"/>
                                    </svg>
                                </div>
                                <div class="ewb-save-option-content">
                                    <strong>${this.i18n.saveToInstance || 'Save to This Instance'}</strong>
                                    <span>${this.i18n.saveToInstanceDesc || 'Only this widget instance will be affected.'}</span>
                                </div>
                            </button>
                        </div>
                    </div>
                    <div class="ewb-save-modal-footer">
                        <button type="button" class="ewb-save-modal-cancel">
                            ${this.i18n.cancel || 'Cancel'}
                        </button>
                    </div>
                </div>
            `;

            // Add styles
            this.addModalStyles();

            // Add event listeners
            this.modal.querySelector('.ewb-save-modal-overlay').addEventListener('click', () => this.hideModal());
            this.modal.querySelector('.ewb-save-modal-close').addEventListener('click', () => this.hideModal());
            this.modal.querySelector('.ewb-save-modal-cancel').addEventListener('click', () => this.hideModal());

            this.modal.querySelectorAll('.ewb-save-option').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    const mode = e.currentTarget.dataset.mode;
                    this.handleSaveChoice(mode);
                });
            });

            document.body.appendChild(this.modal);
        }

        /**
         * Add modal styles
         */
        addModalStyles() {
            const style = document.createElement('style');
            style.textContent = `
                .ewb-save-modal {
                    display: none;
                    position: fixed;
                    inset: 0;
                    z-index: 100000;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
                }

                .ewb-save-modal.ewb-save-modal-visible {
                    display: flex;
                    align-items: center;
                    justify-content: center;
                }

                .ewb-save-modal-overlay {
                    position: absolute;
                    inset: 0;
                    background: rgba(0, 0, 0, 0.6);
                    animation: ewb-fade-in 0.2s ease;
                }

                .ewb-save-modal-content {
                    position: relative;
                    background: #fff;
                    border-radius: 8px;
                    box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
                    width: 100%;
                    max-width: 480px;
                    margin: 20px;
                    animation: ewb-slide-up 0.3s ease;
                }

                .ewb-save-modal-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 16px 20px;
                    border-bottom: 1px solid #e5e7eb;
                }

                .ewb-save-modal-header h3 {
                    margin: 0;
                    font-size: 18px;
                    font-weight: 600;
                    color: #1f2937;
                }

                .ewb-save-modal-close {
                    background: none;
                    border: none;
                    font-size: 24px;
                    color: #9ca3af;
                    cursor: pointer;
                    padding: 0;
                    line-height: 1;
                }

                .ewb-save-modal-close:hover {
                    color: #ef4444;
                }

                .ewb-save-modal-body {
                    padding: 20px;
                }

                .ewb-save-modal-description {
                    margin: 0 0 16px 0;
                    color: #6b7280;
                    font-size: 14px;
                }

                .ewb-save-options {
                    display: flex;
                    flex-direction: column;
                    gap: 12px;
                }

                .ewb-save-option {
                    display: flex;
                    align-items: flex-start;
                    gap: 16px;
                    padding: 16px;
                    background: #f9fafb;
                    border: 2px solid #e5e7eb;
                    border-radius: 8px;
                    cursor: pointer;
                    text-align: left;
                    transition: all 0.15s ease;
                }

                .ewb-save-option:hover {
                    background: #eff6ff;
                    border-color: #3b82f6;
                }

                .ewb-save-option-icon {
                    flex-shrink: 0;
                    color: #3b82f6;
                }

                .ewb-save-option-content {
                    flex: 1;
                }

                .ewb-save-option-content strong {
                    display: block;
                    font-size: 15px;
                    font-weight: 600;
                    color: #1f2937;
                    margin-bottom: 4px;
                }

                .ewb-save-option-content span {
                    display: block;
                    font-size: 13px;
                    color: #6b7280;
                    line-height: 1.4;
                }

                .ewb-save-modal-footer {
                    display: flex;
                    justify-content: flex-end;
                    padding: 16px 20px;
                    border-top: 1px solid #e5e7eb;
                    background: #f9fafb;
                    border-radius: 0 0 8px 8px;
                }

                .ewb-save-modal-cancel {
                    padding: 8px 16px;
                    background: #fff;
                    border: 1px solid #d1d5db;
                    border-radius: 6px;
                    font-size: 14px;
                    color: #374151;
                    cursor: pointer;
                    transition: all 0.15s ease;
                }

                .ewb-save-modal-cancel:hover {
                    background: #f3f4f6;
                    border-color: #9ca3af;
                }

                @keyframes ewb-fade-in {
                    from { opacity: 0; }
                    to { opacity: 1; }
                }

                @keyframes ewb-slide-up {
                    from {
                        opacity: 0;
                        transform: translateY(20px);
                    }
                    to {
                        opacity: 1;
                        transform: translateY(0);
                    }
                }

                /* Saving state */
                .ewb-save-modal.ewb-saving .ewb-save-option {
                    pointer-events: none;
                    opacity: 0.6;
                }

                .ewb-save-modal.ewb-saving .ewb-save-option.ewb-saving-active {
                    opacity: 1;
                    border-color: #3b82f6;
                    background: #eff6ff;
                }

                .ewb-save-modal.ewb-saving .ewb-save-option.ewb-saving-active::after {
                    content: '';
                    position: absolute;
                    top: 50%;
                    right: 16px;
                    width: 20px;
                    height: 20px;
                    margin-top: -10px;
                    border: 2px solid #3b82f6;
                    border-top-color: transparent;
                    border-radius: 50%;
                    animation: ewb-spin 0.8s linear infinite;
                }

                @keyframes ewb-spin {
                    to { transform: rotate(360deg); }
                }
            `;
            document.head.appendChild(style);
        }

        /**
         * Show the save modal
         *
         * @returns {Promise} Resolves with save mode or rejects on cancel
         */
        showModal() {
            return new Promise((resolve, reject) => {
                this._modalResolve = resolve;
                this._modalReject = reject;
                this.modal.classList.add('ewb-save-modal-visible');
            });
        }

        /**
         * Hide the save modal
         */
        hideModal() {
            this.modal.classList.remove('ewb-save-modal-visible', 'ewb-saving');
            this.modal.querySelectorAll('.ewb-save-option').forEach(btn => {
                btn.classList.remove('ewb-saving-active');
            });

            if (this._modalReject) {
                this._modalReject(new Error('User cancelled'));
                this._modalResolve = null;
                this._modalReject = null;
            }
        }

        /**
         * Handle save choice
         *
         * @param {string} mode 'widget' or 'instance'
         */
        async handleSaveChoice(mode) {
            const button = this.modal.querySelector(`[data-mode="${mode}"]`);

            this.modal.classList.add('ewb-saving');
            button.classList.add('ewb-saving-active');

            try {
                await this.visualEditor.save(mode);

                // Success - close modal
                this.modal.classList.remove('ewb-saving');
                this.modal.classList.remove('ewb-save-modal-visible');

                if (this._modalResolve) {
                    this._modalResolve(mode);
                    this._modalResolve = null;
                    this._modalReject = null;
                }

                this.showToast(this.i18n.saved || 'Changes saved successfully!', 'success');

                // Clear preview styles since they're now saved
                this.clearPreviewStyles();

            } catch (error) {
                this.modal.classList.remove('ewb-saving');
                button.classList.remove('ewb-saving-active');

                this.showToast(error.message || this.i18n.error || 'Error saving changes', 'error');
            }
        }

        /**
         * Show a toast notification
         *
         * @param {string} message Message to show
         * @param {string} type 'success', 'error', or 'info'
         */
        showToast(message, type = 'info') {
            const toast = document.createElement('div');
            toast.className = `ewb-toast ewb-toast-${type}`;
            toast.textContent = message;
            document.body.appendChild(toast);

            setTimeout(() => {
                toast.classList.add('ewb-toast-fadeout');
                setTimeout(() => toast.remove(), 300);
            }, 3000);
        }

        /**
         * Prompt user to save if there are unsaved changes
         *
         * @returns {Promise<boolean>} True if saved or no changes, false if cancelled
         */
        async promptSaveIfNeeded() {
            if (!this.visualEditor.hasChanges()) {
                return true;
            }

            try {
                await this.showModal();
                return true;
            } catch {
                return false;
            }
        }

        /**
         * Destroy the save manager
         */
        destroy() {
            if (this.modal) {
                this.modal.remove();
            }
            if (this.previewStyleTag) {
                this.previewStyleTag.remove();
            }
        }
    }

    // Export
    window.EWBSaveManager = EWBSaveManager;

})(window, document);
