<?php
/**
 * CacheStore on WordPress transients and one non-autoloaded option. Names
 * start with `wpos_`, so Core\Uninstaller removes them with the
 * plugin's other transients and options. Without WordPress (unit tier) it
 * stores nothing.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class TransientStore implements CacheStore
{
    /** Index of the schema transients this site has set (autoload off). */
    public const INDEX_OPTION = 'wpos_el_schema_index';

    public function read(string $key)
    {
        return function_exists('get_transient') ? get_transient($key) : false;
    }

    public function write(string $key, $value, int $ttl): void
    {
        if (function_exists('set_transient')) {
            set_transient($key, $value, $ttl);
        }
    }

    public function delete(string $key): void
    {
        if (function_exists('delete_transient')) {
            delete_transient($key);
        }
    }

    public function readIndex(): array
    {
        if (!function_exists('get_option')) {
            return [];
        }
        $index = get_option(self::INDEX_OPTION, []);
        return is_array($index) ? $index : [];
    }

    public function writeIndex(array $index): void
    {
        if (function_exists('update_option')) {
            update_option(self::INDEX_OPTION, $index, false);
        }
    }
}
