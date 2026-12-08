<?php
/**
 * Optimization Dashboard Admin Page
 *
 * @package WPOS\Admin
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

class OptimizationPage
{
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ai-agent-for-wpos'));
        }

        include WPOS_PATH . 'views/optimization/optimization-page.php';
    }
}
