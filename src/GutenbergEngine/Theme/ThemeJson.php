<?php
/**
 * Pure theme.json helpers of gb_theme (spec/gutenberg-engine 01 §9.4): split the user style layer (the
 * wp_global_styles post) into what moves into a child theme's theme.json and what stays in the database,
 * merge theme.json documents, and merge the named lists customTemplates / templateParts.
 *
 * The user layer keeps presets keyed by origin ({"theme": [...], "custom": [...]}; a bare list is the custom
 * origin, WP_Theme_JSON::__construct wraps it). A theme.json file holds the theme origin only, as a bare list,
 * and a child's list replaces the parent's whole (WP_Theme_JSON::merge "Replace the presets",
 * class-wp-theme-json.php, 7.1.5). So per preset path:
 *  - `theme` (the user edited the theme's presets) becomes the file's list; without it the file starts from
 *    the theme's current list, so custom entries are added to it, never instead of it;
 *  - `custom` entries are appended, replacing a theme entry with the same slug (custom wins in core's CSS too);
 *  - `default` (a user override of core's defaults) cannot be expressed by a theme file and stays in the
 *    database, as do `typography.fontFamilies.custom`: Font Library fonts are content (their posts and files),
 *    and the Site Editor's font manager activates them in the user layer.
 * Keys of the user layer the engine does not know stay in the database too: nothing is dropped.
 *
 * array_replace_recursive() merges sequential lists by index, so the top-level lists customTemplates and
 * templateParts are always written whole (the parent's entries, the child's, then the new ones, by name).
 *
 * Owner: GB-THEME. Spec: 01 §9.
 *
 * @package WPOS\GutenbergEngine\Theme
 */

namespace WPOS\GutenbergEngine\Theme;

defined('ABSPATH') || exit;

final class ThemeJson
{
    /** Preset paths under a settings node (WP_Theme_JSON::PRESETS_METADATA paths, 7.1.5), used without WordPress. */
    public const PRESET_PATHS = [
        ['color', 'duotone'], ['color', 'gradients'], ['color', 'palette'], ['typography', 'fontFamilies'],
        ['typography', 'fontSizes'], ['spacing', 'spacingSizes'], ['shadow', 'presets'], ['dimensions', 'aspectRatios'],
        ['border', 'radiusSizes'],
    ];

    /** Origins a user layer may key presets by (WP_Theme_JSON::VALID_ORIGINS). */
    public const ORIGINS = ['default', 'blocks', 'theme', 'custom'];

    /** Top-level user-layer keys that are bookkeeping, not data. */
    private const META_KEYS = ['version', 'isGlobalStylesUserThemeJSON', '$schema', 'title', 'slug', 'description'];

    /**
     * Split a user layer.
     *
     * @param array<string,mixed> $user the decoded wp_global_styles post content
     * @param array<string,mixed> $themeSettings the theme layer's settings as WP_Theme_JSON keeps them (presets keyed by origin)
     * @param list<list<string>>|null $presetPaths preset paths (default PRESET_PATHS, or WordPress's own)
     * @return array{file:array<string,mixed>,residual:array<string,mixed>,kept:list<array{what:string,reason:string}>,paths:list<string>}
     *   file: {settings?, styles?} for theme.json; residual: what stays in the user layer (no meta keys); kept: why;
     *   paths: the dotted paths the layer sets (status summary)
     */
    public static function split(array $user, array $themeSettings, ?array $presetPaths = null): array
    {
        $presetPaths ??= self::PRESET_PATHS;
        $file = [];
        $residual = [];
        $kept = [];

        if (isset($user['styles']) && is_array($user['styles']) && $user['styles'] !== []) {
            $file['styles'] = $user['styles'];
        }
        if (isset($user['settings']) && is_array($user['settings'])) {
            [$fs, $rs] = self::splitSettingsNode($user['settings'], $themeSettings, ['settings'], $presetPaths, $kept, true);
            if ($fs !== []) {
                $file['settings'] = $fs;
            }
            if ($rs !== []) {
                $residual['settings'] = $rs;
            }
        }
        foreach ($user as $k => $v) {
            if (in_array($k, ['settings', 'styles'], true) || in_array($k, self::META_KEYS, true)) {
                continue;
            }
            $residual[$k] = $v;
            $kept[] = ['what' => 'global styles key "' . $k . '"', 'reason' => 'not a theme.json key the engine moves'];
        }

        return ['file' => $file, 'residual' => $residual, 'kept' => $kept, 'paths' => self::paths($user)];
    }

