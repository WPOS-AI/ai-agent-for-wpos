(function($) {
    'use strict';

    var API = wposSeo.restUrl;
    var nonce = wposSeo.nonce;

    function apiGet(endpoint) {
        return $.ajax({
            url: API + endpoint,
            method: 'GET',
            headers: { 'X-WP-Nonce': nonce }
        });
    }

    function setScoreRing(id, value) {
        var $card = $(id);
        var $ring = $card.find('.score-ring');
        var $val = $card.find('.score-value');
        if (value === null || value === undefined) {
            $val.text('--');
            return;
        }
        $val.text(Math.round(value));
        $ring.removeClass('good ok bad');
        if (value >= 70) $ring.addClass('good');
        else if (value >= 40) $ring.addClass('ok');
        else $ring.addClass('bad');
    }

    function esc(val) {
        return $('<span>').text(val === null || val === undefined ? '--' : val).html();
    }

    function statCard(value, label) {
        return '<div class="seo-stat"><div class="seo-stat-value">' + esc(value) + '</div><div class="seo-stat-label">' + esc(label) + '</div></div>';
    }

    function renderStats(data) {
        // Scores
        setScoreRing('#card-seo-score', data.avg_seo_score);
        setScoreRing('#card-aeo-score', data.avg_aeo_score);
        setScoreRing('#card-readability-score', data.avg_readability_score);

        // Content stats
        $('#content-stats').html('<div class="seo-stat-grid">' +
            statCard(data.total_posts, 'Total Posts') +
            statCard(data.posts_with_meta, 'With SEO Meta') +
            statCard(data.posts_without_meta, 'Without Meta') +
            statCard(data.posts_missing_meta, 'Incomplete Meta') +
            '</div>');

        // Schema coverage
        var missingSchema = (parseInt(data.total_posts, 10) || 0) - (parseInt(data.schema_coverage, 10) || 0);
        $('#schema-content').html('<div class="seo-stat-grid">' +
            statCard(data.schema_coverage, 'Posts with Schema') +
            statCard(missingSchema, 'Missing Schema') +
            '</div>');

        // Links
        $('#links-content').html('<div class="seo-stat-grid">' +
            statCard(data.internal_links, 'Internal Links') +
            statCard(data.external_links, 'External Links') +
            '</div>');

        // Entities
        $('#entities-content').html(statCard(data.entity_count, 'Entities Tracked'));

        // Redirects
        $('#redirects-content').html(statCard(data.redirect_count, 'Active Redirects'));
    }

    function showError(message) {
        var html = '<p>' + $('<span>').text(message).html() + '</p>';
        $('#content-stats, #schema-content, #links-content, #entities-content, #redirects-content').html(html);
        // Reset score rings to show no data
        setScoreRing('#card-seo-score', null);
        setScoreRing('#card-aeo-score', null);
        setScoreRing('#card-readability-score', null);
    }

    // Load dashboard data
    apiGet('/seo/dashboard').done(function(data) {
        renderStats(data);
    }).fail(function() {
        showError('Failed to load SEO data.');
    });

    /* Audit result panel — shown under the page header when an audit
       finishes, so the click is never silent. `items` is a list of
       { title, ok } for every post the audit looked at. */
    function renderAuditResult(items, emptyMessage) {
        $('#seo-audit-result').remove();
        var failed = items.filter(function(i) { return !i.ok; }).length;
        var html = '<div class="seo-section" id="seo-audit-result">';
        if (!items.length) {
            html += '<h2>Audit complete</h2><p>' + esc(emptyMessage) + '</p>';
        } else {
            html += '<h2>Audit complete</h2>';
            html += '<p>' + esc((items.length - failed) + ' of ' + items.length + ' posts analyzed' +
                (failed ? ', ' + failed + ' failed.' : '.') + ' Scores above are updated.') + '</p>';
            html += '<ul style="margin:8px 0 0 18px;list-style:disc;">';
            items.forEach(function(i) {
                html += '<li>' + esc(i.title) + ' — ' + (i.ok ? 'analyzed' : '<strong>failed</strong>') + '</li>';
            });
            html += '</ul>';
        }
        html += '</div>';
        $('.wpos-seo .seo-header').after(html);
    }

    // Run Site Audit button
    $('#wpos-seo-audit').on('click', function() {
        var $btn = $(this);
        var idleHtml = '<span class="dashicons dashicons-search"></span> Run Site Audit';
        $btn.prop('disabled', true).text('Running audit...');
        $('#seo-audit-result').remove();

        // Get posts needing audit, then analyze sequentially to avoid server overload
        apiGet('/seo/audit-queue?per_page=20').done(function(data) {
            if (!data || !data.length) {
                $btn.prop('disabled', false).html(idleHtml);
                renderAuditResult([], 'No posts need auditing. All posts have SEO metadata.');
                return;
            }
            var queue = data.slice();
            var total = queue.length;
            var results = [];
            function processNext() {
                if (queue.length === 0) {
                    // All done — reload dashboard
                    apiGet('/seo/dashboard').done(function(freshData) {
                        renderStats(freshData);
                    });
                    $btn.prop('disabled', false).html(idleHtml);
                    renderAuditResult(results);
                    return;
                }
                var item = queue.shift();
                var postId = item.ID || item.object_id;
                var title = item.post_title || item.title || ('Post #' + postId);
                $btn.text('Auditing ' + (total - queue.length) + '/' + total + '...');
                $.ajax({
                    url: API + '/seo/analyze/' + postId,
                    method: 'POST',
                    headers: { 'X-WP-Nonce': nonce }
                }).done(function() {
                    results.push({ title: title, ok: true });
                }).fail(function() {
                    results.push({ title: title, ok: false });
                }).always(function() {
                    processNext();
                });
            }
            processNext();
        }).fail(function() {
            $btn.prop('disabled', false).html(idleHtml);
            showError('Failed to start audit.');
        });
    });

})(jQuery);
