<?php
/**
 * Database Migrator
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Migrator class for handling database schema changes
 */
class Migrator {

    /**
     * Current database version
     */
    const DB_VERSION = '1.10.0';

    /**
     * Option name for storing the current DB version
     */
    const VERSION_OPTION = 'wpos_db_version';

    /**
     * Transient that holds off the next attempt after one failed, so a schema
     * that cannot be created is retried every few minutes, not on every
     * admin request.
     */
    const RETRY_TRANSIENT = 'wpos_migration_retry_after';

    /**
     * Seconds to wait before the first retry of a failed migration. Each
     * further consecutive failure doubles the wait, up to RETRY_MAX.
     */
    const RETRY_AFTER = 300;

    /**
     * Longest wait between retries, however many attempts have failed.
     */
    const RETRY_MAX = 86400;

    /**
     * Option counting consecutive failed migrations, so a table a host can
     * never create (permissions, engine) backs off instead of running dbDelta
     * and logging every five minutes for good. Cleared on success.
     */
    const RETRY_FAILURES_OPTION = 'wpos_migration_failures';

    /**
     * Transient that spaces out the missing-table check on sites already
     * stamped with DB_VERSION.
     */
    const HEALTH_TRANSIENT = 'wpos_schema_checked';

    /**
     * Seconds between missing-table checks on an up-to-date site.
     */
    const HEALTH_CHECK_EVERY = 86400;

    /**
     * Run migrations if needed
     *
     * The version is stamped only when the schema is really there afterwards.
     * It used to be stamped unconditionally, so one failed CREATE TABLE was
     * never retried and left a plugin that looked migrated and was not.
     */
    public static function run(): void {
        // Never create tables while the stored-name move (RenameMigration) is
        // pending: dbDelta would make empty wpos_* tables next to the
        // wpcursor_* ones still holding the data. The move runs first, at
        // plugins_loaded 0 and on activation; this only waits out a request
        // that lost its lock to another one doing the move.
        if (class_exists(\WPOS\Core\RenameMigration::class) && !\WPOS\Core\RenameMigration::isComplete()) {
            return;
        }

        $installed_version = get_option(self::VERSION_OPTION, '0');

        if (version_compare($installed_version, self::DB_VERSION, '<')) {
            if (get_transient(self::RETRY_TRANSIENT)) {
                return;
            }

            if (self::migrate()) {
                update_option(self::VERSION_OPTION, self::DB_VERSION);
                self::clearRetryHold();
                return;
            }

            self::holdOffAfterFailure();
            return;
        }

        self::repairMissingTables();
    }

    /**
     * Recreate any plugin table missing on a site already stamped current.
     *
     * Sites stamped before run() learned to verify its tables (or that lost a
     * table since) never re-ran migrate(), so e.g. the file-revisions table
     * stayed missing and snippet revisions were silently dropped. Once a day
     * at most: one SHOW TABLES per plugin table, and dbDelta only if one is
     * missing. Version-specific migrations do not re-run (the stored version
     * is current); dbDelta creates the tables from Schema.
     */
    private static function repairMissingTables(): void {
        if (get_transient(self::HEALTH_TRANSIENT) || get_transient(self::RETRY_TRANSIENT)) {
            return;
        }
        set_transient(self::HEALTH_TRANSIENT, 1, self::HEALTH_CHECK_EVERY);

        if (empty(self::missingTables())) {
            return;
        }

        if (self::migrate()) {
            self::clearRetryHold();
            return;
        }

        self::holdOffAfterFailure();
        // Re-check after the retry window, not a day later.
        delete_transient(self::HEALTH_TRANSIENT);
    }

    /**
     * Seconds to hold off after the given number of consecutive failures:
     * RETRY_AFTER, then doubled per failure (5 min, 10, 20, ...), capped at
     * RETRY_MAX.
     *
     * @param int $failures Consecutive failed attempts, including this one
     * @return int
     */
    public static function retryWindow(int $failures): int {
        $window = self::RETRY_AFTER;
        for ($i = 1; $i < $failures && $window < self::RETRY_MAX; $i++) {
            $window *= 2;
        }
        return min($window, self::RETRY_MAX);
    }