    /**
     * @param array<string,mixed> $node a settings node (root settings, or settings.blocks.<name>)
     * @param array<string,mixed> $theme the theme layer's settings (same node level as $node's root)
     * @param list<string> $at the node's path (for messages and theme lookups)
     * @param list<array{what:string,reason:string}> $kept
     * @return array{0:array<string,mixed>,1:array<string,mixed>} [file part, residual part]
     */
    private static function splitSettingsNode(array $node, array $theme, array $at, array $presetPaths, array &$kept, bool $root): array
    {
        $file = [];
        $residual = [];
        foreach ($node as $category => $value) {
            if ($root && $category === 'blocks' && is_array($value)) {
                foreach ($value as $block => $blockNode) {
                    if (!is_array($blockNode)) {
                        $file['blocks'][$block] = $blockNode;
                        continue;
                    }
                    $blockTheme = $theme;
                    [$f, $r] = self::splitSettingsNode($blockNode, $blockTheme, array_merge($at, ['blocks', (string) $block]), $presetPaths, $kept, false);
                    if ($f !== []) {
                        $file['blocks'][$block] = $f;
                    }
                    if ($r !== []) {
                        $residual['blocks'][$block] = $r;
                    }
                }
                continue;
            }
            if (!is_array($value) || array_is_list($value)) {
                $file[$category] = $value;
                continue;
            }
            foreach ($value as $key => $sub) {
                $presetPath = [(string) $category, (string) $key];
                if (!in_array($presetPath, $presetPaths, true)) {
                    $file[$category][$key] = $sub;
                    continue;
                }
                $where = implode('.', array_merge($at, $presetPath));
                $origins = is_array($sub) && !array_is_list($sub) ? $sub : ['custom' => $sub];
                foreach ($origins as $origin => $list) {
                    if (!in_array($origin, self::ORIGINS, true)) {
                        $residual[$category][$key][$origin] = $list;
                        $kept[] = ['what' => $where . '.' . $origin, 'reason' => 'an origin a theme file cannot hold'];
                    }
                }
                if (array_key_exists('default', $origins)) {
                    $residual[$category][$key]['default'] = $origins['default'];
                    $kept[] = ['what' => $where . '.default', 'reason' => 'a change to WordPress\'s default presets cannot live in a theme file'];
                }
                if (array_key_exists('blocks', $origins)) {
                    $residual[$category][$key]['blocks'] = $origins['blocks'];
                    $kept[] = ['what' => $where . '.blocks', 'reason' => 'block-origin presets cannot live in a theme file'];
                }
                $custom = is_array($origins['custom'] ?? null) ? $origins['custom'] : null;
                if ($presetPath === ['typography', 'fontFamilies'] && $custom !== null) {
                    $residual[$category][$key]['custom'] = $custom;
                    $kept[] = ['what' => $where . '.custom', 'reason' => 'Font Library fonts are content: their posts, files and activation stay in the database'];
                    $custom = null;
                }
                $themeList = is_array($origins['theme'] ?? null) ? $origins['theme'] : null;
                if ($themeList === null && $custom === null) {
                    continue;
                }
                if ($themeList === null) {
                    $current = self::get($theme, array_merge(array_slice($at, 1), $presetPath, ['theme']));
                    $themeList = is_array($current) && array_is_list($current) ? $current : [];
                }
                $file[$category][$key] = self::mergeBySlug($themeList, $custom ?? []);
            }
        }
        return [self::clean($file), self::clean($residual)];
    }

