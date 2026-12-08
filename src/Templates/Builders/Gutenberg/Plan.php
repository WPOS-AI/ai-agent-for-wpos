<?php
/**
 * What a Gutenberg template snapshot (manifest format 2, builder "gutenberg") may contain and how a restore reads it: the rules, as
 * pure functions (no WordPress, no database, no files). The counterpart of Templates\SnapshotPlan / ApplyPlan, which stay Elementor's.
 *
 * A snapshot holds:
 *   manifest.json                 what it is (ManifestValidator)
 *   content/pages.json            the pages (block markup in `content`), only the page template as meta
 *   content/blocks.json           the reusable blocks (wp_block) the pages and templates use
 *   content/templates.json        a block theme's customised templates and template parts (wp_template, wp_template_part)
 *   content/global-styles.json    the site's Styles customisations (theme.json shaped), and the fonts they name
 *   media/index.json, media/N-name, fonts/N-name   the images, video and fonts the markup and the styles use
 * Nothing else: no user, no option, no comment, no order.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

use WPOS\Templates\SnapshotPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Plan {

    const FORMAT  = 2;
    const BUILDER = 'gutenberg';

    const MAX_ARCHIVE    = 32 * 1024 * 1024;
    const MAX_UNPACKED   = 300 * 1024 * 1024;
    const MAX_TEXT_ENTRY = 40 * 1024 * 1024;
    const MAX_MEDIA_ENTRY = 10 * 1024 * 1024;
    const MAX_ENTRIES    = 1000;
    const MAX_RATIO      = 200;
    const MAX_POST_BYTES = 2 * 1024 * 1024;
    const MAX_BLOCKS     = 100;
    const MAX_TEMPLATES  = 100;
    const MAX_STYLES_BYTES = 262144;
    const MAX_FONTS      = 20;

    const TEXT_FILES = ['manifest.json', 'content/pages.json', 'content/blocks.json', 'content/templates.json', 'content/global-styles.json', 'media/index.json'];

    /** Post meta that may travel, by post type. */
    const META = ['page' => ['_wp_page_template'], 'wp_block' => ['wp_pattern_sync_status']];

    const TEMPLATE_TYPES = ['wp_template', 'wp_template_part'];

    /** The choices a user makes, with their safe defaults: nothing that changes the live site is on by default. */
    const DEFAULT_OPTIONS = [
        'importPages'     => true,
        'importMedia'     => true,
        'importBlocks'    => true,
        'importTemplates' => false,
        'applyStyles'     => false,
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
        return preg_match('#^media/\d{1,12}-[A-Za-z0-9._-]{1,120}$#', $name) === 1
            || preg_match('#^fonts/\d{1,3}-[A-Za-z0-9._-]{1,120}\.(?:ttf|otf|woff2?)$#i', $name) === 1;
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
                if (!in_array($name, ['content/', 'media/', 'fonts/'], true)) {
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

    /** @param array<string,mixed> $p @return array<string,string> */
    private static function meta(string $type, array $p): array {
        $out = [];
        $src = isset($p['meta']) && is_array($p['meta']) ? $p['meta'] : [];
        foreach (self::META[$type] ?? [] as $key) {
            if (isset($src[$key]) && is_string($src[$key]) && preg_match('/^[A-Za-z0-9_\/.-]{0,120}$/', $src[$key]) === 1) {
                $out[$key] = $src[$key];
            }
        }
        return $out;
    }

    /**
     * The pages of pages.json that will be imported, parents before their children.
     *
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    public static function importablePages($raw): array {
        if (!is_array($raw)) {
            return [];
        }
        $pages = [];
        foreach ($raw as $p) {
            if (!is_array($p) || !isset($p['id']) || !is_int($p['id']) || ($p['type'] ?? '') !== 'page') {
                continue;
            }
            $content = self::content($p['content'] ?? '');
            if ($content === null) {
                continue;
            }
            $title = self::text($p['title'] ?? '', 200);
            $pages[] = [
                'id'         => $p['id'],
                'type'       => 'page',
                'title'      => $title,
                'slug'       => \WPOS\Templates\ApplyPlan::slug(self::text($p['slug'] ?? '', 200), $title),
                'parent'     => (int) ($p['parent'] ?? 0),
                'menu_order' => (int) ($p['menu_order'] ?? 0),
                'excerpt'    => self::text($p['excerpt'] ?? '', 5000),
                'content'    => $content,
                'meta'       => self::meta('page', $p),
            ];
            if (count($pages) >= SnapshotPlan::MAX_POSTS) {
                break;
            }
        }
        return self::parentsFirst($pages);
    }

    /** @param list<array<string,mixed>> $pages @return list<array<string,mixed>> */
    private static function parentsFirst(array $pages): array {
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

    /** json_encode that never throws; '' on failure. @param mixed $v */
    private static function encode($v): string {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $s === false ? '' : $s;
    }

    /** @param mixed $raw @return list<array<string,mixed>> */
    public static function importableBlocks($raw): array {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $b) {
            if (!is_array($b) || !isset($b['id']) || !is_int($b['id'])) {
                continue;
            }
            $content = self::content($b['content'] ?? '');
            if ($content === null) {
                continue;
            }
            $title = self::text($b['title'] ?? '', 200);
            $meta  = self::meta('wp_block', $b);
            if (isset($meta['wp_pattern_sync_status']) && $meta['wp_pattern_sync_status'] !== 'unsynced') {
                unset($meta['wp_pattern_sync_status']);
            }
            $out[] = ['id' => $b['id'], 'type' => 'wp_block', 'title' => $title, 'slug' => \WPOS\Templates\ApplyPlan::slug(self::text($b['slug'] ?? '', 200), $title), 'content' => $content, 'meta' => $meta];
            if (count($out) >= self::MAX_BLOCKS) {
                break;
            }
        }
        return $out;
    }

    /** @param mixed $raw @return list<array<string,mixed>> */
    public static function importableTemplates($raw): array {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $t) {
            if (!is_array($t) || !isset($t['id']) || !is_int($t['id']) || !in_array($t['type'] ?? '', self::TEMPLATE_TYPES, true)) {
                continue;
            }
            $slug = is_string($t['slug'] ?? null) ? $t['slug'] : '';
            if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,100}$/', $slug) !== 1) {
                continue;
            }
            $content = self::content($t['content'] ?? '');
            if ($content === null) {
                continue;
            }
            $area = is_string($t['area'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/', $t['area']) === 1 ? $t['area'] : '';
            $out[] = ['id' => $t['id'], 'type' => $t['type'], 'slug' => $slug, 'title' => self::text($t['title'] ?? '', 200), 'content' => $content, 'area' => $area];
            if (count($out) >= self::MAX_TEMPLATES) {
                break;
            }
        }
        return $out;
    }

    /**
     * The site's Styles customisations: only version, settings and styles, within a size, and the fonts they name.
     *
     * @param mixed $raw content/global-styles.json decoded
     * @param array<string,int> $sizes archive entry => bytes
     * @return array{settings:array,styles:array,fonts:list<array<string,mixed>>}
     */
    public static function importableStyles($raw, array $sizes = []): array {
        $none = ['settings' => [], 'styles' => [], 'fonts' => []];
        if (!is_array($raw)) {
            return $none;
        }
        $settings = isset($raw['settings']) && is_array($raw['settings']) ? $raw['settings'] : [];
        $styles   = isset($raw['styles']) && is_array($raw['styles']) ? $raw['styles'] : [];
        if (strlen(self::encode([$settings, $styles])) > self::MAX_STYLES_BYTES) {
            return $none;
        }
        $fonts = [];
        foreach (isset($raw['fonts']) && is_array($raw['fonts']) ? $raw['fonts'] : [] as $f) {
            if (!is_array($f) || !isset($f['file'], $f['url'], $f['ext']) || !is_string($f['file']) || !is_string($f['url']) || !is_string($f['ext'])) {
                continue;
            }
            if (preg_match('#^fonts/\d{1,3}-[A-Za-z0-9._-]{1,120}\.(?:ttf|otf|woff2?)$#i', $f['file']) !== 1 || !isset($sizes[$f['file']]) || $sizes[$f['file']] > SnapshotPlan::MAX_FONT_BYTES) {
                continue;
            }
            $fonts[] = ['file' => $f['file'], 'url' => mb_substr($f['url'], 0, 600), 'ext' => strtolower($f['ext'])];
            if (count($fonts) >= self::MAX_FONTS) {
                break;
            }
        }
        return ['settings' => $settings, 'styles' => $styles, 'fonts' => $fonts];
    }
}
