<?php
/**
 * Repeater Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for manual/repeater items (entered in widget settings)
 */
class RepeaterSource implements DataSourceInterface {

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'repeater';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('Manual Items / Repeater', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Manually define items in widget settings using a repeater field.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $field_name = $config['field_name'] ?? 'items';

        // Get items from widget settings
        $items = $settings[$field_name] ?? [];

        if (empty($items) || !is_array($items)) {
            return [];
        }

        // Process each item
        $processed_items = [];

        foreach ($items as $index => $item) {
            $processed = $this->processItem($item, $index, $config);
            if ($processed !== null) {
                $processed_items[] = $processed;
            }
        }

        return $processed_items;
    }

    /**
     * Process a single item
     *
     * @param array $item Item data
     * @param int $index Item index
     * @param array $config Config
     * @return array|null
     */
    private function processItem(array $item, int $index, array $config): ?array {
        // Add index
        $item['_index'] = $index;
        $item['_number'] = $index + 1;

        // Process images if present
        $item = $this->processImages($item);

        // Process links if present
        $item = $this->processLinks($item);

        // Process icons if present
        $item = $this->processIcons($item);

        return $item;
    }

    /**
     * Process image fields in item
     *
     * @param array $item Item data
     * @return array
     */
    private function processImages(array $item): array {
        foreach ($item as $key => $value) {
            // Handle Elementor image format
            if (is_array($value) && isset($value['id']) && isset($value['url'])) {
                $item[$key . '_id'] = $value['id'];
                $item[$key . '_url'] = $value['url'];

                // Get additional sizes if ID is present
                if (!empty($value['id'])) {
                    $item[$key . '_thumbnail'] = wp_get_attachment_image_url($value['id'], 'thumbnail') ?: $value['url'];
                    $item[$key . '_medium'] = wp_get_attachment_image_url($value['id'], 'medium') ?: $value['url'];
                    $item[$key . '_large'] = wp_get_attachment_image_url($value['id'], 'large') ?: $value['url'];
                    $item[$key . '_full'] = wp_get_attachment_image_url($value['id'], 'full') ?: $value['url'];
                    $item[$key . '_alt'] = get_post_meta($value['id'], '_wp_attachment_image_alt', true);
                }
            }
        }

        return $item;
    }

    /**
     * Process link fields in item
     *
     * @param array $item Item data
     * @return array
     */
    private function processLinks(array $item): array {
        foreach ($item as $key => $value) {
            // Handle Elementor link format
            if (is_array($value) && isset($value['url'])) {
                $item[$key . '_url'] = $value['url'];
                $item[$key . '_target'] = !empty($value['is_external']) ? '_blank' : '_self';
                $item[$key . '_nofollow'] = !empty($value['nofollow']) ? 'nofollow' : '';
                $item[$key . '_custom_attributes'] = $value['custom_attributes'] ?? '';

                // Build link attributes string
                $attrs = 'href="' . esc_url($value['url']) . '"';
                if (!empty($value['is_external'])) {
                    $attrs .= ' target="_blank"';
                }
                if (!empty($value['nofollow'])) {
                    $attrs .= ' rel="nofollow"';
                }
                $item[$key . '_attributes'] = $attrs;
            }
        }

        return $item;
    }

    /**
     * Process icon fields in item
     *
     * @param array $item Item data
     * @return array
     */
    private function processIcons(array $item): array {
        foreach ($item as $key => $value) {
            // Handle Elementor icon format
            if (is_array($value) && isset($value['library']) && isset($value['value'])) {
                $item[$key . '_library'] = $value['library'];
                $item[$key . '_value'] = $value['value'];

                // Generate icon HTML
                if ($value['library'] === 'svg' && !empty($value['value']['url'])) {
                    $item[$key . '_html'] = '<img src="' . esc_url($value['value']['url']) . '" class="ewb-icon ewb-svg-icon" alt="">';
                } else {
                    $item[$key . '_html'] = '<i class="' . esc_attr($value['value']) . ' ewb-icon"></i>';
                }
            }
        }

        return $item;
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            // Dynamic based on repeater fields
            '*' => ['type' => 'dynamic', 'label' => 'Repeater Fields'],
            '_index' => ['type' => 'integer', 'label' => 'Item Index (0-based)'],
            '_number' => ['type' => 'integer', 'label' => 'Item Number (1-based)'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        return [
            'field_name' => [
                'type' => 'text',
                'label' => 'Repeater Field Name',
                'default' => 'items',
                'description' => 'The name of the repeater control in widget settings',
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
