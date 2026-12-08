<?php
/**
 * Database Schema Definition
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Schema class for database table definitions
 */
class Schema {

    /**
     * Table name for widgets (without prefix)
     */
    const TABLE_WIDGETS = 'wpos_widgets';

    /**
     * Table name for code snippets (without prefix)
     */
    const TABLE_SNIPPETS = 'wpos_snippets';

    /**
     * Table name for snippet execution audit log (without prefix)
     */
    const TABLE_SNIPPET_RUNS = 'wpos_snippet_runs';

    /**
     * Table name for widget revisions (without prefix)
     */
    const TABLE_REVISIONS = 'wpos_widget_revisions';

    /**
     * Table name for widget errors (without prefix)
     */
    const TABLE_ERRORS = 'wpos_errors';

    /**
     * Table name for themes (without prefix)
     */
    const TABLE_THEMES = 'wpos_themes';

    /**
     * Table name for components (without prefix)
     */
    const TABLE_COMPONENTS = 'wpos_components';

    /**
     * Table name for templates (without prefix)
     */
    const TABLE_TEMPLATES = 'wpos_templates';

    /**
     * Table name for Twig compilation cache (without prefix)
     */
    const TABLE_TWIG_CACHE = 'wpos_twig_cache';

    /**
     * Table name for SEO metadata (without prefix)
     */
    const TABLE_SEO_METADATA = 'wpos_seo_metadata';

    /**
     * Table name for SEO links (without prefix)
     */
    const TABLE_SEO_LINKS = 'wpos_seo_links';

    /**
     * Table name for SEO entities (without prefix)
     */
    const TABLE_SEO_ENTITIES = 'wpos_seo_entities';

    /**
     * Table name for SEO post-entity relationships (without prefix)
     */
    const TABLE_SEO_POST_ENTITIES = 'wpos_seo_post_entities';

    /**
     * Table name for SEO redirects (without prefix)
     */
    const TABLE_SEO_REDIRECTS = 'wpos_seo_legacy_redirects';

    /**
     * Table name for WooCommerce template overrides (without prefix)
     */
    const TABLE_WC_TEMPLATE_OVERRIDES = 'wpos_wc_template_overrides';

    /**
     * Table name for plugin source file revisions (without prefix)
     */
    const TABLE_FILE_REVISIONS = 'wpos_file_revisions';

    /**
     * Get the full table name with WordPress prefix
     *
     * @param string $table Table name constant
     * @return string Full table name
     */
    public static function getTableName(string $table): string {
        global $wpdb;
        return $wpdb->prefix . $table;
    }

    /**
     * Get the widgets table name
     *
     * @return string
     */
    public static function widgetsTable(): string {
        return self::getTableName(self::TABLE_WIDGETS);
    }

    /**
     * Get the snippets table name
     *
     * @return string
     */
    public static function snippetsTable(): string {
        return self::getTableName(self::TABLE_SNIPPETS);
    }

    /**
     * Get the snippet execution audit log table name
     *
     * @return string
     */
    public static function snippetRunsTable(): string {
        return self::getTableName(self::TABLE_SNIPPET_RUNS);
    }

    /**
     * Get the widget revisions table name
     *
     * @return string
     */
    public static function revisionsTable(): string {
        return self::getTableName(self::TABLE_REVISIONS);
    }

    /**
     * Get the widget errors table name
     *
     * @return string
     */
    public static function errorsTable(): string {
        return self::getTableName(self::TABLE_ERRORS);
    }

    /**
     * Get the themes table name
     *
     * @return string
     */
    public static function themesTable(): string {
        return self::getTableName(self::TABLE_THEMES);
    }

    /**
     * Get the components table name
     *
     * @return string
     */
    public static function componentsTable(): string {
        return self::getTableName(self::TABLE_COMPONENTS);
    }

    /**
     * Get the templates table name
     *
     * @return string
     */
    public static function templatesTable(): string {
        return self::getTableName(self::TABLE_TEMPLATES);
    }

