<?php
/**
 * SEO Meta Box Template
 *
 * Rendered inside the post editor meta box.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}

// $meta and $post are available from MetaBoxRenderer::render()
$metaTitle = $meta['meta_title'] ?? '';
$metaDesc = $meta['meta_description'] ?? '';
$canonicalUrl = $meta['canonical_url'] ?? '';
$robotsDirectives = $meta['robots_directives'] ?? '';
$ogTitle = $meta['og_title'] ?? '';
$ogDesc = $meta['og_description'] ?? '';
$ogImage = $meta['og_image'] ?? '';
$twitterTitle = $meta['twitter_title'] ?? '';
$twitterDesc = $meta['twitter_description'] ?? '';
$twitterImage = $meta['twitter_image'] ?? '';
$focusEntities = $meta['focus_entities'] ?? '';
$seoScore = $meta['seo_score'] ?? null;
$aeoScore = $meta['aeo_score'] ?? null;
$readabilityScore = $meta['readability_score'] ?? null;
?>

<div class="wpos-seo-metabox">
    <!-- Score indicators -->
    <?php if ($seoScore !== null): ?>
    <div class="seo-scores-bar">
        <span class="seo-score-badge seo-score-<?php echo $seoScore >= 70 ? 'good' : ($seoScore >= 40 ? 'ok' : 'bad'); ?>">
            <?php echo esc_html__('SEO:', 'ai-agent-for-wpos') . ' ' . esc_html($seoScore); ?>
        </span>
        <?php if ($aeoScore !== null): ?>
        <span class="seo-score-badge seo-score-<?php echo $aeoScore >= 70 ? 'good' : ($aeoScore >= 40 ? 'ok' : 'bad'); ?>">
            <?php echo esc_html__('AEO:', 'ai-agent-for-wpos') . ' ' . esc_html($aeoScore); ?>
        </span>
        <?php endif; ?>
        <?php if ($readabilityScore !== null): ?>
        <span class="seo-score-badge seo-score-<?php echo $readabilityScore >= 70 ? 'good' : ($readabilityScore >= 40 ? 'ok' : 'bad'); ?>">
            <?php echo esc_html__('Readability:', 'ai-agent-for-wpos') . ' ' . esc_html($readabilityScore); ?>
        </span>
        <?php endif; ?>
        <button type="button" class="button button-small wpos-seo-analyze" data-post-id="<?php echo esc_attr($post->ID); ?>">
            <?php esc_html_e('Analyze', 'ai-agent-for-wpos'); ?>
        </button>
    </div>
    <?php endif; ?>

    <!-- SEO Title -->
    <div class="seo-field">
        <label for="wpos_seo_meta_title">
            <?php esc_html_e('SEO Title', 'ai-agent-for-wpos'); ?>
            <span class="seo-char-count" id="meta-title-count"><?php echo (int) mb_strlen($metaTitle); ?>/60</span>
        </label>
        <input type="text" id="wpos_seo_meta_title" name="wpos_seo_meta_title"
               value="<?php echo esc_attr($metaTitle); ?>" maxlength="120"
               placeholder="<?php echo esc_attr($post->post_title); ?>"
               class="widefat" />
        <button type="button" class="button button-small wpos-seo-generate" data-field="meta_title" data-post-id="<?php echo esc_attr($post->ID); ?>">
            <?php esc_html_e('Auto-fill from Content', 'ai-agent-for-wpos'); ?>
        </button>
    </div>

    <!-- Meta Description -->
    <div class="seo-field">
        <label for="wpos_seo_meta_description">
            <?php esc_html_e('Meta Description', 'ai-agent-for-wpos'); ?>
            <span class="seo-char-count" id="meta-desc-count"><?php echo (int) mb_strlen($metaDesc); ?>/160</span>
        </label>
        <textarea id="wpos_seo_meta_description" name="wpos_seo_meta_description"
                  rows="3" maxlength="320" class="widefat"
                  placeholder="<?php esc_attr_e('Enter a description for search results...', 'ai-agent-for-wpos'); ?>"><?php echo esc_textarea($metaDesc); ?></textarea>
        <button type="button" class="button button-small wpos-seo-generate" data-field="meta_description" data-post-id="<?php echo esc_attr($post->ID); ?>">
            <?php esc_html_e('Auto-fill from Content', 'ai-agent-for-wpos'); ?>
        </button>
    </div>

    <!-- Focus Entity -->
    <div class="seo-field">
        <label for="wpos_seo_focus_entities">
            <?php esc_html_e('Focus Entity', 'ai-agent-for-wpos'); ?>
        </label>
        <?php
        // Display value: show comma-separated names for structured data, or raw string
        if (is_array($focusEntities)) {
            $displayValue = implode(', ', array_column($focusEntities, 'name'));
            $jsonValue = wp_json_encode($focusEntities);
        } elseif (is_string($focusEntities) && $focusEntities !== '') {
            $displayValue = $focusEntities;
            $jsonValue = $focusEntities; // Plain text preserved for round-trip
        } else {
            $displayValue = '';
            $jsonValue = '';
        }
        ?>
        <input type="text" id="wpos_seo_focus_entities_display"
               value="<?php echo esc_attr($displayValue); ?>"
               class="widefat"
               placeholder="<?php esc_attr_e('Primary topic or entity this content is about', 'ai-agent-for-wpos'); ?>" />
        <input type="hidden" id="wpos_seo_focus_entities" name="wpos_seo_focus_entities"
               value="<?php echo esc_attr($jsonValue); ?>" />
    </div>

    <!-- Advanced toggle -->
    <div class="seo-advanced-toggle">
        <button type="button" class="button button-link" id="wpos-seo-show-advanced">
            <?php esc_html_e('Show Advanced', 'ai-agent-for-wpos'); ?> &#9660;
        </button>
    </div>

    <div class="seo-advanced-fields" id="wpos-seo-advanced" style="display:none;">
        <!-- Canonical URL -->
        <div class="seo-field">
            <label for="wpos_seo_canonical_url"><?php esc_html_e('Canonical URL', 'ai-agent-for-wpos'); ?></label>
            <input type="url" id="wpos_seo_canonical_url" name="wpos_seo_canonical_url"
                   value="<?php echo esc_url($canonicalUrl); ?>" class="widefat"
                   placeholder="<?php echo esc_url(get_permalink($post)); ?>" />
        </div>

        <!-- Robots -->
        <div class="seo-field">
            <label for="wpos_seo_robots_directives"><?php esc_html_e('Robots Directives', 'ai-agent-for-wpos'); ?></label>
            <select id="wpos_seo_robots_directives" name="wpos_seo_robots_directives" class="widefat">
                <option value="" <?php selected($robotsDirectives, ''); ?>><?php esc_html_e('Default (index, follow)', 'ai-agent-for-wpos'); ?></option>
                <option value="noindex" <?php selected($robotsDirectives, 'noindex'); ?>><?php esc_html_e('noindex', 'ai-agent-for-wpos'); ?></option>
                <option value="nofollow" <?php selected($robotsDirectives, 'nofollow'); ?>><?php esc_html_e('nofollow', 'ai-agent-for-wpos'); ?></option>
                <option value="noindex, nofollow" <?php selected($robotsDirectives, 'noindex, nofollow'); ?>><?php esc_html_e('noindex, nofollow', 'ai-agent-for-wpos'); ?></option>
                <option value="noarchive" <?php selected($robotsDirectives, 'noarchive'); ?>><?php esc_html_e('noarchive', 'ai-agent-for-wpos'); ?></option>
            </select>
        </div>

        <!-- OG Overrides -->
        <h4><?php esc_html_e('Open Graph Overrides', 'ai-agent-for-wpos'); ?></h4>
        <div class="seo-field">
            <label for="wpos_seo_og_title"><?php esc_html_e('OG Title', 'ai-agent-for-wpos'); ?></label>
            <input type="text" id="wpos_seo_og_title" name="wpos_seo_og_title"
                   value="<?php echo esc_attr($ogTitle); ?>" class="widefat"
                   placeholder="<?php esc_attr_e('Defaults to SEO title', 'ai-agent-for-wpos'); ?>" />
        </div>
        <div class="seo-field">
            <label for="wpos_seo_og_description"><?php esc_html_e('OG Description', 'ai-agent-for-wpos'); ?></label>
            <textarea id="wpos_seo_og_description" name="wpos_seo_og_description" rows="2" class="widefat"
                      placeholder="<?php esc_attr_e('Defaults to meta description', 'ai-agent-for-wpos'); ?>"><?php echo esc_textarea($ogDesc); ?></textarea>
        </div>
        <div class="seo-field">
            <label for="wpos_seo_og_image"><?php esc_html_e('OG Image URL', 'ai-agent-for-wpos'); ?></label>
            <input type="url" id="wpos_seo_og_image" name="wpos_seo_og_image"
                   value="<?php echo esc_url($ogImage); ?>" class="widefat"
                   placeholder="<?php esc_attr_e('Defaults to featured image', 'ai-agent-for-wpos'); ?>" />
        </div>

        <!-- Twitter Overrides -->
        <h4><?php esc_html_e('Twitter Card Overrides', 'ai-agent-for-wpos'); ?></h4>
        <div class="seo-field">
            <label for="wpos_seo_twitter_title"><?php esc_html_e('Twitter Title', 'ai-agent-for-wpos'); ?></label>
            <input type="text" id="wpos_seo_twitter_title" name="wpos_seo_twitter_title"
                   value="<?php echo esc_attr($twitterTitle); ?>" class="widefat"
                   placeholder="<?php esc_attr_e('Defaults to OG/SEO title', 'ai-agent-for-wpos'); ?>" />
        </div>
        <div class="seo-field">
            <label for="wpos_seo_twitter_description"><?php esc_html_e('Twitter Description', 'ai-agent-for-wpos'); ?></label>
            <textarea id="wpos_seo_twitter_description" name="wpos_seo_twitter_description" rows="2" class="widefat"
                      placeholder="<?php esc_attr_e('Defaults to OG/meta description', 'ai-agent-for-wpos'); ?>"><?php echo esc_textarea($twitterDesc); ?></textarea>
        </div>
        <div class="seo-field">
            <label for="wpos_seo_twitter_image"><?php esc_html_e('Twitter Image URL', 'ai-agent-for-wpos'); ?></label>
            <input type="url" id="wpos_seo_twitter_image" name="wpos_seo_twitter_image"
                   value="<?php echo esc_url($twitterImage); ?>" class="widefat"
                   placeholder="<?php esc_attr_e('Defaults to OG/featured image', 'ai-agent-for-wpos'); ?>" />
        </div>
    </div>
</div>
