(function($) {
    'use strict';

    var config = window.wposOptimization || {};
    var restUrl = config.restUrl || '';
    var nonce = config.nonce || '';
    var homeUrl = config.homeUrl || '';
    var currentStrategy = 'mobile';
    var dashboardData = null;
    var isTestRunning = false;

    $(document).ready(function() {
        loadDashboard();
        bindEvents();
    });

    // ========================================================================
    // Data loading
    // ========================================================================

    function loadDashboard() {
        $.ajax({
            url: restUrl + '/optimization/dashboard',
            method: 'GET',
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', nonce);
            },
            success: function(data) {
                dashboardData = data;
                renderPageSpeed(data.pagespeed);
                renderOpportunities(data.pagespeed);
                renderImageStats(data.images);
                renderDatabaseStats(data.database);
                $('#wpos-run-test').prop('disabled', false);
            },
            error: function(xhr) {
                renderError('#pagespeed-content', 'Failed to load dashboard data.');
                renderError('#images-content', 'Failed to load image stats.');
                renderError('#database-content', 'Failed to load database stats.');
                renderError('#opportunities-content', 'Failed to load opportunities.');
                $('#wpos-run-test').prop('disabled', false);
            }
        });
    }

    // ========================================================================
    // Event binding
    // ========================================================================

    function bindEvents() {
        // Strategy tabs
        $(document).on('click', '.strategy-tab', function() {
            var strategy = $(this).data('strategy');
            if (strategy === currentStrategy) return;
            currentStrategy = strategy;
            $('.strategy-tab').removeClass('active');
            $(this).addClass('active');
            if (dashboardData) {
                renderPageSpeed(dashboardData.pagespeed);
                renderOpportunities(dashboardData.pagespeed);
            }
        });

        // Run test button
        $('#wpos-run-test').on('click', function() {
            runPageSpeedTest();
        });

        // Clean transients button
        $(document).on('click', '#clean-transients-btn', function() {
            cleanExpiredTransients();
        });
    }

    // ========================================================================
    // PageSpeed rendering
    // ========================================================================

    function renderPageSpeed(pagespeed) {
        var data = pagespeed ? pagespeed[currentStrategy] : null;
        var $el = $('#pagespeed-content');

        if (!data) {
            $el.html(
                '<div class="no-data">' +
                    '<span class="dashicons dashicons-performance" style="font-size:48px;width:48px;height:48px;color:#c3c4c7;"></span>' +
                    '<p>No performance data available for ' + escHtml(currentStrategy) + '.</p>' +
                    '<button class="button button-primary run-first-test">Run First Test</button>' +
                '</div>'
            );
            $el.find('.run-first-test').on('click', function() { runPageSpeedTest(); });
            return;
        }

        var scores = data.scores || {};
        var cwv = data.core_web_vitals || [];

        // Score cards
        var scoreCategories = [
            { key: 'performance', label: 'Performance' },
            { key: 'accessibility', label: 'Accessibility' },
            { key: 'best-practices', label: 'Best Practices' },
            { key: 'seo', label: 'SEO' }
        ];

        var html = '<div class="score-cards-grid">';
        for (var i = 0; i < scoreCategories.length; i++) {
            var cat = scoreCategories[i];
            var score = scores[cat.key];
            if (score === undefined) score = '-';
            var colorClass = getScoreColorClass(score);
            html += '<div class="score-card">';
            html += '<div class="score-circle ' + colorClass + '">' + escHtml(String(score)) + '</div>';
            html += '<div class="score-label">' + escHtml(cat.label) + '</div>';
            html += '</div>';
        }
        html += '</div>';

        // CWV grid
        if (cwv.length > 0) {
            html += '<div class="cwv-grid">';
            for (var j = 0; j < cwv.length; j++) {
                var metric = cwv[j];
                html += '<div class="cwv-item">';
                html += '<span class="cwv-metric">' + escHtml(metric.metric) + '</span>';
                html += '<span class="cwv-value">';
                html += escHtml(metric.display);
                html += ' <span class="cwv-badge rating-' + escHtml(metric.rating) + '"></span>';
                html += '</span>';
                html += '</div>';
            }
            html += '</div>';
        }

        // Test info
        if (data.tested_at) {
            html += '<div class="pagespeed-test-info">';
            html += '<span>Tested ' + escHtml(timeAgo(data.tested_at)) + '</span>';
            html += '<button class="button button-small" id="run-new-test-btn">Run New Test</button>';
            html += '</div>';
        }

        $el.html(html);

        // Bind run new test button
        $el.find('#run-new-test-btn').on('click', function() { runPageSpeedTest(); });
    }

    // ========================================================================
    // Opportunities rendering
    // ========================================================================

    function renderOpportunities(pagespeed) {
        var data = pagespeed ? pagespeed[currentStrategy] : null;
        var $el = $('#opportunities-content');

        if (!data || !data.opportunities || data.opportunities.length === 0) {
            $el.html('<p style="color:#646970;margin:0;">No optimization opportunities found. Run a test to see suggestions.</p>');
            return;
        }

        var html = '<ul class="opportunities-list">';
        var ops = data.opportunities;
        for (var i = 0; i < ops.length; i++) {
            var op = ops[i];
            var savingsText = '';
            if (op.savings_ms) {
                savingsText = '~' + formatDuration(op.savings_ms) + ' savings';
            } else if (op.savings_bytes) {
                savingsText = '~' + formatBytes(op.savings_bytes) + ' savings';
            }
            html += '<li class="opportunity-item">';
            html += '<div class="opportunity-info">';
            html += '<span class="opportunity-number">' + escHtml(String(i + 1)) + '</span>';
            html += '<span class="opportunity-title">' + escHtml(op.title) + '</span>';
            html += '</div>';
            if (savingsText) {
                html += '<span class="opportunity-savings">' + escHtml(savingsText) + '</span>';
            }
            html += '</li>';
        }
        html += '</ul>';

        $el.html(html);
    }

    // ========================================================================
    // Image stats rendering
    // ========================================================================

    function renderImageStats(images) {
        var $el = $('#images-content');
        if (!images || images.error) {
            renderError('#images-content', (images && images.error) || 'Image data unavailable.');
            return;
        }

        var html = '<div class="stat-cards-grid">';
        html += statCard(images.total, 'Total Images');
        html += statCard(images.optimized, 'Optimized');
        html += statCard(images.unoptimized, 'Unoptimized');
        html += '</div>';

        if (images.bytes_saved > 0) {
            html += '<div class="stat-sub" style="text-align:center;margin-top:12px;">';
            html += escHtml(formatBytes(images.bytes_saved) + ' saved (' + images.savings_percent + '%)');
            html += '</div>';
        }

        if (images.unoptimized > 0) {
            // Optimizing happens in the Command Center's image tool, so the
            // notice links there instead of leaving a dead-end count.
            html += '<div class="db-warning" style="margin-top:16px;">';
            html += '<span class="dashicons dashicons-warning"></span> ';
            html += escHtml(formatNumber(images.unoptimized) + (images.unoptimized === 1 ? ' image is' : ' images are') + ' not optimized yet.');
            html += ' <a class="button button-small" id="optimize-images-btn" href="admin.php?page=wpos">Optimize images</a>';
            html += '</div>';
        }

        $el.html(html);
    }

    // ========================================================================
    // Database stats rendering
    // ========================================================================

    function renderDatabaseStats(db) {
        var $el = $('#database-content');
        if (!db || db.error) {
            renderError('#database-content', (db && db.error) || 'Database data unavailable.');
            return;
        }

        var html = '<div class="stat-cards-grid">';
        html += statCard(formatNumber(db.total_options), 'Options');
        html += statCard(formatNumber(db.autoloaded_count), 'Autoloaded (' + escHtml(formatBytes(db.autoloaded_size_bytes)) + ')');
        html += statCard(formatNumber(db.transient_count), 'Transients');
        html += '</div>';

        if (db.expired_transient_count > 0) {
            html += '<div class="db-warning">';
            html += '<span class="dashicons dashicons-warning"></span> ';
            html += escHtml(formatNumber(db.expired_transient_count) + ' expired transients found.');
            html += ' <button class="button button-small" id="clean-transients-btn">Clean Up</button>';
            html += '</div>';
        }

        if (db.autoloaded_size_bytes > 1000000) {
            html += '<div class="db-warning">';
            html += '<span class="dashicons dashicons-warning"></span> ';
            html += escHtml('Autoloaded data is ' + formatBytes(db.autoloaded_size_bytes) + ' (recommended: < 1 MB).');
            html += '</div>';
        }

        $el.html(html);
    }

    // ========================================================================
    // Actions
    // ========================================================================

    function runPageSpeedTest() {
        if (isTestRunning) return;
        isTestRunning = true;

        var $btn = $('#wpos-run-test');
        var $content = $('#pagespeed-content');
        var $opContent = $('#opportunities-content');

        $btn.prop('disabled', true).text('Testing...');
        $content.html(
            '<div class="loading-placeholder">' +
                '<span class="spinner is-active"></span>' +
                '<p>Running PageSpeed test (' + escHtml(currentStrategy) + ')... This may take 30-60 seconds.</p>' +
            '</div>'
        );
        $opContent.html(
            '<div class="loading-placeholder">' +
                '<span class="spinner is-active"></span>' +
                '<p>Waiting for test results...</p>' +
            '</div>'
        );

        function resetTestState() {
            isTestRunning = false;
            $btn.prop('disabled', false).html('<span class="dashicons dashicons-performance"></span> Run Test');
        }

        $.ajax({
            url: restUrl + '/optimization/pagespeed',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({
                url: homeUrl,
                strategy: currentStrategy
            }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', nonce);
            },
            success: function(data) {
                // Update cache
                if (!dashboardData) dashboardData = { pagespeed: {}, images: null, database: null };
                if (!dashboardData.pagespeed) dashboardData.pagespeed = {};
                dashboardData.pagespeed[currentStrategy] = data;
                renderPageSpeed(dashboardData.pagespeed);
                renderOpportunities(dashboardData.pagespeed);
                resetTestState();
            },
            error: function(xhr) {
                var msg = 'Test failed.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                } else if (xhr.responseJSON && xhr.responseJSON.error) {
                    msg = xhr.responseJSON.error;
                }
                renderError('#pagespeed-content', msg);
                $opContent.html('<p style="color:#646970;margin:0;">Run a test to see suggestions.</p>');
                resetTestState();
            }
        });
    }

    function cleanExpiredTransients() {
        var $btn = $('#clean-transients-btn');
        $btn.prop('disabled', true).text('Cleaning...');

        $.ajax({
            url: restUrl + '/options-cleanup/transients',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ purge_all: false }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', nonce);
            },
            success: function(data) {
                var deletedCount = data.deleted_count || 0;

                // Refresh database section
                $.ajax({
                    url: restUrl + '/optimization/dashboard',
                    method: 'GET',
                    beforeSend: function(xhr) {
                        xhr.setRequestHeader('X-WP-Nonce', nonce);
                    },
                    success: function(refreshed) {
                        dashboardData.database = refreshed.database;
                        renderDatabaseStats(refreshed.database);
                    },
                    error: function() {
                        // Re-enable the button if refresh fails
                        var $newBtn = $('#clean-transients-btn');
                        if ($newBtn.length) {
                            $newBtn.prop('disabled', false).text('Clean Up');
                        }
                    }
                });

                var $section = $('#section-database');
                $section.find('.optimization-notice').remove();
                $section.append(
                    '<div class="optimization-notice success">' +
                        escHtml('Cleaned ' + deletedCount + ' expired transients.') +
                    '</div>'
                );
                setTimeout(function() { $section.find('.optimization-notice').fadeOut(); }, 4000);
            },
            error: function() {
                $btn.prop('disabled', false).text('Clean Up');
            }
        });
    }

    // ========================================================================
    // Helpers
    // ========================================================================

    function statCard(value, label) {
        return '<div class="stat-card">' +
            '<div class="stat-value">' + escHtml(String(value)) + '</div>' +
            '<div class="stat-label">' + escHtml(label) + '</div>' +
            '</div>';
    }

    function renderError(selector, message) {
        $(selector).html('<div class="section-error">' + escHtml(message) + '</div>');
    }

    function getScoreColorClass(score) {
        if (score === '-' || score === undefined) return 'score-none';
        var n = parseInt(score, 10);
        if (isNaN(n)) return 'score-none';
        if (n >= 90) return 'score-good';
        if (n >= 50) return 'score-average';
        return 'score-poor';
    }

    function formatBytes(bytes) {
        if (!bytes || bytes === 0) return '0 B';
        var units = ['B', 'KB', 'MB', 'GB'];
        var i = 0;
        var val = bytes;
        while (val >= 1024 && i < units.length - 1) {
            val /= 1024;
            i++;
        }
        return val.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
    }

    function formatDuration(ms) {
        if (ms >= 1000) {
            return (ms / 1000).toFixed(1) + 's';
        }
        return Math.round(ms) + 'ms';
    }

    function formatNumber(n) {
        if (n === null || n === undefined) return '0';
        return n.toLocaleString();
    }

    function timeAgo(isoStr) {
        if (!isoStr) return '';
        var date = new Date(isoStr);
        if (isNaN(date.getTime())) return '';
        var now = new Date();
        var seconds = Math.floor((now - date) / 1000);

        if (seconds < 0) seconds = 0;
        if (seconds < 60) return 'just now';
        var minutes = Math.floor(seconds / 60);
        if (minutes < 60) return minutes + ' minute' + (minutes !== 1 ? 's' : '') + ' ago';
        var hours = Math.floor(minutes / 60);
        if (hours < 24) return hours + ' hour' + (hours !== 1 ? 's' : '') + ' ago';
        var days = Math.floor(hours / 24);
        return days + ' day' + (days !== 1 ? 's' : '') + ' ago';
    }

    function escHtml(str) {
        if (str === null || str === undefined) return '';
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(String(str)));
        return div.innerHTML;
    }

})(jQuery);
