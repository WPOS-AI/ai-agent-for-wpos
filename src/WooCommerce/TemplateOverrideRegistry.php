<?php
/**
 * WooCommerce Template Override Registry
 *
 * @package WPOS
 */

namespace WPOS\WooCommerce;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;

/**
 * Repository for WooCommerce template overrides.
 *
 * Each row maps a WC template name (e.g. "single-product.php",
 * "archive-product.php", "cart/cart.php") to a Twig source string.
 * The TemplateLoader (Step 2) consults find() at runtime via the
 * wc_get_template / wc_get_template_part filters; no theme files are written.
 */
class TemplateOverrideRegistry {

    /**
     * Request-scoped cache of the ACTIVE overrides keyed by template_name.
     * Stored as associative arrays exactly as fetched from the DB
     * (no domain object yet — kept minimal for Step 1).
     *
     * Filled by ONE query the first time anything asks (see find()), not one
     * query per template name: WooCommerce calls wc_get_template() for dozens
     * of distinct names on a single shop or product page.
     *
     * @var array<string,array<string,mixed>>
     */
    private array $cache = [];

    /**
     * Whether $cache holds every active override (the one query has run).
     */
    private bool $cacheLoaded = false;

    /**
     * Whether the underlying table is known to exist.
     * Determined lazily so unit tests / activation order can't crash us.
     */
    private ?bool $tableExists = null;

    /**
     * Status value indicating an override should be applied.
     */
    public const STATUS_ACTIVE = 'active';

    /**
     * Status value indicating an override exists but is disabled.
     */
    public const STATUS_DISABLED = 'disabled';

    /**
     * Find an active override for a given WC template name.
     *
     * @param string $templateName e.g. "single-product.php".
     * @return array<string,mixed>|null Row data or null if not overridden.
     */
    public function find(string $templateName): ?array {
        $templateName = self::normalizeName($templateName);
        if ($templateName === '') {
            return null;
        }

        if ($this->cacheLoaded) {
            return $this->cache[$templateName] ?? null;
        }

        if (!$this->ensureTable()) {
            return null;
        }

        global $wpdb;
        $table = Schema::wcTemplateOverridesTable();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from constant
                "SELECT * FROM {$table} WHERE status = %s",
                self::STATUS_ACTIVE
            ),
            ARRAY_A
        );

        // A failed read is not "no overrides": leave the cache unloaded so the
        // next lookup asks again rather than rendering every page stock.
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            return null;
        }

        $this->cache = [];
        foreach ($rows as $row) {
            $this->cache[(string) $row['template_name']] = $row;
        }
        $this->cacheLoaded = true;

        return $this->cache[$templateName] ?? null;
    }

    /**
     * Forget the request-scoped cache (after any write).
     */
    private function forgetCache(): void {
        $this->cache = [];
        $this->cacheLoaded = false;
    }

    /**
     * Get all overrides regardless of status.
     *
     * @return array<int,array<string,mixed>>
     */
    public function all(): array {
        if (!$this->ensureTable()) {
            return [];
        }

        global $wpdb;
        $table = Schema::wcTemplateOverridesTable();

        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from constant
            "SELECT * FROM {$table} ORDER BY template_name ASC",
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Upsert an override.
     *
     * @param string      $templateName WC template name.
     * @param string      $twigSource   Twig source to render in place of the WC template.
     * @param string      $status       One of STATUS_ACTIVE | STATUS_DISABLED.
     * @param string|null $notes        Optional human notes.
     * @return int|false                The override id, or false on failure.
     */
    public function save(string $templateName, string $twigSource, string $status = self::STATUS_ACTIVE, ?string $notes = null) {
        $templateName = self::normalizeName($templateName);
        if ($templateName === '') {
            return false;
        }
        // The REST layer holds an allowlist; this is the same door checked
        // again where the row is written, so no other caller can store a name
        // that is not a plain relative WC template path.
        if (!self::isValidName($templateName)) {
            return false;
        }
        if (!self::isValidStatus($status)) {
            return false;
        }
        if (!$this->ensureTable()) {
            return false;
        }

        global $wpdb;
        $table = Schema::wcTemplateOverridesTable();
        $now   = current_time('mysql', true);

        $existing = $this->find($templateName) ?? $this->findAnyStatus($templateName);

        if ($existing) {
            $updated = $wpdb->update(
                $table,
                [
                    'twig_source' => $twigSource,
                    'status'      => $status,
                    'notes'       => $notes,
                    'updated_at'  => $now,
                ],
                ['id' => (int) $existing['id']],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );
            if ($updated === false) {
                return false;
            }
            $this->forgetCache();
            return (int) $existing['id'];
        }

        $inserted = $wpdb->insert(
            $table,
            [
                'template_name' => $templateName,
                'twig_source'   => $twigSource,
                'status'        => $status,
                'notes'         => $notes,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s']
        );

        if ($inserted === false) {
            return false;
        }

        $this->forgetCache();
        return (int) $wpdb->insert_id;
    }

    /**
     * Delete an override entirely.
     *
     * @param string $templateName WC template name.
     * @return bool True if a row was removed.
     */
    public function delete(string $templateName): bool {
        $templateName = self::normalizeName($templateName);
        if ($templateName === '' || !$this->ensureTable()) {
            return false;
        }

        global $wpdb;
        $table = Schema::wcTemplateOverridesTable();

        $deleted = $wpdb->delete(
            $table,
            ['template_name' => $templateName],
            ['%s']
        );

        $this->forgetCache();
        return $deleted !== false && $deleted > 0;
    }

    /**
     * Normalize a WC template name for storage / lookup:
     * lowercased, slashes preserved, leading/trailing whitespace + slashes stripped.
     *
     * NB: input is trusted to be a real WC template name (e.g. comes from
     * wc_get_template's $template_name arg or from a curated allowlist in
     * the REST endpoint). We do not attempt to validate against WC's
     * actual on-disk template list here — that belongs in the REST layer.
     *
     * @param string $name Raw template name.
     * @return string
     */
    public static function normalizeName(string $name): string {
        $name = strtolower(trim($name));
        $name = ltrim($name, '/\\');
        return $name;
    }

    /**
     * Whether a (normalized) name is a plain relative WC template path:
     * lowercase segments of [a-z0-9_-] joined by "/", ending ".php". No dots
     * elsewhere, so no "..", no absolute or stream paths, no NUL or backslash.
     */
    public static function isValidName(string $name): bool {
        return (bool) preg_match('#^[a-z0-9][a-z0-9_-]*(?:/[a-z0-9][a-z0-9_-]*)*\.php$#', $name);
    }

    /**
     * Whether a status value is one we accept.
     */
    public static function isValidStatus(string $status): bool {
        return $status === self::STATUS_ACTIVE || $status === self::STATUS_DISABLED;
    }

    /**
     * Find an override regardless of status (used by save() to detect updates
     * vs inserts when a disabled row already exists).
     *
     * @param string $templateName Already normalized.
     * @return array<string,mixed>|null
     */
    private function findAnyStatus(string $templateName): ?array {
        global $wpdb;
        $table = Schema::wcTemplateOverridesTable();

        $row = $wpdb->get_row(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM {$table} WHERE template_name = %s LIMIT 1",
                $templateName
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * Lazy check that the table exists; results memoized per-request.
     */
    private function ensureTable(): bool {
        if ($this->tableExists === null) {
            $this->tableExists = Schema::tableExists(Schema::TABLE_WC_TEMPLATE_OVERRIDES);
        }
        return $this->tableExists;
    }
}
