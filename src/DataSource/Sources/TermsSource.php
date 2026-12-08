<?php
/**
 * Terms Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for WordPress terms (categories, tags, custom taxonomies)
 */
class TermsSource implements DataSourceInterface {

    /**
     * Store the last query result count for pagination
     *
     * @var int|null
     */
    private $lastTotalCount = null;

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'terms';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Terms / Taxonomies', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Query terms from categories, tags, or custom taxonomies.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $args = $this->buildQueryArgs($settings, $config);

        // For pagination, we need to get total count first
        if (!empty($config['number']) || !empty($config['offset'])) {
            $count_args = $args;
            unset($count_args['number']);
            unset($count_args['offset']);
            $count_args['fields'] = 'count';
            $this->lastTotalCount = get_terms($count_args);
        }

        $terms = get_terms($args);

        if (is_wp_error($terms) || empty($terms)) {
            $this->lastTotalCount = 0;
            return [];
        }

        return array_map([$this, 'mapTerm'], $terms);
    }

    /**
     * Build get_terms arguments
     *
     * @param array $settings Widget settings
     * @param array $config Data source config
     * @return array
     */
    private function buildQueryArgs(array $settings, array $config): array {
        // Handle hide_empty as string or bool
        $hide_empty = $config['hide_empty'] ?? true;
        if (is_string($hide_empty)) {
            $hide_empty = $hide_empty === '1' || $hide_empty === 'true';
        }

        // Support both 'number' and 'per_page' for limit
        $per_page = (int) ($config['number'] ?? $config['limit'] ?? $config['per_page'] ?? 10);

        // Support both 'offset' and 'page' for pagination
        $page = (int) ($config['page'] ?? 1);
        $offset = (int) ($config['offset'] ?? 0);

        // If page is specified, calculate offset
        if (!empty($config['page']) && $page > 1) {
            $offset = ($page - 1) * $per_page;
        }

        $args = [
            'taxonomy' => $config['taxonomy'] ?? 'category',
            'number' => $per_page,
            'orderby' => $config['orderby'] ?? 'name',
            'order' => $config['order'] ?? 'ASC',
            'hide_empty' => $hide_empty,
        ];

        // Add offset if specified
        if ($offset > 0) {
            $args['offset'] = $offset;
        }

        // Include specific terms (comma-separated string or array)
        if (!empty($config['include'])) {
            $ids = is_array($config['include']) ? $config['include'] : array_map('intval', array_filter(explode(',', $config['include'])));
            if (!empty($ids)) {
                $args['include'] = $ids;
            }
        }

        // Exclude specific terms (comma-separated string or array)
        if (!empty($config['exclude'])) {
            $ids = is_array($config['exclude']) ? $config['exclude'] : array_map('intval', array_filter(explode(',', $config['exclude'])));
            if (!empty($ids)) {
                $args['exclude'] = $ids;
            }
        }

        // Parent filter (for hierarchical taxonomies)
        if (isset($config['parent']) && $config['parent'] !== '') {
            $args['parent'] = (int) $config['parent'];
        }

        // Child of (include all descendants)
        if (!empty($config['child_of'])) {
            $args['child_of'] = (int) $config['child_of'];
        }

        // Search
        if (!empty($config['search'])) {
            $args['search'] = $config['search'];
        }

        // Slug filter
        if (!empty($config['slug'])) {
            $args['slug'] = is_array($config['slug']) ? $config['slug'] : [$config['slug']];
        }

        // Get only top-level terms
        if (!empty($config['top_level_only'])) {
            $args['parent'] = 0;
        }

        return $args;
    }

    /**
     * Map a WP_Term to item array
     *
     * @param \WP_Term $term Term object
     * @return array
     */
    private function mapTerm(\WP_Term $term): array {
        return [
            // Core fields
            'id' => $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
            'taxonomy' => $term->taxonomy,

            // Hierarchy
            'parent' => $term->parent,
            'parent_name' => $term->parent ? get_term($term->parent)->name : '',

            // Counts
            'count' => $term->count,

            // URLs
            'url' => get_term_link($term),

            // Additional
            'term_group' => $term->term_group,

            // Children (if hierarchical)
            'children' => $this->getChildTerms($term),

            // Meta
            'meta' => get_term_meta($term->term_id),
        ];
    }

    /**
     * Get child terms
     *
     * @param \WP_Term $term Parent term
     * @return array
     */
    private function getChildTerms(\WP_Term $term): array {
        $children = get_terms([
            'taxonomy' => $term->taxonomy,
            'parent' => $term->term_id,
            'hide_empty' => false,
        ]);

        if (is_wp_error($children) || empty($children)) {
            return [];
        }

        return array_map(function($child) {
            return [
                'id' => $child->term_id,
                'name' => $child->name,
                'slug' => $child->slug,
                'url' => get_term_link($child),
                'count' => $child->count,
            ];
        }, $children);
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            'id' => ['type' => 'integer', 'label' => 'Term ID'],
            'name' => ['type' => 'string', 'label' => 'Name'],
            'slug' => ['type' => 'string', 'label' => 'Slug'],
            'description' => ['type' => 'string', 'label' => 'Description'],
            'url' => ['type' => 'url', 'label' => 'Archive URL'],
            'count' => ['type' => 'integer', 'label' => 'Post Count'],
            'parent' => ['type' => 'integer', 'label' => 'Parent ID'],
            'parent_name' => ['type' => 'string', 'label' => 'Parent Name'],
            'children' => ['type' => 'array', 'label' => 'Child Terms'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        $taxonomy_options = [];

        foreach ($taxonomies as $taxonomy) {
            $taxonomy_options[$taxonomy->name] = $taxonomy->label;
        }

        return [
            'taxonomy' => [
                'type' => 'select',
                'label' => 'Taxonomy',
                'options' => $taxonomy_options,
                'default' => 'category',
            ],
            'number' => [
                'type' => 'number',
                'label' => 'Number of Terms',
                'default' => 10,
                'min' => 1,
                'max' => 100,
            ],
            'orderby' => [
                'type' => 'select',
                'label' => 'Order By',
                'options' => [
                    'name' => 'Name',
                    'slug' => 'Slug',
                    'count' => 'Post Count',
                    'term_id' => 'Term ID',
                    'description' => 'Description',
                    'parent' => 'Parent',
                ],
                'default' => 'name',
            ],
            'order' => [
                'type' => 'select',
                'label' => 'Order',
                'options' => [
                    'ASC' => 'Ascending',
                    'DESC' => 'Descending',
                ],
                'default' => 'ASC',
            ],
            'hide_empty' => [
                'type' => 'boolean',
                'label' => 'Hide Empty',
                'default' => true,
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
        if ($this->lastTotalCount === null) {
            return [
                'current_page' => 1,
                'total_pages' => 1,
                'total_items' => 0,
                'has_next' => false,
                'has_prev' => false,
                'has_more' => false,
            ];
        }

        $per_page = (int) ($config['number'] ?? $config['limit'] ?? $config['per_page'] ?? 10);
        $page = (int) ($config['page'] ?? 1);
        $total_items = $this->lastTotalCount;
        $total_pages = $total_items > 0 ? (int) ceil($total_items / $per_page) : 1;

        return [
            'current_page' => $page,
            'total_pages' => $total_pages,
            'total_items' => $total_items,
            'has_next' => $page < $total_pages,
            'has_prev' => $page > 1,
            'has_more' => $page < $total_pages,
            'per_page' => $per_page,
        ];
    }
}