    /**
     * Get the Twig cache table name
     *
     * @return string
     */
    public static function twigCacheTable(): string {
        return self::getTableName(self::TABLE_TWIG_CACHE);
    }

    /**
     * Get the SEO metadata table name
     */
    public static function seoMetadataTable(): string {
        return self::getTableName(self::TABLE_SEO_METADATA);
    }

    /**
     * Get the SEO links table name
     */
    public static function seoLinksTable(): string {
        return self::getTableName(self::TABLE_SEO_LINKS);
    }

    /**
     * Get the SEO entities table name
     */
    public static function seoEntitiesTable(): string {
        return self::getTableName(self::TABLE_SEO_ENTITIES);
    }

    /**
     * Get the SEO post-entities table name
     */
    public static function seoPostEntitiesTable(): string {
        return self::getTableName(self::TABLE_SEO_POST_ENTITIES);
    }

    /**
     * Get the SEO redirects table name
     */
    public static function seoRedirectsTable(): string {
        return self::getTableName(self::TABLE_SEO_REDIRECTS);
    }

    /**
     * Get the WooCommerce template overrides table name
     */
    public static function wcTemplateOverridesTable(): string {
        return self::getTableName(self::TABLE_WC_TEMPLATE_OVERRIDES);
    }

    /**
     * Get the file revisions table name
     *
     * @return string
     */
    public static function fileRevisionsTable(): string {
        return self::getTableName(self::TABLE_FILE_REVISIONS);
    }

