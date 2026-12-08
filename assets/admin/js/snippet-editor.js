/**
 * Snippet Editor JavaScript
 * Handles Monaco editor integration and AJAX operations
 */
(function($) {
    'use strict';

    // Monaco editor instance
    let editor = null;
    let validationTimeout = null;

    // Language mappings for Monaco
    const languageMap = {
        'php': 'php',
        'javascript': 'javascript',
        'css': 'css'
    };

    // Hook descriptions
    const hookDescriptions = {
        // Frontend
        'wp_head': 'Fires in the head section of the front-end',
        'wp_footer': 'Fires before the closing body tag',
        'wp_enqueue_scripts': 'Fires when scripts and styles are enqueued',
        'wp_body_open': 'Fires right after the opening body tag',
        'get_header': 'Fires before the header template is loaded',
        'get_footer': 'Fires before the footer template is loaded',
        // Admin
        'admin_head': 'Fires in the head section of admin pages',
        'admin_footer': 'Fires in the footer of admin pages',
        'admin_enqueue_scripts': 'Fires when admin scripts are enqueued',
        'admin_init': 'Fires on admin initialization',
        'admin_notices': 'Fires to display admin notices',
        // Core
        'init': 'Fires after WordPress is fully loaded',
        'wp_loaded': 'Fires once WP, plugins, and theme are loaded',
        'plugins_loaded': 'Fires after all plugins are loaded',
        'after_setup_theme': 'Fires after the theme is loaded',
        'shutdown': 'Fires on script shutdown',
        // Content
        'the_content': 'Filter for post content',
        'the_title': 'Filter for post title',
        'wp_insert_post': 'Fires after a post is saved',
        'save_post': 'Fires when a post is saved',
        'delete_post': 'Fires before a post is deleted',
        // Login
        'login_head': 'Fires in the login page head',
        'login_footer': 'Fires in the login page footer',
        'wp_login': 'Fires after user login',
        'wp_logout': 'Fires after user logout'
    };

    /**
     * Initialize Monaco Editor
     */
    function initMonacoEditor() {
        if (typeof window.ewbSnippetData === 'undefined') {
            console.error('Snippet data not available');
            return;
        }

        const container = document.getElementById('ewb-monaco-editor');
        if (!container) {
            console.error('Monaco container not found');
            return;
        }

        // Check if Monaco is available
        if (typeof monaco === 'undefined') {
            // Monaco not loaded yet, wait for it
            loadMonaco(function() {
                createEditor(container);
            });
        } else {
            createEditor(container);
        }
    }

    /**
     * Load Monaco editor
     */
    function loadMonaco(callback) {
        if (typeof window.wposEwb === 'undefined' || !window.wposEwb.monacoBase) {
            console.error('Monaco base path not configured');
            return;
        }

        // Save existing AMD define
        const existingDefine = window.define;
        const existingRequire = window.require;

        // Create Monaco require config
        window.require = { paths: { 'vs': window.wposEwb.monacoBase + '/vs' } };

        // Load Monaco loader
        const script = document.createElement('script');
        script.src = window.wposEwb.monacoBase + '/vs/loader.js';
        script.onload = function() {
            window.require(['vs/editor/editor.main'], function() {
                // Restore AMD define if it existed
                if (existingDefine) {
                    window.define = existingDefine;
                }
                callback();
            });
        };
        document.head.appendChild(script);
    }

    /**
     * Create the Monaco editor instance
     */
    function createEditor(container) {
        const language = languageMap[window.ewbSnippetData.language] || 'php';
        // Skip the language workers the package does not ship (editor.js).
        if (window.EWB && typeof window.EWB.disableUnshippedLanguageServices === 'function') {
            window.EWB.disableUnshippedLanguageServices(monaco);
        }

        editor = monaco.editor.create(container, {
            value: window.ewbSnippetData.code || getDefaultCode(language),
            language: language,
            theme: 'vs-dark',
            automaticLayout: true,
            minimap: { enabled: false },
            scrollBeyondLastLine: false,
            fontSize: 14,
            lineNumbers: 'on',
            renderLineHighlight: 'line',
            tabSize: 4,
            insertSpaces: true,
            wordWrap: 'on',
            folding: true,
            lineDecorationsWidth: 10,
            scrollbar: {
                vertical: 'auto',
                horizontal: 'auto'
            }
        });

        // Sync code to hidden textarea on change
        editor.onDidChangeModelContent(function() {
            $('#snippet-code').val(editor.getValue());

            // Debounced validation
            clearTimeout(validationTimeout);
            validationTimeout = setTimeout(function() {
                validateCodeQuiet();
            }, 1000);
        });

        // Initial sync
        $('#snippet-code').val(editor.getValue());
    }

    /**
     * Get default code template for language
     */
    function getDefaultCode(language) {
        switch (language) {
            case 'php':
                return '// Your PHP code here\n// Note: Do not include <?php opening tag\n\n';
            case 'javascript':
                return '// Your JavaScript code here\n\n(function() {\n    \'use strict\';\n    \n    // Your code\n    \n})();\n';
            case 'css':
                return '/* Your CSS styles here */\n\n';
            default:
                return '';
        }
    }

    /**
     * Change editor language
     */
    function changeLanguage(newLanguage) {
        if (!editor) return;

        const monacoLanguage = languageMap[newLanguage] || 'php';
        monaco.editor.setModelLanguage(editor.getModel(), monacoLanguage);

        // Update language note
        const notes = {
            'php': 'PHP code is validated for dangerous functions before saving.',
            'javascript': 'JavaScript will be wrapped in a script tag when output.',
            'css': 'CSS will be wrapped in a style tag when output.'
        };
        $('#ewb-language-note').text(notes[newLanguage] || '');
    }

    /**
     * Validate code silently (no UI notification unless errors)
     */
    function validateCodeQuiet() {
        const code = editor ? editor.getValue() : $('#snippet-code').val();
        const language = $('input[name="language"]:checked').val();

        if (!code.trim()) {
            hideValidation();
            return;
        }

        $.ajax({
            url: window.ewbSnippetData.restUrl + '/validate',
            method: 'POST',
            headers: {
                'X-WP-Nonce': window.ewbSnippetData.restNonce
            },
            data: JSON.stringify({
                code: code,
                language: language
            }),
            contentType: 'application/json',
            success: function(response) {
                if (response.valid) {
                    hideValidation();
                } else {
                    showValidation(false, response.errors || [], response.warnings || []);
                }
            },
            error: function() {
                // Silently fail for quiet validation
            }
        });
    }

    /**
     * Validate code with explicit user feedback
     */
    function validateCode() {
        const code = editor ? editor.getValue() : $('#snippet-code').val();
        const language = $('input[name="language"]:checked').val();

        if (!code.trim()) {
            showNotice('error', 'Please enter some code to validate.');
            return;
        }

        $('#ewb-validate-code').prop('disabled', true).text('Validating...');

        $.ajax({
            url: window.ewbSnippetData.restUrl + '/validate',
            method: 'POST',
            headers: {
                'X-WP-Nonce': window.ewbSnippetData.restNonce
            },
            data: JSON.stringify({
                code: code,
                language: language
            }),
            contentType: 'application/json',
            success: function(response) {
                showValidation(response.valid, response.errors || [], response.warnings || []);
            },
            error: function(xhr) {
                const message = xhr.responseJSON?.message || 'Validation failed';
                showNotice('error', message);
            },
            complete: function() {
                $('#ewb-validate-code').prop('disabled', false).html(
                    '<span class="dashicons dashicons-yes-alt"></span> Validate'
                );
            }
        });
    }

    /**
     * Show validation results
     */
    function showValidation(valid, errors, warnings) {
        const $results = $('#ewb-validation-results');
        const $icon = $results.find('.ewb-validation-icon');
        const $title = $results.find('.ewb-validation-title');
        const $messages = $results.find('.ewb-validation-messages');

        $results.removeClass('valid invalid warning').show();
        $messages.empty();

        if (valid && warnings.length === 0) {
            $results.addClass('valid');
            $icon.html('<span class="dashicons dashicons-yes-alt"></span>');
            $title.text('Code is valid');
        } else if (valid && warnings.length > 0) {
            $results.addClass('warning');
            $icon.html('<span class="dashicons dashicons-warning"></span>');
            $title.text('Code has warnings');
            warnings.forEach(function(warning) {
                $messages.append('<div class="ewb-validation-warning">' + escapeHtml(warning) + '</div>');
            });
        } else {
            $results.addClass('invalid');
            $icon.html('<span class="dashicons dashicons-dismiss"></span>');
            $title.text('Code has errors');
            errors.forEach(function(error) {
                $messages.append('<div class="ewb-validation-error">' + escapeHtml(error) + '</div>');
            });
            if (warnings.length > 0) {
                warnings.forEach(function(warning) {
                    $messages.append('<div class="ewb-validation-warning">' + escapeHtml(warning) + '</div>');
                });
            }
        }
    }

    /**
     * Hide validation results
     */
    function hideValidation() {
        $('#ewb-validation-results').hide();
    }

    /**
     * Show execution type fields
     */
    function showExecutionFields(type) {
        $('#ewb-hook-settings, #ewb-shortcode-info, #ewb-manual-info').hide();

        switch (type) {
            case 'global':
                $('#ewb-hook-settings').show();
                break;
            case 'shortcode':
                $('#ewb-shortcode-info').show();
                break;
            case 'manual':
                $('#ewb-manual-info').show();
                break;
        }
    }

    /**
     * Update hook description
     */
    function updateHookDescription() {
        const hook = $('#hook-name').val();
        const description = hookDescriptions[hook] || '';
        $('#ewb-hook-description').text(description);
    }

    /**
     * Save snippet
     */
    function saveSnippet(e) {
        e.preventDefault();

        const $form = $('#ewb-snippet-form');
        const $button = $('#ewb-save-snippet');
        const isNew = window.ewbSnippetData.isNew;

        // Sync editor to textarea
        if (editor) {
            $('#snippet-code').val(editor.getValue());
        }

        // Gather form data
        const data = {
            name: $('#snippet-name').val(),
            title: $('#snippet-title').val(),
            description: $('#snippet-description').val(),
            language: $('input[name="language"]:checked').val(),
            code: $('#snippet-code').val(),
            execution_type: $('#execution-type').val(),
            hook_name: $('#hook-name').val(),
            hook_priority: parseInt($('#hook-priority').val()) || 10,
            is_active: $('input[name="is_active"]').is(':checked') ? 1 : 0
        };

        // Validate required fields
        if (!data.name || !data.title || !data.code) {
            showNotice('error', 'Please fill in all required fields.');
            return;
        }

        // Validate hook for global execution
        if (data.execution_type === 'global' && !data.hook_name) {
            showNotice('error', 'Please select a WordPress hook for global execution.');
            return;
        }

        $button.prop('disabled', true).text('Saving...');

        const url = isNew
            ? window.ewbSnippetData.restUrl
            : window.ewbSnippetData.restUrl + '/' + window.ewbSnippetData.snippetId;

        const method = isNew ? 'POST' : 'PUT';

        $.ajax({
            url: url,
            method: method,
            headers: {
                'X-WP-Nonce': window.ewbSnippetData.restNonce
            },
            data: JSON.stringify(data),
            contentType: 'application/json',
            success: function(response) {
                showNotice('success', isNew ? 'Snippet created successfully!' : 'Snippet saved successfully!');

                if (isNew && response.id) {
                    // Redirect to edit page
                    window.location.href = window.ewbSnippetData.listUrl + '&saved=1';
                }
            },
            error: function(xhr) {
                const message = xhr.responseJSON?.message || 'Failed to save snippet';
                showNotice('error', message);
            },
            complete: function() {
                $button.prop('disabled', false).text(isNew ? 'Create Snippet' : 'Update Snippet');
            }
        });
    }

    /**
     * Delete snippet
     */
    function deleteSnippet() {
        if (!confirm('Are you sure you want to delete this snippet? This cannot be undone.')) {
            return;
        }

        const $button = $('#ewb-delete-snippet');
        $button.prop('disabled', true).text('Deleting...');

        $.ajax({
            url: window.ewbSnippetData.restUrl + '/' + window.ewbSnippetData.snippetId,
            method: 'DELETE',
            headers: {
                'X-WP-Nonce': window.ewbSnippetData.restNonce
            },
            success: function() {
                window.location.href = window.ewbSnippetData.listUrl + '?deleted=1';
            },
            error: function(xhr) {
                const message = xhr.responseJSON?.message || 'Failed to delete snippet';
                showNotice('error', message);
                $button.prop('disabled', false).text('Delete');
            }
        });
    }

    /**
     * Clear error count
     */
    function clearErrors() {
        $.ajax({
            url: window.ewbSnippetData.restUrl + '/' + window.ewbSnippetData.snippetId + '/toggle',
            method: 'POST',
            headers: {
                'X-WP-Nonce': window.ewbSnippetData.restNonce
            },
            data: JSON.stringify({
                active: $('input[name="is_active"]').is(':checked')
            }),
            contentType: 'application/json',
            success: function() {
                $('.ewb-error-info').fadeOut();
                showNotice('success', 'Error count cleared.');
            },
            error: function(xhr) {
                const message = xhr.responseJSON?.message || 'Failed to clear errors';
                showNotice('error', message);
            }
        });
    }

    /**
     * Format code (basic)
     */
    function formatCode() {
        if (!editor) return;

        // Use Monaco's built-in formatting
        editor.getAction('editor.action.formatDocument').run();
    }

    /**
     * Show admin notice
     */
    function showNotice(type, message) {
        const $container = $('#ewb-snippet-notices');
        const cssClass = type === 'success' ? 'notice-success' : 'notice-error';

        $container.html(
            '<div class="notice ' + cssClass + ' is-dismissible">' +
            '<p>' + escapeHtml(message) + '</p>' +
            '<button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss</span></button>' +
            '</div>'
        );

        // Scroll to top to show notice
        $('html, body').animate({ scrollTop: 0 }, 300);

        // Auto-dismiss after 5 seconds for success
        if (type === 'success') {
            setTimeout(function() {
                $container.find('.notice').fadeOut(function() {
                    $(this).remove();
                });
            }, 5000);
        }

        // Make dismiss button work
        $container.find('.notice-dismiss').on('click', function() {
            $(this).parent().fadeOut(function() {
                $(this).remove();
            });
        });
    }

    /**
     * Escape HTML entities
     */
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    /**
     * Toggle snippet active status (list page)
     */
    function toggleSnippetList(snippetId, currentActive) {
        const $button = $('.ewb-toggle-snippet[data-id="' + snippetId + '"]');
        // jQuery .data() turns data-active="1" into the number 1.
        const newActive = String(currentActive) !== '1';

        $button.prop('disabled', true);

        $.ajax({
            url: getRestUrl() + '/' + snippetId + '/toggle',
            method: 'POST',
            headers: {
                'X-WP-Nonce': getRestNonce()
            },
            data: JSON.stringify({ active: newActive }),
            contentType: 'application/json',
            success: function() {
                // Update button
                $button.data('active', newActive ? '1' : '0');
                $button.text(newActive ? 'Deactivate' : 'Activate');

                // Update status badge
                const $row = $button.closest('tr');
                const $status = $row.find('.column-status span');
                if (newActive) {
                    $status.removeClass('ewb-status-inactive').addClass('ewb-status-active')
                           .css({ background: '#46b450', color: '#fff' }).text('Active');
                } else {
                    $status.removeClass('ewb-status-active').addClass('ewb-status-inactive')
                           .css({ background: '#ccc', color: '#666' }).text('Inactive');
                }
            },
            error: function(xhr) {
                alert(xhr.responseJSON?.message || 'Failed to toggle snippet');
            },
            complete: function() {
                $button.prop('disabled', false);
            }
        });
    }

    /**
     * Duplicate snippet (list page)
     */
    function duplicateSnippetList(snippetId) {
        const $button = $('.ewb-duplicate-snippet[data-id="' + snippetId + '"]');
        $button.prop('disabled', true).text('Duplicating...');

        $.ajax({
            url: getRestUrl() + '/' + snippetId + '/duplicate',
            method: 'POST',
            headers: {
                'X-WP-Nonce': getRestNonce()
            },
            success: function() {
                window.location.href = window.location.href.split('?')[0] + '?page=wpos-snippets&duplicated=1';
            },
            error: function(xhr) {
                alert(xhr.responseJSON?.message || 'Failed to duplicate snippet');
                $button.prop('disabled', false).text('Duplicate');
            }
        });
    }

    /**
     * Delete snippet (list page)
     */
    function deleteSnippetList(snippetId) {
        if (!confirm('Are you sure you want to delete this snippet? This cannot be undone.')) {
            return;
        }

        const $button = $('.ewb-delete-snippet[data-id="' + snippetId + '"]');
        $button.prop('disabled', true).text('Deleting...');

        $.ajax({
            url: getRestUrl() + '/' + snippetId,
            method: 'DELETE',
            headers: {
                'X-WP-Nonce': getRestNonce()
            },
            success: function() {
                $button.closest('tr').fadeOut(function() {
                    $(this).remove();
                    // Check if table is empty
                    if ($('.ewb-snippets-table tbody tr').length === 0) {
                        window.location.reload();
                    }
                });
            },
            error: function(xhr) {
                alert(xhr.responseJSON?.message || 'Failed to delete snippet');
                $button.prop('disabled', false).text('Delete');
            }
        });
    }

    /**
     * Delete every unreadable switched-off snippet (list page, PG-100).
     * Lists first (dry run), then deletes after a confirm.
     */
    function deleteUnreadableSnippets($button) {
        const url = getRestUrl() + '/unreadable/delete';
        const headers = { 'X-WP-Nonce': getRestNonce() };

        $button.prop('disabled', true);
        $.ajax({
            url: url,
            method: 'POST',
            headers: headers,
            data: JSON.stringify({ dry_run: true }),
            contentType: 'application/json',
            success: function(preview) {
                const names = (preview.snippets || []).map(function(s) { return '#' + s.id + ' ' + s.title; });
                if (names.length === 0) {
                    window.location.reload();
                    return;
                }
                if (!confirm('Delete these ' + names.length + ' switched-off snippets whose code can\'t be read? This cannot be undone.\n\n' + names.join('\n'))) {
                    $button.prop('disabled', false);
                    return;
                }
                $.ajax({
                    url: url,
                    method: 'POST',
                    headers: headers,
                    data: JSON.stringify({ dry_run: false }),
                    contentType: 'application/json',
                    success: function() {
                        window.location.reload();
                    },
                    error: function(xhr) {
                        alert(xhr.responseJSON?.message || 'Failed to delete the snippets');
                        $button.prop('disabled', false);
                    }
                });
            },
            error: function(xhr) {
                alert(xhr.responseJSON?.message || 'Failed to list the snippets');
                $button.prop('disabled', false);
            }
        });
    }

    /**
     * Get REST URL for list page
     */
    function getRestUrl() {
        if (typeof window.ewbSnippetData !== 'undefined' && window.ewbSnippetData.restUrl) {
            return window.ewbSnippetData.restUrl;
        }
        // Both snippet screens print ewbSnippetData (with the REST URL built
        // from the plugin's namespace in PHP); nothing to call without it.
        return '';
    }

    /**
     * Get REST nonce for list page
     */
    function getRestNonce() {
        if (typeof window.ewbSnippetData !== 'undefined' && window.ewbSnippetData.restNonce) {
            return window.ewbSnippetData.restNonce;
        }
        // Fallback
        return wpApiSettings?.nonce || '';
    }

    /**
     * Initialize on document ready
     */
    $(document).ready(function() {
        // Initialize Monaco editor (if on editor page)
        if ($('#ewb-monaco-editor').length) {
            initMonacoEditor();
        }

        // Language selector change
        $('input[name="language"]').on('change', function() {
            changeLanguage($(this).val());
            $('.ewb-language-option').removeClass('selected');
            $(this).closest('.ewb-language-option').addClass('selected');
        });

        // Execution type change
        $('#execution-type').on('change', function() {
            showExecutionFields($(this).val());
        });

        // Hook selection change
        $('#hook-name').on('change', updateHookDescription);

        // Form submit
        $('#ewb-snippet-form').on('submit', saveSnippet);

        // Validate button
        $('#ewb-validate-code').on('click', validateCode);

        // Format button
        $('#ewb-format-code').on('click', formatCode);

        // Delete button (editor page)
        $('#ewb-delete-snippet').on('click', deleteSnippet);

        // Clear errors button
        $('#ewb-clear-errors').on('click', clearErrors);

        // Initialize hook description
        updateHookDescription();

        // List page handlers
        $(document).on('click', '.ewb-toggle-snippet', function() {
            toggleSnippetList($(this).data('id'), $(this).data('active'));
        });

        $(document).on('click', '.ewb-duplicate-snippet', function() {
            duplicateSnippetList($(this).data('id'));
        });

        $(document).on('click', '.ewb-delete-snippet', function() {
            deleteSnippetList($(this).data('id'));
        });

        $(document).on('click', '.ewb-delete-unreadable-snippets', function() {
            deleteUnreadableSnippets($(this));
        });
    });

})(jQuery);
