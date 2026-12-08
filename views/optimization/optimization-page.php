<?php
/**
 * Optimization Dashboard Template
 *
 * Data loaded via JavaScript AJAX on page load. Sections render independently.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap wpos-optimization">
    <div class="optimization-header">
        <h1><?php esc_html_e('Optimization Overview', 'ai-agent-for-wpos'); ?></h1>
        <div class="optimization-header-actions">
            <button id="wpos-run-test" class="button button-primary" disabled>
                <span class="dashicons dashicons-performance"></span>
                <?php esc_html_e('Run Test', 'ai-agent-for-wpos'); ?>
            </button>
        </div>
    </div>

    <!-- Performance Scores Section -->
    <div class="optimization-section" id="section-pagespeed">
        <div class="section-header">
            <h2><?php esc_html_e('Performance Scores', 'ai-agent-for-wpos'); ?></h2>
            <div class="strategy-tabs">
                <button class="strategy-tab active" data-strategy="mobile">
                    <span class="dashicons dashicons-smartphone"></span>
                    <?php esc_html_e('Mobile', 'ai-agent-for-wpos'); ?>
                </button>
                <button class="strategy-tab" data-strategy="desktop">
                    <span class="dashicons dashicons-desktop"></span>
                    <?php esc_html_e('Desktop', 'ai-agent-for-wpos'); ?>
                </button>
            </div>
        </div>

        <div id="pagespeed-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading performance data...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Top Opportunities Section -->
    <div class="optimization-section" id="section-opportunities">
        <h2><?php esc_html_e('Top Opportunities', 'ai-agent-for-wpos'); ?></h2>
        <div id="opportunities-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading opportunities...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Image Optimization Section -->
    <div class="optimization-section" id="section-images">
        <h2><?php esc_html_e('Image Optimization', 'ai-agent-for-wpos'); ?></h2>
        <div id="images-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading image stats...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>

    <!-- Database Health Section -->
    <div class="optimization-section" id="section-database">
        <div class="section-header">
            <h2><?php esc_html_e('Database Health', 'ai-agent-for-wpos'); ?></h2>
        </div>
        <div id="database-content" class="section-content">
            <div class="loading-placeholder">
                <span class="spinner is-active"></span>
                <p><?php esc_html_e('Loading database stats...', 'ai-agent-for-wpos'); ?></p>
            </div>
        </div>
    </div>
</div>
