<?php
/**
 * Migration: Repair shipped widgets still carrying their pre-H8 templates
 *
 * The H8 fix corrected the sample widget and the ten seed widgets only where
 * they are inserted, so rows inserted before it (existing sites, sandboxes
 * built from an older snapshot) kept `{{ content|raw }}` and rendered
 * "Widget Error (HTML)". Only rows nobody has edited are touched; see
 * WPOS\Database\ShippedWidgetRepair.
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

function wpos_migration_005_up() {
    $repaired = \WPOS\Database\ShippedWidgetRepair::run();

    if (!empty($repaired)) {
        error_log('EWB Migration 005: repaired shipped widget templates: ' . implode(', ', $repaired));
    }
}
