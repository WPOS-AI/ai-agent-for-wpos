<?php
/**
 * Menu Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for WordPress navigation menus
 */
class MenuSource implements DataSourceInterface {

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'menu';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Navigation Menu', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Display items from a WordPress navigation menu.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $menu_id = $config['menu_id'] ?? '';

        if (empty($menu_id)) {
            return [];
        }

        $menu_items = wp_get_nav_menu_items($menu_id);

        if (empty($menu_items) || is_wp_error($menu_items)) {
            return [];
        }

        $depth = (int) ($config['depth'] ?? 0);

        // Build hierarchical structure
        $items = $this->buildHierarchy($menu_items, $depth);

        return $items;
    }

    /**
     * Build hierarchical menu structure
     *
     * @param array $menu_items Flat menu items
     * @param int $depth Maximum depth (0 = unlimited)
     * @return array
     */
    private function buildHierarchy(array $menu_items, int $depth = 0): array {
        $items_by_parent = [];

        // Group items by parent
        foreach ($menu_items as $item) {
            $parent_id = (int) $item->menu_item_parent;
            if (!isset($items_by_parent[$parent_id])) {
                $items_by_parent[$parent_id] = [];
            }
            $items_by_parent[$parent_id][] = $item;
        }

        // Build tree starting from top level (parent = 0)
        return $this->buildTree($items_by_parent, 0, $depth, 1);
    }

    /**
     * Recursively build menu tree
     *
     * @param array $items_by_parent Items grouped by parent ID
     * @param int $parent_id Current parent ID
     * @param int $max_depth Maximum depth
     * @param int $current_depth Current depth
     * @return array
     */
    private function buildTree(array $items_by_parent, int $parent_id, int $max_depth, int $current_depth): array {
        if (!isset($items_by_parent[$parent_id])) {
            return [];
        }

        $items = [];

        foreach ($items_by_parent[$parent_id] as $item) {
            $mapped = $this->mapMenuItem($item, $current_depth);

            // Add children if depth allows
            if ($max_depth === 0 || $current_depth < $max_depth) {
                $children = $this->buildTree($items_by_parent, $item->ID, $max_depth, $current_depth + 1);
                $mapped['children'] = $children;
                $mapped['has_children'] = !empty($children);
            } else {
                $mapped['children'] = [];
                $mapped['has_children'] = isset($items_by_parent[$item->ID]);
            }

            $items[] = $mapped;
        }

        return $items;
    }

    /**
     * Map a menu item to array
     *
     * @param object $item Menu item object
     * @param int $depth Current depth
     * @return array
     */
    private function mapMenuItem(object $item, int $depth): array {
        $current_url = (is_ssl() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];

        return [
            // Core fields
            'id' => $item->ID,
            'title' => $item->title,
            'url' => $item->url,
            'target' => $item->target ?: '_self',
            'attr_title' => $item->attr_title,
            'description' => $item->description,
            'classes' => implode(' ', array_filter($item->classes)),
            'classes_array' => array_filter($item->classes),
            'xfn' => $item->xfn,

            // Navigation
            'menu_order' => $item->menu_order,
            'parent_id' => (int) $item->menu_item_parent,
            'depth' => $depth,

            // Object reference
            'object' => $item->object,
            'object_id' => $item->object_id,
            'type' => $item->type,
            'type_label' => $item->type_label,

            // State
            'is_current' => $this->isCurrentUrl($item->url, $current_url),
            'is_current_ancestor' => $this->isCurrentAncestor($item),
            'is_current_parent' => $this->isCurrentParent($item),
        ];
    }

    /**
     * Check if URL matches current page
     *
     * @param string $url Menu item URL
     * @param string $current_url Current page URL
     * @return bool
     */
    private function isCurrentUrl(string $url, string $current_url): bool {
        $url = trailingslashit($url);
        $current_url = trailingslashit($current_url);
        return $url === $current_url;
    }

    /**
     * Check if menu item is ancestor of current page
     *
     * @param object $item Menu item
     * @return bool
     */
    private function isCurrentAncestor(object $item): bool {
        return in_array('current-menu-ancestor', $item->classes);
    }

    /**
     * Check if menu item is parent of current page
     *
     * @param object $item Menu item
     * @return bool
     */
    private function isCurrentParent(object $item): bool {
        return in_array('current-menu-parent', $item->classes);
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            'id' => ['type' => 'integer', 'label' => 'Menu Item ID'],
            'title' => ['type' => 'string', 'label' => 'Title'],
            'url' => ['type' => 'url', 'label' => 'URL'],
            'target' => ['type' => 'string', 'label' => 'Target'],
            'description' => ['type' => 'string', 'label' => 'Description'],
            'classes' => ['type' => 'string', 'label' => 'CSS Classes'],
            'depth' => ['type' => 'integer', 'label' => 'Depth Level'],
            'is_current' => ['type' => 'boolean', 'label' => 'Is Current Page'],
            'has_children' => ['type' => 'boolean', 'label' => 'Has Children'],
            'children' => ['type' => 'array', 'label' => 'Child Items'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        $menus = wp_get_nav_menus();
        $menu_options = ['' => __('Select Menu', 'ai-agent-for-wpos')];

        foreach ($menus as $menu) {
            $menu_options[$menu->term_id] = $menu->name;
        }

        return [
            'menu_id' => [
                'type' => 'select',
                'label' => 'Menu',
                'options' => $menu_options,
                'default' => '',
            ],
            'depth' => [
                'type' => 'number',
                'label' => 'Depth',
                'default' => 0,
                'min' => 0,
                'max' => 10,
                'description' => '0 = All levels',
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
