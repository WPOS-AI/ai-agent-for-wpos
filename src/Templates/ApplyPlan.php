<?php
/**
 * What it takes to apply a template snapshot to a site, as pure decisions: no WordPress, no files. (ApplyRunner does the work.)
 *
 * The rules this class holds:
 *   - only the snapshot format's own entries are read (the five JSON files and media/<id>-<name>), under the same name checks the
 *     export uses, with bounded sizes, so nothing in an archive can name a path or be a bomb;
 *   - only pages and the builder's saved templates are imported, never the builder's kit post, and never more than a limit;
 *   - everything is created NEW, as a DRAFT: the names it wants are made unique against what the site already has, and the
 *     result says which were changed;
 *   - media ids and urls inside the builder data are re-pointed at the media that was imported, and nothing else is touched;
 *   - the global styles and theme settings are opt-in, and only the keys the template carries are ever changed.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

if (!defined('ABSPATH')) {
    exit;
}

final class ApplyPlan {

    /** The archive the site accepts for an apply (the backend refuses larger before sending). */
    const MAX_ARCHIVE      = 32 * 1024 * 1024;
    const MAX_UNPACKED     = 300 * 1024 * 1024;
    const MAX_TEXT_ENTRY   = 40 * 1024 * 1024;
    const MAX_MEDIA_ENTRY  = 10 * 1024 * 1024;
    const MAX_ENTRIES      = 1000;
    const MAX_RATIO        = 200;

    const TEXT_FILES = ['manifest.json', 'content/pages.json', 'content/kit.json', 'content/theme.json', 'content/widgets.json', 'content/design.json', 'media/index.json'];

    /** The choices a user makes, with their safe defaults. Anything else is dropped. */
    const DEFAULT_OPTIONS = [
        'importPages'       => true,
        'importMedia'       => true,
        'importWidgets'     => true,
        'importDesign'      => true,
        'applyStyles'       => false,
    ];

    /** A name inside the archive the site will read. */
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
     * Is an archive's listing acceptable? $entries: list of ['name','size','comp'] (uncompressed and compressed bytes).
     *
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
                if ($name !== 'content/' && $name !== 'media/') {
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

    /**
     * The options a user chose, from whatever was sent: only known switches, only real booleans.
     *
     * @param mixed $raw
     * @return array<string,bool>
     */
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

    /**
     * The posts of a snapshot that will be imported, in an order where a parent comes before its children. The builder's kit is
     * never imported as a page or a template (its settings travel in content/kit.json), and only the two known types are.
     *
     * @param mixed $raw content/pages.json decoded
     * @return list<array<string,mixed>>
     */
    public static function importablePages($raw): array {
        if (!is_array($raw)) {
            return [];
        }
        $pages = [];
        foreach ($raw as $p) {
            if (!is_array($p) || !isset($p['id']) || !is_int($p['id'])) {
                continue;
            }
            $type = (string) ($p['type'] ?? '');
            if (!SnapshotPlan::postTypeAllowed($type)) {
                continue;
            }
            $meta = isset($p['meta']) && is_array($p['meta']) ? $p['meta'] : [];
            if (($meta['_elementor_template_type'] ?? '') === 'kit') {
                continue;
            }
            $clean = [];
            foreach ($meta as $key => $value) {
                if (SnapshotPlan::metaAllowed((string) $key)) {
                    $clean[(string) $key] = $value;
                }
            }
            $pages[] = [
                'id'         => (int) $p['id'],
                'type'       => $type,
                'title'      => mb_substr((string) ($p['title'] ?? ''), 0, 200),
                'slug'       => self::slug((string) ($p['slug'] ?? ''), (string) ($p['title'] ?? '')),
                'parent'     => (int) ($p['parent'] ?? 0),
                'menu_order' => (int) ($p['menu_order'] ?? 0),
                'excerpt'    => (string) ($p['excerpt'] ?? ''),
                'content'    => (string) ($p['content'] ?? ''),
                'meta'       => $clean,
            ];
            if (count($pages) >= SnapshotPlan::MAX_POSTS) {
                break;
            }
        }
        // parents first: a child whose parent is in the set waits for it
        $ids   = array_column($pages, 'id');
        $order = [];
        $done  = [];
        $guard = 0;
        $queue = $pages;
        while ($queue && $guard++ < 1000) {
            $rest = [];
            foreach ($queue as $p) {
                if ($p['parent'] > 0 && in_array($p['parent'], $ids, true) && !isset($done[$p['parent']]) && $p['parent'] !== $p['id']) {
                    $rest[] = $p;
                    continue;
                }
                $order[]         = $p;
                $done[$p['id']]  = true;
            }
            if (count($rest) === count($queue)) {
                foreach ($rest as $p) { // a cycle: import them anyway, without a parent
                    $p['parent'] = 0;
                    $order[]     = $p;
                }
                break;
            }
            $queue = $rest;
        }
        return $order;
    }

    /** A usable slug: lower-case letters, digits and hyphens; made from the title when the snapshot had none. */
    public static function slug(string $slug, string $title): string {
        $s = strtolower(trim($slug));
        $s = preg_replace('/[^a-z0-9-]+/', '-', $s) ?? '';
        $s = trim(preg_replace('/-+/', '-', $s) ?? '', '-');
        if ($s === '') {
            $t = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $title) ?? '');
            $s = trim($t, '-');
        }
        return $s === '' ? 'imported-page' : substr($s, 0, 190);
    }

    /**
     * The slugs the pages will end up with: a wanted slug the site already has (or an earlier page of the import took) gets -2, -3...
     * Nothing existing is ever reused or replaced. A prediction for the preview; the real insert makes the same decision.
     *
     * @param list<array<string,mixed>> $pages from importablePages()
     * @param callable(string,string):bool $exists  fn($slug, $type) true when the site already has it
     * @return list<array{id:int,wanted:string,final:string,renamed:bool}>
     */
    public static function planSlugs(array $pages, callable $exists): array {
        $taken = [];
        $out   = [];
        foreach ($pages as $p) {
            $wanted = (string) $p['slug'];
            $final  = $wanted;
            $n      = 2;
            while (isset($taken[$p['type'] . '|' . $final]) || $exists($final, (string) $p['type'])) {
                $final = substr($wanted, 0, 180) . '-' . $n++;
                if ($n > 500) {
                    break;
                }
            }
            $taken[$p['type'] . '|' . $final] = true;
            $out[] = ['id' => (int) $p['id'], 'wanted' => $wanted, 'final' => $final, 'renamed' => $final !== $wanted];
        }
        return $out;
    }

    /**
     * The custom widgets a snapshot carries, checked: a list of entries SnapshotPlan::widgetEntry() would have made, each name once,
     * within the limits. Anything else in the file is dropped.
     *
     * @param mixed $raw content/widgets.json decoded
     * @return array{widgets:list<array<string,mixed>>,missing:list<string>}
     */
    public static function importableWidgets($raw): array {
        $out     = ['widgets' => [], 'missing' => []];
        $list    = is_array($raw) && isset($raw['widgets']) && is_array($raw['widgets']) ? $raw['widgets'] : [];
        $missing = is_array($raw) && isset($raw['missing']) && is_array($raw['missing']) ? $raw['missing'] : [];
        $seen    = [];
        foreach ($list as $w) {
            if (count($out['widgets']) >= SnapshotPlan::MAX_WIDGETS) {
                break;
            }
            if (!is_array($w) || !isset($w['name']) || !is_string($w['name']) || isset($seen[$w['name']])) {
                continue;
            }
            $t = isset($w['templates']) && is_array($w['templates']) ? $w['templates'] : [];
            $c = isset($w['config']) && is_array($w['config']) ? $w['config'] : [];
            $entry = SnapshotPlan::widgetEntry([
                'name'            => $w['name'],
                'title'           => $w['title'] ?? $w['name'],
                'icon'            => $w['icon'] ?? '',
                'html'            => is_string($t['html'] ?? null) ? $t['html'] : '',
                'css'             => is_string($t['css'] ?? null) ? $t['css'] : '',
                'js'              => is_string($t['js'] ?? null) ? $t['js'] : '',
                'controls'        => $c['controls'] ?? [],
                'options'         => $c['options'] ?? [],
                'has_data_source' => !empty($w['has_data_source']),
            ]);
            if ($entry !== null) {
                $seen[$entry['name']] = true;
                $out['widgets'][]     = $entry;
            }
        }
        foreach ($missing as $name) {
            if (is_string($name) && preg_match(SnapshotPlan::WIDGET_NAME, $name) === 1 && count($out['missing']) < 100) {
                $out['missing'][] = $name;
            }
        }
        return $out;
    }

    /**
     * The design a snapshot carries, checked again here (the file is data from outside): plain token values, Google Fonts addresses, and
     * font files that are really in the archive and within the size limit. Anything else is dropped.
     *
     * @param mixed                $raw   content/design.json decoded
     * @param array<string,int>    $sizes archive entry name => bytes ([] to skip the file check)
     * @return array{tokens:array<string,string>,families:list<string>,links:list<string>,faces:list<array<string,string>>}
     */
    public static function importableDesign($raw, array $sizes = []): array {
        $out = ['tokens' => [], 'families' => [], 'links' => [], 'faces' => []];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ((array) ($raw['tokens'] ?? []) as $name => $value) {
            if (count($out['tokens']) >= SnapshotPlan::MAX_TOKENS) {
                break;
            }
            $v = SnapshotPlan::tokenValue($value);
            if (is_string($name) && preg_match(SnapshotPlan::TOKEN_NAME, $name) === 1 && $v !== null) {
                $out['tokens'][$name] = $v;
            }
        }
        $fonts = isset($raw['fonts']) && is_array($raw['fonts']) ? $raw['fonts'] : [];
        foreach ((array) ($fonts['families'] ?? []) as $f) {
            if (is_string($f) && preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $f) === 1 && count($out['families']) < 40) {
                $out['families'][] = $f;
            }
        }
        foreach ((array) ($fonts['links'] ?? []) as $link) {
            $ok = SnapshotPlan::googleFontLink($link);
            if ($ok !== null && count($out['links']) < SnapshotPlan::MAX_FONT_LINKS) {
                $out['links'][] = $ok;
            }
        }
        foreach ((array) ($fonts['faces'] ?? []) as $face) {
            if (!is_array($face) || count($out['faces']) >= SnapshotPlan::MAX_FONT_FILES) {
                continue;
            }
            $file = (string) ($face['file'] ?? '');
            if (!self::entryAllowed($file) || strpos($file, 'fonts/') !== 0) {
                continue;
            }
            if ($sizes && (!isset($sizes[$file]) || $sizes[$file] <= 0 || $sizes[$file] > SnapshotPlan::MAX_FONT_BYTES)) {
                continue;
            }
            $family = (string) ($face['family'] ?? '');
            $style  = (string) ($face['style'] ?? 'normal');
            $weight = (string) ($face['weight'] ?? '400');
            $format = strtolower((string) ($face['format'] ?? ''));
            if (preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $family) !== 1 || !in_array($style, ['normal', 'italic', 'oblique'], true)
                || preg_match('/^(?:[0-9]{3}(?: [0-9]{3})?|normal|bold)$/', $weight) !== 1 || !in_array($format, ['ttf', 'otf', 'woff', 'woff2'], true)) {
                continue;
            }
            $out['faces'][] = ['family' => $family, 'style' => $style, 'weight' => $weight, 'file' => $file, 'format' => $format];
        }
        return $out;
    }

    /**
     * Two widgets are the same widget when their markup, style, script, controls and options are: a fingerprint of exactly those. The
     * address of an uploaded image is NOT part of it: it is different on every site, and on every import (a new copy of the file), so a
     * widget that was installed from a template still matches the template it came from.
     *
     * @param array<string,mixed> $w
     */
    public static function widgetFingerprint(array $w): string {
        $t = isset($w['templates']) && is_array($w['templates']) ? $w['templates'] : [];
        $c = isset($w['config']) && is_array($w['config']) ? $w['config'] : [];
        $json = (string) wp_json_encode([
            (string) ($t['html'] ?? ''), (string) ($t['css'] ?? ''), (string) ($t['js'] ?? ''), $c['controls'] ?? [], $c['options'] ?? [],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $json = preg_replace('~(?:https?:(?:\\\\?/){2}[^\s"\'()<>\\\\]+?)?(?:\\\\?/)wp-content(?:\\\\?/)uploads(?:\\\\?/)[^\s"\'()<>\\\\?#]+~', '{uploads}', $json) ?? $json;
        return sha1($json);
    }

    /**
     * Point builder data at the widgets as they were named here: a widget that could not keep its name (this site already has a different
     * one by that name) was installed under another, and the page that uses it must say so.
     *
     * @param mixed                $node
     * @param array<string,string> $names old name => name on this site
     * @return mixed
     */
    public static function renameWidgetTypes($node, array $names) {
        if (!is_array($node) || !$names) {
            return $node;
        }
        if (isset($node['widgetType']) && is_string($node['widgetType']) && strpos($node['widgetType'], 'ewb_') === 0) {
            $old = substr($node['widgetType'], 4);
            if (isset($names[$old])) {
                $node['widgetType'] = 'ewb_' . $names[$old];
            }
        }
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $node[$key] = self::renameWidgetTypes($child, $names);
            }
        }
        return $node;
    }

    /**
     * Every media object in builder data: old attachment id => the url it had there.
     *
     * @param mixed $node
     * @param array<int,string> $out
     */
    public static function collectMediaUrls($node, array &$out): void {
        if (!is_array($node)) {
            return;
        }
        if (array_key_exists('url', $node) && array_key_exists('id', $node) && is_string($node['url'])
            && (is_int($node['id']) || (is_string($node['id']) && ctype_digit($node['id']) && strlen($node['id']) <= 12))) {
            $out[(int) $node['id']] = $node['url'];
        }
        foreach ($node as $child) {
            self::collectMediaUrls($child, $out);
        }
    }

    /**
     * Re-point media in builder data at what was imported. Only objects that are media ({url, id}) with an id that WAS imported are
     * changed; an id that was not imported is left exactly as it was (never pointed at some other file on this site).
     *
     * @param mixed $node
     * @param array<int,array{id:int,url:string}> $map old id => new attachment
     * @return mixed
     */
    public static function remapMedia($node, array $map) {
        if (!is_array($node)) {
            return $node;
        }
        $isMedia = array_key_exists('url', $node) && array_key_exists('id', $node)
            && (is_int($node['id']) || (is_string($node['id']) && ctype_digit($node['id']) && strlen($node['id']) <= 12));
        if ($isMedia && isset($map[(int) $node['id']])) {
            $entry       = $map[(int) $node['id']];
            $node['id']  = $entry['id'];
            $node['url'] = $entry['url'];
        }
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $node[$key] = self::remapMedia($child, $map);
            }
        }
        return $node;
    }

    /**
     * Swap the addresses media had on the site the template came from for the addresses of what was imported, in every string of builder
     * data or widget settings (a control's default image, an image a widget names as plain text). Only the exact addresses in $swap change.
     *
     * @param mixed                $node
     * @param array<string,string> $swap old address => new address
     * @return mixed
     */
    public static function swapUrls($node, array $swap) {
        if (!$swap) {
            return $node;
        }
        if (is_string($node)) {
            return strpos($node, 'http') === false ? $node : strtr($node, $swap);
        }
        if (is_array($node)) {
            foreach ($node as $key => $child) {
                $node[$key] = self::swapUrls($child, $swap);
            }
        }
        return $node;
    }

    /**
     * The same, in a page's HTML: the wp-image-N class and the old urls.
     *
     * @param array<int,array{id:int,url:string}> $map
     * @param array<int,string> $oldUrls old id => old url (from the builder data)
     */
    public static function remapContent(string $html, array $map, array $oldUrls): string {
        if ($html === '' || !$map) {
            return $html;
        }
        $html = preg_replace_callback('/wp-image-(\d{1,12})/', static function ($m) use ($map) {
            $id = (int) $m[1];
            return isset($map[$id]) ? 'wp-image-' . $map[$id]['id'] : $m[0];
        }, $html) ?? $html;
        foreach ($oldUrls as $id => $old) {
            if ($old !== '' && isset($map[$id])) {
                $html = str_replace($old, $map[$id]['url'], $html);
            }
        }
        return $html;
    }

    /**
     * Styles and theme settings: the keys the template carries, laid over what the site has. Keys the template does not carry are
     * kept; nothing is removed. Returns the merged settings and the backup of ONLY the keys that change (key => previous value, or
     * null when the key did not exist), so the previous state can be put back exactly.
     *
     * @param array<string,mixed> $current
     * @param array<string,mixed> $incoming
     * @return array{merged:array<string,mixed>,backup:array<string,mixed>,changed:int}
     */
    public static function mergeSettings(array $current, array $incoming): array {
        $backup  = [];
        $merged  = $current;
        $changed = 0;
        foreach ($incoming as $key => $value) {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $key) !== 1) {
                continue;
            }
            if (array_key_exists($key, $current) && $current[$key] === $value) {
                continue;
            }
            $backup[$key] = array_key_exists($key, $current) ? $current[$key] : null;
            $merged[$key] = $value;
            $changed++;
        }
        return ['merged' => $merged, 'backup' => $backup, 'changed' => $changed];
    }

    /** The idempotency key a replay is found by: from what the backend sent, bounded, hashed. */
    public static function jobKey($raw): string {
        $s = is_string($raw) ? trim($raw) : '';
        return preg_match('/^[A-Za-z0-9_-]{8,80}$/', $s) === 1 ? hash('sha256', $s) : '';
    }
}
