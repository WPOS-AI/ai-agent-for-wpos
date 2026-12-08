<?php
/**
 * Migration Manager
 *
 * Manages database schema migrations with version tracking.
 *
 * @package WPOS\Database
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal developer errors (unregistered service, bad migration file); messages hold no user input, are logged, never printed as HTML.

/**
 * Migration Manager class
 */
class MigrationManager {

    /**
     * Table name for tracking migrations
     */
    private const MIGRATIONS_TABLE = 'wpos_migrations';

    /**
     * Directory containing migration files
     */
    private string $migrationsPath;

    /**
     * Constructor
     */
    public function __construct() {
        $this->migrationsPath = dirname(__DIR__, 2) . '/migrations';
    }

    /**
     * Run all pending migrations
     *
     * @return array List of applied migrations
     */
    public function migrate(): array {
        $this->ensureMigrationsTable();
        $applied = [];

        $migrations = $this->getPendingMigrations();
        foreach ($migrations as $migration) {
            try {
                $this->runMigration($migration);
                $this->recordMigration($migration);
                $applied[] = $migration;
            } catch (\Exception $e) {
                \error_log("EWB Migration failed: {$migration} - " . $e->getMessage());
                throw $e;
            }
        }

        return $applied;
    }

    /**
     * Get list of pending migrations
     *
     * @return array List of migration filenames (without .php extension)
     */
    private function getPendingMigrations(): array {
        global $wpdb;

        // Get all migration files
        $files = glob($this->migrationsPath . '/*.php');
        if ($files === false) {
            return [];
        }

        $migrations = array_map(function($f) {
            return basename($f, '.php');
        }, $files);
        sort($migrations);

        // Get already applied migrations
        $migrationsTable = $this->getMigrationsTableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $applied = $wpdb->get_col("SELECT migration FROM {$migrationsTable}");
        if ($applied === null) {
            $applied = [];
        }

        // Return only pending migrations
        return array_diff($migrations, $applied);
    }

    /**
     * Run a single migration
     *
     * @param string $migration Migration filename (without .php)
     * @throws \Exception If migration file doesn't exist or fails
     */
    private function runMigration(string $migration): void {
        $file = $this->migrationsPath . '/' . $migration . '.php';

        if (!file_exists($file)) {
            throw new \Exception("Migration file not found: {$migration}");
        }

        // Include the migration file
        require_once $file;

        // Call the namespaced up function: wpos_migration_{NNN}_up()
        // Migration files use the numeric prefix only (e.g., 001 from 001_add_widgets_indexes)
        $prefix = explode('_', $migration, 2)[0];
        $functionName = 'wpos_migration_' . $prefix . '_up';
        // Also try the legacy 'up' function name
        if (function_exists($functionName)) {
            $functionName();
        } elseif (function_exists('up')) {
            up();
        } else {
            throw new \Exception("Migration {$migration} does not define a {$functionName}() or up() function");
        }
    }

    /**
     * Record a successful migration
     *
     * @param string $migration Migration filename
     */
    private function recordMigration(string $migration): void {
        global $wpdb;

        $migrationsTable = $this->getMigrationsTableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->insert(
            $migrationsTable,
            [
                'migration' => $migration,
                'applied_at' => current_time('mysql'),
            ],
            ['%s', '%s']
        );
    }

    /**
     * Ensure migrations tracking table exists
     */
    private function ensureMigrationsTable(): void {
        global $wpdb;

        $table = $this->getMigrationsTableName();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            migration VARCHAR(255) NOT NULL,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_migration (migration)
        ) ENGINE=InnoDB {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Get full migrations table name with prefix
     *
     * @return string
     */
    private function getMigrationsTableName(): string {
        global $wpdb;
        return $wpdb->prefix . self::MIGRATIONS_TABLE;
    }

    /**
     * Check if migrations table exists
     *
     * @return bool
     */
    public function migrationsTableExists(): bool {
        global $wpdb;
        $table = $this->getMigrationsTableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        return $result === $table;
    }

    /**
     * Get list of applied migrations
     *
     * @return array
     */
    public function getAppliedMigrations(): array {
        global $wpdb;

        if (!$this->migrationsTableExists()) {
            return [];
        }

        $table = $this->getMigrationsTableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $results = $wpdb->get_results("SELECT migration, applied_at FROM {$table} ORDER BY id ASC");

        if ($results === null) {
            return [];
        }

        return $results;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
