<?php
/**
 * Current Post Data Source
 *
 * Provides access to the currently viewed post in CPT single templates.
 * This is essential for single post templates where widgets need to display
 * data from the post being viewed, not from a query.
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;
use WPOS\DataSource\PostExposureGuard;
use WPOS\WpMcp\CptTemplateLoader;

/**
 * Data source for the current post (used in single templates)
 */
class CurrentPostSource implements DataSourceInterface
{
    /**
     * {@inheritdoc}
     */
    public function getType(): string
    {
        return 'current_post';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string
    {
        return __('Current Post (Single Template)', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return __('Access the current post being viewed. Use this in single post templates to display the post\'s data.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array
    {
        // Priority 1: Check CptTemplateLoader context
        if (CptTemplateLoader::isSingleTemplate()) {
            $context = CptTemplateLoader::getCurrentContext();
            if ($context && isset($context['current_post'])) {
                return $this->single($context['current_post']);
            }
        }

        // Priority 2: Check global variable set by CptTemplateLoader
        $cptPost = CptTemplateLoader::getCurrentCptPost();
        if ($cptPost) {
            return $this->single($cptPost);
        }

        // Priority 3: Check if we're on a singular view
        if (is_singular()) {
            $post = get_post();
            if ($post) {
                return $this->single($post);
            }
        }

        // Priority 4: Check global $post
        global $post;
        if ($post instanceof \WP_Post) {
            return $this->single($post);
        }

        // Priority 5: If a specific post_id is provided in config, use that (for Elementor preview)
        if (!empty($config['post_id'])) {
            $specificPost = get_post($config['post_id']);
            if ($specificPost) {
                return $this->single($specificPost);
            }
        }

        // No post found
        return [];
    }

    /**
     * Wrap one post as the item list, or nothing when this viewer may not see it.
     *
     * The post can come from a widget-author-typed post_id (Elementor preview
     * path) or from template globals, so publish-status and read capability are
     * checked here rather than trusted from the caller.
     *
     * @param \WP_Post $post Post object
     * @return array
     */
    private function single(\WP_Post $post): array
    {
        if (!PostExposureGuard::canExpose($post)) {
            return [];
        }
        return [$this->mapPost($post)];
    }

    /**
     * Map a WP_Post to item array (same format as PostsSource)
     *
     * @param \WP_Post $post Post object
     * @return array
     */
    private function mapPost(\WP_Post $post): array
    {
        $thumbnail_id = get_post_thumbnail_id($post->ID);
        // No cache here, so core's per-visitor answer (password cookie) is right.
        $gated = PostExposureGuard::isBodyGated($post, false);

        $item = [
            // Core fields
            'id' => $post->ID,
            'title' => get_the_title($post),
            'content' => $gated ? '' : apply_filters('the_content', $post->post_content),
            'raw_content' => $gated ? '' : $post->post_content,
            'excerpt' => $gated ? '' : get_the_excerpt($post),
            'url' => get_permalink($post),
            'slug' => $post->post_name,
            'type' => $post->post_type,
            'status' => $post->post_status,

            // Dates
            'date' => $post->post_date,
            'date_formatted' => get_the_date('', $post),
            'time_formatted' => get_the_time('', $post),
            'modified' => $post->post_modified,
            'modified_formatted' => get_the_modified_date('', $post),

            // Author
            'author_id' => $post->post_author,
            'author_name' => get_the_author_meta('display_name', $post->post_author),
            'author_email' => get_the_author_meta('email', $post->post_author),
            'author_bio' => get_the_author_meta('description', $post->post_author),
            'author_url' => get_author_posts_url($post->post_author),
            'author_avatar' => get_avatar_url($post->post_author),
            'author_avatar_large' => get_avatar_url($post->post_author, ['size' => 200]),

            // Featured image
            'image_id' => $thumbnail_id,
            'image' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'full') : '',
            'image_thumbnail' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'thumbnail') : '',
            'image_medium' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'medium') : '',
            'image_large' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'large') : '',
            'image_alt' => $thumbnail_id ? get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true) : '',
            'image_caption' => $thumbnail_id ? wp_get_attachment_caption($thumbnail_id) : '',

            // Counts
            'comment_count' => (int) $post->comment_count,
            'comment_status' => $post->comment_status,

            // Hierarchical
            'parent_id' => $post->post_parent,
            'parent_title' => $post->post_parent ? get_the_title($post->post_parent) : '',
            'menu_order' => $post->menu_order,

            // Standard taxonomies
            'categories' => $this->getPostTerms($post->ID, 'category'),
            'tags' => $this->getPostTerms($post->ID, 'post_tag'),
        ];

        // Add ALL taxonomies for this post type (including CPT taxonomies)
        $item['taxonomies'] = $this->getAllPostTaxonomies($post);

