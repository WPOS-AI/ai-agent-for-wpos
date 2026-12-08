<?php
/**
 * update_option() that survives a plugin listener throwing.
 *
 * WordPress writes the row and only then fires update_option_{$name}. A
 * listener that throws there leaves the new value saved but unwinds the whole
 * request, so a REST caller gets a 500 for a change that did happen.
 *
 * The case that made this necessary: Elementor's Kits Manager copies blogname
 * and blogdescription into the active kit on update_option_blogname /
 * update_option_blogdescription (core/kits/manager.php:488-494, Elementor
 * 3.0 - 4.4.3). The kit save checks current_user_can('edit_post', $kit_id)
 * and throws \Exception('Access denied.') when there is no such user
 * (core/settings/page/manager.php:104-106, same versions), which is every
 * X-MCP-API-Key or signed-token request that names no WordPress user.
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class OptionWrite
{
    /**
     * Run update_option($name, $value), catching anything a hooked listener throws.
     *
     * `saved` says whether the new value reached the database: it is true when
     * update_option_{$name} fired, which WordPress does only after the row is
     * written, and also when nothing threw. `error` is the message of the
     * exception a listener threw (before or after the write), null when none did.
     *
     * @param mixed $value
     * @return array{saved: bool, error: ?string}
     */
    public static function update(string $name, $value): array
    {
        $hook = 'update_option_' . $name;
        $written = false;
        // First on the hook, so it has run before any listener that may throw.
        $listener = static function () use (&$written): void {
            $written = true;
        };
        add_action($hook, $listener, PHP_INT_MIN, 0);
        try {
            update_option($name, $value);
            return ['saved' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['saved' => $written, 'error' => $e->getMessage()];
        } finally {
            remove_action($hook, $listener, PHP_INT_MIN);
        }
    }
}
