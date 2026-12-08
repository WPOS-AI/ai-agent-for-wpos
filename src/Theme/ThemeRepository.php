<?php
/**
 * Theme Repository
 *
 * Database operations for design system themes.
 *
 * @package WPOS\Theme
 */

namespace WPOS\Theme;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;

/**
 * Repository class for theme CRUD operations
 */
class ThemeRepository {

    /**
     * In-memory cache for loaded themes (request-scoped)
     */
    private array $cache = [];

    /**
     * Cache TTL for theme definitions (1 hour)
     */
    private const CACHE_TTL = 3600;

    /**
     * Get all themes
     *
     * @return array Array of theme data
     */
    public function getAll(): array {
        global $wpdb;

        $table = Schema::themesTable();
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY title ASC",
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        $themes = [];
        foreach ($results as $row) {
            $themes[] = $this->hydrateTheme($row);
        }

        return $themes;
    }

    /**
     * Get the active theme
     *
     * @return array|null Active theme data or null
     */
    public function getActive(): ?array {
        global $wpdb;

        $table = Schema::themesTable();
        $row = $wpdb->get_row(
            "SELECT * FROM {$table} WHERE is_active = 1 LIMIT 1",
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        return $this->hydrateTheme($row);
    }

    /**
     * Find a theme by ID
     *
     * @param int $id Theme ID
     * @return array|null Theme data or null
     */
    public function find(int $id): ?array {
        return $this->getById($id);
    }

    /**
     * Get a theme by ID
     *
     * @param int $id Theme ID
     * @return array|null Theme data or null
     */
    public function getById(int $id): ?array {
        // Check in-memory cache first
        if (isset($this->cache['id_' . $id])) {
            return $this->cache['id_' . $id];
        }

        global $wpdb;

        $table = Schema::themesTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $theme = $this->hydrateTheme($row);

        // Cache in memory
        $this->cache['id_' . $id] = $theme;
        $this->cache['name_' . $theme['name']] = $theme;

        return $theme;
    }

    /**
     * Find a theme by name
     *
     * @param string $name Theme name
     * @return array|null Theme data or null
     */
    public function findByName(string $name): ?array {
        // Check in-memory cache first
        if (isset($this->cache['name_' . $name])) {
            return $this->cache['name_' . $name];
        }

        global $wpdb;

        $table = Schema::themesTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE name = %s", $name),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $theme = $this->hydrateTheme($row);

        // Cache in memory
        $this->cache['id_' . $theme['id']] = $theme;
        $this->cache['name_' . $name] = $theme;

        return $theme;
    }

    /**
     * Create a new theme
     *
     * @param array $data Theme data
     * @return int|false The new theme ID or false on failure
     */
    public function create(array $data) {
        global $wpdb;

        $table = Schema::themesTable();

        // Prepare tokens JSON
        $tokens_json = isset($data['tokens']) ? wp_json_encode($data['tokens']) : '{}';

        // Generate CSS variables from tokens, scoped to theme slug
        $css_variables = $this->generateCssVariables($data['tokens'] ?? [], $data['name'] ?? '');

        $result = $wpdb->insert(
            $table,
            [
                'name' => $data['name'],
                'title' => $data['title'],
                'description' => $data['description'] ?? '',
                'preset' => $data['preset'] ?? 'minimal',
                'tokens_css' => $data['tokens_css'] ?? '',
                'custom_css' => $data['custom_css'] ?? '',
                'tokens_json' => $tokens_json,
                'css_variables' => $css_variables,
                'checksum' => $data['checksum'] ?? null,
                'is_active' => $data['is_active'] ?? 0,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d']
        );

        if ($result === false) {
            return false;
        }

        $id = $wpdb->insert_id;

        // Clear cache
        $this->clearCache();
        $this->themesChanged();
        if (!empty($data['is_active'])) {
            $this->purgePageCache('design theme created active');
        }

        return $id;
    }

    /**
     * Update a theme
     *
     * @param int $id Theme ID
     * @param array $data Theme data to update
     * @return bool True on success, false on failure
     */
    public function update(int $id, array $data): bool {
        global $wpdb;

        $table = Schema::themesTable();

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

        if (isset($data['preset'])) {
            $update['preset'] = $data['preset'];
            $format[] = '%s';
        }

        if (isset($data['tokens_css'])) {
            $update['tokens_css'] = $data['tokens_css'];
            $format[] = '%s';
        }

        if (isset($data['custom_css'])) {
            $update['custom_css'] = $data['custom_css'];
            $format[] = '%s';
        }

        if (isset($data['tokens'])) {
            $update['tokens_json'] = wp_json_encode($data['tokens']);
            $format[] = '%s';

            // Regenerate CSS variables — need theme slug for scoped prefix
            $themeSlug = $data['name'] ?? '';
            if ($themeSlug === '') {
                $existing = $this->getById($id);
                $themeSlug = $existing['name'] ?? '';
            }
            $update['css_variables'] = $this->generateCssVariables($data['tokens'], $themeSlug);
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
        $this->themesChanged();
        if ($result) {
            $this->purgePageCache(sprintf('design theme #%d changed', $id));
        }

        return $result !== false;
    }

    /**
     * Delete a theme
     *
     * @param int $id Theme ID
     * @return bool True on success, false on failure
     */
    public function delete(int $id): bool {
        global $wpdb;

        $table = Schema::themesTable();

        $result = $wpdb->delete(
            $table,
            ['id' => $id],
            ['%d']
        );

        // Clear cache
        $this->clearCache();
        $this->themesChanged();
        if ($result) {
            $this->purgePageCache(sprintf('design theme #%d deleted', $id));
        }

        return $result !== false;
    }

    /**
     * Activate a theme (deactivates all others)
     *
     * @param int $id Theme ID to activate
     * @return bool True on success, false on failure
     */
    public function activate(int $id): bool {
        global $wpdb;

        $table = Schema::themesTable();

        // Deactivate all themes first
        $wpdb->update(
            $table,
            ['is_active' => 0],
            ['is_active' => 1],
            ['%d'],
            ['%d']
        );

        // Activate the specified theme
        $result = $wpdb->update(
            $table,
            ['is_active' => 1],
            ['id' => $id],
            ['%d'],
            ['%d']
        );

        // Clear cache
        $this->clearCache();
        $this->themesChanged();
        if ($result !== false) {
            $this->purgePageCache(sprintf('design theme #%d activated', $id));
        }

        return $result !== false;
    }

    /**
     * Get checksums for all themes
     *
     * @return array Array of name => { id, checksum }
     */
    public function getAllChecksums(): array {
        global $wpdb;

        $table = Schema::themesTable();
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
     * Check if a theme name exists
     *
     * @param string $name Theme name
     * @param int|null $excludeId Optional ID to exclude from check
     * @return bool True if name exists
     */
    public function nameExists(string $name, ?int $excludeId = null): bool {
        global $wpdb;

        $table = Schema::themesTable();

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
     * Hydrate theme data from database row
     *
     * @param array $row Database row
     * @return array Hydrated theme data
     */
    private function hydrateTheme(array $row): array {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'title' => $row['title'],
            'description' => $row['description'] ?? '',
            'preset' => $row['preset'] ?? 'minimal',
            'tokens_css' => $row['tokens_css'] ?? '',
            'custom_css' => $row['custom_css'] ?? '',
            'tokens' => json_decode($row['tokens_json'] ?? '{}', true) ?: [],
            'css_variables' => $row['css_variables'] ?? '',
            'checksum' => $row['checksum'],
            'is_active' => (bool) $row['is_active'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * Generate CSS variables from tokens
     *
     * @param array $tokens Theme tokens
     * @return string CSS variables string
     */
    /**
     * Generate CSS variables from tokens, scoped to the theme's slug.
     *
     * Outputs BOTH new-format and legacy variables inside .wpc-theme-{slug}:
     *   --wpc-{slug}-color-primary: #fff;   (new — unique per theme)
     *   --color-primary: #fff;              (legacy — for existing widgets)
     *   --font-heading: ...;                (legacy shorthand)
     *   --space-md: ...;                    (legacy shorthand)
     *
     * This ensures multiple themes on one page never conflict (new format),
     * while existing widgets using var(--color-primary) continue to work
     * because the legacy vars cascade from the .wpc-theme-{slug} ancestor.
     *
     * @param array  $tokens     Theme tokens
     * @param string $themeSlug  Theme name/slug (sanitized to lowercase alphanumeric + hyphens)
     * @return string CSS variables string
     */
    private function generateCssVariables(array $tokens, string $themeSlug = ''): string {
        // Normalize slug: lowercase, replace underscores with hyphens, strip non-alphanumeric
        $slug = preg_replace('/[^a-z0-9\-]/', '', str_replace('_', '-', strtolower($themeSlug)));
        if ($slug === '') {
            $slug = 'default';
        }

        $lines = [".wpc-theme-{$slug} {"];

        $categories = [
            'colors' => 'color',
            'fonts'  => 'font',
            'spacing' => 'space',
            'radius' => 'radius',
        ];

        foreach ($categories as $category => $prefix) {
            if (!empty($tokens[$category])) {
                foreach ($tokens[$category] as $key => $value) {
                    // Sanitize key: only allow alphanumeric, hyphens, underscores
                    $safeKey = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $key);
                    // Sanitize value: strip semicolons, closing braces, newlines to prevent CSS injection
                    $safeValue = str_replace([';', '}', '{', "\n", "\r", '</'], '', (string) $value);
                    if ($safeKey !== '') {
                        // New format: --wpc-{slug}-{prefix}-{key} (unique per theme)
                        $lines[] = "  --wpc-{$slug}-{$prefix}-{$safeKey}: {$safeValue};";
                        // Legacy format: --{prefix}-{key} (for existing widgets)
                        $lines[] = "  --{$prefix}-{$safeKey}: {$safeValue};";
                    }
                }
            }
        }

        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * Tell listeners a theme row changed (ThemeProvider rewrites the cached
     * front-end stylesheet, PG-018).
     */
    private function themesChanged(): void {
        if (function_exists('do_action')) {
            do_action('wpos_themes_changed');
        }
    }

    /**
     * The design theme's tokens and CSS style every page: the host page cache
     * and CDN must drop all of them (PG-059), once, when the request ends.
     */
    private function purgePageCache(string $reason): void {
        \WPOS\Cache\PageCachePurge::queueAll($reason);
    }

    /**
     * Clear in-memory cache
     */
    public function clearCache(): void {
        $this->cache = [];
    }
}
