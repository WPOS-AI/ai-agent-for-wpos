<?php
/**
 * The block schema gutenberg_list_block_types answers (EWB #668, spec §4.1, §4.3-§4.6): three layers of
 * evidence merged per block, with where each fact came from.
 *
 * - L1 server registry: WP_Block_Type_Registry (wp-includes/class-wp-block-type-registry.php:158
 *   get_all_registered(), WordPress 7.1.5). Attributes keep source/selector/attribute/query/role/items.
 *   A registration with no render callback, no editor/view/script handles and no block.json metadata is a
 *   `server_stub_suspect` (PublishPress Blocks 3.7.8 assets/blocks/register-blocks.php registers such stubs
 *   "for WordPress.org detection"; their attributes do not match the editor's).
 * - L2 static discovery: BlockDiscovery (block.json files and a JS name scan of the active plugins/themes).
 * - L3 editor snapshot: wp.blocks.getBlockTypes() captured in a real block editor page
 *   (assets/gutenberg/js/schema-capture.js, BlockSchemaCapture), stored gzip-compressed with autoload off.
 *
 * Merge (spec §4.4): the editor's attributes replace the server's whole when a snapshot has the block, as the
 * editor itself does (wp-includes/js/dist/blocks.js processBlockType: `{...bootstrappedBlockType,
 * ...blockSettings}`, client wins per key, 7.1.5 :2866-2890). Everything else falls back L3 → L1 → block.json
 * → JS hint. Every row says `registered_in`, `schema_status` and `verify_in_editor`.
 *
 * Fingerprint (spec §4.5): sha256 of the WordPress and Gutenberg versions, the active plugins with their
 * versions, mu-plugin mtimes, the themes and their versions, this plugin's version and the locale. A snapshot
 * taken under another fingerprint is `stale` and still served (the best evidence there is); it is never
 * deleted by invalidation, only replaced by the next capture, and it expires after 30 days.
 *
 * The merge, the snapshot sanitising and trimming and the response shaping are pure static functions
 * (tests/Unit/Gutenberg/BlockSchemaTest.php).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockSchema
{
    public const SNAPSHOT_OPTION = 'wpos_block_schema_snapshot';
    public const META_OPTION = 'wpos_block_schema_meta';
    /** Passive capture opt-out: set to "off" (or false) to stop the editor capture. Default on. */
    public const CAPTURE_OPTION = 'wpos_block_schema_capture';

    /** Limits (spec §4.5). */
    public const MAX_RAW_BYTES = 2097152;
    public const MAX_BLOCK_BYTES = 16384;
    public const MAX_BLOCKS = 2000;
    public const MAX_BODY_BYTES = 3145728;
    public const MAX_DEFAULT_BYTES = 1024;
    public const MAX_SAMPLE_BYTES = 4096;
    /** A snapshot older than this is re-captured on the next editor visit. */
    public const REFRESH_AFTER = 7 * 86400;
    /** A snapshot older than this is not used at all. */
    public const EXPIRES_AFTER = 30 * 86400;

    /** List response paging (spec §4.5; the default keeps every row of a typical site, as the old tool did). */
    public const DEFAULT_LIMIT = 500;
    public const MAX_LIMIT = 500;
    /** attribute_diff lists are capped at this many names. */
    public const DIFF_CAP = 30;

    public const STATUSES = [
        'editor_verified', 'editor_stale', 'editor_only_hidden', 'server_only', 'server_stub_suspect',
        'server_only_not_in_editor', 'client_only_unverified', 'client_only_not_captured',
    ];

    /** Statuses whose attributes the agent must not trust: their namespace is reported incomplete. */
    private const INCOMPLETE = ['server_stub_suspect', 'client_only_unverified', 'client_only_not_captured'];

    /** Attribute sources whose value lives in the HTML, not in the comment JSON. */
    public const HTML_SOURCES = ['html', 'attribute', 'text', 'rich-text', 'query', 'tag', 'raw'];

    private const NAME = '/^[a-z0-9-]+\/[a-z0-9-]+$/';

    /** Attributes WordPress puts on every block type (WP_Block_Type::GLOBAL_ATTRIBUTES, 6.x-7.1). */
    private const GLOBAL_ATTRIBUTES = ['lock', 'metadata'];

    /** @var array<string,true> names registered from block.json metadata this request (filter block_type_metadata) */
    private static array $metadataNames = [];

    private static ?string $fingerprint = null;

    // ------------------------------------------------------------------ hooks

    /** Invalidation hooks and the block.json registration collector (from Plugin::initHooks, before init). */
    public static function register(): void
    {
        // wp-includes/blocks.php register_block_type_from_metadata() applies block_type_metadata to every
        // block.json registration (5.7+), core's included.
        add_filter('block_type_metadata', [self::class, 'collectMetadata']);
        foreach (['activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme', 'update_option_active_plugins', '_core_updated_successfully'] as $hook) {
            add_action($hook, [self::class, 'markStale'], 10, 0);
        }
    }

    /**
     * @param mixed $metadata
     * @return mixed
     */
    public static function collectMetadata($metadata)
    {
        if (is_array($metadata) && isset($metadata['name']) && is_string($metadata['name'])) {
            self::$metadataNames[$metadata['name']] = true;
        }
        return $metadata;
    }

    /** Plugins, themes or core changed: the snapshot is stale (kept), the discovery is rebuilt. */
    public static function markStale(): void
    {
        $meta = get_option(self::META_OPTION, null);
        if (is_array($meta) && empty($meta['stale'])) {
            $meta['stale'] = true;
            update_option(self::META_OPTION, $meta, false);
        }
        delete_option(BlockDiscovery::OPTION);
        self::$fingerprint = null;
    }

    // ------------------------------------------------------------ fingerprint

    /** The site fingerprint the snapshot and discovery are cached for (spec §4.5). */
    public static function fingerprint(): string
    {
        if (self::$fingerprint !== null) {
            return self::$fingerprint;
        }
        $plugins = [];
        if (function_exists('get_plugins') || (defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php'))) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all = get_plugins();
            foreach ((array) get_option('active_plugins', []) as $file) {
                $plugins[(string) $file] = (string) ($all[$file]['Version'] ?? '');
            }
        }
        ksort($plugins);
        $network = function_exists('is_multisite') && is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : [];
        sort($network);
        $mu = [];
        if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
            foreach ((array) glob(WPMU_PLUGIN_DIR . '/*.php') as $file) {
                $mu[basename((string) $file)] = (int) @filemtime((string) $file);
            }
            ksort($mu);
        }
        $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
        $parent = $theme && $theme->parent() ? $theme->parent() : null;

        return self::$fingerprint = self::fingerprintOf([
            'wp' => $GLOBALS['wp_version'] ?? null,
            'gutenberg' => defined('GUTENBERG_VERSION') ? GUTENBERG_VERSION : null,
            'plugins' => $plugins,
            'network' => $network,
            'mu' => $mu,
            'stylesheet' => function_exists('get_stylesheet') ? get_stylesheet() . '@' . ($theme ? $theme->get('Version') : '') : null,
            'template' => function_exists('get_template') ? get_template() . '@' . ($parent ? $parent->get('Version') : '') : null,
            'ewb' => defined('WPOS_VERSION') ? WPOS_VERSION : null,
            'locale' => function_exists('get_locale') ? get_locale() : null,
        ]);
    }

    /** @param array<string,mixed> $facts */
    public static function fingerprintOf(array $facts): string
    {
        return hash('sha256', (string) json_encode($facts, JSON_UNESCAPED_SLASHES));
    }

    // ------------------------------------------------------------- attributes

    /**
     * Attributes as the agent needs them: type, enum, default (≤ 1 KB JSON, else default_omitted), and where
     * the value lives (source, selector, attribute, query, role, items.type).
     *
     * @param array<mixed> $attributes
     * @return array<string,array<string,mixed>>
     */
    public static function simplifyAttributes(array $attributes, int $depth = 0): array
    {
        $out = [];
        foreach ($attributes as $name => $config) {
            if (!is_string($name) || $name === '' || strlen($name) > 100 || !is_array($config)) {
                continue;
            }
            $out[$name] = self::simplifyAttribute($config, $depth);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function simplifyAttribute(array $config, int $depth = 0): array
    {
        $row = [];
        $type = $config['type'] ?? null;
        if (is_string($type)) {
            $row['type'] = substr($type, 0, 20);
        } elseif (is_array($type)) {
            $row['type'] = array_values(array_map(static fn ($t): string => substr((string) $t, 0, 20), array_filter($type, 'is_string')));
        }
        if (isset($config['enum']) && is_array($config['enum'])) {
            $row['enum'] = array_values(array_filter(array_slice($config['enum'], 0, 100), static fn ($v): bool => is_scalar($v) || $v === null));
        }
        if (array_key_exists('default', $config)) {
            $json = json_encode($config['default']);
            if ($json !== false && strlen($json) <= self::MAX_DEFAULT_BYTES) {
                $row['default'] = $config['default'];
            } else {
                $row['default_omitted'] = true;
            }
        }
        foreach (['source', 'selector', 'attribute'] as $key) {
            if (isset($config[$key]) && is_string($config[$key])) {
                $row[$key] = substr($config[$key], 0, 200);
            }
        }
        $role = $config['role'] ?? ($config['__experimentalRole'] ?? null);
        if (is_string($role)) {
            $row['role'] = substr($role, 0, 40);
        }
        if (isset($config['query']) && is_array($config['query']) && $depth < 3) {
            $row['query'] = self::simplifyAttributes($config['query'], $depth + 1);
        }
        if (isset($config['items']) && is_array($config['items']) && isset($config['items']['type']) && is_string($config['items']['type'])) {
            $row['items'] = ['type' => substr($config['items']['type'], 0, 20)];
        }
        return $row;
    }

    // ---------------------------------------------------------------- L1 rows

    /**
     * L1: every registered block type, keyed by name.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function serverRows(): array
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return [];
        }
        $rows = [];
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
            if (is_object($type)) {
                $rows[(string) $name] = self::serverRow($type, isset(self::$metadataNames[(string) $name]));
            }
        }
        return $rows;
    }

    /**
     * One L1 row of a registered type (a WP_Block_Type; any object with its public properties works).
     *
     * @return array<string,mixed>
     */
    public static function serverRow(object $type, bool $fromBlockJson = false): array
    {
        $name = (string) ($type->name ?? '');
        $supports = is_array($type->supports ?? null) ? $type->supports : [];
        $dynamic = method_exists($type, 'is_dynamic') ? (bool) $type->is_dynamic() : !empty($type->render_callback ?? null);
        $handles = static fn (string $prop): array => array_values(array_filter((array) ($type->{$prop} ?? []), static fn ($h): bool => is_string($h) && $h !== ''));
        $editorScripts = array_merge($handles('editor_script_handles'), isset($type->editor_script) && is_string($type->editor_script) ? [$type->editor_script] : []);
        $scripts = array_merge($handles('script_handles'), $handles('view_script_handles'), $handles('view_script_module_ids'));
        $fromBlockJson = $fromBlockJson || str_starts_with($name, 'core/');
        $variations = method_exists($type, 'get_variations') ? $type->get_variations() : ($type->variations ?? []);
        $list = static fn ($v): ?array => is_array($v) ? array_values(array_map('strval', $v)) : null;

        return [
            'name' => $name,
            'title' => is_string($type->title ?? null) && $type->title !== '' ? $type->title : $name,
            'category' => is_string($type->category ?? null) && $type->category !== '' ? $type->category : null,
            'description' => is_string($type->description ?? null) ? $type->description : '',
            'keywords' => array_values(array_map('strval', (array) ($type->keywords ?? []))),
            'icon' => is_string($type->icon ?? null) ? $type->icon : null,
            'attributes' => self::simplifyAttributes(is_array($type->attributes ?? null) ? $type->attributes : []),
            'supports' => $supports,
            'parent' => $list($type->parent ?? null),
            'ancestor' => $list($type->ancestor ?? null),
            'allowed_blocks' => $list($type->allowed_blocks ?? null),
            'uses_context' => $list($type->uses_context ?? null),
            'provides_context' => is_array($type->provides_context ?? null) && $type->provides_context !== [] ? $type->provides_context : null,
            'styles' => array_values(array_slice(array_filter(array_map(static fn ($s) => is_array($s) && isset($s['name']) ? (string) $s['name'] : null, (array) ($type->styles ?? []))), 0, 20)),
            'variations' => array_values(array_slice(array_filter(array_map(static fn ($v) => is_array($v) && isset($v['name']) ? ['name' => (string) $v['name'], 'title' => (string) ($v['title'] ?? $v['name'])] : null, (array) $variations)), 0, 20)),
            'is_dynamic' => $dynamic,
            'inserter' => ($supports['inserter'] ?? true) !== false,
            'has_editor_script' => $editorScripts !== [],
            'from_block_json' => $fromBlockJson,
            'server_stub_suspect' => !$dynamic && $editorScripts === [] && $scripts === [] && !$fromBlockJson,
        ];
    }

    // ------------------------------------------------------------ L3 snapshot

    /**
     * One captured block type, as stored: only known keys, bounded strings and lists (the snapshot comes from a
     * browser session, so it is untrusted data). Null when it has no valid name.
     *
     * @param mixed $raw
     * @return array<string,mixed>|null
     */
    public static function sanitizeSnapshotBlock($raw): ?array
    {
        if (!is_array($raw) || !is_string($raw['name'] ?? null) || !preg_match(self::NAME, $raw['name'])) {
            return null;
        }
        $names = static function ($v): ?array {
            if (!is_array($v)) {
                return null;
            }
            $out = [];
            foreach (array_slice($v, 0, 200) as $n) {
                if (is_string($n) && (preg_match(self::NAME, $n) || $n === '*')) {
                    $out[] = $n;
                }
            }
            return $out;
        };
        $json = static function ($v, int $max) {
            if (!is_array($v)) {
                return null;
            }
            $s = json_encode($v);
            return $s !== false && strlen($s) <= $max ? $v : null;
        };
        $str = static fn ($v, int $max): ?string => is_string($v) ? mb_substr(self::plain($v), 0, $max) : null;
        $markup = static fn ($v): ?string => is_string($v) && $v !== '' && strlen($v) <= self::MAX_SAMPLE_BYTES ? $v : null;

        $variations = [];
        foreach (array_slice(is_array($raw['variations'] ?? null) ? $raw['variations'] : [], 0, 20) as $v) {
            if (is_array($v) && is_string($v['name'] ?? null)) {
                $variations[] = array_filter([
                    'name' => mb_substr($v['name'], 0, 80),
                    'title' => $str($v['title'] ?? null, 80) ?? '',
                    'is_default' => !empty($v['is_default']),
                    'attributes' => $json($v['attributes'] ?? null, 1024),
                ], static fn ($x): bool => $x !== null);
            }
        }
        $children = [];
        foreach (is_array($raw['sample_with_children'] ?? null) ? array_slice($raw['sample_with_children'], 0, 10, true) : [] as $child => $html) {
            if (is_string($child) && preg_match(self::NAME, $child) && ($m = $markup($html)) !== null) {
                $children[$child] = $m;
            }
        }

        return [
            'name' => $raw['name'],
            'title' => $str($raw['title'] ?? null, 120) ?? $raw['name'],
            'category' => is_string($raw['category'] ?? null) ? substr($raw['category'], 0, 60) : null,
            'api_version' => is_int($raw['api_version'] ?? null) ? $raw['api_version'] : null,
            'parent' => $names($raw['parent'] ?? null),
            'ancestor' => $names($raw['ancestor'] ?? null),
            'allowed_blocks' => $names($raw['allowed_blocks'] ?? null),
            'attributes' => is_array($raw['attributes'] ?? null) ? self::simplifyAttributes(array_slice($raw['attributes'], 0, 300, true)) : [],
            'supports' => $json($raw['supports'] ?? null, 4096) ?? [],
            'provides_context' => $json($raw['provides_context'] ?? null, 1024),
            'uses_context' => is_array($raw['uses_context'] ?? null) ? array_values(array_map(static fn ($c): string => substr((string) $c, 0, 80), array_filter(array_slice($raw['uses_context'], 0, 50), 'is_string'))) : null,
            'styles' => is_array($raw['styles'] ?? null) ? array_values(array_map(static fn ($s): string => substr((string) $s, 0, 60), array_filter(array_slice($raw['styles'], 0, 20), 'is_string'))) : [],
            'variations' => $variations,
            'inserter' => ($raw['inserter'] ?? true) !== false,
            'deprecations' => is_int($raw['deprecations'] ?? null) ? max(0, $raw['deprecations']) : 0,
            'sample_markup' => $markup($raw['sample_markup'] ?? null),
            'sample_with_children' => $children === [] ? null : $children,
        ];
    }

    /**
     * Sanitise and size a captured snapshot (spec §4.5): at most MAX_BLOCKS types, each ≤ MAX_BLOCK_BYTES after
     * trimming, the whole ≤ MAX_RAW_BYTES after trimming (core sample markup, then variation attributes, then
     * core supports). `error: too_large` when it still does not fit.
     *
     * @param mixed $blocks
     * @return array{blocks:array<string,array<string,mixed>>,bytes:int,trimmed:list<string>,dropped:int,error:?string}
     */
    public static function prepareSnapshot($blocks, int $maxBytes = self::MAX_RAW_BYTES, int $maxBlock = self::MAX_BLOCK_BYTES): array
    {
        $out = [];
        $dropped = 0;
        $trimmed = [];
        foreach (is_array($blocks) ? $blocks : [] as $raw) {
            if (count($out) >= self::MAX_BLOCKS) {
                $dropped++;
                continue;
            }
            $row = self::sanitizeSnapshotBlock($raw);
            if ($row === null) {
                $dropped++;
                continue;
            }
            $row = self::fitBlock($row, $maxBlock);
            if ($row === null) {
                $dropped++;
                continue;
            }
            $out[$row['name']] = $row;
        }
        ksort($out, SORT_STRING);

        $steps = [
            'core_sample_markup' => static function (array &$all): void {
                foreach ($all as $n => &$r) {
                    if (str_starts_with($n, 'core/')) {
                        $r['sample_markup'] = null;
                        $r['sample_with_children'] = null;
                    }
                }
            },
            'variation_attributes' => static function (array &$all): void {
                foreach ($all as &$r) {
                    foreach ($r['variations'] as &$v) {
                        unset($v['attributes']);
                    }
                }
            },
            'core_supports' => static function (array &$all): void {
                foreach ($all as $n => &$r) {
                    if (str_starts_with($n, 'core/')) {
                        $r['supports'] = [];
                    }
                }
            },
        ];
        $bytes = strlen((string) json_encode($out));
        foreach ($steps as $label => $step) {
            if ($bytes <= $maxBytes) {
                break;
            }
            $step($out);
            $trimmed[] = $label;
            $bytes = strlen((string) json_encode($out));
        }

        return ['blocks' => $out, 'bytes' => $bytes, 'trimmed' => $trimmed, 'dropped' => $dropped, 'error' => $bytes > $maxBytes ? 'too_large' : null];
    }

    /**
     * One block within $max bytes: drop samples, variation attributes, supports, then attribute defaults; null
     * when even that does not fit.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function fitBlock(array $row, int $max): ?array
    {
        $size = static fn (array $r): int => strlen((string) json_encode($r));
        if ($size($row) <= $max) {
            return $row;
        }
        $row['sample_with_children'] = null;
        if ($size($row) <= $max) {
            return $row;
        }
        $row['sample_markup'] = null;
        foreach ($row['variations'] as &$v) {
            unset($v['attributes']);
        }
        unset($v);
        if ($size($row) <= $max) {
            return $row;
        }
        $row['supports'] = [];
        if ($size($row) <= $max) {
            return $row;
        }
        foreach ($row['attributes'] as &$a) {
            if (array_key_exists('default', $a)) {
                unset($a['default']);
                $a['default_omitted'] = true;
            }
            unset($a['enum'], $a['query']);
        }
        unset($a);
        return $size($row) <= $max ? $row : null;
    }

    /**
     * Store a capture. Returns the new meta, or `{error: too_large}` (recorded in the meta; an older snapshot
     * is kept).
     *
     * @param mixed $blocks
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function storeSnapshot($blocks, array $context, string $capturedBy): array
    {
        $prepared = self::prepareSnapshot($blocks);
        $now = time();
        if ($prepared['error'] !== null) {
            $meta = get_option(self::META_OPTION, null);
            $meta = is_array($meta) ? $meta : [];
            $meta['last_error'] = ['code' => $prepared['error'], 'at' => gmdate('c', $now), 'bytes' => $prepared['bytes']];
            update_option(self::META_OPTION, $meta, false);
            return ['error' => $prepared['error'], 'bytes' => $prepared['bytes']];
        }
        $json = (string) json_encode(array_values($prepared['blocks']));
        $packed = base64_encode((string) gzcompress($json, 6));
        $meta = [
            'fingerprint' => self::fingerprint(),
            'captured_at' => gmdate('c', $now),
            'captured_ts' => $now,
            'captured_by' => in_array($capturedBy, ['editor_visit', 'headless_probe'], true) ? $capturedBy : 'editor_visit',
            'context' => self::sanitizeContext($context),
            'bytes_raw' => strlen($json),
            'block_count' => count($prepared['blocks']),
            'dropped' => $prepared['dropped'],
            'trimmed' => $prepared['trimmed'],
            'stale' => false,
        ];
        // Delete first so the autoload flag is set on a fresh row (update_option keeps an existing row's flag
        // before WordPress 6.4).
        delete_option(self::SNAPSHOT_OPTION);
        add_option(self::SNAPSHOT_OPTION, $packed, '', false);
        update_option(self::META_OPTION, $meta, false);
        return $meta;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function sanitizeContext(array $context): array
    {
        $out = [];
        foreach (['post_type' => 40, 'locale' => 20, 'wp_version' => 20, 'role' => 40] as $key => $max) {
            if (isset($context[$key]) && is_string($context[$key])) {
                $out[$key] = substr(preg_replace('/[^A-Za-z0-9_.\-]/', '', $context[$key]) ?? '', 0, $max);
            }
        }
        if (isset($context['not_insertable_at_root']) && is_array($context['not_insertable_at_root'])) {
            $out['not_insertable_at_root'] = array_values(array_filter(array_slice($context['not_insertable_at_root'], 0, self::MAX_BLOCKS), static fn ($n): bool => is_string($n) && (bool) preg_match(self::NAME, $n)));
        }
        if (isset($context['scan_names']) && is_int($context['scan_names'])) {
            $out['scan_names'] = $context['scan_names'];
        }
        return $out;
    }

    /**
     * The stored snapshot: meta and blocks by name (null when there is none or it cannot be read).
     *
     * @return array{meta:array<string,mixed>,blocks:array<string,array<string,mixed>>}|null
     */
    public static function loadSnapshot(): ?array
    {
        $meta = get_option(self::META_OPTION, null);
        $packed = get_option(self::SNAPSHOT_OPTION, null);
        if (!is_array($meta) || !is_string($packed) || $packed === '' || empty($meta['captured_ts'])) {
            return null;
        }
        $raw = base64_decode($packed, true);
        $json = $raw === false ? false : @gzuncompress($raw);
        $list = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($list)) {
            return null;
        }
        $blocks = [];
        foreach ($list as $row) {
            if (is_array($row) && isset($row['name']) && is_string($row['name'])) {
                $blocks[$row['name']] = $row;
            }
        }
        return ['meta' => $meta, 'blocks' => $blocks];
    }

    /**
     * missing | fresh | stale (fingerprint changed, invalidated or older than REFRESH_AFTER) | expired.
     *
     * @param array<string,mixed>|null $meta
     */
    public static function snapshotStatus(?array $meta, string $fingerprint, int $now): string
    {
        if ($meta === null || empty($meta['captured_ts'])) {
            return 'missing';
        }
        $age = $now - (int) $meta['captured_ts'];
        if ($age > self::EXPIRES_AFTER) {
            return 'expired';
        }
        if (!empty($meta['stale']) || ($meta['fingerprint'] ?? null) !== $fingerprint || $age > self::REFRESH_AFTER) {
            return 'stale';
        }
        return 'fresh';
    }

    /** Whether an editor visit should capture the schema now (passive capture, spec §4.3.2). */
    public static function needsCapture(): bool
    {
        $opt = get_option(self::CAPTURE_OPTION, 'on');
        if ($opt === 'off' || $opt === false || $opt === '0' || $opt === 0) {
            return false;
        }
        $meta = get_option(self::META_OPTION, null);
        return self::snapshotStatus(is_array($meta) ? $meta : null, self::fingerprint(), time()) !== 'fresh';
    }

    // ------------------------------------------------------------------ merge

    /**
     * Merge the three layers into one row per block name (spec §4.4).
     *
     * @param array<string,array<string,mixed>> $server L1 rows by name (serverRow)
     * @param array<string,array<string,mixed>>|null $discovered L2 names (BlockDiscovery::scan()['names'])
     * @param array<string,array<string,mixed>>|null $snapshot L3 blocks by name (null: no usable snapshot)
     * @param string $snapshotStatus fresh|stale (others mean no snapshot)
     * @return array<string,array<string,mixed>>
     */
    public static function merge(array $server, ?array $discovered, ?array $snapshot, string $snapshotStatus): array
    {
        $discovered ??= [];
        $useSnapshot = $snapshot !== null && in_array($snapshotStatus, ['fresh', 'stale'], true);
        $fresh = $useSnapshot && $snapshotStatus === 'fresh';
        $snapshot = $useSnapshot ? $snapshot : [];

        // Namespaces whose plugin registers in JavaScript (a name the server lacks) or registers stubs.
        $clientNs = [];
        foreach ($discovered as $name => $d) {
            if (!isset($server[$name]) && !str_starts_with($name, 'core/')) {
                $clientNs[strstr($name, '/', true)] = true;
            }
        }
        foreach ($server as $name => $s) {
            if (!empty($s['server_stub_suspect']) && !str_starts_with($name, 'core/')) {
                $clientNs[strstr($name, '/', true)] = true;
            }
        }

        $names = array_unique(array_merge(array_keys($server), array_keys($discovered), array_keys($snapshot)));
        sort($names, SORT_STRING);
        $rows = [];
        foreach ($names as $name) {
            $s = $server[$name] ?? null;
            $d = $discovered[$name] ?? null;
            $e = $snapshot[$name] ?? null;
            $bj = is_array($d['block_json'] ?? null) ? $d['block_json'] : null;
            $ns = (string) strstr($name, '/', true);

            $in = [];
            if ($s !== null) {
                $in[] = 'server';
            }
            if ($e !== null) {
                $in[] = 'editor';
            }
            if ($bj !== null || (!empty($s['from_block_json']) && !str_starts_with($name, 'core/'))) {
                $in[] = 'block_json';
            }
            if ($d !== null && in_array('js_scan', (array) ($d['found_in'] ?? []), true)) {
                $in[] = 'js_scan';
            }

            $pick = static function (string $key) use ($e, $s, $bj) {
                foreach ([$e, $s, $bj] as $layer) {
                    if ($layer !== null && isset($layer[$key]) && $layer[$key] !== null && $layer[$key] !== []) {
                        return $layer[$key];
                    }
                }
                return null;
            };

            if ($e !== null) {
                $status = $fresh ? ($e['inserter'] === false ? 'editor_only_hidden' : 'editor_verified') : 'editor_stale';
            } elseif ($s !== null) {
                if ($fresh) {
                    $status = 'server_only_not_in_editor';
                } elseif (!empty($s['server_stub_suspect']) || isset($clientNs[$ns])) {
                    $status = 'server_stub_suspect';
                } else {
                    $status = 'server_only';
                }
            } else {
                $status = $fresh ? 'client_only_not_captured' : 'client_only_unverified';
            }
            // A core or block.json registration is what the editor bootstraps from, so a server-only or stale
            // row of one is still trustworthy; everything else needs the editor (spec §4.4).
            $trustedServer = $s !== null && (str_starts_with($name, 'core/') || !empty($s['from_block_json']));
            // editor_only_hidden is a fresh editor capture too (inserter: false, e.g. advgb/tab, used as a child).
            $verify = !(in_array($status, ['editor_verified', 'editor_only_hidden'], true)
                || (in_array($status, ['server_only', 'editor_stale'], true) && $trustedServer));

            $parent = null;
            $parentFrom = null;
            foreach (['editor' => $e, 'server' => $s, 'block_json' => $bj] as $from => $layer) {
                if (is_array($layer) && !empty($layer['parent'])) {
                    [$parent, $parentFrom] = [$layer['parent'], $from];
                    break;
                }
            }
            if ($parent === null && !empty($d['parent_hint'])) {
                [$parent, $parentFrom] = [$d['parent_hint'], 'js_scan'];
            }
            $row = [
                'name' => $name,
                'title' => (string) ($pick('title') ?? $name),
                'category' => $pick('category'),
                'description' => (string) ($s['description'] ?? ''),
                'keywords' => $s['keywords'] ?? [],
                'icon' => $s['icon'] ?? null,
                'attributes' => $e !== null ? ($e['attributes'] ?? []) : ($s !== null ? ($s['attributes'] ?? []) : ($bj['attributes'] ?? null)),
                'attributes_from' => $e !== null ? 'editor' : ($s !== null ? 'server' : ($bj !== null ? 'block_json' : null)),
                'supports' => $pick('supports') ?? [],
                'parent' => $parent,
                'parent_from' => $parentFrom,
                'ancestor' => $pick('ancestor'),
                'allowed_blocks' => $pick('allowed_blocks'),
                'uses_context' => $pick('uses_context'),
                'provides_context' => $pick('provides_context'),
                'styles' => $e['styles'] ?? ($s['styles'] ?? []),
                'variations' => $e['variations'] ?? ($s['variations'] ?? []),
                'inserter' => $e !== null ? $e['inserter'] !== false : ($s !== null ? (bool) $s['inserter'] : (($bj['supports']['inserter'] ?? true) !== false)),
                'is_dynamic' => $s !== null ? (bool) $s['is_dynamic'] : null,
                'registered_in' => $in,
                'origin' => $d['origin'] ?? null,
                'schema_status' => $status,
                'verify_in_editor' => $verify,
                'sample_markup' => $e['sample_markup'] ?? null,
                'sample_with_children' => $e['sample_with_children'] ?? null,
                'deprecations' => $e['deprecations'] ?? null,
            ];
            if ($s !== null && $e !== null) {
                $row['attribute_diff'] = self::attributeDiff((array) ($s['attributes'] ?? []), (array) ($e['attributes'] ?? []));
            }
            $rows[$name] = $row;
        }
        return $rows;
    }

    /**
     * Server versus editor attributes: names only one side has, and types that differ (each list ≤ DIFF_CAP,
     * then "+N more").
     *
     * @param array<string,array<string,mixed>> $server
     * @param array<string,array<string,mixed>> $editor
     * @return array{server_only:list<string>,editor_only:list<string>,type_mismatch:list<array<string,mixed>|string>}
     */
    public static function attributeDiff(array $server, array $editor): array
    {
        // WP_Block_Type::GLOBAL_ATTRIBUTES (lock, metadata; class-wp-block-type.php:282, 7.1.5) are on every
        // server type, and the editor adds them to every type too (block-editor hooks lock.js / metadata.js).
        $serverOnly = array_values(array_diff(array_keys($server), array_keys($editor), self::GLOBAL_ATTRIBUTES));
        $editorOnly = array_values(array_diff(array_keys($editor), array_keys($server)));
        $mismatch = [];
        foreach (array_intersect_key($server, $editor) as $name => $a) {
            $st = $a['type'] ?? null;
            $et = $editor[$name]['type'] ?? null;
            if ($st !== null && $et !== null && $st !== $et) {
                $mismatch[] = ['name' => (string) $name, 'server' => $st, 'editor' => $et];
            }
        }
        sort($serverOnly, SORT_STRING);
        sort($editorOnly, SORT_STRING);
        return [
            'server_only' => self::cap($serverOnly),
            'editor_only' => self::cap($editorOnly),
            'type_mismatch' => self::cap($mismatch),
        ];
    }

    /**
     * @param list<mixed> $list
     * @return list<mixed>
     */
    private static function cap(array $list): array
    {
        if (count($list) <= self::DIFF_CAP) {
            return $list;
        }
        $more = count($list) - self::DIFF_CAP;
        $list = array_slice($list, 0, self::DIFF_CAP);
        $list[] = '+' . $more . ' more';
        return $list;
    }

    // --------------------------------------------------------------- response

    /**
     * The list response (spec §4.5, §4.6) over merged rows.
     *
     * @param array<string,array<string,mixed>> $merged
     * @param array<string,mixed> $args category, search, name, include_children, detail, limit, offset
     * @param array<string,mixed> $snapshotInfo {status, captured_at, captured_by, post_type, block_count}
     * @param array<string,mixed> $discoveryInfo {status, truncated}
     * @param array<string,array<string,mixed>> $extra extra facts per name merged into each row (engine facts)
     * @return array<string,mixed>
     */
    public static function respond(array $merged, array $args, array $snapshotInfo, array $discoveryInfo, array $extra = []): array
    {
        $category = self::argString($args, 'category');
        $search = strtolower((string) self::argString($args, 'search'));
        $name = self::argString($args, 'name');
        $children = self::argBool($args, 'include_children');
        $detail = self::argString($args, 'detail');
        if (!in_array($detail, ['summary', 'full'], true)) {
            $detail = ($name !== null || $search !== '') ? 'full' : 'summary';
        }
        $limit = isset($args['limit']) && is_numeric($args['limit']) ? max(1, min(self::MAX_LIMIT, (int) $args['limit'])) : self::DEFAULT_LIMIT;
        $offset = isset($args['offset']) && is_numeric($args['offset']) ? max(0, (int) $args['offset']) : 0;

        $match = [];
        foreach ($merged as $n => $row) {
            if ($name !== null) {
                $isChild = $children && (in_array($name, (array) ($row['parent'] ?? []), true) || in_array($name, (array) ($row['ancestor'] ?? []), true));
                if ($n !== $name && !$isChild) {
                    continue;
                }
            }
            if ($category !== null && ($row['category'] ?? null) !== $category) {
                continue;
            }
            if ($search !== '' && strpos(strtolower($n . ' ' . (string) ($row['title'] ?? '')), $search) === false) {
                continue;
            }
            $match[$n] = $row;
        }
        if ($name !== null && isset($match[$name])) {
            $match = [$name => $match[$name]] + $match; // the block asked for first, then its children
        }

        $incomplete = [];
        foreach ($merged as $n => $row) {
            if (in_array($row['schema_status'], self::INCOMPLETE, true)) {
                $incomplete[(string) strstr($n, '/', true)] = true;
            }
        }
        $incomplete = array_keys($incomplete);
        sort($incomplete, SORT_STRING);

        $page = array_slice(array_values($match), $offset, $limit);
        $out = [];
        foreach ($page as $row) {
            $out[] = self::shape($row + ($extra[$row['name']] ?? []), $detail);
        }

        return [
            'success' => true,
            'block_types' => $out,
            'total' => count($match),
            'offset' => $offset,
            'limit' => $limit,
            'detail' => $detail,
            'schema' => [
                'complete' => $incomplete === [] && empty($discoveryInfo['truncated']),
                'snapshot' => $snapshotInfo,
                'discovery' => $discoveryInfo,
                'incomplete_namespaces' => $incomplete,
                'message' => self::message($incomplete, (string) ($snapshotInfo['status'] ?? 'missing')),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shape(array $row, string $detail): array
    {
        if ($detail === 'full') {
            foreach (['sample_markup', 'sample_with_children', 'deprecations', 'origin', 'icon'] as $k) {
                if (($row[$k] ?? null) === null) {
                    unset($row[$k]);
                }
            }
            if (is_array($row['attributes'] ?? null)) {
                $row['attributes'] = (object) $row['attributes'];
            }
            if (is_array($row['supports'] ?? null)) {
                $row['supports'] = (object) $row['supports'];
            }
            return $row;
        }
        $attrs = null;
        if (is_array($row['attributes'] ?? null)) {
            $attrs = [];
            foreach ($row['attributes'] as $k => $a) {
                $attrs[$k] = $a['type'] ?? null;
            }
            $attrs = (object) $attrs;
        }
        $keep = ['name', 'title', 'category', 'parent', 'ancestor', 'inserter', 'is_dynamic', 'registered_in', 'schema_status', 'verify_in_editor',
            'save', 'markup_path', 'generator_proven', 'render'];
        $out = [];
        foreach ($keep as $k) {
            if (array_key_exists($k, $row)) {
                $out[$k] = $row[$k];
            }
        }
        $out['attributes'] = $attrs;
        $out['has_sample_markup'] = ($row['sample_markup'] ?? null) !== null;
        return $out;
    }

    /** @param list<string> $incomplete */
    public static function message(array $incomplete, string $snapshotStatus): string
    {
        $parts = [];
        if ($incomplete !== []) {
            $list = implode(', ', array_map(static fn (string $ns): string => $ns . '/*', array_slice($incomplete, 0, 10)));
            $parts[] = "Block schemas for {$list} come from the server registry or a file scan only, and may not match what the editor uses (the plugin registers blocks in JavaScript).";
        }
        if ($snapshotStatus !== 'fresh') {
            $parts[] = $snapshotStatus === 'stale'
                ? 'The editor snapshot is from before the last plugin, theme or core change; it is refreshed the next time an administrator opens the block editor.'
                : 'No editor snapshot yet: it is captured the next time an administrator opens the block editor.';
        }
        if ($parts === []) {
            return 'Block schemas match the block editor (captured from wp.blocks.getBlockTypes()).';
        }
        $parts[] = 'For blocks with verify_in_editor true, call gutenberg_list_block_types(name=…, include_children=true), copy sample_markup when present, and run gutenberg_validate_blocks before telling the user the page is done.';
        return implode(' ', $parts);
    }

    /** Tags stripped from an untrusted title (wp_strip_all_tags when WordPress is loaded). */
    private static function plain(string $s): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback only when WordPress is not loaded (unit tests); wp_strip_all_tags is used otherwise.
        return function_exists('wp_strip_all_tags') ? wp_strip_all_tags($s) : trim(strip_tags($s));
    }

    /** @param array<string,mixed> $args */
    private static function argString(array $args, string $key): ?string
    {
        $v = $args[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** @param array<string,mixed> $args */
    private static function argBool(array $args, string $key): bool
    {
        $v = $args[$key] ?? false;
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

    // -------------------------------------------------------------- WP glue

    /**
     * Everything the merge needs, read from WordPress.
     *
     * @param bool $scan run the static discovery when it is not cached (false on write paths)
     * @return array{merged:array<string,array<string,mixed>>,snapshot:array<string,mixed>,discovery:array<string,mixed>,fingerprint:string}
     */
    public static function load(bool $scan = true): array
    {
        $fingerprint = self::fingerprint();
        $snap = self::loadSnapshot();
        $status = self::snapshotStatus($snap['meta'] ?? null, $fingerprint, time());
        $discovery = BlockDiscovery::cached($fingerprint, $scan);
        $merged = self::merge(self::serverRows(), $discovery['names'] ?? null, $snap['blocks'] ?? null, $status);
        $meta = $snap['meta'] ?? (get_option(self::META_OPTION, null) ?: []);

        $snapshotInfo = ['status' => $status];
        if (is_array($meta)) {
            foreach (['captured_at', 'captured_by', 'block_count'] as $k) {
                if (isset($meta[$k])) {
                    $snapshotInfo[$k] = $meta[$k];
                }
            }
            if (isset($meta['context']['post_type'])) {
                $snapshotInfo['post_type'] = $meta['context']['post_type'];
            }
            if (isset($meta['last_error']['code'])) {
                $snapshotInfo['last_error'] = $meta['last_error']['code'];
            }
        }
        $discoveryInfo = $discovery === null
            ? ['status' => 'not_scanned', 'truncated' => false]
            : ['status' => 'scanned', 'truncated' => (bool) ($discovery['truncated'] ?? false), 'files' => (int) ($discovery['files'] ?? 0)];

        return ['merged' => $merged, 'snapshot' => $snapshotInfo, 'discovery' => $discoveryInfo, 'fingerprint' => $fingerprint];
    }

    /**
     * The gutenberg_list_block_types response.
     *
     * @param array<string,mixed> $args
     * @param array<string,array<string,mixed>> $extra
     * @return array<string,mixed>
     */
    public static function listBlockTypes(array $args, array $extra = []): array
    {
        $all = self::load(true);
        return self::respond($all['merged'], $args, $all['snapshot'], $all['discovery'], $extra);
    }
}