    /**
     * Get the SQL for creating the WooCommerce template overrides table.
     *
     * Stores per-template Twig source that replaces a WooCommerce template
     * file at runtime via the wc_get_template / wc_get_template_part filters.
     * No theme file writes; one row per overridden template_name.
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getWcTemplateOverridesTableSql(): string {
        global $wpdb;

        $table_name = self::wcTemplateOverridesTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            template_name VARCHAR(255) NOT NULL,
            twig_source LONGTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            notes TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_template_name (template_name),
            KEY idx_status (status)
        ) ENGINE=InnoDB {$charset_collate};";
    }

    /**
     * Get the SQL for creating the widgets table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getWidgetsTableSql(): string {
        global $wpdb;

        $table_name = self::widgetsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(128) NOT NULL,
            title VARCHAR(255) NOT NULL,
            icon VARCHAR(64) DEFAULT 'eicon-code',
            templates LONGTEXT NOT NULL,
            config LONGTEXT NOT NULL,
            theme_id BIGINT(20) UNSIGNED DEFAULT NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_name (name),
            KEY idx_active (is_active),
            KEY idx_theme_id (theme_id)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the snippets table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getSnippetsTableSql(): string {
        global $wpdb;

        $table_name = self::snippetsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(128) NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            language VARCHAR(20) NOT NULL DEFAULT 'php',
            code LONGTEXT NOT NULL,
            code_hash VARCHAR(64) DEFAULT NULL,
            execution_type VARCHAR(20) NOT NULL DEFAULT 'shortcode',
            hook_name VARCHAR(128) DEFAULT NULL,
            hook_priority INT(11) DEFAULT 10,
            is_active TINYINT(1) DEFAULT 0,
            is_encrypted TINYINT(1) DEFAULT 0,
            audit_runs TINYINT(1) DEFAULT 0,
            error_count INT(11) DEFAULT 0,
            last_error TEXT DEFAULT NULL,
            last_executed DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_name (name),
            KEY idx_active_language (is_active, language),
            KEY idx_execution_type (execution_type, hook_name),
            KEY idx_active_hook (is_active, execution_type, hook_name)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the snippet execution audit log table.
     *
     * Deliberately has NO foreign key to the snippets table: the whole point of
     * this log is that the record outlives the code. `snippet_id` is a soft
     * reference that stays populated after the snippet row is deleted, and is
     * NULL for one-shot runs (which never have a snippet row at all).
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getSnippetRunsTableSql(): string {
        global $wpdb;

        $table_name = self::snippetRunsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            run_uuid CHAR(36) NOT NULL,
            snippet_id BIGINT(20) UNSIGNED DEFAULT NULL,
            snippet_name VARCHAR(128) DEFAULT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT 'one_shot',
            language VARCHAR(20) NOT NULL DEFAULT 'php',
            code LONGTEXT DEFAULT NULL,
            code_hash VARCHAR(64) DEFAULT NULL,
            is_encrypted TINYINT(1) DEFAULT 0,
            description TEXT DEFAULT NULL,
            trigger_source VARCHAR(32) NOT NULL DEFAULT 'agent',
            trigger_actor VARCHAR(255) DEFAULT NULL,
            trigger_hook VARCHAR(128) DEFAULT NULL,
            request_uri TEXT DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'running',
            return_value LONGTEXT DEFAULT NULL,
            output LONGTEXT DEFAULT NULL,
            php_errors LONGTEXT DEFAULT NULL,
            changes LONGTEXT DEFAULT NULL,
            changes_truncated TINYINT(1) DEFAULT 0,
            rows_affected INT(11) DEFAULT 0,
            duration_ms INT(11) DEFAULT NULL,
            started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_run_uuid (run_uuid),
            KEY idx_started_at (started_at),
            KEY idx_snippet_id (snippet_id),
            KEY idx_status (status),
            KEY idx_kind_started (kind, started_at)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the widget revisions table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getRevisionsTableSql(): string {
        global $wpdb;

        $table_name = self::revisionsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            widget_id BIGINT(20) UNSIGNED NOT NULL,
            revision_data LONGTEXT NOT NULL,
            created_by BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_widget_id (widget_id),
            KEY idx_created_at (created_at),
            KEY idx_widget_created (widget_id, created_at)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the widget errors table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getErrorsTableSql(): string {
        global $wpdb;

        $table_name = self::errorsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            widget_id BIGINT(20) UNSIGNED NOT NULL,
            phase VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            context TEXT DEFAULT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_widget_id (widget_id),
            KEY idx_created_at (created_at),
            KEY idx_phase (phase),
            KEY idx_widget_phase (widget_id, phase),
            KEY idx_phase_created (phase, created_at)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the themes table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getThemesTableSql(): string {
        global $wpdb;

        $table_name = self::themesTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            preset VARCHAR(50) DEFAULT 'minimal',
            tokens_css LONGTEXT NOT NULL,
            custom_css LONGTEXT DEFAULT NULL,
            tokens_json LONGTEXT NOT NULL,
            css_variables TEXT DEFAULT NULL,
            checksum VARCHAR(32) DEFAULT NULL,
            is_active TINYINT(1) DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_name (name),
            KEY idx_active (is_active)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the components table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getComponentsTableSql(): string {
        global $wpdb;

        $table_name = self::componentsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            type ENUM('primitive', 'molecule', 'organism') DEFAULT 'primitive',
            html_template LONGTEXT NOT NULL,
            css_template LONGTEXT DEFAULT NULL,
            props_schema LONGTEXT NOT NULL,
            checksum VARCHAR(32) DEFAULT NULL,
            is_system TINYINT(1) DEFAULT 0,
            is_active TINYINT(1) DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_name (name),
            KEY idx_type (type),
            KEY idx_active (is_active)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the templates table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getTemplatesTableSql(): string {
        global $wpdb;

        $table_name = self::templatesTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            type ENUM('header', 'footer', 'single', 'archive') DEFAULT 'header',
            html_template LONGTEXT NOT NULL,
            css_template LONGTEXT DEFAULT NULL,
            display_conditions LONGTEXT DEFAULT NULL,
            options LONGTEXT DEFAULT NULL,
            page_id BIGINT(20) UNSIGNED DEFAULT NULL,
            checksum VARCHAR(32) DEFAULT NULL,
            is_active TINYINT(1) DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_name (name),
            KEY idx_type (type),
            KEY idx_active (is_active),
            KEY idx_type_active (type, is_active)
        ) {$charset_collate};";
    }

    /**
     * Get all table creation SQL statements
     *
     * @return array Array of SQL statements
     */
    /**
     * Get the SQL for creating the Twig cache table
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getTwigCacheTableSql(): string {
        global $wpdb;

        $table_name = self::twigCacheTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            cache_key VARCHAR(255) NOT NULL,
            content LONGTEXT NOT NULL,
            created_at INT(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (cache_key)
        ) ENGINE=InnoDB {$charset_collate};";
    }

    /**
     * Get the SQL for creating the SEO metadata table
     */
    public static function getSeoMetadataTableSql(): string {
        global $wpdb;

        $table_name = self::seoMetadataTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            object_id BIGINT(20) UNSIGNED NOT NULL,
            object_type VARCHAR(20) NOT NULL DEFAULT 'post',
            meta_title VARCHAR(255) DEFAULT NULL,
            meta_description TEXT DEFAULT NULL,
            canonical_url VARCHAR(2048) DEFAULT NULL,
            robots_directives VARCHAR(255) DEFAULT NULL,
            og_title VARCHAR(255) DEFAULT NULL,
            og_description TEXT DEFAULT NULL,
            og_image VARCHAR(2048) DEFAULT NULL,
            og_image_id BIGINT(20) UNSIGNED DEFAULT NULL,
            twitter_title VARCHAR(255) DEFAULT NULL,
            twitter_description TEXT DEFAULT NULL,
            twitter_image VARCHAR(2048) DEFAULT NULL,
            schema_type VARCHAR(100) DEFAULT NULL,
            schema_graph LONGTEXT DEFAULT NULL,
            focus_entities LONGTEXT DEFAULT NULL,
            seo_score TINYINT UNSIGNED DEFAULT NULL,
            aeo_score TINYINT UNSIGNED DEFAULT NULL,
            readability_score TINYINT UNSIGNED DEFAULT NULL,
            last_analyzed DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idx_object (object_id, object_type),
            KEY idx_object_type (object_type),
            KEY idx_seo_score (seo_score),
            KEY idx_aeo_score (aeo_score)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the SEO links table
     */
    public static function getSeoLinksTableSql(): string {
        global $wpdb;

        $table_name = self::seoLinksTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source_post_id BIGINT(20) UNSIGNED NOT NULL,
            target_post_id BIGINT(20) UNSIGNED DEFAULT NULL,
            target_url VARCHAR(2048) DEFAULT NULL,
            anchor_text VARCHAR(500) DEFAULT NULL,
            link_type VARCHAR(20) NOT NULL DEFAULT 'internal',
            relevance_score FLOAT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_source (source_post_id),
            KEY idx_target (target_post_id),
            KEY idx_link_type (link_type)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the SEO entities table
     */
    public static function getSeoEntitiesTableSql(): string {
        global $wpdb;

        $table_name = self::seoEntitiesTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            entity_name VARCHAR(255) NOT NULL,
            entity_type VARCHAR(100) NOT NULL,
            entity_uri VARCHAR(2048) DEFAULT NULL,
            properties LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_entity_type (entity_type),
            KEY idx_entity_name (entity_name(191))
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the SEO post-entities junction table
     */
    public static function getSeoPostEntitiesTableSql(): string {
        global $wpdb;

        $table_name = self::seoPostEntitiesTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            post_id BIGINT(20) UNSIGNED NOT NULL,
            entity_id BIGINT(20) UNSIGNED NOT NULL,
            salience FLOAT DEFAULT 0,
            PRIMARY KEY (post_id, entity_id),
            KEY idx_entity_id (entity_id)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the SEO redirects table
     */
    public static function getSeoRedirectsTableSql(): string {
        global $wpdb;

        $table_name = self::seoRedirectsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source_url VARCHAR(2048) NOT NULL,
            target_url VARCHAR(2048) NOT NULL,
            status_code SMALLINT UNSIGNED NOT NULL DEFAULT 301,
            hit_count BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            last_hit DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_source_url (source_url(191)),
            KEY idx_status_code (status_code)
        ) {$charset_collate};";
    }

    /**
     * Get the SQL for creating the plugin source file revisions table.
     *
     * One row per save of a plugin source file, keyed by its path relative to
     * the plugin root (not by an auto-increment file id — there is no "files"
     * table, the editor writes straight to disk). A full-content snapshot is
     * taken before every overwrite so a bad save can be rolled back.
     *
     * @return string SQL CREATE TABLE statement
     */
    public static function getFileRevisionsTableSql(): string {
        global $wpdb;

        $table_name = self::fileRevisionsTable();
        $charset_collate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            file_path VARCHAR(500) NOT NULL,
            content LONGTEXT NOT NULL,
            content_hash VARCHAR(64) DEFAULT NULL,
            created_by BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_file_path (file_path(191)),
            KEY idx_created_at (created_at),
            KEY idx_file_created (file_path(191), created_at)
        ) {$charset_collate};";
    }

    /**
     * Get all table creation SQL statements
     *
     * @return array Array of SQL statements
     */
    public static function getAllTablesSql(): array {
        return [
            self::getWidgetsTableSql(),
            self::getSnippetsTableSql(),
            self::getSnippetRunsTableSql(),
            self::getRevisionsTableSql(),
            self::getErrorsTableSql(),
            self::getThemesTableSql(),
            self::getComponentsTableSql(),
            self::getTemplatesTableSql(),
            self::getTwigCacheTableSql(),
            self::getSeoMetadataTableSql(),
            self::getSeoLinksTableSql(),
            self::getSeoEntitiesTableSql(),
            self::getSeoPostEntitiesTableSql(),
            self::getSeoRedirectsTableSql(),
            self::getWcTemplateOverridesTableSql(),
            self::getFileRevisionsTableSql(),
        ];
    }

    /**
     * Check if a table exists
     *
     * @param string $table Table name (without prefix)
     * @return bool
     */
    public static function tableExists(string $table): bool {
        global $wpdb;
        $table_name = self::getTableName($table);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from prefix + constant
        $result = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name));
        return $result === $table_name;
    }

