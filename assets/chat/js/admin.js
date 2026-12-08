/**
 * WPOS Admin Settings
 *
 * Handles license validation and settings page functionality.
 */

(function($) {
    'use strict';

    $(document).ready(function() {
        var $validateBtn = $('#wpos-validate-license');
        var $licenseInput = $('#wpos_license_key');
        var $statusEl = $('#wpos-license-status');

        /**
         * Validate license key
         */
        $validateBtn.on('click', function() {
            var licenseKey = $licenseInput.val().trim();

            if (!licenseKey) {
                showStatus('error', 'Please enter a license key');
                return;
            }

            // Show loading state
            $validateBtn.prop('disabled', true).text(wposAdmin.strings.validating);
            $statusEl.removeClass('valid error').html('<span class="spinner is-active"></span>');

            // Call REST API
            $.ajax({
                url: wposAdmin.restUrl + wposAdmin.restNamespace + '/validate-license',
                method: 'POST',
                headers: {
                    'X-WP-Nonce': wposAdmin.nonce,
                    'Content-Type': 'application/json'
                },
                data: JSON.stringify({
                    license_key: licenseKey
                }),
                success: function(response) {
                    if (response.valid) {
                        showStatus('valid', wposAdmin.strings.valid);
                    } else {
                        showStatus('error', response.message || wposAdmin.strings.invalid);
                    }
                },
                error: function(xhr) {
                    var message;
                    if (xhr.status === 0) {
                        message = 'Could not reach the REST API. Check that no security plugin is blocking it.';
                    } else {
                        try {
                            var response = JSON.parse(xhr.responseText);
                            message = response.message || response.data?.message || 'Validation failed (HTTP ' + xhr.status + ')';
                        } catch (e) {
                            message = 'Your site returned an invalid response (HTTP ' + xhr.status + '). A security plugin, firewall, or server error may be interfering with the REST API.';
                        }
                    }
                    showStatus('error', message);
                },
                complete: function() {
                    $validateBtn.prop('disabled', false).text('Validate');
                }
            });
        });

        /**
         * Show status message
         */
        function showStatus(type, message) {
            var icon = type === 'valid' ? 'dashicons-yes-alt' : 'dashicons-warning';
            var className = type === 'valid' ? 'valid' : 'error';

            $statusEl
                .removeClass('valid error')
                .addClass(className)
                .html('<span class="dashicons ' + icon + '"></span> ' + escapeHtml(message));
        }

        /**
         * Escape HTML
         */
        function escapeHtml(text) {
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        /**
         * Toggle password visibility
         */
        $licenseInput.on('focus', function() {
            if ($(this).attr('type') === 'password' && $(this).val() === '') {
                $(this).attr('type', 'text');
            }
        }).on('blur', function() {
            if ($(this).val() === '') {
                $(this).attr('type', 'password');
            }
        });
    });

})(jQuery);
