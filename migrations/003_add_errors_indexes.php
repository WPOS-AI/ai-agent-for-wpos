<?php
/**
 * Migration: Add indexes to widget errors table
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Add performance indexes to widget errors table
 */
function wpos_migration_003_up() {
    global $wpdb;

    $table = $wpdb->prefix . 'wpos_errors';

    // Check if table exists
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if ($table_exists !== $table) {
        error_log("EWB Migration 003: Widget errors table not found, skipping");
        return;
    }

    // Get existing indexes
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $existing_indexes = $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A);
    $index_names = array_column($existing_indexes, 'Key_name');

    // Note: idx_widget_id, idx_phase, idx_widget_phase, idx_phase_created already exist in Schema.php
    // We only add new ones if needed

    // Add user_id index if not exists (for filtering errors by user)
    if (!in_array('idx_user_id', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_user_id (user_id)");
    }

    // Add composite widget_created index for efficient time-based queries
    if (!in_array('idx_widget_created', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_widget_created (widget_id, created_at)");
    }
}