    /**
     * $base with $add appended, an entry of $add replacing the $base entry with the same slug in place.
     *
     * @param list<mixed> $base
     * @param list<mixed> $add
     * @return list<mixed>
     */
    public static function mergeBySlug(array $base, array $add): array
    {
        $out = array_values($base);
        foreach ($add as $entry) {
            $slug = is_array($entry) ? ($entry['slug'] ?? null) : null;
            $found = false;
            if (is_string($slug)) {
                foreach ($out as $i => $existing) {
                    if (is_array($existing) && ($existing['slug'] ?? null) === $slug) {
                        $out[$i] = $entry;
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * Deep merge for theme.json documents: objects merge key by key, anything else (lists included) is replaced.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $add
     * @return array<string,mixed>
     */
    public static function merge(array $base, array $add): array
    {
        foreach ($add as $k => $v) {
            if (is_array($v) && !array_is_list($v) && $v !== [] && isset($base[$k]) && is_array($base[$k]) && !array_is_list($base[$k])) {
                $base[$k] = self::merge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    /**
     * A named list (customTemplates, templateParts) written whole: $parent's entries in order, each replaced by
     * the child's or the new entry with the same name, then the child's other entries, then the new ones.
     *
     * @param list<mixed> $parent
     * @param list<mixed> $child
     * @param list<array<string,mixed>> $new
     * @return list<array<string,mixed>>
     */
    public static function mergeNamed(array $parent, array $child, array $new): array
    {
        $byName = [];
        $order = [];
        foreach ([$parent, $child, $new] as $list) {
            foreach ($list as $entry) {
                if (!is_array($entry) || !is_string($entry['name'] ?? null) || $entry['name'] === '') {
                    continue;
                }
                $name = $entry['name'];
                if (!isset($byName[$name])) {
                    $order[] = $name;
                    $byName[$name] = $entry;
                } else {
                    $byName[$name] = array_merge($byName[$name], $entry);
                }
            }
        }
        return array_map(static fn (string $n): array => $byName[$n], $order);
    }

    /**
     * The dotted paths a user layer sets, two levels below settings / styles (styles.blocks.<name> and
     * styles.elements.<name> one deeper), for status summaries. At most 60.
     *
     * @param array<string,mixed> $user
     * @return list<string>
     */
    public static function paths(array $user): array
    {
        $out = [];
        foreach (['settings', 'styles'] as $top) {
            if (!is_array($user[$top] ?? null)) {
                continue;
            }
            foreach ($user[$top] as $k => $v) {
                if (in_array($k, ['blocks', 'elements'], true) && is_array($v)) {
                    foreach (array_keys($v) as $name) {
                        $out[] = "{$top}.{$k}.{$name}";
                    }
                } elseif (is_array($v) && !array_is_list($v) && $v !== []) {
                    foreach (array_keys($v) as $sub) {
                        $out[] = "{$top}.{$k}.{$sub}";
                    }
                } else {
                    $out[] = "{$top}.{$k}";
                }
            }
        }
        return array_slice($out, 0, 60);
    }

    /**
     * JSON as the engine writes theme files: pretty, tabs, slashes and Unicode unescaped, trailing newline.
     * json_decode(..., true) reads an empty object `{}` as `[]`; each of $emptyObjects (paths from
     * emptyObjectPaths() of the documents read) that is still `[]` is written back as `{}`.
     *
     * @param list<list<string>> $emptyObjects
     */
    public static function encode(array $data, array $emptyObjects = []): string
    {
        foreach ($emptyObjects as $path) {
            if ($path !== [] && self::get($data, $path) === []) {
                $data = self::setPath($data, $path, new \stdClass());
            }
        }
        $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $json = (string) preg_replace_callback('/^( {4})+/m', static fn (array $m): string => str_repeat("\t", intdiv(strlen($m[0]), 4)), $json);
        return $json . "\n";
    }

    /**
     * The paths of the empty JSON objects in $json (which json_decode(..., true) turns into `[]`), for encode().
     *
     * @return list<list<string>>
     */
    public static function emptyObjectPaths(string $json): array
    {
        $out = [];
        $walk = static function ($node, array $at) use (&$walk, &$out): void {
            if ($node instanceof \stdClass) {
                $vars = get_object_vars($node);
                if ($vars === [] && $at !== []) {
                    $out[] = $at;
                }
                foreach ($vars as $k => $v) {
                    $walk($v, array_merge($at, [(string) $k]));
                }
            } elseif (is_array($node)) {
                foreach ($node as $i => $v) {
                    $walk($v, array_merge($at, [(string) $i]));
                }
            }
        };
        $walk(json_decode($json, false), []);
        return $out;
    }

    /**
     * The schema version a theme file is written at when a user layer is merged into it: the file's own when
     * the two agree (or there is no layer, $layer 0); otherwise the newest of the two and $latest, so neither
     * document is written under an older label than its data (core migrates a theme file by its label:
     * WP_Theme_JSON_Schema::migrate_v2_to_v3 sets defaultFontSizes / defaultSpacingSizes to false for a v2
     * theme file with fontSizes / spacingSizes), and WP_Theme_JSON_Schema::migrate (which goes to the latest)
     * can bring the older one up.
     */
    public static function targetVersion(int $file, int $layer, int $latest): int
    {
        if ($layer === 0 || $layer === $file) {
            return $file;
        }
        return max($file, $layer, $latest);
    }

    /**
     * @param array<string,mixed> $data
     * @param list<string> $path
     * @return mixed
     */
    public static function get(array $data, array $path)
    {
        foreach ($path as $p) {
            if (!is_array($data) || !array_key_exists($p, $data)) {
                return null;
            }
            $data = $data[$p];
        }
        return $data;
    }

    /** @param list<string> $path */
    private static function setPath(array $data, array $path, mixed $value): array
    {
        $k = array_shift($path);
        $data[$k] = $path === [] ? $value : self::setPath(is_array($data[$k] ?? null) ? $data[$k] : [], $path, $value);
        return $data;
    }

    /** @param array<string,mixed> $a @return array<string,mixed> without empty objects */
    private static function clean(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_array($v) && !array_is_list($v)) {
                $v = self::clean($v);
                if ($v === []) {
                    unset($a[$k]);
                    continue;
                }
                $a[$k] = $v;
            }
        }
        return $a;
    }
}