    /**
     * Record one more failed attempt and hold off the next for a window that
     * doubles with each consecutive failure.
     */
    private static function holdOffAfterFailure(): void {
        $failures = (int) get_option(self::RETRY_FAILURES_OPTION, 0) + 1;
        update_option(self::RETRY_FAILURES_OPTION, $failures, false);
        set_transient(self::RETRY_TRANSIENT, 1, self::retryWindow($failures));
    }

    /**
     * A migration succeeded: lift the hold and reset the back-off.
     */
    private static function clearRetryHold(): void {
        delete_transient(self::RETRY_TRANSIENT);
        delete_option(self::RETRY_FAILURES_OPTION);
    }

    /**
     * Run the migration
     *
     * @return bool Whether every plugin table exists once it has run.
     */
    private static function migrate(): bool {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // Get all table SQL statements
        $sql_statements = Schema::getAllTablesSql();

        // Run dbDelta for each statement
        foreach ($sql_statements as $sql) {
            dbDelta($sql);
        }

        // Run version-specific migrations
        self::runVersionMigrations();

        $missing = self::missingTables();
        if (!empty($missing)) {
            global $wpdb;
            \error_log('WPOS: migration to ' . self::DB_VERSION . ' left these tables missing, will retry: '
                . implode(', ', $missing) . '. ' . ($wpdb->last_error ?? ''));
            return false;
        }

        return true;
    }

    /**
     * Plugin tables (without prefix) that do not exist.
     *
     * @return string[]
     */
    public static function missingTables(): array {
        $missing = [];
        foreach (Schema::allTableNames() as $table) {
            if (!Schema::tableExists($table)) {
                $missing[] = $table;
            }
        }
        return $missing;
    }

    /**
     * Run version-specific migrations
     */
    private static function runVersionMigrations(): void {
        $installed_version = get_option(self::VERSION_OPTION, '0');

        // Example: Migration from 0 to 1.0.0
        if (version_compare($installed_version, '1.0.0', '<')) {
            self::migrateToV100();
        }

        // Migration to 1.1.0 - Add snippets table
        if (version_compare($installed_version, '1.1.0', '<')) {
            self::migrateToV110();
        }

        // Migration to 1.2.0 - Add Design System Framework tables (themes, components, templates)
        if (version_compare($installed_version, '1.2.0', '<')) {
            self::migrateToV120();
        }

        // Migration to 1.3.0 - Add Twig compilation cache table
        if (version_compare($installed_version, '1.3.0', '<')) {
            self::migrateToV130();
        }

        // Migration to 1.4.0 - Add SEO Engine tables
        if (version_compare($installed_version, '1.4.0', '<')) {
            self::migrateToV140();
        }

        // Migration to 1.5.0 - Add theme_id to widgets table
        if (version_compare($installed_version, '1.5.0', '<')) {
            self::migrateToV150();
        }

        // Migration to 1.6.0 - Regenerate theme css_variables to scoped format
        if (version_compare($installed_version, '1.6.0', '<')) {
            self::migrateToV160();
        }

        // Migration to 1.7.0 - Add WooCommerce template overrides table
        if (version_compare($installed_version, '1.7.0', '<')) {
            self::migrateToV170();
        }

        // Migration to 1.8.0 - Add snippet execution audit log
        if (version_compare($installed_version, '1.8.0', '<')) {
            self::migrateToV180();
        }

        // Migration to 1.10.0 - Backfill the one-time auto-scan gate for
        // sites already licensed before it shipped (kanban #357 review,
        // blocking 2).
        if (version_compare($installed_version, '1.10.0', '<')) {
            self::migrateToV1100();
        }
    }

    /**
     * Migration to version 1.8.0 - Snippet execution audit log.
     *
     * The runs table itself is created by dbDelta in migrate(); this adds the
     * per-snippet `audit_runs` opt-in column, which dbDelta does not reliably
     * add to an existing table (same reason as the v1.5.0 theme_id migration).
     */
    private static function migrateToV180(): void {
        self::ensureSnippetAuditSchema();
    }

