<?php
/**
 * Small filesystem helpers that behave the same on every supported WordPress.
 *
 * @package WPOS\Support
 */

namespace WPOS\Support;

defined('ABSPATH') || exit;

final class Files
{
    /**
     * Delete a file and report whether it is gone.
     *
     * wp_delete_file() returns a bool only on recent WordPress; older releases
     * return nothing. Checking the file afterwards gives the same answer on all.
     */
    public static function delete(string $path): bool
    {
        wp_delete_file($path);
        clearstatcache(true, $path);
        return !file_exists($path);
    }
}
