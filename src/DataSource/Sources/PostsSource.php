<?php
/**
 * Posts Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;
use WPOS\Cache\CacheManager;
use WPOS\DataSource\PostExposureGuard;
use WPOS\DataSource\ItemFieldAnalyzer;

/**
 * Data source for WordPress posts and custom post types
 */
class PostsSource implements DataSourceInterface {

    /**
     * Store the last WP_Query object for pagination data
     *
     * @var \WP_Query|null
     */
    private $lastQuery = null;

    /**
     * Cache manager for Layer 4 (Datasource Results)
     *
     * @var CacheManager|null
     */
    private ?CacheManager $cacheManager = null;

    /**
     * Cache TTL for datasource results (15 minutes)
     */
    private const CACHE_TTL = 900;

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'posts';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Posts / Custom Post Types', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Query WordPress posts, pages, or custom post types.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     *
     * Layer 4 Cache: Datasource results cached for 15 minutes
     */
    public function fetch(array $settings, array $config): array {
        $args = $this->buildQueryArgs($settings, $config);
        $heavy = $this->heavyFields($config);

        // Generate cache key based on query args (and, when the template reads
        // fewer than all of the expensive fields, which ones were built). The
        // generation is bumped by every post/term save (CacheInvalidation),
        // which retires the entry.
        $cacheKey = 'ewb_ds_posts_' . CacheManager::dsGeneration() . '_' . md5(json_encode($args) . ($heavy === null ? '' : '|fields:' . implode(',', $heavy)));

        // Only results that are identical for every visitor may go through the
        // shared cache. A privileged viewer asking for draft/private posts gets
        // a per-request result that is neither read from nor written to it, or
        // those posts would be replayed to the next anonymous visitor.
        $cacheable = PostExposureGuard::allPublic((array) $args['post_status']);

        // Check cache (Layer 4)
        $cached = $cacheable ? $this->getCacheManager()->get($cacheKey) : null;
        if ($cached !== null && is_array($cached)) {
            // Restore pagination data from cache
            if (isset($cached['pagination'])) {
                $this->lastQuery = (object) $cached['pagination'];
            }
            return $cached['items'] ?? [];
        }

        // Execute query
        $query = new \WP_Query($args);
        $this->lastQuery = $query; // Store for pagination data
        $items = [];

        if ($query->have_posts()) {
            while ($query->have_posts()) {
                $query->the_post();
                $post = get_post();
                // Belt and braces on top of the post_status whitelist: a post
                // the viewer may not read never becomes an item.
                if ($post instanceof \WP_Post && PostExposureGuard::canExpose($post)) {
                    $items[] = $this->mapPost($post, $cacheable, $heavy);
                }
            }
            wp_reset_postdata();
        }

        // Cache results with pagination data (Layer 4)
        $cacheData = [
            'items' => $items,
            'pagination' => [
                'max_num_pages' => $query->max_num_pages,
                'found_posts' => $query->found_posts,
            ],
        ];
        if ($cacheable) {
            $this->getCacheManager()->set($cacheKey, $cacheData, self::CACHE_TTL);
        }

        return $items;
    }

    /**
     * Which expensive fields (content, excerpt) to build.
     *
     * `fields` in the data source config (array or comma list) names the item
     * fields the widget reads; WidgetBase derives it from the template. Absent
     * means unknown, so everything is built exactly as before.
     *
     * @return string[]|null null = build all
     */
    private function heavyFields(array $config): ?array {
        if (!array_key_exists('fields', $config)) {
            return null;
        }
        $fields = $config['fields'];
        if (is_string($fields)) {
            $fields = explode(',', $fields);
        }
        if (!is_array($fields)) {
            return null;
        }
        $fields = array_map(static fn($f) => strtolower(trim((string) $f)), $fields);
        if (in_array('*', $fields, true) || in_array('all', $fields, true)) {
            return null;
        }
        $heavy = array_values(array_intersect(ItemFieldAnalyzer::HEAVY_FIELDS, $fields));
        return count($heavy) === count(ItemFieldAnalyzer::HEAVY_FIELDS) ? null : $heavy;
    }

