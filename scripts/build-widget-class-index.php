<?php
/**
 * Build assets/frontend/css/widget-utilities.classes.php: the class names the
 * utility sheet defines, as a PHP array opcache can serve, so
 * ConditionalWidgetAssets (PG-016) never parses the 260 KB sheet or reads a
 * transient on a page view.
 *
 * Run after rebuilding the sheet (chained into `npm run build:widget-css`):
 *   php scripts/build-widget-class-index.php [--check]
 * --check exits 1 when the committed index does not match the sheet.
 */

declare(strict_types=1);

// src classes open with `defined('ABSPATH') || exit;`; without this the first
// autoload would end the script with exit code 0 and nothing checked.
if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/wpos-script-abspath/');
}
require __DIR__ . '/../vendor/autoload.php';

use WPOS\Template\ConditionalWidgetAssets;

$root  = dirname(__DIR__) . '/';
$css   = (string) file_get_contents($root . 'assets/frontend/css/widget-utilities.css');
$out   = $root . ConditionalWidgetAssets::INDEX_FILE;
$built = ConditionalWidgetAssets::indexFileSource($css);

if (in_array('--check', $argv, true)) {
    $current = is_file($out) ? (string) file_get_contents($out) : '';
    if ($current !== $built) {
        fwrite(STDERR, ConditionalWidgetAssets::INDEX_FILE . " is out of date: run php scripts/build-widget-class-index.php\n");
        exit(1);
    }
    echo "OK: class index matches widget-utilities.css\n";
    exit(0);
}

file_put_contents($out, $built);
echo 'Wrote ' . ConditionalWidgetAssets::INDEX_FILE . "\n";
