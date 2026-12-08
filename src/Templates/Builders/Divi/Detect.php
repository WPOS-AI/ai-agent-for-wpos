<?php
/**
 * Is Divi here, and which generation? Divi is either the Divi theme or the Divi Builder plugin. Both answers can be overridden by a
 * filter (wpos_template_divi_active, wpos_template_divi_version) so a test site without Divi can stand in for one; nothing else
 * in the plugin sets them.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

if (!defined('ABSPATH')) {
    exit;
}

final class Detect {

    public static function active(): bool {
        $real = class_exists('ET_Builder_Element') || defined('ET_BUILDER_VERSION') || defined('ET_BUILDER_PLUGIN_VERSION') || function_exists('et_pb_is_pagebuilder_used');
        if (!$real && function_exists('wp_get_theme')) {
            $theme = wp_get_theme();
            $real  = 'Divi' === $theme->get('Name') || 'Divi' === $theme->get_template();
        }
        return (bool) apply_filters('wpos_template_divi_active', $real);
    }

    public static function version(): string {
        $v = '';
        if (defined('ET_BUILDER_VERSION')) {
            $v = (string) ET_BUILDER_VERSION;
        } elseif (defined('ET_BUILDER_PLUGIN_VERSION')) {
            $v = (string) ET_BUILDER_PLUGIN_VERSION;
        } elseif (function_exists('wp_get_theme')) {
            $t = wp_get_theme();
            $p = $t->parent();
            $v = (string) (($p ? $p : $t)->get('Version'));
        }
        return (string) apply_filters('wpos_template_divi_version', $v);
    }

    public static function isDivi5(): bool {
        $v = self::version();
        return $v !== '' && version_compare($v, '5.0.0', '>=');
    }

    /** The theme folder name when the Divi theme is in use (parent or child), lower-case; '' for the plugin or none. */
    public static function themeSlug(): string {
        $t = function_exists('get_template') ? strtolower((string) get_template()) : '';
        return $t === 'divi' ? 'divi' : '';
    }
}
