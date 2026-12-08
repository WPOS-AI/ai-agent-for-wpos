<?php
/**
 * Data Source Registry
 *
 * @package WPOS
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

use WPOS\DataSource\Sources\PostsSource;
use WPOS\DataSource\Sources\CurrentPostSource;
use WPOS\DataSource\Sources\UsersSource;
use WPOS\DataSource\Sources\TermsSource;
use WPOS\DataSource\Sources\MenuSource;
use WPOS\DataSource\Sources\OptionsSource;
use WPOS\DataSource\Sources\RestApiSource;
use WPOS\DataSource\Sources\RepeaterSource;

/**
 * Registry for managing data sources
 */
class DataSourceRegistry {

    /**
     * Registered data sources
     */
    private array $sources = [];

    /**
     * Constructor
     */
    public function __construct() {
        $this->registerBuiltInSources();

        /**
         * Action hook to register custom data sources
         *
         * @param DataSourceRegistry $registry The registry instance
         */
        do_action('wpos/data_sources/register', $this);
    }

    /**
     * Register built-in data sources
     */
    private function registerBuiltInSources(): void {
        $this->register(new PostsSource());
        $this->register(new CurrentPostSource());
        $this->register(new UsersSource());
        $this->register(new TermsSource());
        $this->register(new MenuSource());
        $this->register(new OptionsSource());
        $this->register(new RestApiSource());
        $this->register(new RepeaterSource());
    }

    /**
     * Register a data source
     *
     * @param DataSourceInterface $source Data source instance
     */
    public function register(DataSourceInterface $source): void {
        $this->sources[$source->getType()] = $source;
    }

    /**
     * Get a data source by type
     *
     * @param string $type Data source type
     * @return DataSourceInterface|null
     */
    public function get(string $type): ?DataSourceInterface {
        return $this->sources[$type] ?? null;
    }

    /**
     * Check if a data source is registered
     *
     * @param string $type Data source type
     * @return bool
     */
    public function has(string $type): bool {
        return isset($this->sources[$type]);
    }

    /**
     * Get all registered data sources
     *
     * @return array Array of DataSourceInterface objects
     */
    public function getAll(): array {
        return $this->sources;
    }

    /**
     * Get all data source types
     *
     * @return array Array of type strings
     */
    public function getTypes(): array {
        return array_keys($this->sources);
    }

    /**
     * Get data sources as options array (for select fields)
     *
     * @return array
     */
    public function getAsOptions(): array {
        $options = [];

        foreach ($this->sources as $type => $source) {
            $options[$type] = $source->getLabel();
        }

        return $options;
    }

    /**
     * Unregister a data source
     *
     * @param string $type Data source type
     */
    public function unregister(string $type): void {
        unset($this->sources[$type]);
    }

    /**
     * Fetch data from a source
     *
     * @param string $type Data source type
     * @param array $settings Widget settings
     * @param array $config Data source configuration
     * @return array
     */
    public function fetch(string $type, array $settings, array $config): array {
        $source = $this->get($type);

        if ($source === null) {
            return [];
        }

        return $source->fetch($settings, $config);
    }
}
