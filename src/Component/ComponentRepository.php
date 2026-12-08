<?php
/**
 * Component Repository
 *
 * Database operations for design system components.
 *
 * @package WPOS\Component
 */

namespace WPOS\Component;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;

/**
 * Repository class for component CRUD operations
 */
class ComponentRepository {

    /**
     * In-memory cache for loaded components (request-scoped)
     */
    private array $cache = [];

    /**
     * Cache TTL for component definitions (1 hour)
     */
    private const CACHE_TTL = 3600;

    /**
     * Get all components
     *
     * @return array Array of component data
     */
    public function getAll(): array {
        global $wpdb;

        $table = Schema::componentsTable();
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY type, title ASC",
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        $components = [];
        foreach ($results as $row) {
            $components[] = $this->hydrateComponent($row);
        }

        return $components;
    }

    /**
     * Get all active components
     *
     * @return array Array of active component data
     */
    public function getAllActive(): array {
        global $wpdb;

        $table = Schema::componentsTable();
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY type, title ASC",
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        $components = [];
        foreach ($results as $row) {
            $components[] = $this->hydrateComponent($row);
        }

        return $components;
    }

    /**
     * Find a component by ID
     *
     * @param int $id Component ID
     * @return array|null Component data or null
     */
    public function find(int $id): ?array {
        return $this->getById($id);
    }

    /**
     * Get a component by ID
     *
     * @param int $id Component ID
     * @return array|null Component data or null
     */
    public function getById(int $id): ?array {
        // Check in-memory cache first
        if (isset($this->cache['id_' . $id])) {
            return $this->cache['id_' . $id];
        }

        global $wpdb;

        $table = Schema::componentsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $component = $this->hydrateComponent($row);

        // Cache in memory
        $this->cache['id_' . $id] = $component;
        $this->cache['name_' . $component['name']] = $component;

        return $component;
    }

    /**
     * Find a component by name
     *
     * @param string $name Component name
     * @return array|null Component data or null
     */
    public function findByName(string $name): ?array {
        // Check in-memory cache first
        if (isset($this->cache['name_' . $name])) {
            return $this->cache['name_' . $name];
        }

        global $wpdb;

        $table = Schema::componentsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE name = %s", $name),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $component = $this->hydrateComponent($row);

        // Cache in memory
        $this->cache['id_' . $component['id']] = $component;
        $this->cache['name_' . $name] = $component;

        return $component;
    }

    /**
     * Create a new component
     *
     * @param array $data Component data
     * @return int|false The new component ID or false on failure
     */
    public function create(array $data) {
        global $wpdb;

        $table = Schema::componentsTable();

        // Prepare props JSON
        $props_schema = isset($data['props']) ? wp_json_encode($data['props']) : '{}';

        $result = $wpdb->insert(
            $table,
            [
                'name' => $data['name'],
                'title' => $data['title'],
                'description' => $data['description'] ?? '',
                'type' => $data['type'] ?? 'primitive',
                'html_template' => $data['html_template'] ?? '',
                'css_template' => $data['css_template'] ?? '',
                'props_schema' => $props_schema,
                'checksum' => $data['checksum'] ?? null,
                'is_system' => $data['is_system'] ?? 0,
                'is_active' => $data['is_active'] ?? 1,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d']
        );

        if ($result === false) {
            return false;
        }

        $id = $wpdb->insert_id;

        // Clear cache
        $this->clearCache();

        return $id;
    }

    /**
     * Update a component
     *
     * @param int $id Component ID
     * @param array $data Component data to update
     * @return bool True on success, false on failure
     */
    public function update(int $id, array $data): bool {
        global $wpdb;

        $table = Schema::componentsTable();

        // Build update array
        $update = [];
        $format = [];

        if (isset($data['title'])) {
            $update['title'] = $data['title'];
            $format[] = '%s';
        }

        if (isset($data['description'])) {
            $update['description'] = $data['description'];
            $format[] = '%s';
        }

        if (isset($data['type'])) {
            $update['type'] = $data['type'];
            $format[] = '%s';
        }

        if (isset($data['html_template'])) {
            $update['html_template'] = $data['html_template'];
            $format[] = '%s';
        }

        if (isset($data['css_template'])) {
            $update['css_template'] = $data['css_template'];
            $format[] = '%s';
        }

        if (isset($data['props'])) {
            $update['props_schema'] = wp_json_encode($data['props']);
            $format[] = '%s';
        }

        if (isset($data['checksum'])) {
            $update['checksum'] = $data['checksum'];
            $format[] = '%s';
        }

        if (isset($data['is_active'])) {
            $update['is_active'] = (int) $data['is_active'];
            $format[] = '%d';
        }

        if (empty($update)) {
            return true; // Nothing to update
        }

        $result = $wpdb->update(
            $table,
            $update,
            ['id' => $id],
            $format,
            ['%d']
        );

        // Clear cache
        $this->clearCache();

        return $result !== false;
    }

    /**
     * Delete a component
     *
     * @param int $id Component ID
     * @return bool True on success, false on failure
     */
    public function delete(int $id): bool {
        global $wpdb;

        $table = Schema::componentsTable();

        // Check if it's a system component
        $component = $this->find($id);
        if ($component && $component['is_system']) {
            return false; // Cannot delete system components
        }

        $result = $wpdb->delete(
            $table,
            ['id' => $id],
            ['%d']
        );

        // Clear cache
        $this->clearCache();

        return $result !== false;
    }

    /**
     * Get checksums for all components
     *
     * @return array Array of name => { id, checksum }
     */
    public function getAllChecksums(): array {
        global $wpdb;

        $table = Schema::componentsTable();
        $results = $wpdb->get_results(
            "SELECT id, name, checksum FROM {$table}",
            ARRAY_A
        );

        $checksums = [];
        foreach ($results as $row) {
            $checksums[$row['name']] = [
                'id' => (int) $row['id'],
                'checksum' => $row['checksum']
            ];
        }

        return $checksums;
    }

    /**
     * Check if a component name exists
     *
     * @param string $name Component name
     * @param int|null $excludeId Optional ID to exclude from check
     * @return bool True if name exists
     */
    public function nameExists(string $name, ?int $excludeId = null): bool {
        global $wpdb;

        $table = Schema::componentsTable();

        if ($excludeId) {
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE name = %s AND id != %d",
                    $name,
                    $excludeId
                )
            );
        } else {
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE name = %s",
                    $name
                )
            );
        }

        return (int) $count > 0;
    }

    /**
     * Get components by type
     *
     * @param string $type Component type (primitive, molecule, organism)
     * @return array Array of components
     */
    public function getByType(string $type): array {
        global $wpdb;

        $table = Schema::componentsTable();
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE type = %s AND is_active = 1 ORDER BY title ASC",
                $type
            ),
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        $components = [];
        foreach ($results as $row) {
            $components[] = $this->hydrateComponent($row);
        }

        return $components;
    }

    /**
     * Hydrate component data from database row
     *
     * @param array $row Database row
     * @return array Hydrated component data
     */
    private function hydrateComponent(array $row): array {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'title' => $row['title'],
            'description' => $row['description'] ?? '',
            'type' => $row['type'] ?? 'primitive',
            'html_template' => $row['html_template'] ?? '',
            'css_template' => $row['css_template'] ?? '',
            'props' => json_decode($row['props_schema'] ?? '{}', true) ?: [],
            'checksum' => $row['checksum'],
            'is_system' => (bool) $row['is_system'],
            'is_active' => (bool) $row['is_active'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * Clear in-memory cache
     */
    public function clearCache(): void {
        $this->cache = [];
    }
}
