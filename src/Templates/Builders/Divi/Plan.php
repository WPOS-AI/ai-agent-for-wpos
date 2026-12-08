<?php
/**
 * What a Divi template snapshot (manifest format 2, builder "divi") may contain and how a restore reads it: pure functions (no
 * WordPress, no database, no files). The counterpart of Gutenberg\Plan.
 *
 * A snapshot holds:
 *   manifest.json           what it is (ManifestValidator)
 *   content/pages.json      the pages: the Divi layout in `content` (shortcodes or blocks), only allowlisted Divi meta
 *   content/layouts.json    the Divi Library items (global modules) the pages point at
 *   content/global.json     the design: global colours and a short allowlist of theme options
 *   media/index.json, media/N-name   the images, video and fonts the layouts use
 * Nothing else: no user, no option beyond the design allowlist, no comment, no order.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Templates\ApplyPlan;
use WPOS\Templates\SnapshotPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Plan {

    const FORMAT  = 2;
    const BUILDER = 'divi';

    const MAX_ARCHIVE     = 32 * 1024 * 1024;
    const MAX_UNPACKED    = 300 * 1024 * 1024;
    const MAX_TEXT_ENTRY  = 40 * 1024 * 1024;
    const MAX_MEDIA_ENTRY = 10 * 1024 * 1024;
    const MAX_ENTRIES     = 1000;
    const MAX_RATIO       = 200;
    const MAX_POST_BYTES  = 2 * 1024 * 1024;
    const MAX_LAYOUTS     = 100;
    const MAX_CSS_BYTES   = 100 * 1024;
    const MAX_COLORS      = 100;

    const TEXT_FILES = ['manifest.json', 'content/pages.json', 'content/layouts.json', 'content/global.json', 'media/index.json'];

    /** The page meta that may travel, and what each may hold. */
    const FLAGS      = ['_et_pb_use_builder', '_et_pb_side_nav', '_et_pb_post_hide_nav', '_et_pb_show_page_creation', '_et_pb_enable_shortcode_tracking'];
    const LAYOUT_OPT = ['et_right_sidebar', 'et_left_sidebar', 'et_no_sidebar', 'et_full_width_page'];

    /** The theme options (the `et_divi` option) that carry the design, and nothing else: no integration code, no API key. */
    const THEME_OPTIONS = [
        'accent_color', 'secondary_accent_color', 'header_color', 'font_color', 'link_color', 'body_font_size', 'body_font_height',
        'body_header_size', 'body_header_spacing', 'body_header_style', 'heading_font', 'body_font', 'boxed_layout', 'content_width',
        'gutter_width', 'use_sidebar_width', 'sidebar_width', 'section_padding', 'phone_section_height', 'tablet_section_height',
    ];

    /** Library taxonomies a layout may be filed under. */
    const TAXONOMIES = ['layout_type', 'scope', 'layout_category', 'layout_tag'];

    /** The choices a user makes, with their safe defaults: nothing that changes the live site is on by default. */
    const DEFAULT_OPTIONS = [
        'importPages'   => true,
        'importMedia'   => true,
        'importLayouts' => true,
        'applyStyles'   => false,
    ];

    /** @param mixed $raw @return array<string,bool> */
    public static function options($raw): array {
        $out = self::DEFAULT_OPTIONS;
        if (is_array($raw)) {
            foreach (self::DEFAULT_OPTIONS as $key => $default) {
                if (array_key_exists($key, $raw) && is_bool($raw[$key])) {
                    $out[$key] = $raw[$key];
                }
            }
        }
        return $out;
    }

    public static function entryAllowed(string $name): bool {
        if (!SnapshotPlan::entryNameSafe($name)) {
            return false;
        }
        if (in_array($name, self::TEXT_FILES, true)) {
            return true;
        }
        return preg_match('#^media/\d{1,12}-[A-Za-z0-9._-]{1,120}$#', $name) === 1;
    }

    /**
     * @param list<array{name:string,size:int,comp:int}> $entries
     * @return string|null why not (a rule name), or null when it is fine
     */
    public static function archiveProblem(array $entries): ?string {
        if (count($entries) > self::MAX_ENTRIES) {
            return 'too_many_entries';
        }
        $total = 0;
        $seen  = [];
        foreach ($entries as $e) {
            $name = (string) $e['name'];
            if (substr($name, -1) === '/') {
                if (!in_array($name, ['content/', 'media/'], true)) {
                    return 'entry_not_allowed';
                }
                continue;
            }
            if (!self::entryAllowed($name)) {
                return 'entry_not_allowed';
            }
            if (isset($seen[$name])) {
                return 'duplicate_entry';
            }
            $seen[$name] = true;
            $size = (int) $e['size'];
            $total += $size;
            $cap = in_array($name, self::TEXT_FILES, true) ? self::MAX_TEXT_ENTRY : self::MAX_MEDIA_ENTRY;
            if ($size > $cap) {
                return 'entry_too_large';
            }
            $comp = (int) $e['comp'];
            if ($size > 1024 * 1024 && $comp > 0 && $size / $comp > self::MAX_RATIO) {
                return 'zip_bomb';
            }
        }
        if ($total > self::MAX_UNPACKED) {
            return 'too_large_unpacked';
        }
        foreach (['manifest.json', 'content/pages.json'] as $required) {
            if (!isset($seen[$required])) {
                return 'missing_' . str_replace(['/', '.'], '_', $required);
            }
        }
        return null;
    }

    private static function text($v, int $max): string {
        return is_string($v) ? mb_substr($v, 0, $max) : '';
    }

    private static function content($v): ?string {
        return is_string($v) && strlen($v) <= self::MAX_POST_BYTES ? $v : null;
    }

    /** The page meta that is allowed, each value checked. @param array<string,mixed> $p @return array<string,string> */
    public static function pageMeta(array $p): array {
        $src = isset($p['meta']) && is_array($p['meta']) ? $p['meta'] : [];
        $out = [];
        foreach (self::FLAGS as $k) {
            if (isset($src[$k]) && in_array($src[$k], ['on', 'off'], true)) {
                $out[$k] = $src[$k];
            }
        }
        if (isset($src['_et_pb_page_layout']) && in_array($src['_et_pb_page_layout'], self::LAYOUT_OPT, true)) {
            $out['_et_pb_page_layout'] = $src['_et_pb_page_layout'];
        }
        if (isset($src['_et_pb_built_for_post_type']) && is_string($src['_et_pb_built_for_post_type']) && preg_match('/^[a-z0-9_-]{1,40}$/', $src['_et_pb_built_for_post_type']) === 1) {
            $out['_et_pb_built_for_post_type'] = $src['_et_pb_built_for_post_type'];
        }
        if (isset($src['_wp_page_template']) && is_string($src['_wp_page_template']) && preg_match('/^[A-Za-z0-9_\/.-]{0,120}$/', $src['_wp_page_template']) === 1) {
            $out['_wp_page_template'] = $src['_wp_page_template'];
        }
        if (isset($src['_et_pb_custom_css']) && is_string($src['_et_pb_custom_css']) && strlen($src['_et_pb_custom_css']) <= self::MAX_CSS_BYTES) {
            $out['_et_pb_custom_css'] = $src['_et_pb_custom_css'];
        }
        return $out;
    }

    /** @param mixed $raw @return list<array<string,mixed>> parents before their children */
    public static function importablePages($raw): array {
        $pages = [];
        foreach (is_array($raw) ? $raw : [] as $p) {
            if (!is_array($p) || !isset($p['id']) || !is_int($p['id']) || ($p['type'] ?? '') !== 'page') {
                continue;
            }
            $content = self::content($p['content'] ?? '');
            if ($content === null) {
                continue;
            }
            $title   = self::text($p['title'] ?? '', 200);
            $pages[] = [
                'id' => $p['id'], 'type' => 'page', 'title' => $title, 'slug' => ApplyPlan::slug(self::text($p['slug'] ?? '', 200), $title),
                'parent' => (int) ($p['parent'] ?? 0), 'menu_order' => (int) ($p['menu_order'] ?? 0), 'excerpt' => self::text($p['excerpt'] ?? '', 5000),
                'content' => $content, 'meta' => self::pageMeta($p),
            ];
            if (count($pages) >= SnapshotPlan::MAX_POSTS) {
                break;
            }
        }
        $ids   = array_column($pages, 'id');
        $order = [];
        $done  = [];
        $queue = $pages;
        $guard = 0;
        while ($queue && $guard++ < 1000) {
            $rest = [];
            foreach ($queue as $p) {
                if ($p['parent'] > 0 && in_array($p['parent'], $ids, true) && !isset($done[$p['parent']]) && $p['parent'] !== $p['id']) {
                    $rest[] = $p;
                    continue;
                }
                $order[]        = $p;
                $done[$p['id']] = true;
            }
            if (count($rest) === count($queue)) {
                foreach ($rest as $p) {
                    $p['parent'] = 0;
                    $order[]     = $p;
                }
                break;
            }
            $queue = $rest;
        }
        return $order;
    }

    /** @param mixed $raw @return list<array<string,mixed>> */
    public static function importableLayouts($raw): array {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $l) {
            if (!is_array($l) || !isset($l['id']) || !is_int($l['id'])) {
                continue;
            }
            $content = self::content($l['content'] ?? '');
            if ($content === null) {
                continue;
            }
            $terms = [];
            foreach (self::TAXONOMIES as $tax) {
                $names = isset($l['terms'][$tax]) && is_array($l['terms'][$tax]) ? $l['terms'][$tax] : [];
                foreach ($names as $n) {
                    if (is_string($n) && preg_match('/^[A-Za-z0-9 _&-]{1,60}$/', $n) === 1 && count($terms[$tax] ?? []) < 10) {
                        $terms[$tax][] = $n;
                    }
                }
            }
            $out[] = ['id' => $l['id'], 'title' => self::text($l['title'] ?? '', 200), 'content' => $content, 'terms' => $terms];
            if (count($out) >= self::MAX_LAYOUTS) {
                break;
            }
        }
        return $out;
    }

    /**
     * The design: global colours (gcid-... => colour entry) and the theme-option allowlist.
     *
     * @param mixed $raw content/global.json decoded
     * @return array{colors:array<string,array<string,string>>,options:array<string,string>}
     */
    public static function importableGlobal($raw): array {
        $none = ['colors' => [], 'options' => []];
        if (!is_array($raw)) {
            return $none;
        }
        $colors = [];
        foreach (isset($raw['colors']) && is_array($raw['colors']) ? $raw['colors'] : [] as $id => $entry) {
            if (!is_string($id) || preg_match('/^gcid-[a-z0-9-]{1,40}$/', $id) !== 1 || !is_array($entry)) {
                continue;
            }
            $clean = [];
            foreach (['color', 'label', 'active'] as $k) {
                if (isset($entry[$k]) && is_string($entry[$k]) && preg_match('/^[A-Za-z0-9 #.,()%_\/-]{0,80}$/', $entry[$k]) === 1) {
                    $clean[$k] = $entry[$k];
                }
            }
            if (isset($clean['color'])) {
                $colors[$id] = $clean;
            }
            if (count($colors) >= self::MAX_COLORS) {
                break;
            }
        }
        $options = [];
        foreach (isset($raw['options']) && is_array($raw['options']) ? $raw['options'] : [] as $k => $v) {
            if (is_string($k) && in_array($k, self::THEME_OPTIONS, true) && (is_string($v) || is_int($v)) && preg_match('/^[A-Za-z0-9 #.,()%_|:-]{0,120}$/', (string) $v) === 1) {
                $options[$k] = (string) $v;
            }
        }
        return ['colors' => $colors, 'options' => $options];
    }
}
