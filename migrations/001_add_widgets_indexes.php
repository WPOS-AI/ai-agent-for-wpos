<?php
/**
 * Migration: Add indexes to widgets table
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Add performance indexes to widgets table
 */
function wpos_migration_001_up() {
    global $wpdb;

    $table = $wpdb->prefix . 'wpos_widgets';

    // Check if table exists
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if ($table_exists !== $table) {
        error_log("EWB Migration 001: Widgets table not found, skipping");
        return;
    }

    // Get existing indexes
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $existing_indexes = $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A);
    $index_names = array_column($existing_indexes, 'Key_name');

    // Add status index if not exists
    if (!in_array('idx_status', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_status (is_active)");
    }

    // Add created_at index if not exists
    if (!in_array('idx_created_at', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_created_at (created_at)");
    }

    // Add updated_at index if not exists
    if (!in_array('idx_updated_at', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_updated_at (updated_at)");
    }

    // Add composite name_status index if not exists
    if (!in_array('idx_name_status', $index_names, true)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_name_status (name, is_active)");
    }
}
