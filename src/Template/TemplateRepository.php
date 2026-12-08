<?php
/**
 * Template Repository
 *
 * Handles database operations for site templates (headers, footers, etc.).
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

/**
 * Template Repository class
 */
class TemplateRepository {

    /**
     * Table name
     *
     * @var string
     */
    private string $table;

    /**
     * Constructor
     */
    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'wpos_templates';
    }

    /**
     * Get all templates
     *
     * @return array Array of templates
     */
    public function getAll(): array {
        global $wpdb;

        $results = $wpdb->get_results(
            "SELECT * FROM {$this->table} ORDER BY type, title",
            ARRAY_A
        );

        return array_map([$this, 'decodeTemplate'], $results ?: []);
    }

    /**
     * Find a template by ID
     *
     * @param int $id Template ID
     * @return array|null Template data or null
     */
    public function find(int $id): ?array {
        global $wpdb;

        $result = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", $id),
            ARRAY_A
        );

        return $result ? $this->decodeTemplate($result) : null;
    }

    /**
     * Find a template by name
     *
     * @param string $name Template name
     * @return array|null Template data or null
     */
    public function findByName(string $name): ?array {
        global $wpdb;

        $result = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE name = %s", $name),
            ARRAY_A
        );

        return $result ? $this->decodeTemplate($result) : null;
    }

    /**
     * Get templates by type
     *
     * @param string $type Template type (header, footer, single, archive)
     * @return array Array of templates
     */
    public function getByType(string $type): array {
        global $wpdb;

        $results = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE type = %s ORDER BY title", $type),
            ARRAY_A
        );

        return array_map([$this, 'decodeTemplate'], $results ?: []);
    }

    /**
     * Get active template for a type
     *
     * @param string $type Template type
     * @return array|null Active template or null
     */
    public function getActiveByType(string $type): ?array {
        global $wpdb;

        $result = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE type = %s AND is_active = 1 LIMIT 1",
                $type
            ),
            ARRAY_A
        );

        return $result ? $this->decodeTemplate($result) : null;
    }

    /**
     * Create a new template
     *
     * @param array $data Template data
     * @return int|false Template ID or false on failure
     */
    public function create(array $data) {
        global $wpdb;

        $result = $wpdb->insert(
            $this->table,
            [
                'name' => $data['name'],
                'title' => $data['title'],
                'description' => $data['description'] ?? '',
                'type' => $data['type'] ?? 'header',
                'html_template' => $data['html_template'] ?? '',
                'css_template' => $data['css_template'] ?? '',
                'display_conditions' => json_encode($data['display'] ?? []),
                'options' => json_encode($data['options'] ?? []),
                'page_id' => $data['page_id'] ?? null,
                'checksum' => $data['checksum'] ?? null,
                'is_active' => $data['is_active'] ?? false,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s']
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Update a template
     *
     * @param int $id Template ID
     * @param array $data Template data
     * @return bool Success
     */
    public function update(int $id, array $data): bool {
        global $wpdb;

        $updateData = ['updated_at' => current_time('mysql')];
        $format = ['%s'];

        if (isset($data['name'])) {
            $updateData['name'] = $data['name'];
            $format[] = '%s';
        }
        if (isset($data['title'])) {
            $updateData['title'] = $data['title'];
            $format[] = '%s';
        }
        if (isset($data['description'])) {
            $updateData['description'] = $data['description'];
            $format[] = '%s';
        }
        if (isset($data['type'])) {
            $updateData['type'] = $data['type'];
            $format[] = '%s';
        }
        if (isset($data['html_template'])) {
            $updateData['html_template'] = $data['html_template'];
            $format[] = '%s';
        }
        if (isset($data['css_template'])) {
            $updateData['css_template'] = $data['css_template'];
            $format[] = '%s';
        }
        if (isset($data['display'])) {
            $updateData['display_conditions'] = json_encode($data['display']);
            $format[] = '%s';
        }
        if (isset($data['options'])) {
            $updateData['options'] = json_encode($data['options']);
            $format[] = '%s';
        }
        if (isset($data['page_id'])) {
            $updateData['page_id'] = $data['page_id'];
            $format[] = '%d';
        }
        if (isset($data['checksum'])) {
            $updateData['checksum'] = $data['checksum'];
            $format[] = '%s';
        }
        if (isset($data['is_active'])) {
            $updateData['is_active'] = $data['is_active'] ? 1 : 0;
            $format[] = '%d';
        }

        $result = $wpdb->update(
            $this->table,
            $updateData,
            ['id' => $id],
            $format,
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Delete a template
     *
     * @param int $id Template ID
     * @return bool Success
     */
    public function delete(int $id): bool {
        global $wpdb;

        $result = $wpdb->delete(
            $this->table,
            ['id' => $id],
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Check if a template name exists
     *
     * @param string $name Template name
     * @param int|null $excludeId ID to exclude from check
     * @return bool Whether name exists
     */
    public function nameExists(string $name, ?int $excludeId = null): bool {
        global $wpdb;

        $sql = "SELECT COUNT(*) FROM {$this->table} WHERE name = %s";
        $params = [$name];

        if ($excludeId) {
            $sql .= " AND id != %d";
            $params[] = $excludeId;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
        $count = (int) $wpdb->get_var($wpdb->prepare($sql, ...$params));
        return $count > 0;
    }

    /**
     * Get checksums for all templates
     *
     * @return array Associative array of name => checksum
     */
    public function getAllChecksums(): array {
        global $wpdb;

        $results = $wpdb->get_results(
            "SELECT name, checksum FROM {$this->table}",
            ARRAY_A
        );

        $checksums = [];
        foreach ($results ?: [] as $row) {
            $checksums[$row['name']] = $row['checksum'];
        }

        return $checksums;
    }

    /**
     * Activate a template (deactivate others of same type)
     *
     * @param int $id Template ID
     * @return bool Success
     */
    public function activate(int $id): bool {
        global $wpdb;

        // Get template type
        $template = $this->find($id);
        if (!$template) {
            return false;
        }

        // Deactivate all templates of this type
        $wpdb->update(
            $this->table,
            ['is_active' => 0],
            ['type' => $template['type']],
            ['%d'],
            ['%s']
        );

        // Activate the specified template
        return $this->update($id, ['is_active' => true]);
    }

    /**
     * Decode template from database format
     *
     * @param array $row Database row
     * @return array Decoded template
     */
    private function decodeTemplate(array $row): array {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'title' => $row['title'],
            'description' => $row['description'],
            'type' => $row['type'],
            'html_template' => $row['html_template'],
            'css_template' => $row['css_template'],
            'display' => json_decode($row['display_conditions'], true) ?: [],
            'options' => json_decode($row['options'], true) ?: [],
            'page_id' => $row['page_id'] ? (int) $row['page_id'] : null,
            'checksum' => $row['checksum'],
            'is_active' => (bool) $row['is_active'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