    /**
     * Drop a table
     *
     * @param string $table Table name (without prefix)
     */
    public static function dropTable(string $table): void {
        global $wpdb;
        $table_name = self::getTableName($table);
        // Table name is safely constructed from $wpdb->prefix + constant (TABLE_WIDGETS)
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("DROP TABLE IF EXISTS `{$table_name}`");
    }

    /**
     * Every plugin table (without prefix), in the order they are dropped.
     *
     * @return string[]
     */
    public static function allTableNames(): array {
        return [
            self::TABLE_WIDGETS,
            self::TABLE_SNIPPETS,
            self::TABLE_SNIPPET_RUNS,
            self::TABLE_REVISIONS,
            self::TABLE_ERRORS,
            self::TABLE_THEMES,
            self::TABLE_COMPONENTS,
            self::TABLE_TEMPLATES,
            self::TABLE_TWIG_CACHE,
            self::TABLE_SEO_POST_ENTITIES,
            self::TABLE_SEO_LINKS,
            self::TABLE_SEO_ENTITIES,
            self::TABLE_SEO_METADATA,
            self::TABLE_SEO_REDIRECTS,
            self::TABLE_WC_TEMPLATE_OVERRIDES,
            self::TABLE_FILE_REVISIONS,
        ];
    }

    /**
     * Drop all plugin tables
     */
    public static function dropAllTables(): void {
        foreach (self::allTableNames() as $table) {
            self::dropTable($table);
        }
    }
}