        // Add custom fields: public meta only (no `_`-prefixed / protected keys)
        $item['custom_fields'] = $gated ? [] : PostExposureGuard::publicMeta((array) get_post_meta($post->ID), (int) $post->ID);

        // Add ACF fields if ACF is active
        $item['acf'] = $gated ? [] : $this->getAcfFields($post->ID);

        // Add WooCommerce product data if applicable
        if (!$gated && $post->post_type === 'product' && function_exists('wc_get_product')) {
            $item['product'] = $this->getWooCommerceProductData($post->ID);
        }

        // Add post type label info
        $postTypeObj = get_post_type_object($post->post_type);
        if ($postTypeObj) {
            $item['type_label'] = $postTypeObj->labels->singular_name;
            $item['type_label_plural'] = $postTypeObj->labels->name;
        }

        return $item;
    }

    /**
     * Get all taxonomies and their terms for a post
     *
     * @param \WP_Post $post Post object
     * @return array Associative array of taxonomy => terms
     */
    private function getAllPostTaxonomies(\WP_Post $post): array
    {
        $taxonomies = get_object_taxonomies($post->post_type, 'objects');
        $result = [];

        foreach ($taxonomies as $taxonomy) {
            if (!$taxonomy->public) {
                continue;
            }

            $terms = $this->getPostTerms($post->ID, $taxonomy->name);
            if (!empty($terms)) {
                $result[$taxonomy->name] = [
                    'label' => $taxonomy->label,
                    'terms' => $terms,
                ];
            }
        }

        return $result;
    }

    /**
     * Get ACF fields for a post
     *
     * @param int $post_id Post ID
     * @return array ACF field values
     */
    private function getAcfFields(int $post_id): array
    {
        if (!function_exists('get_fields')) {
            return [];
        }

        $fields = get_fields($post_id);

        if (empty($fields) || !is_array($fields)) {
            return [];
        }

        return $this->processAcfFields($fields);
    }

    /**
     * Process ACF fields to normalize special field types
     *
     * @param array $fields ACF fields
     * @return array Processed fields
     */
    private function processAcfFields(array $fields): array
    {
        $processed = [];

        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                // Handle image fields
                if (isset($value['url']) && isset($value['id']) && isset($value['sizes'])) {
                    $processed[$key] = [
                        'id' => $value['id'],
                        'url' => $value['url'],
                        'alt' => $value['alt'] ?? '',
                        'title' => $value['title'] ?? '',
                        'thumbnail' => $value['sizes']['thumbnail'] ?? $value['url'],
                        'medium' => $value['sizes']['medium'] ?? $value['url'],
                        'large' => $value['sizes']['large'] ?? $value['url'],
                    ];
                }
                // Handle link fields
                elseif (isset($value['url']) && isset($value['title']) && !isset($value['sizes'])) {
                    $processed[$key] = $value;
                }
                // Handle gallery fields (array of images)
                elseif (isset($value[0]) && is_array($value[0]) && isset($value[0]['url']) && isset($value[0]['id'])) {
                    $processed[$key] = array_map(function ($img) {
                        return [
                            'id' => $img['id'],
                            'url' => $img['url'],
                            'alt' => $img['alt'] ?? '',
                            'title' => $img['title'] ?? '',
                            'thumbnail' => $img['sizes']['thumbnail'] ?? $img['url'],
                            'medium' => $img['sizes']['medium'] ?? $img['url'],
                            'large' => $img['sizes']['large'] ?? $img['url'],
                        ];
                    }, $value);
                }
                // Handle repeater/group fields (recursively)
                elseif (isset($value[0]) && is_array($value[0])) {
                    $processed[$key] = array_map([$this, 'processAcfFields'], $value);
                }
                // Handle relationship/post object fields
                elseif (isset($value[0]) && $value[0] instanceof \WP_Post) {
                    $processed[$key] = array_map(function ($p) {
                        return [
                            'id' => $p->ID,
                            'title' => get_the_title($p),
                            'url' => get_permalink($p),
                            'excerpt' => get_the_excerpt($p),
                            'image' => get_the_post_thumbnail_url($p, 'medium'),
                        ];
                    }, $value);
                }
                // Keep other arrays as-is
                else {
                    $processed[$key] = $value;
                }
            }
            // Handle single post object
            elseif ($value instanceof \WP_Post) {
                $processed[$key] = [
                    'id' => $value->ID,
                    'title' => get_the_title($value),
                    'url' => get_permalink($value),
                    'excerpt' => get_the_excerpt($value),
                    'image' => get_the_post_thumbnail_url($value, 'medium'),
                ];
            }
            // Handle term objects
            elseif ($value instanceof \WP_Term) {
                $processed[$key] = [
                    'id' => $value->term_id,
                    'name' => $value->name,
                    'slug' => $value->slug,
                    'url' => get_term_link($value),
                ];
            }
            // Handle user objects
            elseif ($value instanceof \WP_User) {
                $processed[$key] = [
                    'id' => $value->ID,
                    'name' => $value->display_name,
                    'email' => $value->user_email,
                    'url' => get_author_posts_url($value->ID),
                    'avatar' => get_avatar_url($value->ID),
                ];
            }
            // Keep scalars as-is
            else {
                $processed[$key] = $value;
            }
        }

        return $processed;
    }

    /**
     * Get WooCommerce product data
     *
     * @param int $post_id Post ID
     * @return array Product data
     */
    private function getWooCommerceProductData(int $post_id): array
    {
        if (!function_exists('wc_get_product')) {
            return [];
        }

        $product = wc_get_product($post_id);
        if (!$product) {
            return [];
        }

        return [
            'price' => $product->get_price(),
            'price_html' => $product->get_price_html(),
            'regular_price' => $product->get_regular_price(),
            'sale_price' => $product->get_sale_price(),
            'on_sale' => $product->is_on_sale(),
            'stock_status' => $product->get_stock_status(),
            'stock_quantity' => $product->get_stock_quantity(),
            'sku' => $product->get_sku(),
            'weight' => $product->get_weight(),
            'dimensions' => [
                'length' => $product->get_length(),
                'width' => $product->get_width(),
                'height' => $product->get_height(),
            ],
            'average_rating' => $product->get_average_rating(),
            'review_count' => $product->get_review_count(),
            'add_to_cart_url' => $product->add_to_cart_url(),
            'product_type' => $product->get_type(),
            'is_virtual' => $product->is_virtual(),
            'is_downloadable' => $product->is_downloadable(),
            'gallery_ids' => $product->get_gallery_image_ids(),
            'gallery_urls' => array_map(function ($id) {
                return wp_get_attachment_image_url($id, 'large');
            }, $product->get_gallery_image_ids()),
        ];
    }

    /**
     * Get terms for a post
     *
     * @param int $post_id Post ID
     * @param string $taxonomy Taxonomy name
     * @return array
     */
    private function getPostTerms(int $post_id, string $taxonomy): array
    {
        $terms = wp_get_post_terms($post_id, $taxonomy);

        if (is_wp_error($terms)) {
            return [];
        }

        return array_map(function ($term) {
            return [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
                'url' => get_term_link($term),
                'count' => $term->count,
                'description' => $term->description,
            ];
        }, $terms);
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array
    {
        return [
            'id' => ['type' => 'integer', 'label' => 'Post ID'],
            'title' => ['type' => 'string', 'label' => 'Title'],
            'content' => ['type' => 'html', 'label' => 'Content (Rendered)'],
            'raw_content' => ['type' => 'html', 'label' => 'Content (Raw)'],
            'excerpt' => ['type' => 'string', 'label' => 'Excerpt'],
            'url' => ['type' => 'url', 'label' => 'Permalink'],
            'slug' => ['type' => 'string', 'label' => 'Slug'],
            'type' => ['type' => 'string', 'label' => 'Post Type'],
            'date' => ['type' => 'datetime', 'label' => 'Date'],
            'date_formatted' => ['type' => 'string', 'label' => 'Formatted Date'],
            'author_name' => ['type' => 'string', 'label' => 'Author Name'],
            'author_bio' => ['type' => 'string', 'label' => 'Author Bio'],
            'author_url' => ['type' => 'url', 'label' => 'Author URL'],
            'author_avatar' => ['type' => 'url', 'label' => 'Author Avatar'],
            'image' => ['type' => 'url', 'label' => 'Featured Image (Full)'],
            'image_thumbnail' => ['type' => 'url', 'label' => 'Featured Image (Thumbnail)'],
            'image_medium' => ['type' => 'url', 'label' => 'Featured Image (Medium)'],
            'image_large' => ['type' => 'url', 'label' => 'Featured Image (Large)'],
            'comment_count' => ['type' => 'integer', 'label' => 'Comment Count'],
            'categories' => ['type' => 'array', 'label' => 'Categories'],
            'tags' => ['type' => 'array', 'label' => 'Tags'],
            'taxonomies' => ['type' => 'array', 'label' => 'All Taxonomies'],
            'acf' => ['type' => 'array', 'label' => 'ACF Fields'],
            'custom_fields' => ['type' => 'array', 'label' => 'Custom Fields (Meta)'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array
    {
        return [
            'post_id' => [
                'type' => 'number',
                'label' => 'Preview Post ID (Optional)',
                'description' => 'For Elementor preview - specify which post to use for preview data',
                'default' => 0,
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
