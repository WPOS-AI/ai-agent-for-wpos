<?php
/**
 * MCP Tools for Custom Post Type Template Management
 *
 * Allows assigning pages (block editor or Elementor) as single/archive templates for CPTs.
 * These templates override WordPress's native template hierarchy.
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

use Mcp\Exception\ToolCallException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * MCP Tools for CPT template management
 */
class CptTemplateTools
{
    /**
     * Option name for storing template mappings
     */
    private const OPTION_NAME = 'wpos_cpt_templates';

    /**
     * Get all CPT template mappings.
     *
     * @return array All template mappings with CPT info
     */
    public function getAllTemplates(): array
    {
        $mappings = $this->getMappings();
        $result = [];

        foreach ($mappings as $postType => $templates) {
            $postTypeObj = get_post_type_object($postType);

            $entry = [
                'post_type' => $postType,
                'post_type_label' => $postTypeObj ? $postTypeObj->labels->singular_name : $postType,
                'single_template' => null,
                'archive_template' => null,
                'header_template' => null,
                'footer_template' => null,
            ];

            if (!empty($templates['single'])) {
                $page = get_post($templates['single']);
                if ($page) {
                    $entry['single_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            if (!empty($templates['archive'])) {
                $page = get_post($templates['archive']);
                if ($page) {
                    $entry['archive_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            if (!empty($templates['header'])) {
                $page = get_post($templates['header']);
                if ($page) {
                    $entry['header_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            if (!empty($templates['footer'])) {
                $page = get_post($templates['footer']);
                if ($page) {
                    $entry['footer_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            $result[] = $entry;
        }

        // Also list CPTs without templates
        $postTypes = get_post_types(['public' => true, '_builtin' => false], 'objects');
        foreach ($postTypes as $postType) {
            $found = false;
            foreach ($result as $entry) {
                if ($entry['post_type'] === $postType->name) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $result[] = [
                    'post_type' => $postType->name,
                    'post_type_label' => $postType->labels->singular_name,
                    'single_template' => null,
                    'archive_template' => null,
                    'header_template' => null,
                    'footer_template' => null,
                ];
            }
        }

        return [
            'templates' => $result,
            'count' => count($result),
        ];
    }

    /**
     * Get template mapping for a specific post type.
     *
     * @param string $post_type The post type slug
     * @return array Template mapping details
     */
    public function getTemplate(string $post_type): array
    {
        $postTypeObj = get_post_type_object($post_type);

        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $mappings = $this->getMappings();
        $templates = $mappings[$post_type] ?? [];

        $result = [
            'post_type' => $post_type,
            'post_type_label' => $postTypeObj->labels->singular_name,
            'has_archive' => $postTypeObj->has_archive,
            'single_template' => null,
            'archive_template' => null,
            'header_template' => null,
            'footer_template' => null,
            'preview_urls' => [],
        ];

        // Get single template info
        if (!empty($templates['single'])) {
            $page = get_post($templates['single']);
            if ($page) {
                $result['single_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        // Get archive template info
        if (!empty($templates['archive'])) {
            $page = get_post($templates['archive']);
            if ($page) {
                $result['archive_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        // Get header template info
        if (!empty($templates['header'])) {
            $page = get_post($templates['header']);
            if ($page) {
                $result['header_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        // Get footer template info
        if (!empty($templates['footer'])) {
            $page = get_post($templates['footer']);
            if ($page) {
                $result['footer_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        // Get sample preview URLs
        $samplePost = get_posts([
            'post_type' => $post_type,
            'posts_per_page' => 1,
            'post_status' => 'publish',
        ]);

        if ($samplePost) {
            $result['preview_urls']['single'] = get_permalink($samplePost[0]->ID);
        }

        if ($postTypeObj->has_archive) {
            $result['preview_urls']['archive'] = get_post_type_archive_link($post_type);
        }

        return $result;
    }

    /**
     * Set the single template page for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param int $page_id The page ID (block editor or Elementor) to use as template
     * @return array Result with template details
     */
    public function setSingleTemplate(string $post_type, int $page_id): array
    {
        // Validate post type
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        // Validate page
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page') {
            throw new ToolCallException("Page with ID {$page_id} not found.");
        }

        // Block-editor pages render too (views/cpt-template.php falls back to the_content).
        $isElementor = get_post_meta($page_id, '_elementor_edit_mode', true) === 'builder';

        // Update mapping
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['single'] = $page_id;
        $this->saveMappings($mappings);

        // Get a sample post for preview URL
        $samplePost = get_posts([
            'post_type' => $post_type,
            'posts_per_page' => 1,
            'post_status' => 'publish',
        ]);

        $result = [
            'success' => true,
            'message' => "Single template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $page_id,
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $page_id . '&action=' . ($isElementor ? 'elementor' : 'edit')),
            'preview_url' => $samplePost ? get_permalink($samplePost[0]->ID) : null,
            'note' => 'The template will now be used for all single ' . $post_type . ' posts.',
        ];
        $warning = CptTargets::staticBlockPageWarning($page_id, 'single');
        if ($warning !== null) {
            $result['warning'] = $warning;
        }

        return $result;
    }

    /**
     * Set the archive template page for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param int $page_id The page ID (block editor or Elementor) to use as template
     * @return array Result with template details
     */
    public function setArchiveTemplate(string $post_type, int $page_id): array
    {
        // Validate post type
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        if (!$postTypeObj->has_archive) {
            throw new ToolCallException("Post type '{$post_type}' does not have archives enabled.");
        }

        // Validate page
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page') {
            throw new ToolCallException("Page with ID {$page_id} not found.");
        }

        // Block-editor pages render too (views/cpt-template.php falls back to the_content).
        $isElementor = get_post_meta($page_id, '_elementor_edit_mode', true) === 'builder';

        // Update mapping
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['archive'] = $page_id;
        $this->saveMappings($mappings);

        $result = [
            'success' => true,
            'message' => "Archive template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $page_id,
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $page_id . '&action=' . ($isElementor ? 'elementor' : 'edit')),
            'preview_url' => get_post_type_archive_link($post_type),
            'note' => 'The template will now be used for the ' . $post_type . ' archive page.',
        ];
        $warning = CptTargets::staticBlockPageWarning($page_id, 'archive');
        if ($warning !== null) {
            $result['warning'] = $warning;
        }

        return $result;
    }

    /**
     * Remove a template mapping for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param string $template_type Which template to remove (single, archive, or both)
     * @return array Result of removal
     */
    public function removeTemplate(string $post_type, string $template_type = 'both'): array
    {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $validTypes = ['single', 'archive', 'both'];
        if (!in_array($template_type, $validTypes)) {
            throw new ToolCallException("Invalid template_type. Use: single, archive, or both.");
        }

        $mappings = $this->getMappings();

        if (!isset($mappings[$post_type])) {
            return [
                'success' => true,
                'message' => "No templates were set for '{$post_type}'.",
                'removed' => [],
            ];
        }

        $removed = [];

        if ($template_type === 'single' || $template_type === 'both') {
            if (isset($mappings[$post_type]['single'])) {
                unset($mappings[$post_type]['single']);
                $removed[] = 'single';
            }
        }

        if ($template_type === 'archive' || $template_type === 'both') {
            if (isset($mappings[$post_type]['archive'])) {
                unset($mappings[$post_type]['archive']);
                $removed[] = 'archive';
            }
        }

        // Clean up empty entries
        if (empty($mappings[$post_type])) {
            unset($mappings[$post_type]);
        }

        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => empty($removed)
                ? "No templates to remove for '{$post_type}'."
                : "Removed " . implode(' and ', $removed) . " template(s) for '{$post_type}'.",
            'removed' => $removed,
            'note' => 'The post type will now use the theme\'s default template.',
        ];
    }

    /**
     * List all custom post types with their template status.
     *
     * @param bool $include_builtin Include built-in post types (post, page)
     * @return array List of post types with template info
     */
    public function listPostTypes(bool $include_builtin = false): array
    {
        $args = ['public' => true];
        if (!$include_builtin) {
            $args['_builtin'] = false;
        }

        $postTypes = get_post_types($args, 'objects');
        $mappings = $this->getMappings();
        $result = [];

        foreach ($postTypes as $postType) {
            $templates = $mappings[$postType->name] ?? [];

            // Count posts
            $counts = wp_count_posts($postType->name);
            $publishedCount = isset($counts->publish) ? $counts->publish : 0;

            $entry = [
                'slug' => $postType->name,
                'label' => $postType->labels->singular_name,
                'plural_label' => $postType->labels->name,
                'has_archive' => $postType->has_archive,
                'published_count' => $publishedCount,
                'has_single_template' => !empty($templates['single']),
                'has_archive_template' => !empty($templates['archive']),
                'single_template_page_id' => $templates['single'] ?? null,
                'archive_template_page_id' => $templates['archive'] ?? null,
            ];

            // Add preview URLs
            if ($publishedCount > 0) {
                $samplePost = get_posts([
                    'post_type' => $postType->name,
                    'posts_per_page' => 1,
                    'post_status' => 'publish',
                ]);
                if ($samplePost) {
                    $entry['sample_single_url'] = get_permalink($samplePost[0]->ID);
                }
            }

            if ($postType->has_archive) {
                $entry['archive_url'] = get_post_type_archive_link($postType->name);
            }

            $result[] = $entry;
        }

        return [
            'post_types' => $result,
            'count' => count($result),
            'mappings_option_name' => self::OPTION_NAME,
        ];
    }

    /**
     * Create a new single template page for a post type.
     *
     * @param string $post_type The post type slug
     * @param string|null $title Page title (default: "[Post Type] Single Template")
     * @param int|null $preview_post_id Post ID to use for preview context
     * @return array Created page details
     */
    public function createSingleTemplate(
        string $post_type,
        ?string $title = null,
        ?int $preview_post_id = null
    ): array {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $title = $title ?? "{$postTypeObj->labels->singular_name} Single Template";

        // Create the page
        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            throw new ToolCallException("Failed to create page: " . $pageId->get_error_message());
        }

        // Initialize as an empty Elementor page, through Elementor's document API (spec 03 §4.4 rule 1)
        self::initEmptyElementorPage($pageId);

        // Store the preview post context
        if ($preview_post_id) {
            update_post_meta($pageId, '_wpos_cpt_preview_post', $preview_post_id);
        } else {
            // Get a sample post for preview
            $samplePost = get_posts([
                'post_type' => $post_type,
                'posts_per_page' => 1,
                'post_status' => 'publish',
            ]);
            if ($samplePost) {
                update_post_meta($pageId, '_wpos_cpt_preview_post', $samplePost[0]->ID);
            }
        }

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'single');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as the template
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['single'] = $pageId;
        $this->saveMappings($mappings);

        $previewPostId = get_post_meta($pageId, '_wpos_cpt_preview_post', true);

        return [
            'success' => true,
            'message' => "Created single template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'preview_url' => $previewPostId ? get_permalink($previewPostId) : null,
            'preview_post_id' => $previewPostId ?: null,
            'note' => 'Add widgets to this page. Use data source with "current_post" type to access the viewed post\'s data.',
        ];
    }

    /**
     * Create a new archive template page for a post type.
     *
     * @param string $post_type The post type slug
     * @param string|null $title Page title (default: "[Post Type] Archive Template")
     * @return array Created page details
     */
    public function createArchiveTemplate(
        string $post_type,
        ?string $title = null
    ): array {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        if (!$postTypeObj->has_archive) {
            throw new ToolCallException("Post type '{$post_type}' does not have archives enabled.");
        }

        $title = $title ?? "{$postTypeObj->labels->name} Archive Template";

        // Create the page
        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            throw new ToolCallException("Failed to create page: " . $pageId->get_error_message());
        }

        // Initialize as an empty Elementor page, through Elementor's document API (spec 03 §4.4 rule 1)
        self::initEmptyElementorPage($pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'archive');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as the template
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['archive'] = $pageId;
        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => "Created archive template '{$title}' for {$postTypeObj->labels->name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'preview_url' => get_post_type_archive_link($post_type),
            'note' => 'Add widgets to this page. Use data source with "posts" type to loop through archive items.',
        ];
    }

    /**
     * Set the header template page for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param int $page_id The Elementor page ID to use as header template
     * @return array Result with template details
     */
    public function setHeaderTemplate(string $post_type, int $page_id): array
    {
        // Validate post type
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        // Validate page
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page') {
            throw new ToolCallException("Page with ID {$page_id} not found.");
        }

        // Check if it's an Elementor page
        $isElementor = get_post_meta($page_id, '_elementor_edit_mode', true) === 'builder';
        if (!$isElementor) {
            throw new ToolCallException("Page {$page_id} is not an Elementor page. Convert it first with convert_to_elementor tool.");
        }

        // Update mapping
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['header'] = $page_id;
        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => "Header template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $page_id,
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $page_id . '&action=elementor'),
            'note' => 'The header renders above the single/archive template content only when that post type\'s single/archive template page uses the Elementor Canvas page template (and Elementor is active). With any other page template, including WPOS Full Width, it is saved but not shown.',
        ];
    }

    /**
     * Set the footer template page for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param int $page_id The Elementor page ID to use as footer template
     * @return array Result with template details
     */
    public function setFooterTemplate(string $post_type, int $page_id): array
    {
        // Validate post type
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        // Validate page
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page') {
            throw new ToolCallException("Page with ID {$page_id} not found.");
        }

        // Check if it's an Elementor page
        $isElementor = get_post_meta($page_id, '_elementor_edit_mode', true) === 'builder';
        if (!$isElementor) {
            throw new ToolCallException("Page {$page_id} is not an Elementor page. Convert it first with convert_to_elementor tool.");
        }

        // Update mapping
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['footer'] = $page_id;
        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => "Footer template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $page_id,
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $page_id . '&action=elementor'),
            'note' => 'The footer renders below the single/archive template content only when that post type\'s single/archive template page uses the Elementor Canvas page template (and Elementor is active). With any other page template, including WPOS Full Width, it is saved but not shown.',
        ];
    }

    /**
     * Create a new header template page for a post type.
     *
     * @param string $post_type The post type slug
     * @param string|null $title Page title (default: "[Post Type] Header Template")
     * @return array Created page details
     */
    public function createHeaderTemplate(string $post_type, ?string $title = null): array
    {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $title = $title ?? "{$postTypeObj->labels->singular_name} Header Template";

        // Create the page
        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            throw new ToolCallException("Failed to create page: " . $pageId->get_error_message());
        }

        // Initialize as an empty Elementor page, through Elementor's document API (spec 03 §4.4 rule 1)
        self::initEmptyElementorPage($pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'header');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as the header template
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['header'] = $pageId;
        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => "Created header template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'note' => 'Add your header widgets to this page. It renders at the top of CPT pages only when that post type\'s single/archive template page uses the Elementor Canvas page template (and Elementor is active). With any other page template, including WPOS Full Width, it is saved but not shown.',
        ];
    }

    /**
     * Create a new footer template page for a post type.
     *
     * @param string $post_type The post type slug
     * @param string|null $title Page title (default: "[Post Type] Footer Template")
     * @return array Created page details
     */
    public function createFooterTemplate(string $post_type, ?string $title = null): array
    {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $title = $title ?? "{$postTypeObj->labels->singular_name} Footer Template";

        // Create the page
        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            throw new ToolCallException("Failed to create page: " . $pageId->get_error_message());
        }

        // Initialize as an empty Elementor page, through Elementor's document API (spec 03 §4.4 rule 1)
        self::initEmptyElementorPage($pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'footer');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as the footer template
        $mappings = $this->getMappings();
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['footer'] = $pageId;
        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => "Created footer template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'note' => 'Add your footer widgets to this page. It renders at the bottom of CPT pages only when that post type\'s single/archive template page uses the Elementor Canvas page template (and Elementor is active). With any other page template, including WPOS Full Width, it is saved but not shown.',
        ];
    }

    /**
     * Remove header or footer template for a custom post type.
     *
     * @param string $post_type The post type slug
     * @param string $template_type Which template to remove (header, footer, or both_hf)
     * @return array Result of removal
     */
    public function removeHeaderFooterTemplate(string $post_type, string $template_type = 'both_hf'): array
    {
        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            throw new ToolCallException("Post type '{$post_type}' does not exist.");
        }

        $validTypes = ['header', 'footer', 'both_hf'];
        if (!in_array($template_type, $validTypes)) {
            throw new ToolCallException("Invalid template_type. Use: header, footer, or both_hf.");
        }

        $mappings = $this->getMappings();

        if (!isset($mappings[$post_type])) {
            return [
                'success' => true,
                'message' => "No templates were set for '{$post_type}'.",
                'removed' => [],
            ];
        }

        $removed = [];

        if ($template_type === 'header' || $template_type === 'both_hf') {
            if (isset($mappings[$post_type]['header'])) {
                unset($mappings[$post_type]['header']);
                $removed[] = 'header';
            }
        }

        if ($template_type === 'footer' || $template_type === 'both_hf') {
            if (isset($mappings[$post_type]['footer'])) {
                unset($mappings[$post_type]['footer']);
                $removed[] = 'footer';
            }
        }

        // Clean up empty entries
        if (empty($mappings[$post_type])) {
            unset($mappings[$post_type]);
        }

        $this->saveMappings($mappings);

        return [
            'success' => true,
            'message' => empty($removed)
                ? "No header/footer templates to remove for '{$post_type}'."
                : "Removed " . implode(' and ', $removed) . " template(s) for '{$post_type}'.",
            'removed' => $removed,
        ];
    }

    /**
     * Set the preview post for a single template.
     *
     * @param int $template_page_id The template page ID
     * @param int $preview_post_id The post ID to use for preview
     * @return array Result
     */
    public function setPreviewPost(int $template_page_id, int $preview_post_id): array
    {
        $page = get_post($template_page_id);
        if (!$page || $page->post_type !== 'page') {
            throw new ToolCallException("Page with ID {$template_page_id} not found.");
        }

        $previewPost = get_post($preview_post_id);
        if (!$previewPost) {
            throw new ToolCallException("Post with ID {$preview_post_id} not found.");
        }

        update_post_meta($template_page_id, '_wpos_cpt_preview_post', $preview_post_id);

        return [
            'success' => true,
            'message' => "Preview post set to '{$previewPost->post_title}' for template page.",
            'template_page_id' => $template_page_id,
            'preview_post_id' => $preview_post_id,
            'preview_post_title' => $previewPost->post_title,
            'preview_url' => get_permalink($preview_post_id),
        ];
    }

    /**
     * Turn a just-inserted page into an empty Elementor document.
     *
     * With Elementor loaded this goes through Elementor's own document API, so
     * `_elementor_data` is never written raw (spec 03 §4.4 rule 1) and the
     * template type is the document's own type (`wp-page`), not a page-template
     * slug. Without Elementor only the builder flag is set (the meta Elementor
     * itself writes, never `_elementor_data`), so the "is an Elementor page"
     * checks of these tools keep working and Elementor, once active, reads the
     * missing tree as empty (Document::get_json_meta returns [] for empty meta,
     * core/base/document.php, Elementor 2.0-4.3.5).
     *
     * Also used by SiteHeaderFooter::createHeader()/createFooter().
     *
     * @return string 'elementor' when Elementor's document API did the work, 'meta' otherwise
     */
    public static function initEmptyElementorPage(int $postId): string
    {
        $document = null;
        if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->documents)) {
            // Documents_Manager::get( $post_id, false ): a page with no _elementor_template_type gets the
            // post type's document class, wp-page (core/documents-manager.php get/get_doc_type_by_id, Elementor 2.0-4.3.5).
            $document = \Elementor\Plugin::$instance->documents->get($postId, false);
        }
        if (!is_object($document) || !method_exists($document, 'set_is_built_with_elementor') || !method_exists($document, 'save')) {
            // The same meta Document::set_is_built_with_elementor writes (never _elementor_data).
            update_post_meta($postId, '_elementor_edit_mode', 'builder');
            return 'meta';
        }

