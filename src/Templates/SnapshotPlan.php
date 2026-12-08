<?php
/**
 * What a template snapshot may contain: the rules, as pure functions (no WordPress, no database, no files), so they are
 * tested on their own and the builder only applies them.
 *
 * A snapshot is built FROM A LIST, never by copying a site and removing what looks sensitive:
 *   - posts: only published, public pages (never a password-protected or private one);
 *   - post meta: only the keys in META_KEYS (the builder's own page data and the page template), nothing else, so a plugin's
 *     private meta, a user id, a license key or a token in a custom field never leaves the site;
 *   - media: only images, video and fonts the content actually uses, each under a size cap;
 *   - everything else (users, options, comments, orders, credentials) is not on the list and is not read.
 * The WPOS backend scans the snapshot again before it is ever listed; this is the first of the two fences.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

if (!defined('ABSPATH')) {
    exit;
}

final class SnapshotPlan {

    /** The snapshot format. A restore reads it by this number. */
    const FORMAT = 1;

    /** Only the builder whose data the exporter is verified for. */
    const BUILDER = 'elementor';

    /** Post types a template may carry: pages, and the builder's own saved templates. */
    const POST_TYPES = ['page', 'elementor_library'];

    /** The only post meta read, per post. */
    const META_KEYS = [
        '_elementor_data',
        '_elementor_page_settings',
        '_elementor_template_type',
        '_elementor_edit_mode',
        '_elementor_version',
        '_wp_page_template',
    ];

    /** Limits: how many posts, and how many bytes of media, a snapshot may hold. */
    const MAX_POSTS         = 200;
    const MAX_MEDIA_FILES   = 300;
    const MAX_MEDIA_FILE    = 10 * 1024 * 1024;   // 10 MB each
    const MAX_MEDIA_TOTAL   = 100 * 1024 * 1024;  // 100 MB in all
    const MAX_ARCHIVE       = 120 * 1024 * 1024;  // the zip itself

    /** Media types that may travel. SVG is left out: it is code, and needs the sanitiser a restore will run. */
    const MEDIA_MIME = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
        'video/mp4', 'video/webm',
        'font/woff', 'font/woff2', 'font/ttf', 'font/otf',
    ];

    /** Active plugins that a restore of this builder's data needs, by slug => display name. */
    const PLUGIN_NAMES = [
        'elementor'     => 'Elementor',
        'elementor-pro' => 'Elementor Pro',
        'woocommerce'   => 'WooCommerce',
    ];

    public static function metaAllowed(string $key): bool {
        return in_array($key, self::META_KEYS, true);
    }

    public static function postTypeAllowed(string $type): bool {
        return in_array($type, self::POST_TYPES, true);
    }

    /**
     * A post may be exported only if it is published, public and has no password. Anything else is not a template's.
     *
     * @param array{status?:string,password?:string,type?:string} $post
     */
    public static function postAllowed(array $post): bool {
        return ($post['status'] ?? '') === 'publish'
            && (string) ($post['password'] ?? '') === ''
            && self::postTypeAllowed((string) ($post['type'] ?? ''));
    }

    /** Media of this type and size may travel. */
    public static function mediaAllowed(string $mime, int $bytes): bool {
        return in_array(strtolower($mime), self::MEDIA_MIME, true) && $bytes > 0 && $bytes <= self::MAX_MEDIA_FILE;
    }

    /**
     * Attachment ids a page uses: image / video / gallery values in the builder's data, and wp-image-N classes in the
     * content. Order of first appearance, no repeats.
     *
     * @param mixed $builderData the builder's page data, decoded
     * @return int[]
     */
    public static function mediaIds($builderData, string $content = ''): array {
        $ids = [];
        $add = static function ($v) use (&$ids): void {
            if (is_int($v) || (is_string($v) && ctype_digit($v) && strlen($v) <= 12)) {
                $n = (int) $v;
                if ($n > 0 && !in_array($n, $ids, true)) {
                    $ids[] = $n;
                }
            }
        };
        $walk = static function ($node) use (&$walk, $add): void {
            if (!is_array($node)) {
                return;
            }
            // An image object: {"url": "...", "id": 123}. A gallery: a list of those.
            if (array_key_exists('url', $node) && array_key_exists('id', $node)) {
                $add($node['id']);
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($builderData);
        if ($content !== '' && preg_match_all('/wp-image-(\d{1,12})/', $content, $m)) {
            foreach ($m[1] as $id) {
                $add($id);
            }
        }
        return $ids;
    }

    /**
     * The plugins a restore needs, from the active plugin list (slug => version).
     *
     * @param array<string,string> $active
     * @return list<array{slug:string,name:string,min_version:string}>
     */
    public static function requiredPlugins(array $active, bool $usesWoo): array {
        $out = [];
        foreach (self::PLUGIN_NAMES as $slug => $name) {
            if (!isset($active[$slug])) {
                continue;
            }
            if ($slug === 'woocommerce' && !$usesWoo) {
                continue;
            }
            $out[] = ['slug' => $slug, 'name' => $name, 'min_version' => (string) $active[$slug]];
        }
        return $out;
    }

    /**
     * The manifest a snapshot carries and the backend reads: format, builder, versions, required plugins, counts.
     * Nothing about the site's address, owner or settings: the template does not say who made it or where.
     *
     * @param list<array{slug:string,name:string,min_version:string}> $required
     * @return array<string,mixed>
     */
    public static function manifest(string $wpVersion, string $builderVersion, string $pluginVersion, array $required, int $pages, int $media, int $bytes, array $theme = [], int $widgets = 0, int $design = 0): array {
        $manifest = [
            'format'          => self::FORMAT,
            'builder'         => self::BUILDER,
            'builder_version' => $builderVersion,
            'wp_version'      => $wpVersion,
            'plugin_version'  => $pluginVersion,
            'required_plugins' => $required,
            'counts'          => ['pages' => $pages, 'media' => $media, 'widgets' => $widgets, 'design' => $design],
            'media_bytes'     => $bytes,
        ];
        if ($theme) {
            $manifest['theme'] = ['stylesheet' => (string) ($theme['stylesheet'] ?? ''), 'name' => (string) ($theme['name'] ?? ''), 'version' => (string) ($theme['version'] ?? '')];
        }
        return $manifest;
    }

    /** Custom widgets: how many travel, how big one may be, and what a name may look like (the Elementor type is 'ewb_' + name). */
    const MAX_WIDGETS      = 60;
    const MAX_WIDGET_BYTES = 256 * 1024;
    const WIDGET_NAME      = '/^[a-z0-9][a-z0-9_-]{0,59}$/';

    /**
     * The names of the custom (ewb_) widgets a page's builder data uses, each once. The page does not carry the widget: it only names it,
     * and a site that does not have it draws nothing there. That is why the widgets travel with the template.
     *
     * @param mixed                $node builder data, decoded
     * @param array<string,true>   $out  name => true
     * @return array<string,true>
     */
    public static function widgetNames($node, array &$out = []): array {
        if (!is_array($node)) {
            return $out;
        }
        if (isset($node['widgetType']) && is_string($node['widgetType']) && strpos($node['widgetType'], 'ewb_') === 0) {
            $name = substr($node['widgetType'], 4);
            if (preg_match(self::WIDGET_NAME, $name) === 1) {
                $out[$name] = true;
            }
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::widgetNames($child, $out);
            }
        }
        return $out;
    }

    /**
     * One custom widget as it travels: its name, title, icon, its markup / style / script, and its controls and options. NEVER its data
     * source (a widget can be wired to an API or a query with credentials of this site): `data_source` is only flagged, not sent.
     *
     * @param array<string,mixed> $w name, title, icon, html, css, js, controls, options, has_data_source
     * @return array<string,mixed>|null null when it is not acceptable (a bad name, or over the size limit)
     */
    public static function widgetEntry(array $w): ?array {
        $name = (string) ($w['name'] ?? '');
        if (preg_match(self::WIDGET_NAME, $name) !== 1) {
            return null;
        }
        $entry = [
            'name'            => $name,
            'title'           => mb_substr((string) ($w['title'] ?? $name), 0, 120),
            'icon'            => preg_match('/^[a-z0-9 _-]{1,60}$/i', (string) ($w['icon'] ?? '')) === 1 ? (string) $w['icon'] : 'eicon-code',
            'templates'       => ['html' => (string) ($w['html'] ?? ''), 'css' => (string) ($w['css'] ?? ''), 'js' => (string) ($w['js'] ?? '')],
            'config'          => ['controls' => is_array($w['controls'] ?? null) ? $w['controls'] : [], 'options' => is_array($w['options'] ?? null) ? $w['options'] : []],
            'has_data_source' => !empty($w['has_data_source']),
        ];
        $size = strlen((string) wp_json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $size > self::MAX_WIDGET_BYTES ? null : $entry;
    }

    /**
     * Design tokens: the CSS custom properties (--color-primary, --font-heading ...) a template's widgets read from the site they were
     * built on, with the fonts they name. A widget's own CSS only carries a fallback for each, so without the creator's values the
     * template draws in its fallbacks. Only plain values travel (no urls, no code); only the tokens the widgets and pages actually use.
     */
    const MAX_TOKENS     = 80;
    const MAX_FONT_LINKS = 8;
    const MAX_FONT_FILES = 10;
    const MAX_FONT_BYTES = 3145728;
    const TOKEN_NAME     = '/^--[A-Za-z0-9_-]{1,60}$/';

    /** The custom properties a piece of CSS, markup or builder data reads: var(--name ...). @return list<string> */
    public static function varNames(string $text): array {
        $out = [];
        if (preg_match_all('/var\(\s*(--[A-Za-z0-9_-]{1,60})/', $text, $m)) {
            foreach ($m[1] as $name) {
                $out[$name] = true;
            }
        }
        return array_keys($out);
    }

    /** A token's value, if it is a plain one: colours, lengths, font lists, calc(). Never a url, an import, a comment or anything with braces or a backslash. */
    public static function tokenValue($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $v = trim((string) preg_replace('/\s+/', ' ', $value));
        if ($v === '' || strlen($v) > 300) {
            return null;
        }
        if (preg_match('/[<>{};\x5c]|url\s*\(|expression|javascript:|@import|\/\*|\*\//i', $v) === 1) {
            return null;
        }
        return preg_match('/^[A-Za-z0-9#%.,\'"() _\/+*-]+$/', $v) === 1 ? $v : null;
    }

    /**
     * The values a stylesheet gives the wanted tokens on :root (or html), outside any media query, the last declaration winning.
     *
     * @param list<string> $wanted
     * @return array<string,string>
     */
    public static function rootTokens(string $css, array $wanted): array {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        // a token set inside @media (a dark mode, a breakpoint) is not the template's own look: left out
        $css = (string) preg_replace('~@(?:media|supports|container|layer)[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $css);
        $out = [];
        if (!preg_match_all('~(?<![\w.#-])(?::root|html)\s*\{([^{}]*)\}~', $css, $blocks)) {
            return [];
        }
        foreach ($blocks[1] as $body) {
            foreach (explode(';', $body) as $decl) {
                $p = strpos($decl, ':');
                if ($p === false) {
                    continue;
                }
                $name = trim(substr($decl, 0, $p));
                if (!in_array($name, $wanted, true) || preg_match(self::TOKEN_NAME, $name) !== 1) {
                    continue;
                }
                $value = self::tokenValue(substr($decl, $p + 1));
                if ($value !== null) {
                    $out[$name] = $value;
                }
            }
        }
        return array_slice($out, 0, self::MAX_TOKENS, true);
    }

    /** The font families a font list names ("Fredoka","Baloo 2",system-ui,sans-serif -> Fredoka, Baloo 2): not the generic ones. @return list<string> */
    public static function fontFamilies(string $value): array {
        $generic = ['serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace', 'ui-rounded', 'inherit', 'initial', 'unset', 'math', 'emoji', 'fangsong'];
        $out = [];
        foreach (explode(',', $value) as $f) {
            $f = trim(trim($f), '"\'');
            if ($f === '' || stripos($f, 'var(') !== false || in_array(strtolower($f), $generic, true)) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $f) === 1) {
                $out[$f] = true;
            }
        }
        return array_keys($out);
    }

    /** The font families a piece of CSS or markup names outright (font-family: Inter, sans-serif), not through a token. @return list<string> */
    public static function cssFontFamilies(string $css): array {
        $out = [];
        if (preg_match_all('/font-family\s*:\s*([^;}"]*(?:"[^"]*"[^;}"]*)*)/i', $css, $m)) {
            foreach ($m[1] as $list) {
                foreach (self::fontFamilies($list) as $f) {
                    $out[$f] = true;
                }
            }
        }
        return array_keys($out);
    }

    /**
     * A Google Fonts stylesheet address, if it is one (https, that host, only its own query characters), optionally only when it
     * carries one of $families. display=swap is added when missing, so text shows in the fallback font while the font loads.
     *
     * @param mixed             $url
     * @param list<string>|null $families
     */
    public static function googleFontLink($url, ?array $families = null): ?string {
        if (!is_string($url)) {
            return null;
        }
        $url = trim(html_entity_decode($url, ENT_QUOTES));
        if (strlen($url) > 700 || preg_match('~^https://fonts\.googleapis\.com/css2?\?[A-Za-z0-9:;,=&+@._%-]+$~', $url) !== 1) {
            return null;
        }
        if ($families !== null) {
            $want  = array_map('strtolower', $families);
            $found = false;
            if (preg_match_all('/family=([^&:;]+)/', $url, $m)) {
                foreach ($m[1] as $f) {
                    if (in_array(strtolower(str_replace('+', ' ', rawurldecode($f))), $want, true)) {
                        $found = true;
                    }
                }
            }
            if (!$found) {
                return null;
            }
        }
        return strpos($url, 'display=') === false ? $url . '&display=swap' : $url;
    }

    /**
     * The @font-face rules of a stylesheet for the wanted families whose file is on this site (under wp-content/uploads).
     *
     * @param list<string> $families
     * @return list<array{family:string,style:string,weight:string,path:string,ext:string}>
     */
    public static function fontFaces(string $css, array $families): array {
        $want = array_map('strtolower', $families);
        $out  = [];
        if (!$want || !preg_match_all('~@font-face\s*\{([^{}]*)\}~i', $css, $m)) {
            return [];
        }
        foreach ($m[1] as $body) {
            if (!preg_match('/font-family\s*:\s*([^;]+)/i', $body, $fam)) {
                continue;
            }
            $family = trim(trim($fam[1]), '"\'');
            if (!in_array(strtolower($family), $want, true) || preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $family) !== 1) {
                continue;
            }
            if (!preg_match('~url\(\s*["\']?([^"\')\s]+)["\']?\s*\)~i', $body, $u) || !preg_match('~/wp-content/uploads/([^?#]+\.(ttf|otf|woff2?))(?:[?#].*)?$~i', $u[1], $rel)) {
                continue;
            }
            $out[] = [
                'family' => $family,
                'style'  => preg_match('/font-style\s*:\s*(normal|italic|oblique)/i', $body, $st) ? strtolower($st[1]) : 'normal',
                'weight' => preg_match('/font-weight\s*:\s*([0-9]{3}(?:\s+[0-9]{3})?|normal|bold)/i', $body, $w) ? strtolower($w[1]) : '400',
                'path'   => rawurldecode($rel[1]),
                'ext'    => strtolower($rel[2]),
            ];
        }
        return array_slice($out, 0, self::MAX_FONT_FILES);
    }

    /** Is this really a font file of the kind it says (its first bytes)? */
    public static function fontSignatureOk(string $head, string $ext): bool {
        switch (strtolower($ext)) {
            case 'ttf':
                return $head === "\x00\x01\x00\x00" || $head === 'true';
            case 'otf':
                return $head === 'OTTO';
            case 'woff':
                return $head === 'wOFF';
            case 'woff2':
                return $head === 'wOF2';
        }
        return false;
    }

    /** Theme settings: how many bytes of them travel, and the keys that never do. */
    const MAX_THEME_BYTES = 256 * 1024;
    const THEME_MOD_DENY  = '/(key|secret|token|passw|licen[cs]e|salt|auth|credential|api|webhook|smtp|email|recaptcha|analytics|pixel|nav_menu_locations|sidebars_widgets)/i';

    /**
     * The active theme's customizer settings (theme mods) that may travel: plain values under plain names, nothing that looks
     * like a credential, nothing that names this site's own menus or widgets (their ids mean nothing elsewhere), and not more
     * than MAX_THEME_BYTES in all. The deny list is a second line: this is an allow-by-shape list, and the backend scans the
     * result again before anything is listed.
     *
     * @param mixed $mods get_theme_mods()
     * @return array<string,mixed>
     */
    public static function themeMods($mods): array {
        if (!is_array($mods)) {
            return [];
        }
        $plain = static function ($v, int $depth) use (&$plain): bool {
            if (is_null($v) || is_bool($v) || is_int($v) || is_float($v)) {
                return true;
            }
            if (is_string($v)) {
                return strlen($v) <= 20000;
            }
            if (!is_array($v) || $depth > 4) {
                return false;
            }
            foreach ($v as $k => $child) {
                if (!is_int($k) && preg_match('/^[A-Za-z0-9_-]{1,80}$/', (string) $k) !== 1) {
                    return false;
                }
                if (!$plain($child, $depth + 1)) {
                    return false;
                }
            }
            return true;
        };
        $out   = [];
        $bytes = 0;
        foreach ($mods as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $key) !== 1 || preg_match(self::THEME_MOD_DENY, $key) === 1 || !$plain($value, 0)) {
                continue;
            }
            $size = strlen((string) json_encode($value));
            if ($bytes + $size > self::MAX_THEME_BYTES) {
                continue;
            }
            $bytes += $size;
            $out[$key] = $value;
        }
        ksort($out);
        return $out;
    }

    /**
     * The theme part of a snapshot (content/theme.json): which theme the site runs, its settings, and which page is the home page.
     *
     * @param array<string,mixed> $mods already filtered by themeMods()
     * @return array<string,mixed>
     */
    public static function theme(string $stylesheet, string $template, string $name, string $version, array $mods, string $showOnFront, string $frontPageSlug, int $logoId, int $iconId): array {
        $safe = static fn(string $s, int $max): string => substr(preg_replace('/[\x00-\x1f]/', '', $s) ?? '', 0, $max);
        return [
            'stylesheet' => $safe($stylesheet, 80),
            'template'   => $safe($template, 80),
            'name'       => $safe($name, 80),
            'version'    => $safe($version, 20),
            'child'      => $stylesheet !== $template,
            'mods'       => $mods,
            'front_page' => ['show_on_front' => $showOnFront === 'page' ? 'page' : 'posts', 'page_slug' => $safe($frontPageSlug, 200)],
            'logo'       => max(0, $logoId),
            'site_icon'  => max(0, $iconId),
        ];
    }

    /** A zip entry name that cannot climb out of where it is unpacked. */
    public static function entryNameSafe(string $name): bool {
        return $name !== ''
            && strlen($name) <= 255
            && strpos($name, '..') === false
            && strpos($name, '\\') === false
            && $name[0] !== '/'
            && preg_match('/^[A-Za-z0-9._\\/-]+$/', $name) === 1;
    }

    /** A job id the download route accepts: 32 hex characters, nothing else. */
    public static function jobIdValid(string $job): bool {
        return preg_match('/^[a-f0-9]{32}$/', $job) === 1;
    }
}
