<?php
/**
 * Options Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for WordPress options, ACF options, and site settings
 */
class OptionsSource implements DataSourceInterface {

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'options';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Options / Site Settings', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Access WordPress options, ACF options pages, and site settings.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $source = $config['source'] ?? 'wordpress';
        $options = [];

        switch ($source) {
            case 'wordpress':
                $options = $this->fetchWordPressOptions($config);
                break;

            case 'acf':
                $options = $this->fetchAcfOptions($config);
                break;

            case 'site_info':
                $options = $this->fetchSiteInfo();
                break;

            case 'custom':
                $options = $this->fetchCustomOptions($config);
                break;
        }

        // Return as single item array for template consistency
        return [$options];
    }

    /**
     * Fetch WordPress options
     *
     * @param array $config Configuration
     * @return array
     */
    private function fetchWordPressOptions(array $config): array {
        $option_names = $config['option_names'] ?? [];

        if (empty($option_names)) {
            return [];
        }

        $options = [];

        foreach ($option_names as $name) {
            $options[$name] = get_option($name);
        }

        return $options;
    }

    /**
     * Fetch ACF options page fields
     *
     * @param array $config Configuration
     * @return array
     */
    private function fetchAcfOptions(array $config): array {
        if (!function_exists('get_fields')) {
            return [];
        }

        // Get all fields from options page
        $fields = get_fields('option');

        if (empty($fields)) {
            return [];
        }

        // Filter by field names if specified
        $field_names = $config['field_names'] ?? [];

        if (!empty($field_names)) {
            $fields = array_intersect_key($fields, array_flip($field_names));
        }

        return $fields;
    }

    /**
     * Fetch site information
     *
     * @return array
     */
    private function fetchSiteInfo(): array {
        return [
            // Site identity
            'site_title' => get_bloginfo('name'),
            'site_description' => get_bloginfo('description'),
            'site_url' => get_bloginfo('url'),
            'home_url' => home_url(),
            'admin_email' => get_bloginfo('admin_email'),

            // URLs
            'stylesheet_url' => get_bloginfo('stylesheet_url'),
            'stylesheet_directory' => get_bloginfo('stylesheet_directory'),
            'template_url' => get_bloginfo('template_url'),
            'template_directory' => get_bloginfo('template_directory'),
            'pingback_url' => get_bloginfo('pingback_url'),
            'rss_url' => get_bloginfo('rss2_url'),
            'atom_url' => get_bloginfo('atom_url'),

            // Technical
            'charset' => get_bloginfo('charset'),
            'language' => get_bloginfo('language'),
            'text_direction' => is_rtl() ? 'rtl' : 'ltr',
            'version' => get_bloginfo('version'),
            'html_type' => get_bloginfo('html_type'),

            // Custom logo
            'logo_id' => get_theme_mod('custom_logo'),
            'logo_url' => $this->getCustomLogoUrl(),

            // Date/time settings
            'date_format' => get_option('date_format'),
            'time_format' => get_option('time_format'),
            'timezone_string' => get_option('timezone_string'),

            // Reading settings
            'posts_per_page' => get_option('posts_per_page'),
            'show_on_front' => get_option('show_on_front'),
            'page_on_front' => get_option('page_on_front'),
            'page_for_posts' => get_option('page_for_posts'),
        ];
    }

    /**
     * Get custom logo URL
     *
     * @return string
     */
    private function getCustomLogoUrl(): string {
        $logo_id = get_theme_mod('custom_logo');

        if ($logo_id) {
            return wp_get_attachment_image_url($logo_id, 'full') ?: '';
        }

        return '';
    }

    /**
     * Fetch custom option values
     *
     * @param array $config Configuration
     * @return array
     */
    private function fetchCustomOptions(array $config): array {
        $options = [];

        // Support for arbitrary option keys
        $keys = $config['keys'] ?? [];

        foreach ($keys as $key => $option_name) {
            if (is_numeric($key)) {
                $key = $option_name;
            }
            $options[$key] = get_option($option_name);
        }

        return $options;
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            // Site info fields
            'site_title' => ['type' => 'string', 'label' => 'Site Title'],
            'site_description' => ['type' => 'string', 'label' => 'Site Tagline'],
            'site_url' => ['type' => 'url', 'label' => 'Site URL'],
            'admin_email' => ['type' => 'string', 'label' => 'Admin Email'],
            'logo_url' => ['type' => 'url', 'label' => 'Logo URL'],
            'language' => ['type' => 'string', 'label' => 'Language'],
            'date_format' => ['type' => 'string', 'label' => 'Date Format'],
            'time_format' => ['type' => 'string', 'label' => 'Time Format'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        return [
            'source' => [
                'type' => 'select',
                'label' => 'Source',
                'options' => [
                    'site_info' => 'Site Information',
                    'wordpress' => 'WordPress Options',
                    'acf' => 'ACF Options Page',
                    'custom' => 'Custom Options',
                ],
                'default' => 'site_info',
            ],
            'option_names' => [
                'type' => 'textarea',
                'label' => 'Option Names',
                'description' => 'Enter option names (one per line)',
                'condition' => ['source' => 'wordpress'],
            ],
            'field_names' => [
                'type' => 'textarea',
                'label' => 'ACF Field Names',
                'description' => 'Enter field names to include (one per line, leave empty for all)',
                'condition' => ['source' => 'acf'],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function supportsPagination(): bool {
        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function getPaginationData(array $config): array {
        return [
            'current_page' => 1,
            'total_pages' => 1,
            'total_items' => 0,
            'has_next' => false,
            'has_prev' => false,
        ];
    }
}
