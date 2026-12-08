<?php
/**
 * Settings — every one of them, minus the handful that would make this install
 * pretend to be the one it copied.
 *
 * The old transfer carried options matching a single prefix, `elementor_`. That
 * covered the builder's own state and nothing else, which is why a migrated
 * site arrived with the right pages and:
 *
 *   - the destination's site title in the browser tab and every email
 *   - the front page set to "your latest posts" when the source showed a page
 *   - the theme's colours, logo and layout back at their defaults, because
 *     those live in `theme_mods_<theme>`
 *   - no footer widgets, because those are `sidebars_widgets` + `widget_*`
 *   - permalinks in a different shape, so every inbound link 404s
 *   - every other plugin's configuration reset: the contact form's recipient,
 *     the SEO plugin's titles, the cookie banner's text, the shop's currency
 *
 * All of that is options. So the rule inverted here the same way it did for
 * post types: everything crosses unless it is named in Inventory's denylist,
 * which is short and is entirely made of this machine's identity, this
 * machine's credentials and this machine's scratch state.
 *
 * THE IDS ARE THE HARD PART. An option is not just a value — several of them
 * hold a POST id, an ATTACHMENT id or a TERM id, and every one of those is
 * re-keyed by the import. `page_on_front` naming post 12 on the source names an
 * unrelated post here; `nav_menu_locations` naming term 8 puts the wrong menu
 * in the header, or none. Copied literally they are worse than absent, because
 * the site looks configured and points at nothing.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class Options {

    /** A single option larger than this is a cache or a log that slipped the
     *  denylist. Skipped rather than carried: it is not settings. */
    const MAX_VALUE_BYTES = 2097152; // 2 MB

    /** And a ceiling on the lot, so the payload stays a body the backend can
     *  relay rather than something that times out on the way through. */
    const MAX_TOTAL_BYTES = 12582912; // 12 MB

    /** How many dropped option names the payload carries. Enough to act on;
     *  a site dropping thousands has a different problem, and the count says so. */
    const MAX_DROPPED_NAMES = 50;

    /** Options whose value IS a post id (attachments included — they are posts). */
    private static function postIdOptions(): array {
        return [
            'page_on_front',
            'page_for_posts',
            'wp_page_for_privacy_policy',
            'site_icon',
            'elementor_active_kit',
            // The shop's own pages. Unmapped, "Cart" in the header opens a
            // blog post and checkout is whichever page holds that number.
            'woocommerce_shop_page_id',
            'woocommerce_cart_page_id',
            'woocommerce_checkout_page_id',
            'woocommerce_myaccount_page_id',
            'woocommerce_terms_page_id',
        ];
    }

    /** Options holding a LIST of post ids. */
    private static function postIdListOptions(): array {
        return ['sticky_posts'];
    }

    /**
     * Every option that is part of the site, unserialized.
     *
     * WHICH options fit is decided by Triage::planOptions, not by row order.
     * Read in row order and cut at the ceiling, a site whose first rows were
     * a few oversized plugin caches lost its theme mods, its widgets and its
     * Elementor settings — the part that makes it look like itself — and the
     * destination was told only that "some settings" stayed behind. The ones
     * the site's design lives in go first now, and whatever is dropped is
     * sent by name.
     *
     * @return array{values:array<string,mixed>, total:int, truncated:bool, dropped:array<int,string>, dropped_total:int, site_owned:bool}
     */
    public static function export(): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}",
            ARRAY_A
        );

        $raw   = [];
        $sizes = [];
        foreach ((array) $rows as $row) {
            $name = (string) $row['option_name'];
            if (Inventory::optionIsExcluded($name)) {
                continue;
            }
            $raw[$name]   = (string) $row['option_value'];
            $sizes[$name] = strlen($raw[$name]);
        }

        $plan   = Triage::planOptions($sizes, self::MAX_VALUE_BYTES, self::MAX_TOTAL_BYTES);
        $values = [];
        foreach ($plan['keep'] as $name) {
            $values[$name] = maybe_unserialize($raw[$name]);
        }

        return [
            'values'        => $values,
            'total'         => count($values),
            'truncated'     => (bool) $plan['dropped'],
            'dropped'       => array_slice($plan['dropped'], 0, self::MAX_DROPPED_NAMES),
            'dropped_total' => count($plan['dropped']),
            /* This build sends WPOS's site-owned options (see Inventory). The
               destination reads the flag to know that one of them being ABSENT
               means the source has no such setting — rather than that an older
               source left it out, which is what absence meant before. */
            'site_owned'    => true,
        ];
    }

    /**
     * Write the source's settings here, with every id re-pointed.
     *
     * @param array<int,int> $idMap   source post id → local post id
     * @param array<int,int> $termMap source term id → local term id
     * @return int options written.
     */
    public static function import(
        array $payload,
        array $idMap,
        array $termMap,
        string $sourceUrl,
        string $destUrl,
        string $uploadsPath,
        bool $mediaCrossed,
        array &$result
    ): int {
        /* Two shapes, because the payload format changed under a feature that
           ships to sites running the previous plugin. v2 sent a flat map of
           `elementor_*`; v3 sends `values` plus its own accounting. Both are
           read, so a destination on the new build can still receive from a
           source on the old one — which is the ordinary direction of a
           migration, since the source is the site being left behind. */
        $options = $payload['options']['values'] ?? ($payload['options'] ?? null);
        if (!is_array($options) || !$options) {
            return 0;
        }

        $postIdOptions     = self::postIdOptions();
        $postIdListOptions = self::postIdListOptions();
        $written           = 0;

        foreach ($options as $name => $value) {
            $name = (string) $name;

            /* Re-checked on the way IN as well as on the way out. The payload is
               whatever the source sent, and a source running an older build — or
               a modified one — is not a reason to write its licence keys, its
               cron state or somebody else's site url into this install. */
            if (Inventory::optionIsExcluded($name)) {
                continue;
            }

            if (in_array($name, IdRemapper::SITE_OWNED_OPTIONS, true)) {
                /* WPOS's own header/footer, CPT templates and preview page.
                   Post ids inside; a value whose one page did not cross comes
                   back null and is removed rather than written. */
                $value = IdRemapper::siteOwnedOption($name, $value, $idMap);
                if ($value === null) {
                    delete_option($name);
                    continue;
                }
            } elseif ($name === 'elementor_pro_theme_builder_conditions') {
                /* Keyed BY template id. Copied as-is it names templates that
                   do not exist here and the header, footer and single
                   templates stop applying. Elementor Pro regenerates this from
                   each template's `_elementor_conditions` at the end of the
                   run where it can (see TransferApi::rebuildSite); this is the
                   answer for when it cannot. */
                $value = is_array($value) ? IdRemapper::elementorConditions($value, $idMap, $termMap) : $value;
            } elseif (strpos($name, 'widget_') === 0) {
                // A menu widget names a TERM, an image widget an attachment.
                $value = IdRemapper::widgetOption($name, $value, $idMap, $termMap);
                $value = Rewrite::urls($value, $sourceUrl, $destUrl, $uploadsPath, $mediaCrossed);
            } elseif (in_array($name, $postIdOptions, true)) {
                $sourceId = (int) $value;
                if (!$sourceId) {
                    continue;
                }
                if (!isset($idMap[$sourceId])) {
                    /* The post it names did not come across. Writing the source's
                       id anyway points this setting at whatever local post holds
                       that number, which renders worse than the setting being
                       absent — a front page that is somebody's draft, or an
                       Elementor kit that is not a kit. */
                    continue;
                }
                $value = $idMap[$sourceId];
            } elseif (in_array($name, $postIdListOptions, true)) {
                $mapped = [];
                foreach ((array) $value as $sourceId) {
                    if (isset($idMap[(int) $sourceId])) {
                        $mapped[] = (int) $idMap[(int) $sourceId];
                    }
                }
                $value = $mapped;
            } elseif (strpos($name, 'theme_mods_') === 0) {
                $value = self::remapThemeMods((array) $value, $idMap, $termMap);
                $value = Rewrite::urls($value, $sourceUrl, $destUrl, $uploadsPath, $mediaCrossed);
            } else {
                $value = Rewrite::urls($value, $sourceUrl, $destUrl, $uploadsPath, $mediaCrossed);
            }

            /* A listener that throws after the write (Elementor's kit sync of
               blogname / blogdescription when no user is acting) must not stop
               the rest of the import: the value is saved, so it counts. */
            $write = \WPOS\Core\OptionWrite::update($name, $value);
            if ($write['error'] !== null) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a failed listener during an import is an operational event the site owner needs in the server log.
                error_log(sprintf('[wpos] transfer: option %s %s; a listener failed: %s', $name, $write['saved'] ? 'saved' : 'not saved', $write['error']));
            }
            if ($write['saved']) {
                $written++;
            }
        }

        /* The source's ABSENCE of a site-owned setting is authoritative too,
           once the source is a build that sends them at all. Otherwise a
           destination that had a header of its own keeps a `header_page_id`
           naming whichever arriving post now holds that number — and renders
           an arbitrary page as the site's header. */
        if (!empty($payload['options']['site_owned'])) {
            foreach (IdRemapper::SITE_OWNED_OPTIONS as $owned) {
                if (!array_key_exists($owned, $options) && !Inventory::optionIsExcluded($owned)) {
                    delete_option($owned);
                }
            }
        }

        if (!empty($payload['options']['truncated'])) {
            $dropped = array_map('strval', (array) ($payload['options']['dropped'] ?? []));
            $count   = max(count($dropped), (int) ($payload['options']['dropped_total'] ?? 0));
            if ($dropped) {
                /* By name, because "some settings" gives nobody anything to
                   check. The names are option keys, which is also what a
                   developer searches for. */
                $shown = array_slice($dropped, 0, 10);
                $result['errors'][] = sprintf(
                    /* translators: 1: number of settings, 2: their names. */
                    __('%1$d of the source’s settings did not fit in the transfer and were left behind: %2$s. They are still on the old site.', 'ai-agent-for-wpos'),
                    $count,
                    implode(', ', $shown) . ($count > count($shown) ? sprintf(' (+%d)', $count - count($shown)) : '')
                );
            } else {
                $result['errors'][] = __('Some of the source’s settings were too large to carry and were left behind. Anything missing is in that plugin’s own settings screen.', 'ai-agent-for-wpos');
            }
            $result['incomplete'][] = [
                'what'    => 'options',
                'missing' => $count,
                'names'   => $dropped,
            ];
        }

        return $written;
    }

    /**
     * Re-point the ids inside a theme's mods.
     *
     * `theme_mods_<stylesheet>` is where a theme keeps everything the customiser
     * sets: the logo (an attachment id), the header image (an attachment id
     * inside an object), custom CSS (a post id) and — the one that breaks
     * visibly — `nav_menu_locations`, a map of the theme's menu slots to TERM
     * ids. Left unmapped, the header of a migrated site shows the destination's
     * old menu, or nothing at all, while the imported menu sits in the admin
     * looking perfectly correct and assigned to nowhere.
     */
    private static function remapThemeMods(array $mods, array $idMap, array $termMap): array {
        foreach (['custom_logo', 'custom_css_post_id', 'site_logo'] as $key) {
            if (!empty($mods[$key]) && isset($idMap[(int) $mods[$key]])) {
                $mods[$key] = (int) $idMap[(int) $mods[$key]];
            } elseif (isset($mods[$key])) {
                // Named something that did not cross. Dropped rather than left
                // pointing at a local post that happens to hold that number.
                unset($mods[$key]);
            }
        }

        if (isset($mods['nav_menu_locations']) && is_array($mods['nav_menu_locations'])) {
            $locations = [];
            foreach ($mods['nav_menu_locations'] as $slot => $termId) {
                if (isset($termMap[(int) $termId])) {
                    $locations[$slot] = (int) $termMap[(int) $termId];
                }
            }
            $mods['nav_menu_locations'] = $locations;
        }

        if (isset($mods['header_image_data']) && is_object($mods['header_image_data'])
            && !empty($mods['header_image_data']->attachment_id)) {
            $attachment = (int) $mods['header_image_data']->attachment_id;
            if (isset($idMap[$attachment])) {
                $mods['header_image_data']->attachment_id = (int) $idMap[$attachment];
            }
        }

        return $mods;
    }
}
