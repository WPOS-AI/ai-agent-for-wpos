<?php
/**
 * Theme.json Bridge
 *
 * Converts the WPOS design token system (ThemeRepository tokens_json)
 * to WordPress theme.json format. Injects via wp_theme_json_data_theme filter (WP 6.1+).
 *
 * This makes design tokens available in the Gutenberg editor's color picker,
 * font selector, and spacing controls.
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

use WPOS\Template\OutputEscaper;
use WPOS\Theme\ThemeRepository;

class ThemeJsonProvider
{
    private ThemeRepository $repository;

    public function __construct(ThemeRepository $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Register the theme.json filter
     */
    public function register(): void
    {
        add_filter('wp_theme_json_data_theme', [$this, 'injectTokens'], 20);
    }

    /**
     * Inject design tokens into theme.json data
     *
     * @param \WP_Theme_JSON_Data $theme_json The theme.json data object
     * @return \WP_Theme_JSON_Data Modified theme.json data
     */
    public function injectTokens($theme_json)
    {
        $theme = $this->repository->getActive();
        if (!$theme || empty($theme['tokens'])) {
            return $theme_json;
        }

        $tokens = $theme['tokens'];
        $new_data = ['version' => 3, 'settings' => []];

        // Every token value ends up in the site-wide stylesheet WordPress builds from theme.json
        // (`--wp--preset--color--<slug>: <value>` in a <style> on every page), so a value that is not what its
        // group says it is — a colour, a font list, a length — is left out rather than passed through (GB-THEMEJSON).

        // Colors → settings.color.palette
        if (!empty($tokens['colors'])) {
            $palette = [];
            foreach ((array) $tokens['colors'] as $key => $value) {
                $slug  = self::slug($key);
                $color = OutputEscaper::cssColor($value);
                if ($slug === '' || $color === '') {
                    continue;
                }
                $palette[] = [
                    'slug'  => $slug,
                    'name'  => ucwords(str_replace(['-', '_'], ' ', $slug)),
                    'color' => $color,
                ];
            }
            if ($palette) {
                $new_data['settings']['color'] = ['palette' => $palette];
            }
        }

        // Fonts → settings.typography.fontFamilies
        if (!empty($tokens['fonts'])) {
            $families = [];
            foreach ((array) $tokens['fonts'] as $key => $value) {
                $slug = self::slug($key);
                $font = OutputEscaper::cssFontFamily($value);
                if ($slug === '' || $font === '') {
                    continue;
                }
                $families[] = [
                    'slug'       => $slug,
                    'name'       => ucwords(str_replace(['-', '_'], ' ', $slug)),
                    'fontFamily' => $font,
                ];
            }
            if ($families) {
                $new_data['settings']['typography'] = ['fontFamilies' => $families];
            }
        }

        // Spacing → settings.spacing.spacingSizes
        if (!empty($tokens['spacing'])) {
            $sizes = [];
            foreach ((array) $tokens['spacing'] as $key => $value) {
                $slug = self::slug($key);
                $size = OutputEscaper::cssNumber($value, '');
                if ($slug === '' || $size === '') {
                    continue;
                }
                $sizes[] = [
                    'slug' => $slug,
                    'name' => ucwords(str_replace(['-', '_'], ' ', $slug)),
                    'size' => $size,
                ];
            }
            if ($sizes) {
                $new_data['settings']['spacing'] = ['spacingSizes' => $sizes];
            }
        }

        return $theme_json->update_with($new_data);
    }

    /**
     * A token key as the slug WordPress puts in a CSS custom property name:
     * letters, digits, hyphens and underscores (a clean key is unchanged).
     *
     * @param mixed $key
     */
    private static function slug($key): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $key);
    }
}
