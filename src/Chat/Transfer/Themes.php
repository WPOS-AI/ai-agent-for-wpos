<?php
/**
 * The theme — the thing a visitor actually sees.
 *
 * Until now a transfer carried a site's pages onto a destination running
 * whatever theme happened to be there, usually Twenty Twenty-Something, and
 * reported success. Every page arrived intact and every page looked wrong: a
 * different header, a different footer, different fonts, different colours,
 * different width, no menu in the place the menu goes. The content was 100%
 * correct and the SITE was not recognisable, which is the complaint "it only
 * migrated part of it" describes almost every time.
 *
 * A theme is files plus theme mods. Both cross:
 *
 *   files       the stylesheet directory, and the parent it inherits from when
 *               the active theme is a child. Fetched from the SOURCE's own disk
 *               through the backend relay, exactly like the plugins — not
 *               installed by slug from wordpress.org, which would find neither
 *               a premium theme nor the child theme somebody hand-built for
 *               this one site, and those are most of the themes worth carrying.
 *   theme mods  `theme_mods_<stylesheet>`: the logo, the colours, the header
 *               image, the layout choices, and `nav_menu_locations` — which
 *               menu is in which slot. Carried as an option (see Options), with
 *               its ids re-pointed, because a mod naming term 14 on the source
 *               names an unrelated term here.
 *
 * What does not cross: a premium theme's licence, for the same reason a
 * plugin's does not. The files run; the seat stays where it was bought.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class Themes {

    /** Separate from the plugin budget: a run that spent all its time on
     *  WooCommerce and then skipped the theme would deliver a working shop that
     *  looks like a default install.
     *
     *  Generous, because a transfer now carries EVERY installed theme rather
     *  than the one being rendered, and because nothing is waiting on it any
     *  more — the migration runs in a worker with no browser attached (see
     *  Transfer\Job), so the only thing this ceiling still protects against is
     *  a run that never ends. The ordering below is what makes a budget that
     *  IS reached harmless: the active theme and its parent are installed
     *  first, so the site renders correctly even if the inert extras run out
     *  of clock. */
    const BUDGET_SECONDS = 900;

    /** One theme, unpacked. A theme past this is carrying a video library. */
    const MAX_THEME_BYTES = 209715200; // 200 MB

    /**
     * The themes this site has — all of them.
     *
     * It used to be the active theme and, when it was a child, its parent, on
     * the reasoning that the rest are inert directories the destination will
     * never render. That reasoning was wrong about what a migration is FOR. A
     * site's themes are part of what somebody bought and built: the one they
     * are about to switch to, the one they switched away from last month and
     * want back, the child theme staged for a redesign, the premium theme whose
     * seat cannot be bought twice. Leaving them behind meant "migrate a site"
     * quietly meant "migrate a site minus its wardrobe", and the only way back
     * was to go and re-download every one of them by hand — assuming they still
     * could.
     *
     * ORDER MATTERS, and it is set here rather than left to whatever
     * wp_get_themes returns. The active theme's parent comes first, then the
     * active theme, then everything else with parents ahead of their children.
     * Two reasons: a child theme installed without its parent is a white screen
     * with an admin notice, and if the destination ever does run out of budget
     * it runs out on themes nobody is looking at, never on the one the site
     * renders with.
     */
    public static function export(): array {
        if (!function_exists('wp_get_themes')) {
            require_once ABSPATH . 'wp-includes/theme.php';
        }

        $active     = wp_get_theme();
        $stylesheet = (string) $active->get_stylesheet();
        $template   = (string) $active->get_template();

        /* The rendered theme first, whole — parent before child. */
        $wanted = array_values(array_unique(array_filter([$template, $stylesheet])));

        /* Then the rest of the wardrobe, in the same parent-before-child order
           so nothing lands ahead of what it inherits from. */
        $rest    = [];
        $parents = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $slug = (string) $slug;
            if (in_array($slug, $wanted, true)) {
                continue;
            }
            /* A theme WordPress cannot read is a broken directory, not a theme,
               and zipping it would carry the breakage across as if it were
               deliberate. */
            if (!$theme->exists()) {
                continue;
            }
            $parent = (string) $theme->get_template();
            if ($parent !== '' && $parent !== $slug) {
                $parents[$slug] = $parent;
            }
            $rest[] = $slug;
        }
        usort($rest, static function ($a, $b) use ($parents) {
            return (isset($parents[$a]) ? 1 : 0) <=> (isset($parents[$b]) ? 1 : 0);
        });
        $wanted = array_values(array_unique(array_merge($wanted, $rest)));

        /** Filter which theme directories a site transfer carries. Now a way to
         *  carry FEWER — a site with twenty abandoned themes and a slow link
         *  can trim the list — where it used to be the way to carry more. */
        $wanted = (array) apply_filters('wpos_transfer_theme_slugs', $wanted, $stylesheet, $template);

        $items = [];
        foreach ($wanted as $slug) {
            $slug  = (string) $slug;
            $theme = wp_get_theme($slug);
            if (!$theme->exists()) {
                continue;
            }
            $items[] = [
                'slug'       => $slug,
                'name'       => (string) $theme->get('Name'),
                'version'    => (string) $theme->get('Version'),
                'parent'     => (string) ($theme->parent() ? $theme->get_template() : ''),
                'is_active'  => $slug === $stylesheet,
                'bytes'      => self::directoryBytes($theme->get_stylesheet_directory()),
            ];
        }

        return [
            'stylesheet' => $stylesheet,
            'template'   => $template,
            'name'       => (string) $active->get('Name'),
            'items'      => $items,
        ];
    }

    /** Bytes on disk, so the destination can refuse an oversized theme before
     *  spending four minutes discovering it cannot hold one. */
    private static function directoryBytes(string $path): int {
        if (!is_dir($path)) {
            return 0;
        }
        $bytes = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $bytes += (int) $file->getSize();
                    if ($bytes > self::MAX_THEME_BYTES) {
                        break;
                    }
                }
            }
        } catch (\Exception $e) {
            return 0;
        }
        return $bytes;
    }

    /**
     * Serve one theme directory as a zip. Called on the SOURCE.
     *
     * @return string|\WP_Error absolute path to the archive.
     */
    public static function buildZip(string $slug) {
        $theme = wp_get_theme($slug);
        if (!$theme->exists()) {
            return new \WP_Error(
                'wpos_transfer_theme_missing',
                __('That theme is no longer installed on this site.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }
        return Archive::directory($slug, $theme->get_stylesheet_directory());
    }
}
