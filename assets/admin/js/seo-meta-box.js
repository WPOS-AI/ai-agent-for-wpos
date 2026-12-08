(function($) {
    'use strict';

    // Character counters
    function updateCharCount(input, countEl, maxLen) {
        var len = input.val().length;
        countEl.text(len + '/' + maxLen);
        countEl.toggleClass('over-limit', len > maxLen);
    }

    var $title = $('#wpos_seo_meta_title');
    var $titleCount = $('#meta-title-count');
    var $desc = $('#wpos_seo_meta_description');
    var $descCount = $('#meta-desc-count');

    $title.on('input', function() { updateCharCount($title, $titleCount, 60); });
    $desc.on('input', function() { updateCharCount($desc, $descCount, 160); });

    // Focus entities: sync display field to hidden field as structured JSON
    function syncFocusEntities() {
        var text = $('#wpos_seo_focus_entities_display').val().trim();
        if (!text) {
            $('#wpos_seo_focus_entities').val('');
            return;
        }
        // Convert comma-separated names to JSON array of {name: "..."} objects
        var entities = text.split(',').map(function(name) {
            name = name.trim();
            return name ? { name: name } : null;
        }).filter(Boolean);
        $('#wpos_seo_focus_entities').val(JSON.stringify(entities));
    }

    $('#wpos_seo_focus_entities_display').on('input', syncFocusEntities);

    // Sync before form submit to catch untouched fields
    $('#post').on('submit', syncFocusEntities);

    // Advanced toggle
    $('#wpos-seo-show-advanced').on('click', function() {
        var $advanced = $('#wpos-seo-advanced');
        $advanced.toggle();
        $(this).html($advanced.is(':visible') ? 'Hide Advanced &#9650;' : 'Show Advanced &#9660;');
    });

    // "Fill from content" buttons. /seo/meta/generate does no AI work: it
    // returns the post title and a plain-text excerpt, which are copied into
    // the field as a starting point. Label the buttons so they don't imply AI.
    $('.wpos-seo-generate').text('Fill from content');
    $('.wpos-seo-generate').on('click', function() {
        var $btn = $(this);
        var field = $btn.data('field');
        var postId = $btn.data('post-id');
        var originalText = $btn.text();
        $btn.prop('disabled', true).text('Filling...');

        $.ajax({
            url: wposSeo.restUrl + '/seo/meta/generate/' + postId,
            method: 'POST',
            headers: { 'X-WP-Nonce': wposSeo.nonce },
            success: function(data) {
                if (field === 'meta_title' && data.title) {
                    $('#wpos_seo_meta_title').val(data.title).trigger('input');
                } else if (field === 'meta_description' && data.content_excerpt) {
                    // Use first 160 chars of content as a starting suggestion
                    var desc = data.content_excerpt.substring(0, 160);
                    $('#wpos_seo_meta_description').val(desc).trigger('input');
                }
                $btn.prop('disabled', false).text(originalText);
            },
            error: function() {
                $btn.prop('disabled', false).text(originalText);
            }
        });
    });

    // Analyze button
    $('.wpos-seo-analyze').on('click', function() {
        var postId = $(this).data('post-id');
        var $btn = $(this);
        $btn.prop('disabled', true).text('Analyzing...');

        $.ajax({
            url: wposSeo.restUrl + '/seo/analyze/' + postId,
            method: 'POST',
            headers: { 'X-WP-Nonce': wposSeo.nonce },
            success: function(data) {
                location.reload();
            },
            error: function() {
                $btn.prop('disabled', false).text('Analyze');
            }
        });
    });

})(jQuery);
