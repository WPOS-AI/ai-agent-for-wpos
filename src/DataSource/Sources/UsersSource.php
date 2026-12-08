<?php
/**
 * Users Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for WordPress users
 */
class UsersSource implements DataSourceInterface {

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'users';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Users', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Query WordPress users by role, meta, or other criteria.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $args = $this->buildQueryArgs($settings, $config);

        $user_query = new \WP_User_Query($args);
        $users = $user_query->get_results();

        if (empty($users)) {
            return [];
        }

        return array_map([$this, 'mapUser'], $users);
    }

    /**
     * Build WP_User_Query arguments
     *
     * @param array $settings Widget settings
     * @param array $config Data source config
     * @return array
     */
    private function buildQueryArgs(array $settings, array $config): array {
        $args = [
            'number' => (int) ($config['number'] ?? $config['limit'] ?? 10),
            'orderby' => $config['orderby'] ?? 'display_name',
            'order' => $config['order'] ?? 'ASC',
        ];

        // Role filter
        if (!empty($config['role'])) {
            $args['role'] = $config['role'];
        }

        // Role__in (multiple roles)
        if (!empty($config['role__in'])) {
            $args['role__in'] = is_array($config['role__in']) ? $config['role__in'] : [$config['role__in']];
        }

        // Role__not_in (exclude roles)
        if (!empty($config['role__not_in'])) {
            $args['role__not_in'] = is_array($config['role__not_in']) ? $config['role__not_in'] : [$config['role__not_in']];
        }

        // Include specific users (comma-separated string or array)
        if (!empty($config['include'])) {
            $ids = is_array($config['include']) ? $config['include'] : array_map('intval', array_filter(explode(',', $config['include'])));
            if (!empty($ids)) {
                $args['include'] = $ids;
            }
        }

        // Exclude specific users (comma-separated string or array)
        if (!empty($config['exclude'])) {
            $ids = is_array($config['exclude']) ? $config['exclude'] : array_map('intval', array_filter(explode(',', $config['exclude'])));
            if (!empty($ids)) {
                $args['exclude'] = $ids;
            }
        }

        // Search
        if (!empty($config['search'])) {
            $args['search'] = '*' . $config['search'] . '*';
        }

        // Meta query
        if (!empty($config['meta_key'])) {
            $args['meta_key'] = $config['meta_key'];

            if (!empty($config['meta_value'])) {
                $args['meta_value'] = $config['meta_value'];
            }
        }

        // Offset
        if (!empty($config['offset'])) {
            $args['offset'] = (int) $config['offset'];
        }

        return $args;
    }

    /**
     * Map a WP_User to item array
     *
     * @param \WP_User $user User object
     * @return array
     */
    private function mapUser(\WP_User $user): array {
        return [
            // Core fields
            'id' => $user->ID,
            'login' => $user->user_login,
            'email' => $user->user_email,
            'url' => $user->user_url,
            'registered' => $user->user_registered,
            'status' => $user->user_status,

            // Display fields
            'display_name' => $user->display_name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'full_name' => trim($user->first_name . ' ' . $user->last_name) ?: $user->display_name,
            'nickname' => $user->nickname,
            'description' => $user->description,

            // Avatar
            'avatar' => get_avatar_url($user->ID),
            'avatar_32' => get_avatar_url($user->ID, ['size' => 32]),
            'avatar_64' => get_avatar_url($user->ID, ['size' => 64]),
            'avatar_96' => get_avatar_url($user->ID, ['size' => 96]),
            'avatar_150' => get_avatar_url($user->ID, ['size' => 150]),

            // Links
            'author_url' => get_author_posts_url($user->ID),

            // Role info
            'roles' => $user->roles,
            'role' => !empty($user->roles) ? $user->roles[0] : '',

            // Post count
            'post_count' => count_user_posts($user->ID),

            // Meta
            'meta' => get_user_meta($user->ID),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            'id' => ['type' => 'integer', 'label' => 'User ID'],
            'login' => ['type' => 'string', 'label' => 'Username'],
            'email' => ['type' => 'string', 'label' => 'Email'],
            'display_name' => ['type' => 'string', 'label' => 'Display Name'],
            'first_name' => ['type' => 'string', 'label' => 'First Name'],
            'last_name' => ['type' => 'string', 'label' => 'Last Name'],
            'full_name' => ['type' => 'string', 'label' => 'Full Name'],
            'description' => ['type' => 'string', 'label' => 'Bio/Description'],
            'avatar' => ['type' => 'url', 'label' => 'Avatar URL'],
            'author_url' => ['type' => 'url', 'label' => 'Author Page URL'],
            'role' => ['type' => 'string', 'label' => 'Primary Role'],
            'post_count' => ['type' => 'integer', 'label' => 'Post Count'],
            'registered' => ['type' => 'datetime', 'label' => 'Registration Date'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        $roles = wp_roles()->get_names();

        return [
            'role' => [
                'type' => 'select',
                'label' => 'Role',
                'options' => array_merge(['' => 'All Roles'], $roles),
                'default' => '',
            ],
            'number' => [
                'type' => 'number',
                'label' => 'Number of Users',
                'default' => 10,
                'min' => 1,
                'max' => 100,
            ],
            'orderby' => [
                'type' => 'select',
                'label' => 'Order By',
                'options' => [
                    'registered' => 'Registration Date',
                    'display_name' => 'Display Name',
                    'login' => 'Username',
                    'email' => 'Email',
                    'post_count' => 'Post Count',
                ],
                'default' => 'registered',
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