    /**
     * Build WP_Query arguments
     *
     * @param array $settings Widget settings
     * @param array $config Data source config
     * @return array
     */
    private function buildQueryArgs(array $settings, array $config): array {
        $args = [
            'post_type' => $config['post_type'] ?? 'post',
            'posts_per_page' => (int) ($config['posts_per_page'] ?? $config['limit'] ?? $config['per_page'] ?? 10),
            'paged' => (int) ($config['paged'] ?? $config['page'] ?? 1),
            'orderby' => $config['orderby'] ?? 'date',
            'order' => $config['order'] ?? 'DESC',
            // The config is widget-author input rendered to anonymous visitors:
            // only statuses the whole world may read survive for them.
            'post_status' => PostExposureGuard::allowedStatuses($config['post_status'] ?? 'publish'),
            'ignore_sticky_posts' => $config['ignore_sticky'] ?? true,
        ];

        // Category filter (accepts slug or ID)
        if (!empty($config['category'])) {
            $cats = array_map('trim', explode(',', $config['category']));
            if (is_numeric($cats[0])) {
                $args['cat'] = implode(',', $cats);
            } else {
                $args['category_name'] = implode(',', $cats);
            }
        }

        // Tag filter (accepts slug)
        if (!empty($config['tag'])) {
            $args['tag'] = $config['tag'];
        }

        // Taxonomy query
        if (!empty($config['taxonomy']) && !empty($config['terms'])) {
            $args['tax_query'] = [
                [
                    'taxonomy' => $config['taxonomy'],
                    'field' => 'term_id',
                    'terms' => is_array($config['terms']) ? $config['terms'] : [$config['terms']],
                ],
            ];
        }

        // Include specific posts (handle both 'include' and 'post__in')
        $include = $config['post__in'] ?? $config['include'] ?? '';
        if (!empty($include)) {
            $ids = is_array($include) ? $include : array_map('intval', array_filter(explode(',', $include)));
            if (!empty($ids)) {
                $args['post__in'] = $ids;
            }
        }

        // Exclude specific posts (handle both 'exclude' and 'post__not_in')
        $exclude = $config['post__not_in'] ?? $config['exclude'] ?? '';
        if (!empty($exclude)) {
            $ids = is_array($exclude) ? $exclude : array_map('intval', array_filter(explode(',', $exclude)));
            if (!empty($ids)) {
                $args['post__not_in'] = $ids;
            }
        }

        // Author filter
        if (!empty($config['author'])) {
            $args['author'] = $config['author'];
        }

        // Date query
        if (!empty($config['date_after'])) {
            $args['date_query'] = [
                ['after' => $config['date_after']],
            ];
        }

        // Meta query
        if (!empty($config['meta_key'])) {
            $args['meta_key'] = $config['meta_key'];

            if (!empty($config['meta_value'])) {
                $args['meta_value'] = $config['meta_value'];
            }

            if (!empty($config['meta_compare'])) {
                $args['meta_compare'] = $config['meta_compare'];
            }
        }

        // Offset
        if (!empty($config['offset'])) {
            $args['offset'] = (int) $config['offset'];
        }

        return $args;
    }