        // Document::set_is_built_with_elementor( true ) writes _elementor_edit_mode = builder
        // (core/base/document.php, Elementor 2.0-4.3.5).
        $document->set_is_built_with_elementor(true);

        // Document::save( [ 'elements' => [] ] ) stores the empty tree through save_elements(), then
        // save_template_type() (_elementor_template_type = the document's name, wp-page) and save_version()
        // (core/base/document.php save, Elementor 2.0-4.3.5).
        $saved = $document->save(['elements' => []]);
        if ($saved === false) {
            // save() refuses when the current user cannot edit the document (no user in cron / WP-CLI).
            // The template type and version still come from Elementor's own setters; the tree stays
            // absent, which Elementor reads as empty (Document::get_json_meta, Elementor 2.0-4.3.5).
            if (method_exists($document, 'save_template_type')) {
                $document->save_template_type();
            }
            if (method_exists($document, 'save_version')) {
                $document->save_version();
            }
        }

        return 'elementor';
    }

    /**
     * Get the current template mappings from the database.
     *
     * @return array Template mappings
     */
    private function getMappings(): array
    {
        return get_option(self::OPTION_NAME, []);
    }

    /**
     * Save template mappings to the database.
     *
     * @param array $mappings The mappings to save
     */
    private function saveMappings(array $mappings): void
    {
        update_option(self::OPTION_NAME, $mappings, false);
    }

    /**
     * Static method to get mappings (for use by CptTemplateLoader).
     *
     * @return array Template mappings
     */
    public static function getTemplateMappings(): array
    {
        return get_option(self::OPTION_NAME, []);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
