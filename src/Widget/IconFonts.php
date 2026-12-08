<?php
/**
 * Font Awesome styles a widget's markup needs.
 *
 * Widget templates print icons as plain `<i class="fas fa-star">` tags. Nothing
 * else loads Font Awesome for them: Elementor does so only for its own icon
 * widgets, and with its inline SVG icons on (the default) it registers no Font
 * Awesome styles on the front end at all; the block editor never does. So a
 * widget that uses Font Awesome classes, or has an icon control, depends on the
 * Font Awesome files Elementor bundles locally (no CDN). Without Elementor there
 * is no local copy and nothing is returned.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

final class IconFonts {

    private const VERSION = '5.15.3';

    /**
     * Style handles (registered on demand) for the Font Awesome libraries the widget uses.
     *
     * @return string[]
     */
    public static function styleHandles(WidgetDefinition $definition): array {
        if (!defined('ELEMENTOR_ASSETS_URL')) {
            return [];
        }

        $handles = [];
        foreach (self::libraries($definition) as $library) {
            $handles[] = self::register($library);
        }

        return $handles;
    }

    /**
     * Libraries (solid, regular, brands) the widget's template or controls need.
     *
     * @return string[]
     */
    public static function libraries(WidgetDefinition $definition): array {
        if (self::hasIconControl($definition->getControls())) {
            return ['solid', 'regular', 'brands'];
        }

        $html = $definition->getHtmlTemplate();
        $libraries = [];
        if (preg_match('/\bfa-solid\b|\bfas\b|\bfa\s/', $html)) {
            $libraries[] = 'solid';
        }
        if (preg_match('/\bfa-regular\b|\bfar\b/', $html)) {
            $libraries[] = 'regular';
        }
        if (preg_match('/\bfa-brands\b|\bfab\b/', $html)) {
            $libraries[] = 'brands';
        }

        return $libraries;
    }

    private static function register(string $library): string {
        $base = ELEMENTOR_ASSETS_URL . 'lib/font-awesome/css/';
        if (!wp_style_is('wpos-fa-base', 'registered')) {
            wp_register_style('wpos-fa-base', $base . 'fontawesome.min.css', [], self::VERSION);
        }
        $handle = 'wpos-fa-' . $library;
        if (!wp_style_is($handle, 'registered')) {
            wp_register_style($handle, $base . $library . '.min.css', ['wpos-fa-base'], self::VERSION);
        }

        return $handle;
    }

    /**
     * Whether any control (nested sections and repeater fields included) is an icon picker.
     */
    private static function hasIconControl(array $controls): bool {
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            if (in_array($control['type'] ?? '', ['icon', 'icons'], true)) {
                return true;
            }
            foreach (['controls', 'fields'] as $children) {
                if (!empty($control[$children]) && is_array($control[$children]) && self::hasIconControl($control[$children])) {
                    return true;
                }
            }
        }

        return false;
    }
}
