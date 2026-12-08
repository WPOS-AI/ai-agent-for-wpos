<?php
/**
 * Migration: Add indexes to widget revisions table
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Add performance indexes to widget revisions table
 */
function wpos_migration_002_up() {
    global $wpdb;

    $table = $wpdb->prefix . 'wpos_widget_revisions';

    // Check if table exists
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if ($table_exists !== $table) {
        error_log("EWB Migration 002: Widget revisions table not found, skipping");
        return;
    }

    // Get existing indexes
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $existing_indexes = $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A);
    $index_names = array_column($existing_indexes, 'Key_name');

    // Note: idx_widget_id and idx_widget_created already exist in Schema.php
    // We only add new ones if needed

    // Add created_by index if not exists
    if (!in_array('idx_created_by', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_created_by (created_by)");
    }
}
