<?php
/**
 * CPT Template Loader
 *
 * Hooks into WordPress template hierarchy to load custom Elementor templates
 * for custom post types (both single and archive views).
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

/**
 * Handles loading of custom CPT templates
 */
class CptTemplateLoader
{
    /**
     * Option name for template mappings
     */
    private const OPTION_NAME = 'wpos_cpt_templates';

    /**
     * The current template context (for widgets to access)
     */
    private static ?array $currentContext = null;

    /**
     * Initialize the template loader
     */
    public function init(): void
    {
        // Hook into template selection with high priority (runs late)
        add_filter('template_include', [$this, 'maybeLoadCustomTemplate'], 999);

        // Set up post context before template loads
        add_action('template_redirect', [$this, 'setupPostContext'], 5);

        // Add body classes for CPT templates
        add_filter('body_class', [$this, 'addBodyClasses']);

        // Filter Elementor's document settings to enable full-width
        add_action('elementor/frontend/before_get_builder_content', [$this, 'beforeBuilderContent'], 10, 1);
    }

    /**
     * Maybe load a custom template for CPT single/archive.
     *
     * @param string $template The current template path
     * @return string The template to use
     */
    public function maybeLoadCustomTemplate(string $template): string
    {
        $mappings = $this->getMappings();

        if (empty($mappings)) {
            return $template;
        }

        // Check for single CPT view
        if (is_singular()) {
            // A password-protected post must keep its theme template: that is
            // where core swaps the body for the password form. Our template
            // renders the post through widgets and would print the body to a
            // visitor who never entered the password (CPT-PW).
            if (self::currentPostNeedsPassword()) {
                return $template;
            }

            $postType = get_post_type();

            // A mapping stored for a type that may not be templated (an
            // older write, or one made by hand) is ignored, not applied.
            if (isset($mappings[$postType]['single']) && CptTargets::isTemplateable($postType)) {
                $templatePageId = $mappings[$postType]['single'];
                $templatePage = get_post($templatePageId);

                if ($templatePage && $templatePage->post_status === 'publish') {
                    // Store context for widgets
                    self::$currentContext = [
                        'type' => 'single',
                        'post_type' => $postType,
                        'template_page_id' => $templatePageId,
                        'current_post_id' => get_the_ID(),
                        'current_post' => get_post(),
                    ];

                    $custom = $this->getElementorTemplate($templatePageId);
                    if ($custom !== null) {
                        return $custom;
                    }
                    self::$currentContext = null;
                    return $template;
                }
            }
        }

        // Check for archive CPT view
        if (is_post_type_archive()) {
            $postType = get_query_var('post_type');

            // Handle array of post types
            if (is_array($postType)) {
                $postType = reset($postType);
            }

            if (isset($mappings[$postType]['archive']) && CptTargets::isTemplateable((string) $postType)) {
                $templatePageId = $mappings[$postType]['archive'];
                $templatePage = get_post($templatePageId);

                if ($templatePage && $templatePage->post_status === 'publish') {
                    // Store context for widgets
                    self::$currentContext = [
                        'type' => 'archive',
                        'post_type' => $postType,
                        'template_page_id' => $templatePageId,
                        'query' => $GLOBALS['wp_query'],
                    ];

                    $custom = $this->getElementorTemplate($templatePageId);
                    if ($custom !== null) {
                        return $custom;
                    }
                    self::$currentContext = null;
                    return $template;
                }
            }
        }

        return $template;
    }

    /**
     * Get the template file path for rendering Elementor content.
     *
     * @param int $pageId The template page ID
     * @return string|null The template file path, or null when the shipped file is missing
     */
    private function getElementorTemplate(int $pageId): ?string
    {
        // The template ships with the plugin (views/cpt-template.php). It is
        // never written at runtime: when it is missing the install is
        // incomplete, so log that and let the theme's template render.
        $templatePath = dirname(__DIR__, 2) . '/views/cpt-template.php';
        if (!is_readable($templatePath)) {
            \error_log('WPOS: CPT template file is missing (' . $templatePath . '); reinstall the plugin. Falling back to the theme template.');
            return null;
        }

        // Store the page ID for use in the template
        $GLOBALS['wpos_cpt_template_page_id'] = $pageId;

        return $templatePath;
    }

