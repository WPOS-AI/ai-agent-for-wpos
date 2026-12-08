<?php
/**
 * Brand Kit Collector
 *
 * Reads the site's own branding from everywhere WordPress keeps it and folds it
 * into the one shape the Command Center's Design System renders:
 *
 *   block themes     theme.json, merged with the user's Global Styles
 *   Elementor        the active Site Settings kit (global colors, typography,
 *                    button radius, container width)
 *   classic themes   add_theme_support('editor-color-palette' / 'editor-font-sizes')
 *   the plugin       the design tokens ThemeRepository holds
 *
 * Nothing here is invented. A section no source can answer is an empty list,
 * and `sources` says which source answered each section, so the panel can say
 * where a value came from and show an honest empty state when nothing did.
 *
 * Everything that ends up in the response reaches the browser as an inline
 * style, so each value is validated as what its group says it is (a colour, a
 * font list, a length) with the same escapers the theme.json bridge uses.
 *
 * `collect()` reads WordPress; `build()` and the helpers under it are pure, so
 * the merge rules are unit-tested without a site.
 *
 * @package WPOS\Theme
 */

namespace WPOS\Theme;

defined('ABSPATH') || exit;

use WPOS\Template\OutputEscaper;

final class DesignSystemCollector
{
    /** Type roles, in the order the panel lists them. */
    public const TYPE_ROLES = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'body', 'button'];

    /** A runaway theme cannot grow the response. */
    private const MAX_ITEMS = 60;

    /**
     * Read the live site.
     */
    public static function collect(): array
    {
        $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
        $isBlock = function_exists('wp_is_block_theme') && wp_is_block_theme();

        $settings = function_exists('wp_get_global_settings') ? (array) wp_get_global_settings() : [];
        $styles = function_exists('wp_get_global_styles') ? (array) wp_get_global_styles() : [];

        $kitId = (int) get_option('elementor_active_kit');
        $kit = $kitId > 0 ? get_post_meta($kitId, '_elementor_page_settings', true) : [];

        $tokens = [];
        $active = null;
        try {
            $active = (new ThemeRepository())->getActive();
            $tokens = is_array($active['tokens'] ?? null) ? $active['tokens'] : [];
        } catch (\Throwable $e) {
            // No themes table yet (fresh install, mid-upgrade): the other sources still answer.
        }

        $supports = [
            'palette'   => self::themeSupport('editor-color-palette'),
            'fontSizes' => self::themeSupport('editor-font-sizes'),
        ];

        $data = self::build([
            'site'           => self::site(),
            'themeName'      => $theme ? (string) $theme->get('Name') : '',
            'isBlockTheme'   => $isBlock,
            'elementorActive' => defined('ELEMENTOR_VERSION') || $kitId > 0,
            'globalSettings' => $settings,
            'globalStyles'   => $styles,
            'elementorKit'   => is_array($kit) ? $kit : [],
            'pluginTokens'   => $tokens,
            'themeSupports'  => $supports,
            'pageCss'        => self::landingPageCss(),
        ]);

        // When the design was last changed on this site: the newest of the user's Global Styles,
        // the plugin's active design theme and the Elementor kit. Read only, in seconds (UTC).
        $stamps = [];
        $userStyles = get_posts(['post_type' => 'wp_global_styles', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'modified', 'order' => 'DESC', 'fields' => 'ids', 'suppress_filters' => true]);
        if ($userStyles) {
            $stamps[] = (int) get_post_modified_time('U', true, (int) $userStyles[0]);
        }
        if ($kitId > 0) {
            $stamps[] = (int) get_post_modified_time('U', true, $kitId);
        }
        $updated = is_array($active ?? null) ? (string) ($active['updated_at'] ?? '') : '';
        if ($updated !== '') {
            $stamps[] = (int) strtotime(get_gmt_from_date($updated) . ' UTC');
        }
        $data['modifiedAt'] = self::lastModified($stamps);

        return $data;
    }

    /** The newest of several unix timestamps; 0 when none is a real time. Pure. */
    public static function lastModified(array $stamps): int
    {
        $real = array_filter(array_map('intval', $stamps), static fn (int $t): bool => $t > 0);

        return $real ? max($real) : 0;
    }

    /**
     * Fold the raw sources into the response. Pure.
     *
     * @param array $in site, themeName, isBlockTheme, elementorActive, globalSettings,
     *                  globalStyles, elementorKit, pluginTokens, themeSupports
     */
    public static function build(array $in): array
    {
        $settings = (array) ($in['globalSettings'] ?? []);
        $styles = (array) ($in['globalStyles'] ?? []);
        $kit = (array) ($in['elementorKit'] ?? []);
        $tokens = (array) ($in['pluginTokens'] ?? []);
        $supports = (array) ($in['themeSupports'] ?? []);
        $isBlock = !empty($in['isBlockTheme']);

        $themeFamilies = self::fontFamiliesFromSettings($settings);
        $themeSizes = self::fontSizesFromList(
            self::flattenOrigins($settings['typography']['fontSizes'] ?? []),
            $settings['typography']['fluid'] ?? false
        );

        // On a block theme the theme.json is the design; on a classic theme the
        // Elementor kit is. Either way the other one is only the fallback.
        $order = $isBlock ? ['theme.json', 'elementor', 'theme-support', 'tokens'] : ['elementor', 'theme.json', 'theme-support', 'tokens'];

        $colors = self::firstNonEmpty($order, [
            'theme.json'    => self::colorsFromList(self::flattenOrigins($settings['color']['palette'] ?? [])),
            'elementor'     => self::colorsFromElementor($kit),
            'theme-support' => self::colorsFromList((array) ($supports['palette'] ?? [])),
            'tokens'        => self::colorsFromTokens((array) ($tokens['colors'] ?? [])),
        ]);

        $fonts = self::firstNonEmpty($order, [
            'theme.json'    => $themeFamilies,
            'elementor'     => self::fontsFromElementor($kit),
            'theme-support' => [],
            'tokens'        => self::fontsFromTokens((array) ($tokens['fonts'] ?? [])),
        ]);

        $fontSizes = self::firstNonEmpty($order, [
            'theme.json'    => $themeSizes,
            'elementor'     => [],
            'theme-support' => self::fontSizesFromList((array) ($supports['fontSizes'] ?? [])),
            'tokens'        => [],
        ]);

        $spacing = self::firstNonEmpty($order, [
            'theme.json'    => self::lengthsFromList(self::flattenOrigins($settings['spacing']['spacingSizes'] ?? [])),
            'elementor'     => self::spacingFromElementor($kit),
            'theme-support' => [],
            'tokens'        => self::lengthsFromTokens((array) ($tokens['spacing'] ?? [])),
        ]);

        $radius = self::firstNonEmpty($order, [
            'theme.json'    => self::radiusFromGlobal($settings, $styles),
            'elementor'     => self::radiusFromElementor($kit),
            'theme-support' => [],
            'tokens'        => self::lengthsFromTokens((array) ($tokens['radius'] ?? [])),
        ]);

        $layout = self::firstNonEmpty($order, [
            'theme.json'    => self::layoutFromGlobal($settings, $styles),
            'elementor'     => self::layoutFromElementor($kit),
            'theme-support' => [],
            'tokens'        => [],
        ]);

        // A generated landing page often sets its own fonts in the page's CSS, which no theme source lists.
        $fonts['items'] = self::withPageFonts($fonts['items'], self::pageFonts((string) ($in['pageCss'] ?? '')));

        $typography = self::firstNonEmpty($order, [
            'theme.json'    => self::typeScaleFromGlobal($styles, $themeFamilies, $themeSizes),
            'elementor'     => self::typeScaleFromElementor($kit),
            'theme-support' => [],
            'tokens'        => [],
        ]);

        return [
            'site'       => (array) ($in['site'] ?? []),
            'themeName'  => self::text($in['themeName'] ?? ''),
            'builder'    => [
                'blockTheme' => $isBlock,
                'elementor'  => !empty($in['elementorActive']),
            ],
            'colors'     => $colors['items'],
            'fonts'      => $fonts['items'],
            'fontSizes'  => $fontSizes['items'],
            'typography' => $typography['items'],
            'spacing'    => $spacing['items'],
            'radius'     => $radius['items'],
            'layout'     => $layout['items'] ? $layout['items'][0] : null,
            'sources'    => [
                'colors'     => $colors['source'],
                'fonts'      => $fonts['source'],
                'fontSizes'  => $fontSizes['source'],
                'typography' => $typography['source'],
                'spacing'    => $spacing['source'],
                'radius'     => $radius['source'],
                'layout'     => $layout['source'],
            ],
        ];
    }

    // ---- WordPress readers -------------------------------------------------

    private static function site(): array
    {
        $name = (string) get_bloginfo('name');
        $url = (string) home_url();
        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        $logo = null;
        $logoId = (int) get_theme_mod('custom_logo');
        if ($logoId <= 0) {
            $logoId = (int) get_option('site_logo');
        }
        if ($logoId > 0) {
            $src = wp_get_attachment_image_src($logoId, 'full');
            if (is_array($src) && !empty($src[0])) {
                $logo = ['id' => $logoId, 'url' => (string) $src[0], 'width' => (int) ($src[1] ?? 0), 'height' => (int) ($src[2] ?? 0)];
            }
        }

        $icon = function_exists('get_site_icon_url') ? (string) get_site_icon_url(512) : '';

        return [
            'name'    => self::text($name),
            'tagline' => self::text((string) get_bloginfo('description')),
            'url'     => $url,
            'host'    => $host !== '' ? $host : $url,
            'logo'    => $logo,
            'icon'    => $icon !== '' ? ['url' => $icon] : null,
        ];
    }

    private static function themeSupport(string $feature): array
    {
        $support = get_theme_support($feature);
        if (!is_array($support)) {
            return [];
        }
        $first = $support[0] ?? [];

        return is_array($first) ? $first : [];
    }

    // ---- merge ---------------------------------------------------------------

    /**
     * The first source, in $order, with anything to say.
     *
     * @return array{items: array, source: string|null}
     */
    private static function firstNonEmpty(array $order, array $bySource): array
    {
        foreach ($order as $source) {
            $items = $bySource[$source] ?? [];
            if ($items) {
                return ['items' => array_slice(array_values($items), 0, self::MAX_ITEMS), 'source' => $source];
            }
        }

        return ['items' => [], 'source' => null];
    }

    /**
     * theme.json settings arrive keyed by origin (default / theme / custom). The
     * core defaults are not this site's design, so they are left out. The
     * theme's presets and the user's own Global Styles / Font Library ones are
     * ADDED together, as WordPress itself does when it builds the preset CSS: a
     * custom preset with a slug the theme also has replaces it in place, any
     * other custom preset follows the theme's. (Returning only one origin hid
     * every theme colour behind a single colour added in the Site Editor.)
     */
    public static function flattenOrigins($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $isOriginMap = array_intersect(array_keys($value), ['default', 'theme', 'custom', 'blocks']) !== [];
        if (!$isOriginMap) {
            return $value;
        }

        $out = [];
        $at = [];
        foreach (['theme', 'custom'] as $origin) {
            if (empty($value[$origin]) || !is_array($value[$origin])) {
                continue;
            }
            foreach ($value[$origin] as $row) {
                $slug = is_array($row) ? self::slug($row['slug'] ?? '') : '';
                if ($slug !== '' && isset($at[$slug])) {
                    $out[$at[$slug]] = $row;
                    continue;
                }
                $out[] = $row;
                if ($slug !== '') {
                    $at[$slug] = array_key_last($out);
                }
            }
        }

        return $out;
    }

    // ---- colours -------------------------------------------------------------

    private static function colorsFromList(array $list): array
    {
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $color = OutputEscaper::cssColor($row['color'] ?? '');
            if ($color === '') {
                continue;
            }
            $slug = self::slug($row['slug'] ?? '');
            $out[] = ['slug' => $slug, 'name' => self::text($row['name'] ?? '') ?: ($slug ?: $color), 'color' => $color];
        }

        return $out;
    }

    private static function colorsFromTokens(array $colors): array
    {
        $out = [];
        foreach ($colors as $key => $value) {
            $color = OutputEscaper::cssColor($value);
            $slug = self::slug($key);
            if ($color === '' || $slug === '') {
                continue;
            }
            $out[] = ['slug' => $slug, 'name' => self::titleCase($slug), 'color' => $color];
        }

        return $out;
    }

    /**
     * Elementor keeps four fixed global colours (primary, secondary, text,
     * accent) and any number of custom ones.
     */
    private static function colorsFromElementor(array $kit): array
    {
        $out = [];
        foreach (['system_colors', 'custom_colors'] as $group) {
            foreach ((array) ($kit[$group] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $color = OutputEscaper::cssColor($row['color'] ?? '');
                if ($color === '') {
                    continue;
                }
                $slug = self::slug($row['_id'] ?? '');
                $out[] = ['slug' => $slug, 'name' => self::text($row['title'] ?? '') ?: ($slug ?: $color), 'color' => $color];
            }
        }

        return $out;
    }

    // ---- fonts ---------------------------------------------------------------

    private static function fontFamiliesFromSettings(array $settings): array
    {
        $out = [];
        foreach (self::flattenOrigins($settings['typography']['fontFamilies'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $family = OutputEscaper::cssFontFamily($row['fontFamily'] ?? '');
            if ($family === '') {
                continue;
            }
            $slug = self::slug($row['slug'] ?? '');
            $out[] = ['slug' => $slug, 'name' => self::text($row['name'] ?? '') ?: ($slug ?: $family), 'family' => $family];
        }

        return $out;
    }

    private static function fontsFromTokens(array $fonts): array
    {
        $out = [];
        foreach ($fonts as $key => $value) {
            $family = OutputEscaper::cssFontFamily($value);
            $slug = self::slug($key);
            if ($family === '' || $slug === '') {
                continue;
            }
            $out[] = ['slug' => $slug, 'name' => self::titleCase($slug), 'family' => $family];
        }

        return $out;
    }

    /**
     * The families Elementor's global typography and per-role typography name,
     * each once, labelled by the first place it is used.
     */
    private static function fontsFromElementor(array $kit): array
    {
        $out = [];
        $seen = [];
        $add = static function ($family, string $label) use (&$out, &$seen): void {
            $family = OutputEscaper::cssFontFamily($family);
            if ($family === '' || isset($seen[strtolower($family)])) {
                return;
            }
            $seen[strtolower($family)] = true;
            $out[] = ['slug' => self::slug($label), 'name' => self::text($label) ?: $family, 'family' => $family];
        };
        foreach (['system_typography', 'custom_typography'] as $group) {
            foreach ((array) ($kit[$group] ?? []) as $row) {
                if (is_array($row)) {
                    $add($row['typography_font_family'] ?? '', (string) ($row['title'] ?? ($row['_id'] ?? '')));
                }
            }
        }
        foreach (self::TYPE_ROLES as $role) {
            $add($kit[$role . '_typography_font_family'] ?? '', $role);
        }

        return $out;
    }

    /**
     * @param mixed $fluid theme.json `settings.typography.fluid` (bool or {minViewportWidth,...}).
     *   With it on, WordPress renders a preset as a responsive clamp() built from the
     *   preset's `fluid` min/max (or computed from its size), NOT as the plain `size`.
     *   Reading `size` alone showed the unscaled base value (H1 34px for a heading
     *   that renders at 47px), so the same function core uses is asked for the real value.
     */
    private static function fontSizesFromList(array $list, $fluid = false): array
    {
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawSize = $row['size'] ?? '';
            if ($fluid && function_exists('wp_get_typography_font_size_value') && is_string($rawSize) && $rawSize !== '') {
                $fluidSize = wp_get_typography_font_size_value($row, ['typography' => ['fluid' => $fluid]]);
                if (is_string($fluidSize) && $fluidSize !== '') {
                    $rawSize = $fluidSize;
                }
            }
            $size = OutputEscaper::cssNumber($rawSize, '');
            if ($size === '') {
                continue;
            }
            $slug = self::slug($row['slug'] ?? '');
            $out[] = ['slug' => $slug, 'name' => self::text($row['name'] ?? '') ?: ($slug ?: $size), 'size' => $size];
        }

        return $out;
    }

    /**
     * The CSS inside the front page's (else the newest page's) content: the `<style>` blocks a
     * generated landing page carries. Read only; capped.
     */
    private static function landingPageCss(): string
    {
        if (!function_exists('get_posts')) {
            return '';
        }
        $front = (int) get_option('page_on_front');
        $ids = $front > 0 ? [$front] : [];
        $newest = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 3, 'orderby' => 'modified', 'order' => 'DESC', 'fields' => 'ids', 'suppress_filters' => true]);
        $css = '';
        foreach (array_merge($ids, (array) $newest) as $id) {
            $content = (string) get_post_field('post_content', (int) $id);
            if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $content, $m)) {
                $css .= implode("
", $m[1]) . "
";
            }
            if (strlen($css) > 60000) {
                break;
            }
        }

        return substr($css, 0, 60000);
    }

    /**
     * The heading and body font families a page's CSS sets: the first `font-family` on a rule for
     * h1-h6 / `.wp-block-heading`, and on `body` / `html`. Values that are variables are skipped.
     * Pure.
     *
     * @return array{heading?: string, body?: string}
     */
    public static function pageFonts(string $css): array
    {
        $out = [];
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        if (!preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($rules as $rule) {
            if (!preg_match('/(?:^|;|\s)font-family\s*:\s*([^;}]+)/i', $rule[2], $f)) {
                continue;
            }
            $family = trim(preg_replace('/\s*!important\s*$/i', '', trim($f[1])) ?? '');
            if ($family === '' || stripos($family, 'var(') !== false || preg_match('/^(?:inherit|initial|unset|revert)$/i', $family)) {
                continue;
            }
            $family = OutputEscaper::cssFontFamily($family);
            if ($family === '') {
                continue;
            }
            foreach (explode(',', $rule[1]) as $selector) {
                $selector = strtolower(trim($selector));
                if (!isset($out['heading']) && preg_match('/(?:^|[\s>])h[1-6]\b|\.wp-block-heading\b/', $selector)) {
                    $out['heading'] = $family;
                } elseif (!isset($out['body']) && preg_match('/^(?:body|html)$/', $selector)) {
                    $out['body'] = $family;
                }
            }
        }

        return $out;
    }

    /**
     * Add the page's heading / body families to the font list when the list lacks them, named so
     * the panel reads them as the heading and body fonts. Pure.
     *
     * @param list<array{slug:string,name:string,family:string}> $fonts
     */
    private static function withPageFonts(array $fonts, array $page): array
    {
        $first = static fn (string $family): string => strtolower(trim(trim(explode(',', $family)[0]), "\"' "));
        $known = array_map(static fn (array $f): string => $first((string) $f['family']), $fonts);
        foreach (['heading' => 'Heading', 'body' => 'Body'] as $key => $name) {
            if (empty($page[$key]) || in_array($first($page[$key]), $known, true)) {
                continue;
            }
            array_unshift($fonts, ['slug' => $key, 'name' => $name, 'family' => $page[$key]]);
        }

        return $fonts;
    }

    // ---- type scale ----------------------------------------------------------

    /**
     * Per-role type from the resolved Global Styles. The values may be preset
     * references (`var:preset|font-family|heading`); they are turned back into
     * the real font list / size so the browser can use them as-is.
     */
    private static function typeScaleFromGlobal(array $styles, array $families, array $sizes): array
    {
        $out = [];
        foreach (self::TYPE_ROLES as $role) {
            $typo = $role === 'body'
                ? ($styles['typography'] ?? [])
                : ($styles['elements'][$role]['typography'] ?? []);
            if (!is_array($typo)) {
                continue;
            }
            // The headings inherit what the `heading` element sets.
            if (in_array($role, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                $shared = $styles['elements']['heading']['typography'] ?? [];
                $typo = array_merge(is_array($shared) ? $shared : [], $typo);
            }
            $row = self::typeRow($role, [
                'fontFamily'    => self::resolvePreset($typo['fontFamily'] ?? '', $families, $sizes),
                'fontSize'      => self::resolvePreset($typo['fontSize'] ?? '', $families, $sizes),
                'fontWeight'    => $typo['fontWeight'] ?? '',
                'lineHeight'    => $typo['lineHeight'] ?? '',
                'letterSpacing' => $typo['letterSpacing'] ?? '',
                'textTransform' => $typo['textTransform'] ?? '',
            ]);
            if ($row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private static function typeScaleFromElementor(array $kit): array
    {
        $out = [];
        foreach (self::TYPE_ROLES as $role) {
            $p = $role . '_typography_';
            $row = self::typeRow($role, [
                'fontFamily'    => $kit[$p . 'font_family'] ?? '',
                'fontSize'      => self::elementorSize($kit[$p . 'font_size'] ?? ''),
                'fontWeight'    => $kit[$p . 'font_weight'] ?? '',
                'lineHeight'    => self::elementorSize($kit[$p . 'line_height'] ?? ''),
                'letterSpacing' => self::elementorSize($kit[$p . 'letter_spacing'] ?? ''),
                'textTransform' => $kit[$p . 'text_transform'] ?? '',
            ]);
            if ($row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * One validated type row; null when the role sets nothing at all.
     */
    private static function typeRow(string $role, array $raw): ?array
    {
        $row = [
            'role'          => $role,
            'fontFamily'    => OutputEscaper::cssFontFamily($raw['fontFamily']),
            'fontSize'      => OutputEscaper::cssNumber($raw['fontSize'], ''),
            'fontWeight'    => preg_match('/^(?:[1-9]00|normal|bold|bolder|lighter)$/i', trim((string) $raw['fontWeight'])) ? trim((string) $raw['fontWeight']) : '',
            'lineHeight'    => OutputEscaper::cssNumber($raw['lineHeight'], ''),
            'letterSpacing' => OutputEscaper::cssNumber($raw['letterSpacing'], ''),
            'textTransform' => preg_match('/^(?:none|uppercase|lowercase|capitalize)$/i', trim((string) $raw['textTransform'])) ? strtolower(trim((string) $raw['textTransform'])) : '',
        ];

        // `inherit` and friends say "nothing of my own": left empty, the panel fills the font from the site's families.
        foreach ($row as $key => $value) {
            if (preg_match('/^(?:inherit|initial|unset|revert)$/i', (string) $value)) {
                $row[$key] = '';
            }
        }

        $set = array_filter($row, static fn ($v, $k) => $k !== 'role' && $v !== '', ARRAY_FILTER_USE_BOTH);

        return $set === [] ? null : $row;
    }

    /**
     * `var:preset|font-family|heading` and `var(--wp--preset--font-size--large)`
     * back to the value the preset names. Anything else passes through.
     */
    public static function resolvePreset($value, array $families, array $sizes): string
    {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^var:preset\|(font-family|font-size)\|([\w-]+)$/', $value, $m)
            || preg_match('/^var\(--wp--preset--(font-family|font-size)--([\w-]+)\)$/', $value, $m)) {
            $list = $m[1] === 'font-family' ? $families : $sizes;
            $key = $m[1] === 'font-family' ? 'family' : 'size';
            foreach ($list as $row) {
                if (($row['slug'] ?? '') === $m[2]) {
                    return (string) $row[$key];
                }
            }

            return '';
        }

        return $value;
    }

    /**
     * Elementor stores a length as {size, unit} (or a bare number).
     */
    public static function elementorSize($value): string
    {
        if (is_array($value)) {
            $size = $value['size'] ?? '';
            if ($size === '' || $size === null || !is_numeric($size)) {
                return '';
            }
            $unit = (string) ($value['unit'] ?? '');

            return $size . (in_array($unit, ['px', 'em', 'rem', '%', 'vw', 'vh'], true) ? $unit : '');
        }

        return is_numeric($value) ? (string) $value : '';
    }

    // ---- spacing, radius, layout ---------------------------------------------

    private static function lengthsFromList(array $list): array
    {
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $size = OutputEscaper::cssNumber($row['size'] ?? '', '');
            if ($size === '') {
                continue;
            }
            $slug = self::slug($row['slug'] ?? '');
            $out[] = ['slug' => $slug, 'name' => self::text($row['name'] ?? '') ?: ($slug ?: $size), 'size' => $size];
        }

        return $out;
    }

    private static function lengthsFromTokens(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $size = OutputEscaper::cssNumber($value, '');
            $slug = self::slug($key);
            if ($size === '' || $slug === '') {
                continue;
            }
            $out[] = ['slug' => $slug, 'name' => self::titleCase($slug), 'size' => $size];
        }

        return $out;
    }

    private static function spacingFromElementor(array $kit): array
    {
        $gap = OutputEscaper::cssNumber(self::elementorSize($kit['space_between_widgets'] ?? ''), '');

        return $gap === '' ? [] : [['slug' => 'widget-gap', 'name' => 'Widget Gap', 'size' => $gap]];
    }

    /**
     * Radius from theme.json: any `settings.custom` key that names a radius, and
     * the button element's border radius.
     */
    private static function radiusFromGlobal(array $settings, array $styles): array
    {
        $out = [];
        foreach ((array) ($settings['custom'] ?? []) as $key => $value) {
            if (stripos((string) $key, 'radius') === false) {
                continue;
            }
            $values = is_array($value) ? $value : [$key => $value];
            foreach ($values as $slug => $size) {
                $size = OutputEscaper::cssNumber(is_scalar($size) ? $size : '', '');
                $slug = self::slug($slug);
                if ($size !== '' && $slug !== '') {
                    $out[] = ['slug' => $slug, 'name' => self::titleCase($slug), 'size' => $size];
                }
            }
        }
        $button = $styles['elements']['button']['border']['radius'] ?? '';
        $button = OutputEscaper::cssNumber(is_scalar($button) ? $button : '', '');
        if ($button !== '' && !$out) {
            $out[] = ['slug' => 'button', 'name' => 'Button', 'size' => $button];
        }

        return $out;
    }

    private static function radiusFromElementor(array $kit): array
    {
        $r = $kit['button_border_radius'] ?? null;
        if (!is_array($r)) {
            return [];
        }
        $corners = [];
        foreach (['top', 'right', 'bottom', 'left'] as $corner) {
            $corners[] = (string) ($r[$corner] ?? '');
        }
        if ($corners[0] === '' || count(array_unique($corners)) !== 1 || !is_numeric($corners[0])) {
            return [];
        }
        $unit = in_array($r['unit'] ?? '', ['px', 'em', 'rem', '%'], true) ? $r['unit'] : 'px';

        return [['slug' => 'button', 'name' => 'Button', 'size' => $corners[0] . $unit]];
    }

    private static function layoutFromGlobal(array $settings, array $styles): array
    {
        $content = OutputEscaper::cssNumber($settings['layout']['contentSize'] ?? '', '');
        $wide = OutputEscaper::cssNumber($settings['layout']['wideSize'] ?? '', '');
        $gap = $styles['spacing']['blockGap'] ?? '';
        $gap = OutputEscaper::cssNumber(is_scalar($gap) ? $gap : '', '');
        if ($content === '' && $wide === '') {
            return [];
        }

        return [['contentSize' => $content, 'wideSize' => $wide, 'gap' => $gap]];
    }

    private static function layoutFromElementor(array $kit): array
    {
        $content = OutputEscaper::cssNumber(self::elementorSize($kit['container_width'] ?? ''), '');
        $gap = OutputEscaper::cssNumber(self::elementorSize($kit['space_between_widgets'] ?? ''), '');

        return $content === '' ? [] : [['contentSize' => $content, 'wideSize' => '', 'gap' => $gap]];
    }

    // ---- small helpers -------------------------------------------------------

    private static function slug($value): string
    {
        $slug = strtolower(trim((string) (is_scalar($value) ? $value : '')));

        return (string) preg_replace('/[^a-z0-9_-]+/', '-', $slug);
    }

    private static function titleCase(string $slug): string
    {
        return ucwords(str_replace(['-', '_'], ' ', $slug));
    }

    private static function text($value): string
    {
        $text = trim(wp_strip_all_tags((string) (is_scalar($value) ? $value : '')));

        return mb_substr($text, 0, 120);
    }
}
