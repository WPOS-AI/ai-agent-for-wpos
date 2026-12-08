<?php
/**
 * SEO Dashboard Admin Page
 *
 * @package WPOS\Admin
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

class SeoPage
{
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ai-agent-for-wpos'));
        }

        include WPOS_PATH . 'views/seo/seo-page.php';
    }
}
