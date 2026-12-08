<?php
/**
 * gb_kit_get: the merged, user, staged and theme layers, tokens, styles, section styles, variations
 * and fonts (01 §6).
 *
 * Layers (wp-includes/class-wp-theme-json-resolver.php, 7.1.5):
 * - `merged`: get_merged_data( 'custom' ) (:644): core defaults, blocks, theme, then the live user layer.
 * - `user`: the active theme's `wp_global_styles` post JSON as stored
 *   (get_user_data_from_wp_global_styles( $theme ), :478, never creating the post). Presets stay keyed by
 *   origin the way WordPress stores them (`settings.color.palette.custom`).
 * - `staged`: the engine's staged copy (option wpos_gb_kit_staged, 01 §6, D8; GB-KIT's Kit\Staging), or the
 *   live user layer when nothing is staged.
 * - `theme`: get_theme_data() (:244): the theme's theme.json (with parent), including the block style
 *   variations injected from the registry and style partials.
 *
 * Parts: `tokens` (presets per origin with their CSS variable and preset reference, layout, viewport),
 * `styles` (the layer's `styles`), `section_styles` (block style variations: registry, theme partials,
 * the engine's registrations; 02 §6.6), `variations` (theme style variations, get_style_variations(),
 * :802), `fonts` (Font Library `wp_font_family`/`wp_font_face` posts plus the layer's font families),
 * `raw` (the layer as decoded JSON). `all` is everything but `raw`.
 *
 * `detail` (03 §6): `summary` (the default of `part: all`) lists each variation as its title, kind, slug, the groups
 * it sets, its colours and fonts, and each section style without its styles (they are in `styles.blocks`);
 * `full` (the default of one named part) gives the whole data. Every detail lists a token once (the origin that
 * wins: WordPress writes one CSS variable per slug), a section style once (a theme partial is registered too)
 * and a variation once (duplicates dropped, a shared slug made unique).
 *
 * Owner: GB-KITREAD (reads); GB-KIT owns Staging, SectionStyles, Fonts and KitOps. Spec: 01 §6, 02 §6.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class GlobalStyles
{
    /** The staged kit option (01 §6). */
    public const STAGED_OPTION = 'wpos_gb_kit_staged';

    /** The engine's section-style registrations (02 §6.6). */
    public const BLOCK_STYLES_OPTION = 'wpos_gb_block_styles';

    public const PARTS = ['all', 'tokens', 'styles', 'section_styles', 'variations', 'fonts', 'raw'];
    public const LAYERS = ['merged', 'user', 'staged', 'theme'];

    /**
     * `detail` (03 §6): `summary` lists variations as names and summaries and section styles without their
     * styles (those are under `styles.blocks.<type>.variations.<name>`); `full` gives the whole data. Default:
     * summary for `part: all`, full for one named part.
     */
    public const DETAILS = ['summary', 'full'];

    /** Section-style sources from the least to the most specific (a name listed by several is one row). */
    private const SECTION_SOURCES = ['registered', 'theme', 'engine'];

    /** Colours and fonts a variation summary lists at most. */
    private const SUMMARY_MAX = 8;

    /**
     * Token presets: output key => [settings path, preset type of var:preset|<type>|<slug>, value key].
     * The CSS custom property is --wp--preset--<type>--<slug> (WP_Theme_JSON::PRESETS_METADATA).
     */
    private const PRESETS = [
        'palette' => [['color', 'palette'], 'color', 'color'],
        'gradients' => [['color', 'gradients'], 'gradient', 'gradient'],
        'duotone' => [['color', 'duotone'], 'duotone', 'colors'],
        'font_families' => [['typography', 'fontFamilies'], 'font-family', 'fontFamily'],
        'font_sizes' => [['typography', 'fontSizes'], 'font-size', 'size'],
        'spacing_sizes' => [['spacing', 'spacingSizes'], 'spacing', 'size'],
        'shadows' => [['shadow', 'presets'], 'shadow', 'shadow'],
    ];

    /** Preset origins in WordPress's merge order (WP_Theme_JSON::VALID_ORIGINS). */
    private const ORIGINS = ['default', 'blocks', 'theme', 'custom'];

    public function __construct(
        private readonly BaseHash $hash = new BaseHash(),
        private readonly Staging $staging = new Staging(),
        private readonly SectionStyles $sectionStyles = new SectionStyles(),
    ) {
    }

    /**
     * The gb_kit_get result.
     *
     * @return array<string,mixed>
     */
    public function get(string $part, string $layer, ?string $detail = null): array
    {
        if (!in_array($part, self::PARTS, true)) {
            throw EngineError::invalidInput("unknown part \"{$part}\"");
        }
        $detail ??= $part === 'all' ? 'summary' : 'full';
        if (!in_array($detail, self::DETAILS, true)) {
            throw EngineError::invalidInput("unknown detail \"{$detail}\"");
        }
        $full = $detail === 'full';
        if (!in_array($layer, self::LAYERS, true)) {
            throw EngineError::invalidInput("unknown layer \"{$layer}\"");
        }
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'WP_Theme_JSON_Resolver is not available']);
        }

        $post = $this->userPost();
        $live = $post['post_content'] ?? '';
        $user = $this->userLayer();
        $staged = $this->stagedOption();
        $stagedLayer = $staged !== null && is_array($staged['layer'] ?? null) ? $staged['layer'] : null;
        $stylesheet = function_exists('get_stylesheet') ? (string) get_stylesheet() : '';

        $data = match ($layer) {
            'merged' => \WP_Theme_JSON_Resolver::get_merged_data('custom')->get_raw_data(),
            'user' => $user,
            'staged' => $stagedLayer ?? $user,
            'theme' => \WP_Theme_JSON_Resolver::get_theme_data()->get_raw_data(),
        };
        $data = is_array($data) ? $data : [];

        $out = [
            'layer' => $layer,
            'kit_hash' => $this->kitHash($stylesheet, (string) $live, $stagedLayer),
            'staged' => $stagedLayer !== null,
            'stale_staged' => $staged !== null && $this->isStale($staged, (string) $live),
            'global_styles_id' => isset($post['ID']) ? (int) $post['ID'] : null,
            'theme' => $stylesheet,
        ];
        $all = $part === 'all';
        if ($all || $part === 'tokens') {
            $out['tokens'] = $this->tokens($data);
        }
        if ($all || $part === 'styles') {
            $out['styles'] = self::object(is_array($data['styles'] ?? null) ? $data['styles'] : []);
        }
        if ($all || $part === 'section_styles') {
            $rows = $this->sectionStyles($data);
            $out['section_styles'] = $full ? $rows : array_map([self::class, 'sectionSummary'], $rows);
        }
        if ($all || $part === 'variations') {
            $rows = $this->variations();
            $out['variations'] = $full ? $rows : array_map([self::class, 'variationSummary'], $rows);
        }
        if ($all || $part === 'fonts') {
            $out['fonts'] = $this->fonts($data);
        }
        if ($part === 'raw') {
            $out['raw'] = self::object($data);
        }
        $out['detail'] = $detail;
        $out['warnings'] = [];
        return $out;
    }

    /**
     * The live user layer (the wp_global_styles post's JSON); gb_corrupt_data when it does not decode.
     *
     * @return array<string,mixed>
     */
    public function userLayer(): array
    {
        $post = $this->userPost();
        if (!isset($post['post_content']) || trim((string) $post['post_content']) === '') {
            return [];
        }
        $decoded = json_decode((string) $post['post_content'], true);
        if (!is_array($decoded)) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, [
                'what' => 'global styles',
                'reason' => json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'not a JSON object',
                'id' => isset($post['ID']) ? (int) $post['ID'] : null,
            ]);
        }
        return $decoded;
    }

    /**
     * Presets of one theme.json-shaped layer by origin, flattened: [{origin, slug, name, value, css_var, ref}],
     * plus layout sizes and viewport breakpoints.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function tokensOf(array $data): array
    {
        $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $out = [];
        foreach (self::PRESETS as $key => [$path, $type, $valueKey]) {
            $node = $settings;
            foreach ($path as $p) {
                $node = is_array($node) ? ($node[$p] ?? null) : null;
            }
            $rows = [];
            if (is_array($node)) {
                // Stored by origin ({default, theme, custom}) in resolver data; a plain list in theme.json files.
                $byOrigin = array_is_list($node) ? ['theme' => $node] : $node;
                foreach (self::ORIGINS as $origin) {
                    foreach ((array) ($byOrigin[$origin] ?? []) as $preset) {
                        if (!is_array($preset) || !isset($preset['slug'])) {
                            continue;
                        }
                        $slug = (string) $preset['slug'];
                        $row = ['origin' => $origin, 'slug' => $slug, 'name' => (string) ($preset['name'] ?? $slug)];
                        if (array_key_exists($valueKey, $preset)) {
                            $row['value'] = $preset[$valueKey];
                        }
                        foreach (['fluid', 'fontFace'] as $extra) {
                            if (array_key_exists($extra, $preset)) {
                                $row[$extra === 'fontFace' ? 'font_face' : $extra] = $preset[$extra];
                            }
                        }
                        $row['css_var'] = 'var(--wp--preset--' . $type . '--' . $slug . ')';
                        $row['ref'] = 'var:preset|' . $type . '|' . $slug;
                        $rows[] = $row;
                    }
                }
            }
            $out[$key] = $rows;
        }
        $layout = is_array($settings['layout'] ?? null) ? $settings['layout'] : [];
        $out['layout'] = self::object(array_intersect_key($layout, ['contentSize' => 1, 'wideSize' => 1]));
        // settings.viewport (7.1, class-wp-theme-json.php:720); absent before.
        $out['viewport'] = self::object(is_array($settings['viewport'] ?? null) ? $settings['viewport'] : []);
        return $out;
    }

    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function tokens(array $data): array
    {
        return self::effectiveTokens(self::tokensOf($data));
    }

    /**
     * tokensOf() without the presets a later origin overrides: WordPress writes one CSS variable per slug, the
     * last origin's (WP_Theme_JSON::get_preset_classes / compute_preset_vars, origins in VALID_ORIGINS order),
     * so a core default "small" under the theme's "small" is not a token the site has.
     *
     * @param array<string,mixed> $tokens tokensOf()
     * @return array<string,mixed>
     */
    public static function effectiveTokens(array $tokens): array
    {
        foreach (array_keys(self::PRESETS) as $key) {
            $rows = (array) ($tokens[$key] ?? []);
            $last = [];
            foreach ($rows as $i => $row) {
                $last[(string) ($row['slug'] ?? '')] = $i;
            }
            $tokens[$key] = array_values(array_filter($rows, static fn ($row, $i): bool => $last[(string) ($row['slug'] ?? '')] === $i, ARRAY_FILTER_USE_BOTH));
        }
        return $tokens;
    }

    /**
     * Section-style rows of several sources as one row per name (pure): a theme partial is also in the block
     * styles registry (WP_Theme_JSON_Resolver registers it, class-wp-theme-json-resolver.php), so it was listed
     * twice. `source` is the most specific source, `sources` all of them when more than one, block types joined.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function mergeSectionRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (!isset($out[$name])) {
                $out[$name] = $row;
                continue;
            }
            $have = &$out[$name];
            $sources = $have['sources'] ?? [$have['source']];
            if (!in_array($row['source'], $sources, true)) {
                $sources[] = $row['source'];
            }
            usort($sources, static fn ($a, $b): int => array_search($a, self::SECTION_SOURCES, true) <=> array_search($b, self::SECTION_SOURCES, true));
            $have['sources'] = $sources;
            $have['source'] = end($sources);
            $have['block_types'] = array_values(array_unique(array_merge((array) $have['block_types'], (array) $row['block_types'])));
            if (!empty($row['has_style_data'])) {
                $have['has_style_data'] = true;
            }
            if (isset($row['state'])) {
                $have['state'] = $row['state'];
            }
            if (($row['label'] ?? '') !== '' && $row['source'] === $have['source']) {
                $have['label'] = $row['label'];
            }
            unset($have);
        }
        return array_values($out);
    }

    /**
     * Theme style variations as rows (pure): `kind` color / typography for the partials (styles/colors,
     * styles/typography, 6.6) that set only that settings group besides `custom`, else full; exact duplicates
     * dropped; a slug two variations share (TT5's "noon" and its colour partial "noon") made unique for the later
     * one (`noon-color`), so variation.apply can name each.
     *
     * @param list<mixed> $raw get_style_variations()
     * @return list<array<string,mixed>>
     */
    public static function variationRows(array $raw): array
    {
        $out = [];
        $seen = [];
        $slugs = [];
        foreach ($raw as $v) {
            if (!is_array($v)) {
                continue;
            }
            $title = (string) ($v['title'] ?? '');
            $settings = is_array($v['settings'] ?? null) ? $v['settings'] : [];
            $styles = is_array($v['styles'] ?? null) ? $v['styles'] : [];
            $groups = array_values(array_diff(array_keys($settings), ['custom']));
            $kind = 'full';
            if ($groups === ['color'] && !isset($styles['typography'])) {
                $kind = 'color';
            } elseif ($groups === ['typography'] && !isset($styles['color'])) {
                $kind = 'typography';
            }
            $key = hash('sha256', (string) json_encode([$title, $settings, $styles]));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $slug = (string) ($v['slug'] ?? (function_exists('sanitize_title') ? sanitize_title($title) : strtolower((string) preg_replace('~[^A-Za-z0-9]+~', '-', $title))));
            if (isset($slugs[$slug])) {
                $base = $kind === 'full' ? $slug : $slug . '-' . $kind;
                $slug = $base;
                for ($n = 2; isset($slugs[$slug]); $n++) {
                    $slug = $base . '-' . $n;
                }
            }
            $slugs[$slug] = true;
            $out[] = [
                'title' => $title,
                'kind' => $kind,
                'slug' => $slug,
                'description' => (string) ($v['description'] ?? ''),
                'settings' => self::object($settings),
                'styles' => self::object($styles),
            ];
        }
        return $out;
    }

    /**
     * A variation row as a summary (pure): title, kind, slug, description, the groups it sets, and its colours
     * (slug => value) and font families (names), at most SUMMARY_MAX each.
     *
     * @param array<string,mixed> $row variationRows()
     * @return array<string,mixed>
     */
    public static function variationSummary(array $row): array
    {
        $settings = (array) $row['settings'];
        $styles = (array) $row['styles'];
        $out = [
            'title' => $row['title'],
            'kind' => $row['kind'],
            'slug' => $row['slug'],
            'description' => $row['description'],
            'sets' => array_values(array_unique(array_merge(
                array_map(static fn ($k) => 'settings.' . $k, array_keys($settings)),
                array_map(static fn ($k) => 'styles.' . $k, array_keys($styles))
            ))),
        ];
        $tokens = self::tokensOf(['settings' => $settings]);
        $colors = [];
        foreach (array_slice($tokens['palette'], 0, self::SUMMARY_MAX) as $c) {
            $colors[$c['slug']] = $c['value'] ?? null;
        }
        if ($colors !== []) {
            $out['colors'] = $colors;
        }
        $fonts = array_slice(array_column($tokens['font_families'], 'name'), 0, self::SUMMARY_MAX);
        if ($fonts !== []) {
            $out['fonts'] = $fonts;
        }
        return $out;
    }

    /**
     * A section-style row without its styles (pure): they are in `styles.blocks.<type>.variations.<name>` of
     * the same result. `has_styles` tells whether the layer styles it.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function sectionSummary(array $row): array
    {
        $styles = $row['styles'] ?? [];
        unset($row['styles']);
        $row['has_styles'] = is_array($styles) && $styles !== [];
        return $row;
    }

    /**
     * Whether WordPress keeps a user style layer (the wp_global_styles post) for the active theme. Before 7.0,
     * WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles() bails for an active theme without a
     * theme.json (6.9 class-wp-theme-json-resolver.php:490, removed in 7.0): no post is read or created, so a
     * kit written there would never apply. A classic theme with a theme.json, any block theme and every theme
     * on 7.0+ have the layer. No symbol tells the two apart, so the version is the check.
     */
    public static function userLayerAvailable(): bool
    {
        if (!function_exists('wp_theme_has_theme_json') || wp_theme_has_theme_json()) {
            return true;
        }
        $version = function_exists('get_bloginfo') ? (string) get_bloginfo('version') : '';
        return $version === '' || version_compare($version, '7.0-alpha', '>=');
    }

    /** @return array<string,mixed> the wp_global_styles post of the active theme as an array, or [] */
    private function userPost(): array
    {
        if (!class_exists('\WP_Theme_JSON_Resolver') || !function_exists('wp_get_theme')) {
            return [];
        }
        // class-wp-theme-json-resolver.php:478; $create_post false: a read never creates the post.
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme(), false);
        return is_array($post) ? $post : [];
    }

    /**
     * The staged option (GB-KIT's Staging::staged(); read directly per 01 §6 until it is built).
     *
     * @return array<string,mixed>|null
     */
    private function stagedOption(): ?array
    {
        try {
            return $this->staging->staged();
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        if (!function_exists('get_option')) {
            return null;
        }
        $raw = get_option(self::STAGED_OPTION, null);
        if ($raw === null || $raw === false || $raw === '') {
            return null;
        }
        $value = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($value) || (array_key_exists('layer', $value) && !is_array($value['layer']))) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['what' => 'staged kit', 'reason' => 'the option is not a staged layer']);
        }
        if (isset($value['stylesheet']) && function_exists('get_stylesheet') && $value['stylesheet'] !== get_stylesheet()) {
            return null;
        }
        return $value;
    }

    private function kitHash(string $stylesheet, string $live, ?array $staged): string
    {
        try {
            return $this->staging->kitHash();
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        // 01 §6: sha256( "kit" | stylesheet | live post_content | canonical_json(staged layer or null) ).
        return $this->hash->kit($stylesheet, $live, $staged);
    }

    /**
     * Staged kit staleness (01 §6): its base_live_hash no longer matches the live layer. The formula of
     * base_live_hash is not specified; until GB-KIT fixes it this compares the first 16 hex of
     * sha256(live post_content) (WORKPLAN gaps).
     *
     * @param array<string,mixed> $staged
     */
    private function isStale(array $staged, string $live): bool
    {
        $base = $staged['base_live_hash'] ?? null;
        if (!is_string($base) || $base === '') {
            return false;
        }
        return !hash_equals(substr(hash('sha256', $live), 0, BaseHash::LENGTH), $base);
    }

    /**
     * Section styles (02 §6.6): block style variations registered (with or without style data), the theme's
     * block style partials, and the engine's registrations, each with the layer's styles for it.
     *
     * @param array<string,mixed> $data the selected layer
     * @return list<array<string,mixed>>
     */
    private function sectionStyles(array $data): array
    {
        $rows = [];
        $add = static function (string $name, string $label, array $types, string $source, array $extra = []) use (&$rows): void {
            $key = $source . '|' . $name;
            if (!isset($rows[$key])) {
                $rows[$key] = ['name' => $name, 'label' => $label, 'block_types' => [], 'source' => $source] + $extra;
            }
            $rows[$key]['block_types'] = array_values(array_unique(array_merge($rows[$key]['block_types'], $types)));
        };
        if (class_exists('\WP_Block_Styles_Registry')) {
            // class-wp-block-styles-registry.php:160; style_data variations are injected into the theme origin (:988).
            foreach ((array) \WP_Block_Styles_Registry::get_instance()->get_all_registered() as $block => $styles) {
                foreach ((array) $styles as $name => $style) {
                    $add((string) $name, (string) ($style['label'] ?? $name), [(string) $block], 'registered', ['has_style_data' => !empty($style['style_data'])]);
                }
            }
        }
        // :802 get_style_variations( 'block' ): theme partials with blockTypes (6.6).
        foreach ((array) \WP_Theme_JSON_Resolver::get_style_variations('block') as $variation) {
            if (!is_array($variation) || empty($variation['blockTypes'])) {
                continue;
            }
            $name = (string) ($variation['slug'] ?? (function_exists('_wp_to_kebab_case') ? _wp_to_kebab_case((string) ($variation['title'] ?? '')) : ($variation['title'] ?? '')));
            $add($name, (string) ($variation['title'] ?? $name), array_map('strval', (array) $variation['blockTypes']), 'theme');
        }
        foreach ($this->engineRegistrations() as $reg) {
            $add((string) $reg['name'], (string) ($reg['label'] ?? $reg['name']), array_map('strval', (array) ($reg['block_types'] ?? [])), 'engine', ['state' => (string) ($reg['state'] ?? 'live')]);
        }

        $rows = self::mergeSectionRows(array_values($rows));
        $blocks = is_array($data['styles']['blocks'] ?? null) ? $data['styles']['blocks'] : [];
        foreach ($rows as &$row) {
            $styles = [];
            foreach ($row['block_types'] as $type) {
                $s = $blocks[$type]['variations'][$row['name']] ?? null;
                if (is_array($s)) {
                    $styles[$type] = $s;
                }
            }
            $row['class'] = 'is-style-' . $row['name'];
            $row['styles'] = self::object($styles);
        }
        unset($row);
        return array_values($rows);
    }

    /** @return list<array<string,mixed>> the engine's registrations (GB-KIT's SectionStyles; the option until built) */
    private function engineRegistrations(): array
    {
        try {
            return array_values(array_merge($this->sectionStyles->registrations('live'), $this->sectionStyles->registrations('staged')));
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        $raw = function_exists('get_option') ? get_option(self::BLOCK_STYLES_OPTION, []) : [];
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;
        return array_values(array_filter(is_array($raw) ? $raw : [], static fn ($r): bool => is_array($r) && isset($r['name'])));
    }

    /**
     * Theme style variations (get_style_variations(), scope theme): [{title, kind, slug, description, settings, styles}]
     * (variationRows()).
     *
     * @return list<array<string,mixed>>
     */
    private function variations(): array
    {
        return self::variationRows((array) \WP_Theme_JSON_Resolver::get_style_variations());
    }

    /**
     * Fonts: Font Library families (wp_font_family posts, JSON post_content, faces as wp_font_face children,
     * 6.5) and the layer's font family presets; `active` when the layer's presets use the slug.
     *
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private function fonts(array $data): array
    {
        $active = [];
        foreach (self::tokensOf($data)['font_families'] as $f) {
            $active[$f['slug']] = $f['origin'];
        }
        $out = [];
        if (function_exists('get_posts') && post_type_exists('wp_font_family')) {
            $families = get_posts(['post_type' => 'wp_font_family', 'post_status' => 'publish', 'posts_per_page' => 200, 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true]);
            foreach ($families as $post) {
                $settings = json_decode((string) $post->post_content, true);
                $settings = is_array($settings) ? $settings : [];
                $slug = (string) ($settings['slug'] ?? $post->post_name);
                $faces = [];
                foreach (get_posts(['post_type' => 'wp_font_face', 'post_parent' => $post->ID, 'post_status' => 'publish', 'posts_per_page' => 100, 'no_found_rows' => true, 'orderby' => 'ID', 'order' => 'ASC']) as $face) {
                    $fs = json_decode((string) $face->post_content, true);
                    $faces[] = ['id' => (int) $face->ID] + (is_array($fs) ? $fs : []);
                }
                $out[] = [
                    'source' => 'library',
                    'id' => (int) $post->ID,
                    'slug' => $slug,
                    'name' => (string) ($settings['name'] ?? $post->post_title),
                    'font_family' => (string) ($settings['fontFamily'] ?? ''),
                    'faces' => $faces,
                    'active' => isset($active[$slug]),
                ];
            }
        }
        $library = array_column($out, 'slug');
        foreach (self::tokensOf($data)['font_families'] as $f) {
            if (in_array($f['slug'], $library, true) && $f['origin'] === 'custom') {
                continue;
            }
            $out[] = [
                'source' => $f['origin'],
                'id' => null,
                'slug' => $f['slug'],
                'name' => $f['name'],
                'font_family' => (string) ($f['value'] ?? ''),
                'faces' => is_array($f['font_face'] ?? null) ? $f['font_face'] : [],
                'active' => true,
            ];
        }
        return $out;
    }

    /** An array that encodes as a JSON object even when empty. */
    private static function object(array $v): array|\stdClass
    {
        return $v === [] ? new \stdClass() : $v;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
