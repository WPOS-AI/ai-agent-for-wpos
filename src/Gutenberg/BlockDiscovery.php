<?php
/**
 * Static block discovery (EWB #668, spec §4.2, layer L2): which block names the active plugins and themes
 * ship, read from their files without running them.
 *
 * Why: WP_Block_Type_Registry only holds what PHP registered. A block registered with
 * wp.blocks.registerBlockType() in an editor script never reaches PHP (WordPress 7.1.5
 * wp-includes/class-wp-block-type-registry.php:48 register(), :158 get_all_registered()), so a plugin like
 * PublishPress Blocks 3.7.8 has child blocks (advgb/accordion-item, advgb/tab, advgb/column, ...) the server
 * never lists.
 *
 * - block.json (depth ≤ 6, ≤ 256 KB, json_decode only, never include): name, title, category, parent,
 *   ancestor, allowedBlocks, attributes, supports, usesContext, providesContext.
 * - JS name scan (*.js, not *.map): a `"ns/name",{` string literal whose object literal names apiVersion or
 *   title within 400 non-brace characters (minified bundles alias registerBlockType), plus
 *   `registerBlockType("ns/name"` for unminified code. A `parent: ["ns/x"` within the next 400 characters is
 *   kept as a hint. Only names come out: attributes are not read from bundles (unreliable).
 * - Roots: active plugins (site and network), mu-plugins, the stylesheet and template theme directories.
 *   This plugin's own directory is skipped (its blocks are PHP-registered). Skipped directories:
 *   node_modules, vendor, tests, .git, and src when a build or dist sibling exists. Files over 3 MB are
 *   skipped, at most 40 MB is read and the scan stops after 2 s (the result says truncated).
 * - The result is cached in the option wpos_block_discovery (autoload off) for the BlockSchema
 *   fingerprint; the invalidation hooks delete it (BlockSchema::register()).
 *
 * The parsers are pure static functions (tests/Unit/Gutenberg/BlockDiscoveryTest.php).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockDiscovery
{
    public const OPTION = 'wpos_block_discovery';

    /** Limits (spec §4.2). */
    public const MAX_FILE_BYTES = 3145728;
    public const MAX_BLOCK_JSON_BYTES = 262144;
    public const MAX_TOTAL_BYTES = 41943040;
    public const BUDGET_SECONDS = 2.0;
    public const MAX_DEPTH = 6;
    /** JS files are often deeper (build/blocks/<name>/index.js); they get two more levels. */
    public const MAX_JS_DEPTH = 8;
    /** At most this many names are kept per scan. */
    public const MAX_NAMES = 2000;

    private const SKIP_DIRS = ['node_modules', 'vendor', 'tests', 'test', '.git', '.svn', '.github'];

    /** A block name: namespace/name, lowercase letters, digits and hyphens (blocks.js registerBlockType). */
    private const NAME = '[a-z0-9-]+\/[a-z0-9-]+';

    /**
     * Block names registered by one JS source, with the parent hint found next to each.
     *
     * @return array<string,list<string>|null> name => parent hint (null when none was seen)
     */
    public static function scanJs(string $source): array
    {
        $out = [];
        $patterns = [
            // Minified: e("advgb/accordion-item",{apiVersion:3,...}). The look-ahead stops at the first brace,
            // so `template:[["advgb/accordion-item",{}]]` and plain string literals do not match.
            '/["\'](' . self::NAME . ')["\']\s*,\s*\{(?=[^{}]{0,400}?\b(?:apiVersion|title)["\']?\s*:)/',
            // Unminified: registerBlockType( 'advgb/tab', ... ) and (0, registerBlockType)('advgb/tab', ...).
            '/registerBlockType\)?\(\s*["\'](' . self::NAME . ')["\']/',
        ];
        $found = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $source, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[1] as [$name, $offset]) {
                    $found[(int) $offset] = $name;
                }
            }
        }
        ksort($found);
        $offsets = array_keys($found);
        foreach ($offsets as $i => $offset) {
            $name = $found[$offset];
            // The hint window ends where the next registration starts, so a sibling's parent is not borrowed.
            $start = $offset + strlen($name);
            $end = isset($offsets[$i + 1]) ? min($offsets[$i + 1], $start + 400) : $start + 400;
            $hint = self::parentHint(substr($source, $start, max(0, $end - $start)));
            if (!array_key_exists($name, $out) || ($out[$name] === null && $hint !== null)) {
                $out[$name] = $hint;
            }
        }
        return $out;
    }

    /**
     * The `parent: ["ns/a", "ns/b"]` list in a window of source, or null.
     *
     * @return list<string>|null
     */
    public static function parentHint(string $window): ?array
    {
        if (!preg_match('/\bparent["\']?\s*:\s*\[([^\]]{0,300})\]/', $window, $m)) {
            return null;
        }
        if (!preg_match_all('/["\'](' . self::NAME . ')["\']/', $m[1], $names)) {
            return null;
        }
        return array_values(array_unique($names[1]));
    }

    /**
     * The facts of one block.json, or null when it is not a block.json (no valid name, not an object).
     *
     * @return array<string,mixed>|null
     */
    public static function parseBlockJson(string $json): ?array
    {
        if (strlen($json) > self::MAX_BLOCK_JSON_BYTES) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['name']) || !is_string($data['name']) || !preg_match('/^' . self::NAME . '$/', $data['name'])) {
            return null;
        }
        $list = static fn ($v): ?array => is_array($v) ? array_values(array_filter($v, 'is_string')) : null;
        $out = [
            'name' => $data['name'],
            // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- strip_tags only when WordPress is not loaded (unit tests).
            'title' => is_string($data['title'] ?? null) ? mb_substr(trim(function_exists('wp_strip_all_tags') ? wp_strip_all_tags($data['title']) : strip_tags($data['title'])), 0, 120) : null,
            'category' => is_string($data['category'] ?? null) ? $data['category'] : null,
            'parent' => $list($data['parent'] ?? null),
            'ancestor' => $list($data['ancestor'] ?? null),
            'allowed_blocks' => $list($data['allowedBlocks'] ?? null),
            'attributes' => is_array($data['attributes'] ?? null) ? BlockSchema::simplifyAttributes($data['attributes']) : [],
            'supports' => is_array($data['supports'] ?? null) ? $data['supports'] : [],
            'uses_context' => $list($data['usesContext'] ?? null),
            'provides_context' => is_array($data['providesContext'] ?? null) ? $data['providesContext'] : null,
        ];
        return $out;
    }

    /**
     * The cached discovery for $fingerprint, scanning when there is none and $scan allows it.
     *
     * @return array{fingerprint:string,names:array<string,array<string,mixed>>,truncated:bool,files:int,bytes:int,ms:int}|null
     */
    public static function cached(string $fingerprint, bool $scan): ?array
    {
        $stored = function_exists('get_option') ? get_option(self::OPTION, null) : null;
        if (is_array($stored) && ($stored['fingerprint'] ?? null) === $fingerprint && is_array($stored['names'] ?? null)) {
            return $stored;
        }
        if (!$scan) {
            return null;
        }
        $result = ['fingerprint' => $fingerprint] + self::scan(self::roots());
        if (function_exists('update_option')) {
            update_option(self::OPTION, $result, false);
        }
        return $result;
    }

    /**
     * Scan roots: label => directory.
     *
     * @param array<string,string> $roots
     * @return array{names:array<string,array<string,mixed>>,truncated:bool,files:int,bytes:int,ms:int}
     */
    public static function scan(array $roots, float $budget = self::BUDGET_SECONDS, int $maxBytes = self::MAX_TOTAL_BYTES): array
    {
        $start = microtime(true);
        $names = [];
        $bytes = 0;
        $files = 0;
        $truncated = false;

        foreach ($roots as $label => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (self::files($dir) as [$path, $depth, $kind]) {
                if (microtime(true) - $start > $budget || $bytes >= $maxBytes || count($names) >= self::MAX_NAMES) {
                    $truncated = true;
                    break 2;
                }
                $size = @filesize($path);
                if ($size === false || $size > ($kind === 'block_json' ? self::MAX_BLOCK_JSON_BYTES : self::MAX_FILE_BYTES)) {
                    continue;
                }
                if ($kind === 'block_json' ? $depth > self::MAX_DEPTH : $depth > self::MAX_JS_DEPTH) {
                    continue;
                }
                $body = @file_get_contents($path);
                if (!is_string($body)) {
                    continue;
                }
                $bytes += strlen($body);
                $files++;
                $rel = ltrim(substr($path, strlen($dir)), '/\\');
                if ($kind === 'block_json') {
                    $meta = self::parseBlockJson($body);
                    if ($meta !== null) {
                        $names[$meta['name']] = self::mergeFound($names[$meta['name']] ?? null, (string) $label, $rel, 'block_json', $meta['parent'], $meta);
                    }
                    continue;
                }
                foreach (self::scanJs($body) as $name => $hint) {
                    $names[$name] = self::mergeFound($names[$name] ?? null, (string) $label, $rel, 'js_scan', $hint, null);
                }
            }
        }
        ksort($names, SORT_STRING);

        return [
            'names' => $names,
            'truncated' => $truncated,
            'files' => $files,
            'bytes' => $bytes,
            'ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * One discovered name, merged with what an earlier file said about it.
     *
     * @param array<string,mixed>|null $prev
     * @param list<string>|null $parentHint
     * @param array<string,mixed>|null $blockJson
     * @return array<string,mixed>
     */
    private static function mergeFound(?array $prev, string $origin, string $file, string $foundIn, ?array $parentHint, ?array $blockJson): array
    {
        $row = $prev ?? ['origin' => $origin, 'file' => $file, 'found_in' => [], 'parent_hint' => null, 'block_json' => null];
        if (!in_array($foundIn, $row['found_in'], true)) {
            $row['found_in'][] = $foundIn;
            sort($row['found_in']);
        }
        if ($row['parent_hint'] === null && $parentHint !== null && $parentHint !== []) {
            $row['parent_hint'] = $parentHint;
        }
        if ($blockJson !== null && $row['block_json'] === null) {
            $row['block_json'] = $blockJson;
            $row['origin'] = $origin;
            $row['file'] = $file;
        }
        return $row;
    }

    /**
     * block.json and *.js files under $dir, breadth-first so shallow files come first.
     *
     * @return \Generator<array{0:string,1:int,2:string}> [path, depth, kind]
     */
    private static function files(string $dir): \Generator
    {
        $queue = [[$dir, 0]];
        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);
            $entries = @scandir($current);
            if (!is_array($entries)) {
                continue;
            }
            $hasBuild = in_array('build', $entries, true) || in_array('dist', $entries, true);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $current . DIRECTORY_SEPARATOR . $entry;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    if (in_array($entry, self::SKIP_DIRS, true) || ($entry === 'src' && $hasBuild) || $depth + 1 > self::MAX_JS_DEPTH) {
                        continue;
                    }
                    $queue[] = [$path, $depth + 1];
                    continue;
                }
                if ($entry === 'block.json') {
                    yield [$path, $depth, 'block_json'];
                } elseif (substr($entry, -3) === '.js') {
                    yield [$path, $depth, 'js'];
                }
            }
        }
    }

    /**
     * The directories to scan: active plugins, mu-plugins, the active themes (label => directory).
     *
     * @return array<string,string>
     */
    public static function roots(): array
    {
        $roots = [];
        if (!defined('WP_PLUGIN_DIR')) {
            return $roots;
        }
        $own = defined('WPOS_PATH') ? rtrim((string) WPOS_PATH, '/\\') : dirname(__DIR__, 2);
        $plugins = (array) get_option('active_plugins', []);
        if (function_exists('is_multisite') && is_multisite()) {
            $plugins = array_merge($plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        foreach (array_unique(array_filter($plugins, 'is_string')) as $file) {
            $slug = dirname($file);
            if ($slug === '.' || $slug === '') {
                continue; // a single-file plugin has no editor bundle to scan
            }
            $dir = WP_PLUGIN_DIR . '/' . $slug;
            if (realpath($dir) !== false && realpath($dir) === realpath($own)) {
                continue;
            }
            $roots['plugin:' . $slug] = $dir;
        }
        if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
            $roots['mu-plugins'] = WPMU_PLUGIN_DIR;
        }
        if (function_exists('get_stylesheet_directory')) {
            $roots['theme:' . get_stylesheet()] = get_stylesheet_directory();
            if (get_template() !== get_stylesheet()) {
                $roots['theme:' . get_template()] = get_template_directory();
            }
        }
        return $roots;
    }
}