    /**
     * Map a WP_Post to item array
     *
     * @param \WP_Post $post   Post object
     * @param bool     $shared True when the result is cached for other visitors
     * @param string[]|null $heavy Expensive fields to build (content, excerpt); null = all
     * @return array
     */
    private function mapPost(\WP_Post $post, bool $shared = true, ?array $heavy = null): array {
        $thumbnail_id = get_post_thumbnail_id($post->ID);
        // Password-protected posts keep their public shell (title, url, dates)
        // but never their body, excerpt, custom fields or ACF data.
        $gated = PostExposureGuard::isBodyGated($post, $shared);

        $item = [
            // Core fields
            'id' => $post->ID,
            'title' => get_the_title($post),
            // `the_content` runs every block, shortcode and embed on the post: only
            // when a template reads it (see heavyFields()).
            'content' => ($gated || ($heavy !== null && !in_array('content', $heavy, true))) ? '' : apply_filters('the_content', $post->post_content),
            'excerpt' => ($gated || ($heavy !== null && !in_array('excerpt', $heavy, true))) ? '' : get_the_excerpt($post),
            'url' => get_permalink($post),
            'slug' => $post->post_name,
            'type' => $post->post_type,
            'status' => $post->post_status,

            // Dates
            'date' => $post->post_date,
            'date_formatted' => get_the_date('', $post),
            'modified' => $post->post_modified,
            'modified_formatted' => get_the_modified_date('', $post),

            // Author
            'author_id' => $post->post_author,
            'author_name' => get_the_author_meta('display_name', $post->post_author),
            'author_url' => get_author_posts_url($post->post_author),
            'author_avatar' => get_avatar_url($post->post_author),

            // Featured image
            'image_id' => $thumbnail_id,
            'image' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'full') : '',
            'image_thumbnail' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'thumbnail') : '',
            'image_medium' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'medium') : '',
            'image_large' => $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'large') : '',
            'image_alt' => $thumbnail_id ? get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true) : '',

            // Counts
            'comment_count' => (int) $post->comment_count,

            // Standard taxonomies (for backwards compatibility)
            'categories' => $this->getPostTerms($post->ID, 'category'),
            'tags' => $this->getPostTerms($post->ID, 'post_tag'),

            // Menu order (useful for pages)
            'menu_order' => $post->menu_order,

            // Parent
            'parent_id' => $post->post_parent,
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

        return $item;
    }

    /**
     * Get all taxonomies and their terms for a post
     *
     * @param \WP_Post $post Post object
     * @return array Associative array of taxonomy => terms
     */
    private function getAllPostTaxonomies(\WP_Post $post): array {
        $taxonomies = get_object_taxonomies($post->post_type, 'objects');
        $result = [];

        foreach ($taxonomies as $taxonomy) {
            // Skip non-public taxonomies
            if (!$taxonomy->public) {
                continue;
            }

            $terms = $this->getPostTerms($post->ID, $taxonomy->name);
            if (!empty($terms)) {
                // Use taxonomy name as key (e.g., 'product_cat', 'genre', etc.)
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
    private function getAcfFields(int $post_id): array {
        // Check if ACF is active
        if (!function_exists('get_fields')) {
            return [];
        }

        $fields = get_fields($post_id);

        if (empty($fields) || !is_array($fields)) {
            return [];
        }

        // Process ACF fields to handle special types
        return $this->processAcfFields($fields);
    }

    /**
     * Process ACF fields to normalize special field types
     *
     * @param array $fields ACF fields
     * @return array Processed fields
     */
    private function processAcfFields(array $fields): array {
        $processed = [];

        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                // Handle image fields (have 'url', 'id', 'sizes' keys)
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
                // Handle repeater/group fields (recursively)
                elseif (isset($value[0]) && is_array($value[0])) {
                    $processed[$key] = array_map([$this, 'processAcfFields'], $value);
                }
                // Handle relationship/post object fields
                elseif (isset($value[0]) && $value[0] instanceof \WP_Post) {
                    $processed[$key] = array_map(function($p) {
                        return [
                            'id' => $p->ID,
                            'title' => get_the_title($p),
                            'url' => get_permalink($p),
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
    private function getWooCommerceProductData(int $post_id): array {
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
        ];
    }

    /**
     * Get terms for a post
     *
     * @param int $post_id Post ID
     * @param string $taxonomy Taxonomy name
     * @return array
     */
    private function getPostTerms(int $post_id, string $taxonomy): array {
        $terms = wp_get_post_terms($post_id, $taxonomy);

        if (is_wp_error($terms)) {
            return [];
        }

        return array_map(function($term) {
            return [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
                'url' => get_term_link($term),
                'count' => $term->count,
            ];
        }, $terms);
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            'id' => ['type' => 'integer', 'label' => 'Post ID'],
            'title' => ['type' => 'string', 'label' => 'Title'],
            'content' => ['type' => 'html', 'label' => 'Content'],
            'excerpt' => ['type' => 'string', 'label' => 'Excerpt'],
            'url' => ['type' => 'url', 'label' => 'Permalink'],
            'slug' => ['type' => 'string', 'label' => 'Slug'],
            'date' => ['type' => 'datetime', 'label' => 'Date'],
            'date_formatted' => ['type' => 'string', 'label' => 'Formatted Date'],
            'author_name' => ['type' => 'string', 'label' => 'Author Name'],
            'author_url' => ['type' => 'url', 'label' => 'Author URL'],
            'author_avatar' => ['type' => 'url', 'label' => 'Author Avatar'],
            'image' => ['type' => 'url', 'label' => 'Featured Image (Full)'],
            'image_thumbnail' => ['type' => 'url', 'label' => 'Featured Image (Thumbnail)'],
            'image_medium' => ['type' => 'url', 'label' => 'Featured Image (Medium)'],
            'image_large' => ['type' => 'url', 'label' => 'Featured Image (Large)'],
            'comment_count' => ['type' => 'integer', 'label' => 'Comment Count'],
            'categories' => ['type' => 'array', 'label' => 'Categories'],
            'tags' => ['type' => 'array', 'label' => 'Tags'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        return [
            'post_type' => [
                'type' => 'select',
                'label' => 'Post Type',
                'options' => get_post_types(['public' => true], 'names'),
                'default' => 'post',
            ],
            'posts_per_page' => [
                'type' => 'number',
                'label' => 'Number of Posts',
                'default' => 10,
                'min' => 1,
                'max' => 100,
            ],
            'orderby' => [
                'type' => 'select',
                'label' => 'Order By',
                'options' => [
                    'date' => 'Date',
                    'title' => 'Title',
                    'modified' => 'Modified Date',
                    'menu_order' => 'Menu Order',
                    'rand' => 'Random',
                    'comment_count' => 'Comment Count',
                ],
                'default' => 'date',
            ],
            'order' => [
                'type' => 'select',
                'label' => 'Order',
                'options' => [
                    'DESC' => 'Descending',
                    'ASC' => 'Ascending',
                ],
                'default' => 'DESC',
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function supportsPagination(): bool {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function getPaginationData(array $config): array {
        if ($this->lastQuery === null) {
            return [
                'current_page' => 1,
                'total_pages' => 1,
                'total_items' => 0,
                'has_next' => false,
                'has_prev' => false,
            ];
        }

        $current_page = max(1, (int) ($config['paged'] ?? 1));
        $total_pages = $this->lastQuery->max_num_pages;
        $total_items = $this->lastQuery->found_posts;

        return [
            'current_page' => $current_page,
            'total_pages' => $total_pages,
            'total_items' => $total_items,
            'has_next' => $current_page < $total_pages,
            'has_prev' => $current_page > 1,
            'has_more' => $current_page < $total_pages,
            'posts_per_page' => (int) ($config['posts_per_page'] ?? $config['limit'] ?? $config['per_page'] ?? 10),
        ];
    }

    /**
     * Get or initialize cache manager
     *
     * @return CacheManager
     */
    private function getCacheManager(): CacheManager {
        if ($this->cacheManager === null) {
            $this->cacheManager = new CacheManager();
        }
        return $this->cacheManager;
    }
}
