<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Always clears the plugin's scheduled events and transients. Its tables and
 * options are removed only when the site owner has opted in; see
 * src/Core/Uninstaller.php for how, and for exactly what "the plugin's" covers.
 *
 * @package WPOS
 */

// WordPress sets this constant when it is the one running this file.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/src/Core/Uninstaller.php';

\WPOS\Core\Uninstaller::uninstall();