    /**
     * Set up the post context before template loads.
     * This ensures $post global is correct for single views.
     */
    public function setupPostContext(): void
    {
        // On single views, the $post global should already be correct
        // But we store additional context for our data sources

        if (is_singular() && !self::currentPostNeedsPassword()) {
            $postType = get_post_type();
            $mappings = $this->getMappings();

            if (isset($mappings[$postType]['single'])) {
                // Store the current post for data source access
                $GLOBALS['wpos_current_cpt_post'] = get_post();
                $GLOBALS['wpos_current_cpt_type'] = $postType;
            }
        }

        if (is_post_type_archive()) {
            $postType = get_query_var('post_type');
            if (is_array($postType)) {
                $postType = reset($postType);
            }

            $mappings = $this->getMappings();

            if (isset($mappings[$postType]['archive'])) {
                $GLOBALS['wpos_current_cpt_archive'] = true;
                $GLOBALS['wpos_current_cpt_type'] = $postType;
            }
        }
    }

    /**
     * Add body classes for CPT template pages.
     *
     * @param array $classes Existing body classes
     * @return array Modified body classes
     */
    public function addBodyClasses(array $classes): array
    {
        $context = self::$currentContext;

        if ($context) {
            $classes[] = 'wpos-cpt-template';
            $classes[] = 'wpos-cpt-template-' . $context['type'];
            $classes[] = 'wpos-cpt-' . $context['post_type'];
            // Pre-rename classes, kept for site CSS that targets them.
            $classes[] = 'wpcursor-cpt-template';
            $classes[] = 'wpcursor-cpt-template-' . $context['type'];
            $classes[] = 'wpcursor-cpt-' . $context['post_type'];

            // Add Elementor full-width class
            $classes[] = 'elementor-page';
            $classes[] = 'elementor-default';
        }

        return $classes;
    }

    /**
     * Before Elementor builder content renders.
     *
     * @param \Elementor\Core\Documents_Manager $document
     */
    public function beforeBuilderContent($document): void
    {
        // This hook can be used to modify document settings if needed
    }

    /**
     * Is the post being viewed password protected and still locked for this visitor?
     */
    private static function currentPostNeedsPassword(): bool
    {
        $post = get_post();

        return $post instanceof \WP_Post && post_password_required($post);
    }

    /**
     * Get the current template context.
     *
     * @return array|null The current context or null
     */
    public static function getCurrentContext(): ?array
    {
        return self::$currentContext;
    }

    /**
     * Get the current CPT post (for single views).
     *
     * @return \WP_Post|null The current post or null
     */
    public static function getCurrentCptPost(): ?\WP_Post
    {
        return $GLOBALS['wpos_current_cpt_post'] ?? null;
    }

    /**
     * Get the current CPT type.
     *
     * @return string|null The post type or null
     */
    public static function getCurrentCptType(): ?string
    {
        return $GLOBALS['wpos_current_cpt_type'] ?? null;
    }

    /**
     * Check if currently rendering a CPT template.
     *
     * @return bool True if rendering CPT template
     */
    public static function isRenderingCptTemplate(): bool
    {
        return self::$currentContext !== null;
    }

    /**
     * Check if currently rendering a single CPT template.
     *
     * @return bool True if rendering single CPT template
     */
    public static function isSingleTemplate(): bool
    {
        return self::$currentContext !== null && self::$currentContext['type'] === 'single';
    }

    /**
     * Check if currently rendering an archive CPT template.
     *
     * @return bool True if rendering archive CPT template
     */
    public static function isArchiveTemplate(): bool
    {
        return self::$currentContext !== null && self::$currentContext['type'] === 'archive';
    }

    /**
     * Get template mappings from database.
     *
     * @return array Template mappings
     */
    private function getMappings(): array
    {
        return get_option(self::OPTION_NAME, []);
    }
}