    /**
     * Migration to version 1.10.0 - backfill `wpos_site_scanned` for
     * sites that were already licensed before the one-time auto site-scan
     * (kanban #353 / #357) existed.
     *
     * The scan's fire effect (ChatContext.tsx) and ChatArea's connecting-
     * window hold are both gated on the `wpos_site_scanned` option,
     * which is brand new — every pre-existing site reads it as unset, making
     * it indistinguishable from a genuinely fresh install by that option
     * alone. This runs exactly once, at the moment a site crosses this DB
     * version, and relies on `run()`'s version gate to make "crossing this
     * version" mean what it needs to mean:
     *
     *  - A genuinely fresh install starts at DB_VERSION '0' and races through
     *    every migration step (including this one) on its very first
     *    `admin_init`, before the user has ever entered a license key — so
     *    `wpos_activated_before` is correctly still unset here, and
     *    this leaves `wpos_site_scanned` alone (the scan stays
     *    eligible, exactly as intended).
     *  - An existing site that was already activated under an older plugin
     *    version has `wpos_activated_before` already set (Chat\Api's
     *    license-validate handler sets it the moment a license first became
     *    valid, and never clears it — see ReactChatPage::getConfig's
     *    `everActivated`) — so this marks it scanned, and neither the scan
     *    nor the hold ever applies to it.
     *
     * Order matters only in that this must run AFTER any code path that
     * would set `wpos_activated_before` for reasons unrelated to
     * "this site actually has history" — there is none; it is set only by a
     * real license validation.
     */
    private static function migrateToV1100(): void {
        if (get_option('wpos_activated_before')) {
            update_option('wpos_site_scanned', '1', false);
        }
    }

