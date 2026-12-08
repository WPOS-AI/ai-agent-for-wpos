<?php
/**
 * Data Source Interface
 *
 * @package WPOS
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

/**
 * Interface for all data sources
 */
interface DataSourceInterface {

    /**
     * Get the data source type identifier
     *
     * @return string
     */
    public function getType(): string;

    /**
     * Get a human-readable label for this data source
     *
     * @return string
     */
    public function getLabel(): string;

    /**
     * Get a description of this data source
     *
     * @return string
     */
    public function getDescription(): string;

    /**
     * Fetch data from this source
     *
     * @param array $settings Widget settings (may include dynamic overrides)
     * @param array $config Data source configuration
     * @return array Array of items
     */
    public function fetch(array $settings, array $config): array;

    /**
     * Get list of available fields this source provides
     *
     * @return array Array of field definitions
     */
    public function getAvailableFields(): array;

    /**
     * Get the configuration schema for this data source
     *
     * @return array Array of configuration options
     */
    public function getConfigSchema(): array;

    /**
     * Check if this data source supports pagination
     *
     * @return bool True if pagination is supported
     */
    public function supportsPagination(): bool;

    /**
     * Get pagination metadata for current fetch
     *
     * @param array $config Data source configuration (should include 'paged' and 'posts_per_page')
     * @return array Pagination data with keys: current_page, total_pages, total_items, has_next, has_prev
     */
    public function getPaginationData(array $config): array;
}
