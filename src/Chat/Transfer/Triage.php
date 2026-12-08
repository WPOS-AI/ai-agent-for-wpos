<?php
/**
 * What goes first when not everything fits.
 *
 * The transfer has three budgets it can run out of — bytes of settings, wall
 * clock for plugin downloads, and attempts at a flaky request — and each used
 * to spend them in whatever order the data happened to arrive:
 *
 *   options   read in row order and cut at 12 MB. A site whose early rows were
 *             a few large plugin caches that slipped the denylist lost its
 *             `theme_mods_*`, `sidebars_widgets` and Elementor settings — the
 *             options that make the site LOOK like itself — while keeping a
 *             contact form's log, and said only "some settings were left".
 *   plugins   downloaded in the order `get_plugins()` lists them, which is
 *             alphabetical. Elementor Pro and a header/footer builder are the
 *             largest downloads on a typical site and sort late; when the
 *             budget ran out, it was always them, and without them every
 *             header, footer and theme-builder template renders as nothing.
 *   requests  one attempt, then give up and hope a re-run picks it up.
 *
 * The decisions are here, pure, so they can be tested without a network or a
 * database; the callers (Options, TransferApi, Media) do the I/O.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

defined('ABSPATH') || exit;

class Triage {

    /* ---------------------------------------------------------------- options */

    /** Settings without which the site does not look or route like itself. */
    const CRITICAL_OPTIONS = [
        'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts',
        'permalink_structure', 'category_base', 'tag_base', 'sidebars_widgets',
        'nav_menu_locations', 'site_icon', 'sticky_posts', 'wp_page_for_privacy_policy',
        'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'start_of_week',
        'WPLANG', 'posts_per_page', 'default_category', 'elementor_active_kit', 'elementor_pro_theme_builder_conditions',
    ];

    /** Prefixes of whole families that are the site's design. */
    const CRITICAL_PREFIXES = ['theme_mods_', 'widget_', 'elementor_', 'astra-', 'woocommerce_'];

    /** True for an option that must win the byte budget. */
    public static function optionIsCritical(string $name): bool {
        if (in_array($name, self::CRITICAL_OPTIONS, true) || in_array($name, IdRemapper::SITE_OWNED_OPTIONS, true)) {
            return true;
        }
        foreach (self::CRITICAL_PREFIXES as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Which options fit, in the order they should be taken.
     *
     * Critical options first, in the order given; then everything else,
     * SMALLEST first, which carries the most settings per byte — a hundred
     * plugins' configuration beats one plugin's cached report. Whatever does
     * not fit is returned BY NAME so it can be reported by name.
     *
     * @param array<string,int> $sizes option name → serialized bytes, denylist
     *                                  already applied.
     * @return array{keep:array<int,string>, dropped:array<int,string>, bytes:int}
     */
    public static function planOptions(array $sizes, int $maxValueBytes, int $maxTotalBytes): array {
        $critical = [];
        $rest     = [];
        foreach ($sizes as $name => $bytes) {
            $name = (string) $name;
            if (self::optionIsCritical($name)) {
                $critical[$name] = (int) $bytes;
            } else {
                $rest[$name] = (int) $bytes;
            }
        }
        asort($rest, SORT_NUMERIC);

        $keep    = [];
        $dropped = [];
        $total   = 0;
        foreach ([$critical, $rest] as $group) {
            foreach ($group as $name => $bytes) {
                if ($bytes > $maxValueBytes || $total + $bytes > $maxTotalBytes) {
                    $dropped[] = (string) $name;
                    continue;
                }
                $total  += $bytes;
                $keep[]  = (string) $name;
            }
        }

        return ['keep' => $keep, 'dropped' => $dropped, 'bytes' => $total];
    }

    /* ---------------------------------------------------------------- plugins */

    /**
     * How early a plugin should be fetched: 0 first.
     *
     *   0  the page builder itself — every builder page is blank without it.
     *   1  what draws the header and footer or runs the theme builder.
     *   2  builder addons: pages render with gaps without them.
     *   3  everything else.
     */
    public static function pluginRank(string $slug, string $name = ''): int {
        $slug = strtolower($slug);
        $hay  = $slug . ' ' . strtolower($name);

        if (in_array($slug, ['elementor', 'elementor-pro', 'pro-elements', 'beaver-builder-lite-version',
                             'bb-plugin', 'divi-builder', 'oxygen', 'bricks', 'brizy', 'brizy-pro',
                             'js_composer', 'siteorigin-panels', 'fusion-builder', 'fusion-core'], true)) {
            return 0;
        }
        foreach (['header-footer', 'header footer', 'theme-builder', 'theme builder', 'hfe',
                  'astra-addon', 'jet-theme-core', 'bb-theme-builder', 'custom-layouts'] as $needle) {
            if (strpos($hay, $needle) !== false) {
                return 1;
            }
        }
        foreach (['elementor', 'builder', 'blocks', 'kadence', 'generatepress', 'generateblocks', 'spectra'] as $needle) {
            if (strpos($hay, $needle) !== false) {
                return 2;
            }
        }
        return 3;
    }

    /**
     * The catalogue, most important first. Stable within a rank, so the order
     * the source listed them in is kept for everything of equal weight.
     *
     * @param array<int,array> $items
     * @return array<int,array>
     */
    public static function orderPlugins(array $items): array {
        $ranked = [];
        foreach (array_values($items) as $i => $item) {
            $ranked[] = [
                self::pluginRank((string) ($item['slug'] ?? ''), (string) ($item['name'] ?? '')),
                $i,
                $item,
            ];
        }
        usort($ranked, static function (array $a, array $b): int {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });
        return array_map(static function (array $r) { return $r[2]; }, $ranked);
    }

    /**
     * Per-request timeout for one plugin download, grown with its size.
     *
     * A flat two minutes is plenty for a contact-form plugin and not enough for
     * Elementor Pro over an office uplink — which is why the plugins that
     * mattered most were the ones that timed out on attempt one. Ten seconds a
     * megabyte on top of the base, capped so one plugin cannot eat the budget.
     */
    public static function pluginFetchTimeout(int $bytes, int $base = 120, int $cap = 600): int {
        $grown = $base + (int) ceil(max(0, $bytes) / 1048576) * 10;
        return max($base, min($cap, $grown));
    }

    /* --------------------------------------------------------------- retries */

    /**
     * Seconds to wait before each RETRY of a failed request — the length of the
     * list is the number of retries. Short, because the whole run is waiting;
     * growing, because a source that is restarting needs longer than one that
     * dropped a packet.
     *
     * @return array<int,int>
     */
    public static function retryDelays(): array {
        return [2, 5, 15];
    }
}
