<?php
/**
 * Every id a site stores somewhere other than a column named for it.
 *
 * The import re-keys every post, term and attachment on arrival, and keeps a
 * map of old id → new id for each. Re-pointing a column through that map is
 * easy and was already done. The ids that broke migrated sites are the ones
 * buried INSIDE values:
 *
 *   _elementor_data            a whole page as JSON: the Template widget's
 *                              `template_id`, a Global widget's `templateID`,
 *                              every image control's `{id, url}`, the gallery
 *                              lists, the Nav Menu widget's `menu`.
 *   theme builder conditions   `elementor_pro_theme_builder_conditions` is keyed
 *                              BY template id, and its condition strings end in
 *                              ids — `include/singular/page/123`.
 *   block markup               `<!-- wp:navigation {"ref":88} /-->`, a synced
 *                              pattern's `wp:block {"ref":N}`, an image block's
 *                              `"id"` and its `wp-image-N` class.
 *   widget options             `widget_nav_menu` names a menu TERM,
 *                              `widget_media_image` an attachment.
 *   target rules               Elementor Header & Footer Builder and Astra's
 *                              custom layouts store where they appear as
 *                              `post-123` / `tax-5-single-category`.
 *   WPOS's own settings        which page is the site's header and footer.
 *
 * Copied literally every one of those still points at the source's number —
 * which on the destination is nothing, or somebody else's page. The site then
 * arrives complete and renders wrong: no header, a template that shows
 * everywhere or nowhere, a menu widget listing the wrong menu, broken images.
 *
 * Pure on purpose: arrays and strings in, arrays and strings out, no database.
 * The import reads a value, passes it through here, and writes it back — so
 * everything that decides WHAT an id becomes is testable without WordPress.
 *
 * ONE RULE runs through all of it: an id with no entry in the map is not
 * guessed at. Where dropping it is safe (a list of images, a target page) it
 * is dropped; where dropping it would widen what something applies to (a
 * theme-builder condition losing its id reads as "every page") the whole
 * entry goes instead. Left as it was, it would point at whatever local row
 * happens to hold that number.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

defined('ABSPATH') || exit;

class IdRemapper {

    /**
     * WPOS's own options that describe the SITE rather than this install.
     *
     * Mirrors Migration\Finalise::SITE_OWNED_OPTIONS — the clone carries the
     * same ones for the same reason. Everything else under `wpos_` is a
     * licence, a key or a site id, and stays excluded (see Inventory).
     */
    const SITE_OWNED_OPTIONS = [
        'wpos_site_header_footer',
        'wpos_cpt_templates',
        'wpos_preview_page_id',
        'wpos_seo_settings',
        'wpos_preferred_editor',
        'wpos_404_page',
    ];

    /** Post meta holding where a header/footer/hook layout applies, in the
     *  `{rule: [...], specific: ['post-12', 'tax-5']}` shape both plugins share. */
    const TARGET_RULE_META = [
        'ehf_target_include_locations',
        'ehf_target_exclude_locations',
        'ast-advanced-hook-location',
        'ast-advanced-hook-exclusion',
    ];

    /* ------------------------------------------------------------ elementor */

    /**
     * `_elementor_data`, as stored: a JSON string. Returned unchanged (byte for
     * byte) when nothing in it needed re-pointing, so a page with no ids is
     * never re-encoded into a subtly different string.
     */
    public static function elementorJson(string $json, array $postMap, array $termMap): string {
        if ($json === '' || ($json[0] !== '[' && $json[0] !== '{')) {
            return $json;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $mapped = self::elementorElements($data, $postMap, $termMap);
        if ($mapped === $data) {
            return $json;
        }
        $encoded = json_encode($mapped);
        return is_string($encoded) ? $encoded : $json;
    }

    /**
     * A tree of Elementor elements — sections, columns, containers, widgets.
     *
     * @param array<int|string,mixed> $elements
     */
    public static function elementorElements(array $elements, array $postMap, array $termMap): array {
        foreach ($elements as $i => $element) {
            if (!is_array($element)) {
                continue;
            }

            /* A Global widget is an element whose content lives in another
               post: `{"widgetType":"global","templateID":123}`. */
            if (isset($element['templateID']) && is_numeric($element['templateID'])) {
                $mapped = self::mapId((int) $element['templateID'], $postMap);
                if ($mapped) {
                    $element['templateID'] = $mapped;
                }
            }

            if (isset($element['settings']) && is_array($element['settings'])) {
                $element['settings'] = self::elementorSettings(
                    $element['settings'],
                    $postMap,
                    $termMap,
                    (string) ($element['widgetType'] ?? '')
                );
            }

            if (isset($element['elements']) && is_array($element['elements'])) {
                $element['elements'] = self::elementorElements($element['elements'], $postMap, $termMap);
            }

            $elements[$i] = $element;
        }
        return $elements;
    }

    /**
     * One element's settings — or a document's (`_elementor_page_settings`,
     * which on the kit holds the site logo and favicon as image controls).
     *
     * @param string $widgetType the element's widget, where it decides what a
     *                           bare number means (`menu` on the nav menu).
     */
    public static function elementorSettings(array $settings, array $postMap, array $termMap, string $widgetType = ''): array {
        foreach ($settings as $key => $value) {
            /* The Template widget, and the popup / off-canvas pickers that
               share its control name. A number naming an elementor_library
               post. */
            if (($key === 'template_id' || $key === 'saved_template') && is_numeric($value) && (int) $value > 0) {
                $mapped = self::mapId((int) $value, $postMap);
                if ($mapped) {
                    $settings[$key] = is_string($value) ? (string) $mapped : $mapped;
                }
                continue;
            }

            /* The Nav Menu widget's menu. A SLUG on current Elementor Pro —
               slugs cross unchanged, so left alone — and a TERM id on older
               builds and on WordPress's own menu widget wrapped by Elementor. */
            if ($key === 'menu' && is_numeric($value) && (int) $value > 0
                && ($widgetType === '' || strpos($widgetType, 'menu') !== false)) {
                $mapped = self::mapId((int) $value, $termMap);
                if ($mapped) {
                    $settings[$key] = is_string($value) ? (string) $mapped : $mapped;
                }
                continue;
            }

            /* WordPress widgets wrapped by Elementor (`wp-widget-nav_menu`,
               `wp-widget-media_image`) keep the widget's own instance under
               `wp`, in exactly the shape of the widget option. */
            if ($key === 'wp' && is_array($value)) {
                $settings[$key] = self::widgetInstance(self::wpWidgetBase($widgetType), $value, $postMap, $termMap);
                continue;
            }

            if (is_array($value)) {
                $settings[$key] = self::mediaControls($value, $postMap);
            }
        }
        return $settings;
    }

    /**
     * Every `{id, url}` pair at any depth — an image, a background, an SVG
     * icon (`{value: {id, url}, library: 'svg'}`), each entry of a gallery or a
     * carousel, each slide of a repeater.
     *
     * Recognised by shape rather than by control name, because the names are
     * whatever each addon's author chose — `image`, `background_image`,
     * `bg_image_mobile`, `eael_team_member_image` — and a list of them would be
     * out of date before it shipped. `id` + `url` side by side is a media
     * control in every one of them. Repeater rows carry `_id`, a string, and
     * are not touched.
     */
    public static function mediaControls(array $value, array $postMap): array {
        if (array_key_exists('url', $value) && array_key_exists('id', $value)
            && is_numeric($value['id']) && (int) $value['id'] > 0) {
            $mapped = self::mapId((int) $value['id'], $postMap);
            /* An image whose attachment did not cross keeps its url (which the
               URL rewrite has already pointed here, or which still resolves on
               the source) and loses its id: Elementor renders from the url, and
               an id naming an unrelated local attachment is what swaps a hero
               image for somebody's invoice PDF on the first re-save. */
            $value['id'] = $mapped ?: '';
        }
        foreach ($value as $k => $child) {
            if (is_array($child)) {
                $value[$k] = self::mediaControls($child, $postMap);
            }
        }
        return $value;
    }

    /* ---------------------------------------------------- theme builder */

    /**
     * `elementor_pro_theme_builder_conditions`:
     * `{location: {templateId: ['include/general', 'include/singular/page/12']}}`.
     *
     * The KEYS are template post ids and all of them change on import, so the
     * option copied as-is names templates that do not exist here — and the
     * header, footer and single templates quietly stop applying. A template
     * that did not cross is dropped from its location rather than left naming
     * a local post that happens to share its number.
     */
    public static function elementorConditions(array $conditions, array $postMap, array $termMap): array {
        $out = [];
        foreach ($conditions as $location => $templates) {
            if (!is_array($templates)) {
                $out[$location] = $templates;
                continue;
            }
            $mappedTemplates = [];
            foreach ($templates as $templateId => $list) {
                $local = self::mapId((int) $templateId, $postMap);
                if (!$local) {
                    continue;
                }
                $mappedTemplates[$local] = is_array($list)
                    ? self::conditionStrings($list, $postMap, $termMap)
                    : $list;
            }
            $out[$location] = $mappedTemplates;
        }
        return $out;
    }

    /**
     * A template's own list — `_elementor_conditions` meta, and each value of
     * the option above. `include/singular/page/12`, `exclude/archive/category/5`.
     *
     * @param array<int,string> $conditions
     * @return array<int,string>
     */
    public static function conditionStrings(array $conditions, array $postMap, array $termMap): array {
        $out = [];
        foreach ($conditions as $condition) {
            $mapped = self::conditionString((string) $condition, $postMap, $termMap);
            if ($mapped !== null) {
                $out[] = $mapped;
            }
        }
        return $out;
    }

    /**
     * One condition, re-pointed — or null when it names something that did
     * not cross.
     *
     * Null rather than the condition with its id cut off, because the id is
     * what NARROWS it: `include/singular/page/12` without the 12 is "every
     * page", and a header meant for one landing page would take over the site.
     *
     * Which map the trailing number belongs to is decided by the sub-name,
     * the way Elementor Pro's own condition classes decide it:
     *
     *   singular/<type>/N              a post
     *   singular/child_of/N, any_child_of/N   a post (the parent)
     *   singular/in_<tax>/N, in_<tax>_children/N   a term
     *   archive/<taxonomy>/N           a term
     *   …/by_author/N, archive/author/N   a USER — users do not cross, and
     *                                  are matched by nothing; left as is.
     */
    public static function conditionString(string $condition, array $postMap, array $termMap): ?string {
        $parts = explode('/', $condition);
        if (count($parts) < 4) {
            return $condition;
        }
        $id = end($parts);
        if (!ctype_digit($id) || (int) $id === 0) {
            return $condition;
        }

        $name = (string) ($parts[1] ?? '');
        /* The segment right before the id — `in_category` in both
           `include/singular/in_category/5` and the longer shapes some addons
           save. */
        $sub  = (string) ($parts[count($parts) - 2] ?? '');

        if ($sub === 'author' || $sub === 'by_author' || substr($sub, -10) === '_by_author') {
            return $condition;
        }

        $isTerm = $name === 'archive' || strpos($sub, 'in_') === 0;
        $mapped = self::mapId((int) $id, $isTerm ? $termMap : $postMap);
        if (!$mapped) {
            return null;
        }

        $parts[count($parts) - 1] = (string) $mapped;
        return implode('/', $parts);
    }

    /* ---------------------------------------------------------------- blocks */

    /**
     * The ids inside block markup — post_content of a page, a template, a
     * template part, a synced pattern, a navigation menu.
     *
     * Edited IN PLACE inside each block comment's attribute JSON, never
     * decoded and re-encoded: WordPress serialises block attributes with its
     * own escaping (`--`, `<`), and a round trip through
     * json_encode would rewrite every block on the page into a string the
     * editor then flags as modified. Only the digits change.
     */
    public static function blockContent(string $content, array $postMap, array $termMap): string {
        if ($content === '' || (strpos($content, '<!-- wp:') === false && strpos($content, 'wp-image-') === false)) {
            return $content;
        }

        $content = (string) preg_replace_callback(
            '/<!--\s+wp:([a-z0-9_\/-]+)\s+(\{.*?\})\s+(\/?)-->/s',
            static function (array $m) use ($postMap, $termMap): string {
                $attrs = self::blockAttributes($m[1], $m[2], $postMap, $termMap);
                return $attrs === $m[2] ? $m[0] : str_replace($m[2], $attrs, $m[0]);
            },
            $content
        );

        /* The class WordPress puts on every inserted image, which is how it
           finds the attachment to build srcset from. Only when that attachment
           crossed — an unmapped one keeps its class, which merely costs the
           srcset. */
        return (string) preg_replace_callback(
            '/\bwp-image-(\d+)\b/',
            static function (array $m) use ($postMap): string {
                $mapped = self::mapId((int) $m[1], $postMap);
                return $mapped ? 'wp-image-' . $mapped : $m[0];
            },
            $content
        );
    }

    /** One block's attribute JSON, with the ids that block type holds re-pointed. */
    private static function blockAttributes(string $block, string $json, array $postMap, array $termMap): string {
        /* A reference to another post: the navigation menu (wp_navigation), a
           synced pattern (wp_block), a template part stored by id. */
        if (in_array($block, ['navigation', 'block', 'template-part', 'pattern'], true)) {
            $json = self::replaceIntAttr($json, 'ref', $postMap);
        }

        /* Media blocks name their attachment. */
        if (in_array($block, ['image', 'cover', 'video', 'audio', 'file'], true)) {
            $json = self::replaceIntAttr($json, 'id', $postMap);
        }
        if ($block === 'media-text') {
            $json = self::replaceIntAttr($json, 'mediaId', $postMap);
        }
        if ($block === 'gallery') {
            $json = self::replaceIntListAttr($json, 'ids', $postMap);
        }

        /* A link in a navigation block names a post, or a term when its kind
           says so. */
        if ($block === 'navigation-link' || $block === 'navigation-submenu') {
            $isTerm = (bool) preg_match('/"kind"\s*:\s*"taxonomy"/', $json);
            $json   = self::replaceIntAttr($json, 'id', $isTerm ? $termMap : $postMap);
        }

        return $json;
    }

    private static function replaceIntAttr(string $json, string $attr, array $map): string {
        return (string) preg_replace_callback(
            '/("' . preg_quote($attr, '/') . '"\s*:\s*)(\d+)/',
            static function (array $m) use ($map): string {
                $mapped = self::mapId((int) $m[2], $map);
                return $mapped ? $m[1] . $mapped : $m[0];
            },
            $json
        );
    }

    private static function replaceIntListAttr(string $json, string $attr, array $map): string {
        return (string) preg_replace_callback(
            '/("' . preg_quote($attr, '/') . '"\s*:\s*\[)([\d,\s]*)(\])/',
            static function (array $m) use ($map): string {
                $ids = array_filter(array_map('trim', explode(',', $m[2])), 'strlen');
                $out = [];
                foreach ($ids as $id) {
                    $mapped = self::mapId((int) $id, $map);
                    if ($mapped) {
                        $out[] = $mapped;
                    }
                }
                return $m[1] . implode(',', $out) . $m[3];
            },
            $json
        );
    }

    /* --------------------------------------------------------------- widgets */

    /**
     * One `widget_<base>` option: `{2: {instance}, 3: {instance}, _multiwidget: 1}`.
     *
     * The instance KEYS are widget numbers, not post ids, and they cross as
     * they are — `sidebars_widgets` names widgets as `nav_menu-2`, and both
     * options arrive together unchanged, so the pairing survives without any
     * re-keying. What changes is what each instance POINTS AT.
     */
    public static function widgetOption(string $optionName, $value, array $postMap, array $termMap) {
        if (!is_array($value) || strpos($optionName, 'widget_') !== 0) {
            return $value;
        }
        $base = substr($optionName, 7);
        foreach ($value as $number => $instance) {
            if (is_array($instance)) {
                $value[$number] = self::widgetInstance($base, $instance, $postMap, $termMap);
            }
        }
        return $value;
    }

    /** One instance of a WordPress widget. */
    public static function widgetInstance(string $base, array $instance, array $postMap, array $termMap): array {
        switch ($base) {
            case 'nav_menu':
                if (!empty($instance['nav_menu'])) {
                    $mapped = self::mapId((int) $instance['nav_menu'], $termMap);
                    /* A menu that did not cross leaves the widget empty rather
                       than showing whichever local menu holds that number. */
                    $instance['nav_menu'] = $mapped ?: 0;
                }
                break;
            case 'media_image':
            case 'media_video':
            case 'media_audio':
                if (!empty($instance['attachment_id'])) {
                    $mapped = self::mapId((int) $instance['attachment_id'], $postMap);
                    $instance['attachment_id'] = $mapped ?: 0;
                }
                break;
            case 'media_gallery':
                if (isset($instance['ids']) && is_array($instance['ids'])) {
                    $instance['ids'] = self::mapIdList($instance['ids'], $postMap);
                }
                break;
            case 'block':
                if (isset($instance['content']) && is_string($instance['content'])) {
                    $instance['content'] = self::blockContent($instance['content'], $postMap, $termMap);
                }
                break;
        }
        return $instance;
    }

    /** `wp-widget-nav_menu` → `nav_menu`. */
    private static function wpWidgetBase(string $widgetType): string {
        return strpos($widgetType, 'wp-widget-') === 0 ? substr($widgetType, 10) : $widgetType;
    }

    /* ---------------------------------------------------------- target rules */

    /**
     * Elementor Header & Footer Builder's and Astra's display rules:
     * `{rule: ['basic-global', 'specifics'], specific: ['post-12', 'tax-5', 'tax-5-single-category']}`.
     *
     * `rule` entries are names and cross unchanged. Each `specific` entry that
     * names something that did not cross is dropped — the layout then applies
     * to fewer places, never to an unrelated page.
     */
    public static function targetRules($value, array $postMap, array $termMap) {
        if (!is_array($value) || !isset($value['specific']) || !is_array($value['specific'])) {
            return $value;
        }
        $out = [];
        foreach ($value['specific'] as $entry) {
            $entry = (string) $entry;
            if (preg_match('/^post-(\d+)$/', $entry, $m)) {
                $mapped = self::mapId((int) $m[1], $postMap);
                if ($mapped) {
                    $out[] = 'post-' . $mapped;
                }
            } elseif (preg_match('/^tax-(\d+)(.*)$/', $entry, $m)) {
                $mapped = self::mapId((int) $m[1], $termMap);
                if ($mapped) {
                    $out[] = 'tax-' . $mapped . $m[2];
                }
            } else {
                $out[] = $entry;
            }
        }
        $value['specific'] = $out;
        return $value;
    }

    /* ------------------------------------------------------- WPOS's own */

    /**
     * One of WPOS's site-owned options, re-pointed. Null means "do not write
     * it": the one page it named did not cross.
     */
    public static function siteOwnedOption(string $name, $value, array $postMap) {
        switch ($name) {
            case 'wpos_site_header_footer':
                return is_array($value) ? self::headerFooter($value, $postMap) : $value;

            case 'wpos_cpt_templates':
                if (!is_array($value)) {
                    return $value;
                }
                foreach ($value as $postType => $slots) {
                    if (!is_array($slots)) {
                        continue;
                    }
                    foreach ($slots as $slot => $pageId) {
                        if (!is_numeric($pageId)) {
                            continue;
                        }
                        $mapped = self::mapId((int) $pageId, $postMap);
                        if ($mapped) {
                            $value[$postType][$slot] = $mapped;
                        } else {
                            unset($value[$postType][$slot]);
                        }
                    }
                    if (!$value[$postType]) {
                        unset($value[$postType]);
                    }
                }
                return $value;

            case 'wpos_preview_page_id':
                $mapped = self::mapId((int) $value, $postMap);
                return $mapped ?: null;

            case 'wpos_404_page':
                // PG-036: {page_id, cache_max_age}. A page that did not cross is no 404 page.
                if (!is_array($value) || empty($value['page_id'])) {
                    return $value;
                }
                $mapped = self::mapId((int) $value['page_id'], $postMap);
                if (!$mapped) {
                    return null;
                }
                $value['page_id'] = $mapped;
                return $value;
        }
        // seo_settings, preferred_editor: no ids in them.
        return $value;
    }

    /**
     * `wpos_site_header_footer` — see WpMcp\SiteHeaderFooter for the shape.
     *
     * A header page that did not cross is switched OFF as well as cleared:
     * `header_enabled` with no page is a setting the renderer skips, but the
     * settings screen shows it as on and pointing at nothing.
     */
    private static function headerFooter(array $settings, array $postMap): array {
        foreach (['header', 'footer'] as $part) {
            $key = $part . '_page_id';
            if (!empty($settings[$key])) {
                $mapped = self::mapId((int) $settings[$key], $postMap);
                if ($mapped) {
                    $settings[$key] = $mapped;
                } else {
                    $settings[$key] = null;
                    $settings[$part . '_enabled'] = false;
                }
            }
            foreach (['_include_pages', '_exclude_pages'] as $suffix) {
                $listKey = $part . $suffix;
                if (isset($settings[$listKey]) && is_array($settings[$listKey])) {
                    $settings[$listKey] = self::mapIdList($settings[$listKey], $postMap);
                }
            }
        }
        return $settings;
    }

    /* ---------------------------------------------------------- WPOS widgets */

    /**
     * Re-point the widget ids written into block comments and builder meta.
     *
     * `<!-- wp:wpos/name {"_ewbWidgetId":2476} -->` (or its pre-rename block name) names a row in this
     * plugin's widgets table. Every one of those rows was re-keyed on insert, so
     * the number in the content belongs to the site the content came from.
     *
     * ONE PASS, every id looked up once. This used to replace pair by pair,
     * so a new id that happened to equal a later OLD id was rewritten again:
     * source widgets 1..13 landing as 5..17 walked 1 → 5 → 9 → 13 → 17, and
     * most blocks on the page ended at the same few rows. It hit a FRESH
     * destination (few prior rows, so the new ids overlap the old ones) and
     * never a second run (the counter has moved past them) — which is why a
     * page arrived as one widget repeated the first time and perfect the next.
     *
     * An id with no entry is left as it is, as before.
     *
     * @param array<int,int> $widgetMap source widget id → local widget id
     */
    public static function widgetIds(string $content, array $widgetMap): string {
        if (!$widgetMap || strpos($content, '_ewbWidgetId') === false) {
            return $content;
        }
        $replaced = preg_replace_callback(
            '/("_ewbWidgetId"\s*:\s*)(\d+)\b/',
            static function (array $m) use ($widgetMap): string {
                $mapped = self::mapId((int) $m[2], $widgetMap);
                return $mapped ? $m[1] . $mapped : $m[0];
            },
            $content
        );
        return $replaced === null ? $content : $replaced;
    }

    /* --------------------------------------------------------------- helpers */

    /** The local id for a source id, or 0. */
    public static function mapId(int $id, array $map): int {
        return ($id > 0 && isset($map[$id])) ? (int) $map[$id] : 0;
    }

    /**
     * A list of ids with each re-pointed and the unmapped ones dropped.
     *
     * @param array<int,mixed> $ids
     * @return array<int,int>
     */
    public static function mapIdList(array $ids, array $map): array {
        $out = [];
        foreach ($ids as $id) {
            $mapped = self::mapId((int) $id, $map);
            if ($mapped) {
                $out[] = $mapped;
            }
        }
        return $out;
    }
}
