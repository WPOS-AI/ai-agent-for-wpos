<?php
/**
 * Page Template Registrar
 *
 * Registers a plugin-owned "WPOS Full Width" page template that works
 * regardless of whether Elementor is installed. Replaces the dependency
 * on Elementor's "Canvas" template for full-width, no-header/footer layouts.
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

class PageTemplateRegistrar
{
    // Stored in every page's _wp_page_template meta: kept under its pre-rename name (REBRAND constraint 3).
    const TEMPLATE_SLUG = 'wpcursor-fullwidth';
    const TEMPLATE_NAME = 'WPOS Full Width';

    public function init(): void
    {
        add_filter('theme_page_templates', [$this, 'registerTemplate'], 10, 3);
        add_filter('template_include', [$this, 'loadTemplate'], 999);
        add_filter('body_class', [$this, 'addBodyClass']);
    }

    public function registerTemplate(array $templates): array
    {
        $templates[self::TEMPLATE_SLUG] = self::TEMPLATE_NAME;
        return $templates;
    }

    public function loadTemplate(string $template): string
    {
        if (get_page_template_slug() === self::TEMPLATE_SLUG) {
            return WPOS_PATH . 'views/page-fullwidth.php';
        }
        return $template;
    }

    public function addBodyClass(array $classes): array
    {
        if (get_page_template_slug() === self::TEMPLATE_SLUG) {
            $classes[] = 'wpos-fullwidth';
            $classes[] = 'wpos-no-theme-chrome';
            // Pre-rename classes, kept for site CSS that targets them.
            $classes[] = 'wpcursor-fullwidth';
            $classes[] = 'wpcursor-no-theme-chrome';
        }
        return $classes;
    }
}
