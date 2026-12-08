<?php
/**
 * SEO Dashboard Template
 *
 * Data loaded via JavaScript AJAX on page load.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap wpos-seo">
    <div class="seo-header">
        <h1><?php esc_html_e('SEO Overview', 'ai-agent-for-wpos'); ?></h1>
        <div class="seo-header-actions">
            <button id="wpos-seo-audit" class="button button-primary">
                <span class="dashicons dashicons-search"></span>
                <?php esc_html_e('Run Site Audit', 'ai-agent-for-wpos'); ?>
            </button>
        </div>
    </div>

    <!-- Score Overview -->
    <div class="seo-section" id="section-scores">
        <h2><?php esc_html_e('Score Overview', 'ai-agent-for-wpos'); ?></h2>
        <div id="scores-content" class="section-content">
            <div class="seo-score-cards">
                <div class="score-card" id="card-seo-score">
                    <div class="score-ring" data-score="--">
                        <span class="score-value">--</span>
                    </div>
                    <div class="score-label"><?php esc_html_e('SEO Score', 'ai-agent-for-wpos'); ?></div>
                </div>
                <div class="score-card" id="card-aeo-score">
                    <div class="score-ring" data-score="--">
                        <span class="score-value">--</span>
                    </div>
                    <div class="score-label"><?php esc_html_e('AEO Score', 'ai-agent-for-wpos'); ?></div>
                </div>
                <div class="score-card" id="card-readability-score">
                    <div class="score-ring" data-score="--">
                        <span class="score-value">--</span>
                    </div>
                    <div class="score-label"><?php esc_html_e('Readability', 'ai-agent-for-wpos'); ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Content Stats -->
    <div class="seo-section" id="section-content-stats">
        <h2><?php esc_html_e('Content Health', 'ai-agent-for-wpos'); ?></h2>
        <div id="content-stats" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading content stats...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Schema Coverage -->
    <div class="seo-section" id="section-schema">
        <h2><?php esc_html_e('Schema Coverage', 'ai-agent-for-wpos'); ?></h2>
        <div id="schema-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading schema data...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Internal Links -->
    <div class="seo-section" id="section-links">
        <h2><?php esc_html_e('Internal Link Health', 'ai-agent-for-wpos'); ?></h2>
        <div id="links-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading link data...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Entities & Redirects -->
    <div class="seo-grid-row">
        <div class="seo-section seo-section-half" id="section-entities">
            <h2><?php esc_html_e('Entity Map', 'ai-agent-for-wpos'); ?></h2>
            <div id="entities-content" class="section-content">
                <div class="loading-placeholder">
                    <span class="spinner is-active"></span>
                </div>
            </div>
        </div>
        <div class="seo-section seo-section-half" id="section-redirects">
            <h2><?php esc_html_e('Redirects', 'ai-agent-for-wpos'); ?></h2>
            <div id="redirects-content" class="section-content">
                <div class="loading-placeholder">
                    <span class="spinner is-active"></span>
                </div>
            </div>
        </div>
    </div>
</div>
