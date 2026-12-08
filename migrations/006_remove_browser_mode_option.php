<?php
/**
 * Migration: Remove the browser mode setting
 *
 * Browser mode (server cloud browser, or the owner's Chrome through the
 * WPOS Browser extension) is no longer a setting: the server browser is the
 * one behaviour. The stored option is dropped. A site that had chosen the
 * local browser also told the backend so, and the backend keeps that per
 * site (registered_sites.browser_mode), so it is flagged for an MCP resync:
 * the next admin page load re-registers it, and the registration always
 * sends 'server' (Api::forceMcpResync).
 *
 * @package WPOS\Database\Migrations
 */

if (!defined('ABSPATH')) {
    exit;
}

function wpos_migration_006_up() {
    $previous = get_option('wpos_browser_mode', null);
    delete_option('wpos_browser_mode');

    if ($previous === 'local') {
        update_option('wpos_mcp_sync_status', 'needs_resync');
        error_log('EWB Migration 006: browser mode setting removed; this site used the local browser and will resync on the server browser');
    }
}