    /**
     * Ensure the snippet audit-log schema exists, creating it if it does not.
     *
     * Deliberately idempotent and safe to call at any time. run() used to bump
     * VERSION_OPTION unconditionally after migrate(), so a migration that failed
     * once — a transient DB error, a half-deployed file tree — was never
     * retried, leaving the site permanently without the audit table. It now
     * stamps only when every table exists; this stays as the targeted repair.
     *
     * That failure mode matters more here than for other tables: OneShotExecutor
     * refuses to execute anything it cannot audit, so a missing table doesn't
     * corrupt anything, but it does disable one-shot execution entirely until
     * someone notices. Repairing on sight is cheaper than diagnosing that.
     *
     * @return bool True if the schema is present (or was repaired)
     */
    public static function ensureSnippetAuditSchema(): bool {
        global $wpdb;

        if (!Schema::tableExists(Schema::TABLE_SNIPPET_RUNS)) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta(Schema::getSnippetRunsTableSql());

            if (!Schema::tableExists(Schema::TABLE_SNIPPET_RUNS)) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                \error_log('WPOS: could not create the snippet audit log table — one-shot execution will be unavailable. ' . $wpdb->last_error);
                return false;
            }
        }

        if (!Schema::tableExists(Schema::TABLE_SNIPPETS)) {
            return true;
        }

        $table = Schema::snippetsTable();

        // dbDelta does not reliably add a nullable column to an existing table
        // (same reason as the v1.5.0 theme_id migration).
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $column_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table} LIKE 'audit_runs'");
        if (empty($column_exists)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN audit_runs TINYINT(1) DEFAULT 0 AFTER is_encrypted");
        }

        return true;
    }

    /**
     * Migration to version 1.7.0 - Add WooCommerce template overrides table.
     * Table is created by dbDelta in migrate(); this verifies it exists.
     */
    private static function migrateToV170(): void {
        if (!Schema::tableExists(Schema::TABLE_WC_TEMPLATE_OVERRIDES)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                \error_log('WPOS: wc_template_overrides table was not created during migration to 1.7.0');
            }
        }
    }

    /**
     * Migration to version 1.1.0 - Add snippets table
     */
    private static function migrateToV110(): void {
        // The snippets table is created by dbDelta in migrate()
        // This method is for any additional migration steps

        // Verify snippets table was created
        if (!Schema::tableExists(Schema::TABLE_SNIPPETS)) {
            // Log error but don't fail - dbDelta should have created it
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                \error_log('WPOS: Snippets table was not created during migration to 1.1.0');
            }
        }
    }

    /**
     * Migration to version 1.2.0 - Add Design System Framework tables
     */
    private static function migrateToV120(): void {
        // Tables are created by dbDelta in migrate()
        // Verify tables were created
        $tables = [
            Schema::TABLE_THEMES => 'themes',
            Schema::TABLE_COMPONENTS => 'components',
            Schema::TABLE_TEMPLATES => 'templates',
        ];

        foreach ($tables as $table => $name) {
            if (!Schema::tableExists($table)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    \error_log("WPOS: {$name} table was not created during migration to 1.2.0");
                }
            }
        }
    }

    /**
     * Migration to version 1.3.0 - Add Twig compilation cache table
     */
    private static function migrateToV130(): void {
        // Table is created by dbDelta in migrate()
        if (!Schema::tableExists(Schema::TABLE_TWIG_CACHE)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                \error_log('WPOS: Twig cache table was not created during migration to 1.3.0');
            }
        }
    }

    /**
     * Migration to version 1.4.0 - Add SEO Engine tables
     */
    private static function migrateToV140(): void {
        $tables = [
            Schema::TABLE_SEO_METADATA => 'seo_metadata',
            Schema::TABLE_SEO_LINKS => 'seo_links',
            Schema::TABLE_SEO_ENTITIES => 'seo_entities',
            Schema::TABLE_SEO_POST_ENTITIES => 'seo_post_entities',
            Schema::TABLE_SEO_REDIRECTS => 'seo_redirects',
        ];

        foreach ($tables as $table => $name) {
            if (!Schema::tableExists($table)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    \error_log("WPOS: {$name} table was not created during migration to 1.4.0");
                }
            }
        }
    }

    /**
     * Migration to version 1.5.0 - Add theme_id column to widgets table
     */
    private static function migrateToV150(): void {
        global $wpdb;

        $table = Schema::widgetsTable();

        // Add theme_id column if it doesn't exist (dbDelta may not add nullable columns reliably)
        $column_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table} LIKE 'theme_id'");
        if (empty($column_exists)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN theme_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER config");
            $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_theme_id (theme_id)");
        }
    }

    /**
     * Migration to version 1.6.0 - Regenerate theme css_variables to new scoped format.
     *
     * Old format: :root { --color-primary: #xxx; --font-heading: ...; }
     * New format: .wpc-theme-{slug} { --wpc-{slug}-color-primary: #xxx; --color-primary: #xxx; ... }
     *
     * This reads each theme's tokens_json and regenerates css_variables using
     * ThemeRepository::regenerateCssVariablesForMigration().
     */
    private static function migrateToV160(): void {
        global $wpdb;

        $table = $wpdb->prefix . Schema::TABLE_THEMES;
        if (!Schema::tableExists(Schema::TABLE_THEMES)) {
            return;
        }

        $themes = $wpdb->get_results("SELECT id, name, tokens_json FROM {$table}", ARRAY_A);
        if (empty($themes)) {
            return;
        }

        $categories = [
            'colors' => 'color',
            'fonts'  => 'font',
            'spacing' => 'space',
            'radius' => 'radius',
        ];

        foreach ($themes as $theme) {
            $tokens = json_decode($theme['tokens_json'] ?? '{}', true);
            if (empty($tokens)) {
                continue;
            }

            $slug = preg_replace('/[^a-z0-9\-]/', '', str_replace('_', '-', strtolower($theme['name'] ?? '')));
            if ($slug === '') {
                $slug = 'default';
            }

            $lines = [".wpc-theme-{$slug} {"];

            foreach ($categories as $category => $prefix) {
                if (!empty($tokens[$category])) {
                    foreach ($tokens[$category] as $key => $value) {
                        $safeKey = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $key);
                        $safeValue = str_replace([';', '}', '{', "\n", "\r", '</'], '', (string) $value);
                        if ($safeKey !== '') {
                            $lines[] = "  --wpc-{$slug}-{$prefix}-{$safeKey}: {$safeValue};";
                            $lines[] = "  --{$prefix}-{$safeKey}: {$safeValue};";
                        }
                    }
                }
            }

            $lines[] = '}';
            $newCssVariables = implode("\n", $lines);

            $wpdb->update(
                $table,
                ['css_variables' => $newCssVariables],
                ['id' => (int) $theme['id']],
                ['%s'],
                ['%d']
            );
        }

        \WPOS\Support\Log::debug('WPOS: migrated ' . count($themes) . ' theme(s) to scoped CSS variable format (v1.6.0)');
    }

    /**
     * Migration to version 1.0.0
     */
    private static function migrateToV100(): void {
        // Initial setup - no migration needed for fresh install
        // This is where you'd add seed data or initial configuration

        // Create a sample widget for testing (optional)
        if (!Schema::tableExists(Schema::TABLE_WIDGETS)) {
            return;
        }

        // Check if any widgets exist
        global $wpdb;
        $table = Schema::widgetsTable();
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");

        if ($count === 0) {
            // Insert a sample widget
            self::insertSampleWidget();
        }
    }

    /**
     * Insert a sample widget for demonstration
     */
    private static function insertSampleWidget(): void {
        global $wpdb;

        $sample = self::sampleWidget();

        $wpdb->insert(
            Schema::widgetsTable(),
            [
                'name' => $sample['name'],
                'title' => $sample['title'],
                'icon' => $sample['icon'],
                'templates' => wp_json_encode($sample['templates']),
                'config' => wp_json_encode($sample['config']),
                'is_active' => 1,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s']
        );
    }

    /**
     * The sample widget a fresh install ships with. Also what
     * ShippedWidgetRepair puts back on a site still carrying the pre-H8 copy.
     *
     * @return array{name:string, title:string, icon:string, templates:array, config:array}
     */
    public static function sampleWidget(): array {
        $templates = [
            'html' => '<div class="wpc-sample-widget">
    <h3>{{ settings.title }}</h3>
    <div class="content">{{ settings.content }}</div>
    {% if items|length > 0 %}
    <ul class="items-list">
        {% for item in items %}
        <li>{{ item.title }}</li>
        {% endfor %}
    </ul>
    {% endif %}
</div>',
            'css' => '.wpc-sample-widget {
    padding: 20px;
    background: #f5f5f5;
    border-radius: 8px;
}
.wpc-sample-widget h3 {
    margin: 0 0 10px;
    color: {{ settings.title_color|default("#333") }};
}
.wpc-sample-widget .items-list {
    margin: 15px 0 0;
    padding-left: 20px;
}',
            // Plain JS: jQuery is not on the front end of block themes.
            // `widget` is this instance's element (TemplateRenderer wrapper).
            'js' => '// Widget JavaScript
widget.addEventListener("click", function() {
    console.log("Sample widget clicked");
});',
        ];

        $config = [
            'controls' => [
                [
                    'type' => 'section',
                    'name' => 'content_section',
                    'label' => 'Content',
                    'tab' => 'content',
                    'controls' => [
                        [
                            'type' => 'text',
                            'name' => 'title',
                            'label' => 'Title',
                            'default' => 'Sample Widget',
                        ],
                        [
                            'type' => 'wysiwyg',
                            'name' => 'content',
                            'label' => 'Content',
                            'default' => '<p>This is a sample widget created with WPOS.</p>',
                        ],
                    ],
                ],
                [
                    'type' => 'section',
                    'name' => 'style_section',
                    'label' => 'Style',
                    'tab' => 'style',
                    'controls' => [
                        [
                            'type' => 'color',
                            'name' => 'title_color',
                            'label' => 'Title Color',
                            'default' => '#333333',
                        ],
                    ],
                ],
            ],
            'data_source' => null,
            'options' => [
                'cache_ttl' => 0,
            ],
        ];

        return [
            'name' => 'sample_widget',
            'title' => 'Sample Widget',
            'icon' => 'eicon-code',
            'templates' => $templates,
            'config' => $config,
        ];
    }

    /**
     * Uninstall - remove all plugin data
     */
    public static function uninstall(): void {
        // Drop all tables
        Schema::dropAllTables();

        // Remove options
        delete_option(self::VERSION_OPTION);
        delete_option(self::RETRY_FAILURES_OPTION);
    }
}
