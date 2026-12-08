<?php
/**
 * Migration: Add introspect audit log table
 *
 * Creates wp_wpos_introspect_log for the wp-introspect MCP audit trail.
 * Also detects MySQL/MariaDB support for `START TRANSACTION READ ONLY` and
 * stores it in option `wpos_introspect_db_supported`.
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

function wpos_migration_004_up() {
    global $wpdb;

    $table = $wpdb->prefix . 'wpos_introspect_log';
    $charset_collate = $wpdb->get_charset_collate();

    // dbDelta is picky about formatting — two spaces between PRIMARY KEY and (col),
    // INDEX clauses on their own lines, no comments inline.
    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        site_id VARCHAR(64) NOT NULL DEFAULT '',
        endpoint VARCHAR(32) NOT NULL,
        args_hash CHAR(64) NOT NULL,
        args_preview VARCHAR(255) NOT NULL DEFAULT '',
        bytes_out INT UNSIGNED NOT NULL DEFAULT 0,
        rows_out INT UNSIGNED DEFAULT NULL,
        took_ms INT UNSIGNED NOT NULL DEFAULT 0,
        outcome VARCHAR(16) NOT NULL DEFAULT 'ok',
        reason VARCHAR(64) DEFAULT NULL,
        session_id VARCHAR(64) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY idx_site_created (site_id, created_at),
        KEY idx_endpoint (endpoint, created_at)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    // Sanity: verify table created
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if ($exists !== $table) {
        error_log("EWB Migration 004: Failed to create introspect log table");
    }

    // Detect READ ONLY transaction support. Shared with the lazy probe in
    // IntrospectApi so a site that never loads wp-admin (and so never runs this
    // migration) still gets a correct answer on first use.
    // Only db-query (introspect_sql, full edition) needs the answer.
    if (\WPOS\Core\Edition::allows('introspect_sql')) {
        \WPOS\Introspect\DbCapability::probeAndStore();
    }
}
