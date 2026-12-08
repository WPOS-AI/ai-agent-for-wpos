<?php
/**
 * gb_blocks and gb_schema: the registered block types with attributes (source/selector), supports →
 * style schema, styles, variations, save kind, markup path and generator coverage (02 §4).
 *
 * Facts and where they come from (WordPress 7.1.5 unless marked):
 * - Types: WP_Block_Type_Registry::get_all_registered() (wp-includes/class-wp-block-type-registry.php). The
 *   registered `attributes` already carry the attributes WordPress adds to every type
 *   (WP_Block_Type::GLOBAL_ATTRIBUTES `lock`, `metadata`, class-wp-block-type.php:282) and those the block
 *   supports add (`WP_Block_Supports::register_attributes()`, class-wp-block-supports.php:169: `style`,
 *   `backgroundColor`, `className`, ...); `source`/`selector`/`attribute`/`query` are as in block.json.
 * - Fingerprint (02 §4): first 16 hex of sha256(canonical_json({attributes, supports, parent, ancestor,
 *   allowedBlocks, styles, selectors})) over the block's **block.json metadata** (missing `attributes` and
 *   `styles` as `[]`, the others as null), which is what `reference/wp-7.1.5-core-blocks.json` records. The
 *   registered type is not that shape (see above), so the metadata is rebuilt: core blocks registered
 *   from core's own metadata use `wp-includes/blocks/blocks-json.php` (blocks/index.php:46), every other
 *   type has the attributes the supports and core add removed again. Recomputing the reference this way on
 *   7.1.5 gives 115 of 115. `Markup\Fingerprint::of()` (GB-GEN-PROOF) takes over once built.
 * - save / markup_path (02 §1, §4): `save` comes from an oracle record for (block, fingerprint): the core
 *   blocks' record is `Markup\CoreSave` (the 7.1.5 JavaScript's save(), P3-M 61), used only when the
 *   registered type has the recorded fingerprint (a save() recorded as `none` also when a filter only changed
 *   the supports, see saveRecord()). Otherwise blocks the editor itself registers with
 *   ServerSideRender and no save (`supports.autoRegister` with a render callback,
 *   `_wp_enqueue_auto_register_blocks`, blocks.php:3299, 7.0) are `none`, and every other block `unknown`
 *   until GB-ORACLE-CI. `none` and `inner_only` are `markup_path: dynamic`. A render callback alone
 *   is not "dynamic" (core/image has one and saves markup). `render` reports the server render
 *   (`callback`, or `file` for block.json `render`, blocks.php:629).
 * - generator_proven: `Markup\Fingerprint::proven(block, fingerprint, block library version)`, the committed
 *   oracle proofs of each recorded release (GB-GEN-PROOF, reference/proofs-<wordpress>.json).
 * - Block styles: the type's `styles` plus WP_Block_Styles_Registry (register_block_style); variations:
 *   WP_Block_Type::get_variations() (variation_callback, 6.5).
 * - Bindable attributes: BindingSources (get_block_bindings_supported_attributes, 6.9).
 *
 * Owner: GB-CATALOG. Spec: 02 §4, §6, 03 §1.
 *
 * @package WPOS\GutenbergEngine\Catalog
 */

namespace WPOS\GutenbergEngine\Catalog;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Markup\Core\Layout;
use WPOS\GutenbergEngine\Markup\Core\Media;
use WPOS\GutenbergEngine\Markup\Core\Text;
use WPOS\GutenbergEngine\Markup\CoreSave;
use WPOS\GutenbergEngine\Markup\Fingerprint;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class BlockRegistry
{
    /** Block supports → the attributes they let a block carry (wp-includes/block-supports/*.php, 7.1.5). */
    private const STYLE_ROWS = [
        // colors.php:4 wp_register_colors_support / :70 wp_apply_colors_support
        ['color.text', 'textColor', 'style.color.text', 'color'],
        ['color.background', 'backgroundColor', 'style.color.background', 'color'],
        ['color.gradients', 'gradient', 'style.color.gradient', 'gradient'],
        // elements.php:164 (link, heading, button element colours; render time)
        ['color.link', null, 'style.elements.link.color.text', 'color'],
        ['color.heading', null, 'style.elements.heading.color', 'color'],
        ['color.button', null, 'style.elements.button.color', 'color'],
        // background.php:57
        ['background.backgroundImage', null, 'style.background.backgroundImage', null],
        ['background.backgroundSize', null, 'style.background.backgroundSize', null],
        ['background.gradient', null, 'style.background.gradient', 'gradient'],
        // typography.php:20 (experimental keys as PHP reads them; the stabilized names are accepted too)
        ['typography.fontSize', 'fontSize', 'style.typography.fontSize', 'font-size'],
        ['typography.__experimentalFontFamily|typography.fontFamily', 'fontFamily', 'style.typography.fontFamily', 'font-family'],
        ['typography.__experimentalFontStyle|typography.fontStyle', null, 'style.typography.fontStyle', null],
        ['typography.__experimentalFontWeight|typography.fontWeight', null, 'style.typography.fontWeight', null],
        ['typography.__experimentalLetterSpacing|typography.letterSpacing', null, 'style.typography.letterSpacing', null],
        ['typography.lineHeight', null, 'style.typography.lineHeight', null],
        ['typography.textAlign', null, 'style.typography.textAlign', null],
        ['typography.textColumns', null, 'style.typography.textColumns', null],
        ['typography.__experimentalTextDecoration|typography.textDecoration', null, 'style.typography.textDecoration', null],
        ['typography.__experimentalTextTransform|typography.textTransform', null, 'style.typography.textTransform', null],
        ['typography.textIndent', null, 'style.typography.textIndent', null],
        ['typography.__experimentalWritingMode|typography.writingMode', null, 'style.typography.writingMode', null],
        // spacing.php:53, layout.php:1163
        ['spacing.padding', null, 'style.spacing.padding', 'spacing'],
        ['spacing.margin', null, 'style.spacing.margin', 'spacing'],
        ['spacing.blockGap', null, 'style.spacing.blockGap', 'spacing'],
        // border.php:25 (__experimentalBorder; `border` is the stabilized name)
        ['__experimentalBorder.color|border.color', 'borderColor', 'style.border.color', 'color'],
        ['__experimentalBorder.radius|border.radius', null, 'style.border.radius', null],
        ['__experimentalBorder.style|border.style', null, 'style.border.style', null],
        ['__experimentalBorder.width|border.width', null, 'style.border.width', null],
        // shadow.php:18
        ['shadow', null, 'style.shadow', 'shadow'],
        // dimensions.php:66, :123
        ['dimensions.minHeight', null, 'style.dimensions.minHeight', null],
        ['dimensions.minWidth', null, 'style.dimensions.minWidth', null],
        ['dimensions.height', null, 'style.dimensions.height', null],
        ['dimensions.width', null, 'style.dimensions.width', null],
        ['dimensions.aspectRatio', null, 'style.dimensions.aspectRatio', null],
        // position.php:17
        ['position.sticky|position.fixed', null, 'style.position', null],
        // class-wp-duotone.php:937
        ['filter.duotone', null, 'style.color.duotone', 'duotone'],
        // layout.php:456
        ['layout|__experimentalLayout', 'layout', null, null],
        // align.php:18, anchor.php:18, aria-label.php:18, custom-classname.php:18 (default on)
        ['align', 'align', null, null],
        ['anchor', 'anchor', null, null],
        ['ariaLabel', 'ariaLabel', null, null],
    ];

    /** Supports whose absence means "on" (block_has_support( …, true )). */
    private const DEFAULT_ON = ['customClassName' => true, 'customCSS' => true, 'visibility' => true, 'inserter' => true, 'lock' => true, 'renaming' => true];

    /** @var array<string,array<string,mixed>> per-request facts by block name */
    private array $facts = [];

    private ?string $library = null;

    /** @var array<string,array<string,mixed>>|null core block.json metadata by name */
    private static ?array $coreMetadata = null;

    public function __construct(
        private readonly BindingSources $bindings = new BindingSources(),
        private readonly Fingerprint $fingerprints = new Fingerprint(),
    ) {
    }

    /**
     * The gb_blocks result.
     *
     * @param array<string,mixed> $in schema-valid gb_blocks input (defaults applied)
     * @return array{total:int,blocks:list<array<string,mixed>>}
     */
    public function blocks(array $in): array
    {
        $search = strtolower(trim((string) ($in['search'] ?? '')));
        $category = isset($in['category']) ? (string) $in['category'] : null;
        $namespace = isset($in['namespace']) ? (string) $in['namespace'] : null;
        $path = (string) ($in['markup_path'] ?? 'any');
        $hidden = !empty($in['include_hidden']);
        $page = max(1, (int) ($in['page'] ?? 1));
        $perPage = max(1, min(500, (int) ($in['per_page'] ?? 100)));

        $rows = [];
        foreach ($this->registered() as $name => $type) {
            $facts = $this->facts($type);
            if (!$hidden && !$facts['inserter']) {
                continue;
            }
            if ($namespace !== null && strstr($name, '/', true) !== $namespace) {
                continue;
            }
            if ($category !== null && $facts['category'] !== $category) {
                continue;
            }
            if ($path !== 'any' && $facts['markup_path'] !== $path) {
                continue;
            }
            if ($search !== '' && !$this->matches($type, $search)) {
                continue;
            }
            $rows[] = [
                'name' => $name,
                'title' => $facts['title'],
                'category' => $facts['category'],
                'parent' => $facts['parent'],
                'ancestor' => $facts['ancestor'],
                'allowed_blocks' => $facts['allowed_blocks'],
                'save' => $facts['save'],
                'markup_path' => $facts['markup_path'],
                'generator_proven' => $facts['generator_proven'],
                'inserter' => $facts['inserter'],
                'render' => $facts['render'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [
            'total' => count($rows),
            'page' => $page,
            'per_page' => $perPage,
            'blocks' => array_slice($rows, ($page - 1) * $perPage, $perPage),
        ];
    }

    /**
     * The gb_schema result for one block type (gb_unknown_type when unregistered).
     *
     * @return array<string,mixed>
     */
    public function schema(string $block): array
    {
        $type = $this->registered()[$block] ?? null;
        if ($type === null) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_TYPE, ['name' => $block]);
        }
        $facts = $this->facts($type);
        $supports = is_array($type->supports) ? $type->supports : [];

        return [
            'name' => $block,
            'title' => $facts['title'],
            'description' => (string) ($type->description ?? ''),
            'category' => $facts['category'],
            'keywords' => array_values(array_map('strval', (array) ($type->keywords ?? []))),
            'api_version' => (int) ($type->api_version ?? 1),
            'attributes' => self::object((array) ($type->attributes ?? [])),
            'sourced' => array_values(array_keys(array_filter(
                (array) ($type->attributes ?? []),
                static fn ($a): bool => is_array($a) && in_array($a['source'] ?? null, Sourcing::SOURCES, true)
            ))),
            'supports' => self::object($supports),
            'style_schema' => self::styleSchema($block, $supports, self::stateContext()),
            'styles' => $this->styles($type),
            'variations' => $this->variations($type),
            'parent' => $facts['parent'],
            'ancestor' => $facts['ancestor'],
            'allowed_blocks' => $facts['allowed_blocks'],
            'uses_context' => array_values(array_map('strval', (array) ($type->uses_context ?? []))),
            'provides_context' => self::object((array) ($type->provides_context ?? [])),
            'bindable' => $this->bindings->supportedAttributes($block),
            'save' => $facts['save'],
            'markup_path' => $facts['markup_path'],
            'render' => $facts['render'],
            'generator' => $facts['generator'],
            'fingerprint' => $facts['fingerprint'],
            'generator_proven' => $facts['generator_proven'],
            'block_library' => $this->blockLibraryVersion(),
            'example' => self::object(is_array($type->example ?? null) ? $type->example : []),
        ];
    }

    /**
     * Catalogue facts of one registered type (save, markup_path, fingerprint, ...), or null.
     *
     * @return array{name:string,title:string,category:?string,parent:?array,ancestor:?array,allowed_blocks:?array,save:string,markup_path:string,render:?string,generator:bool,fingerprint:string,generator_proven:bool,inserter:bool}|null
     */
    public function type(string $name): ?array
    {
        $type = $this->registered()[$name] ?? null;
        return $type === null ? null : $this->facts($type);
    }

    /**
     * Block names a PHP generator covers (02 §3, the Markup\Core\* BLOCKS tables).
     *
     * @return list<string>
     */
    public static function generatorBlocks(): array
    {
        $all = array_merge((new Text())->blocks(), (new Layout())->blocks(), (new Media())->blocks());
        $all = array_values(array_unique($all));
        sort($all, SORT_STRING);
        return $all;
    }

    /**
     * The wp-block-library script version (02 §4): Fingerprint's, or the registered script's.
     */
    public function blockLibraryVersion(): string
    {
        if ($this->library !== null) {
            return $this->library;
        }
        try {
            return $this->library = $this->fingerprints->blockLibraryVersion();
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        // wp-includes/script-loader.php wp_default_packages_scripts() registers wp-block-library with the
        // version from wp-includes/assets/script-loader-packages.php (826956a445520f55109c in 7.1.5).
        $ver = '';
        if (function_exists('wp_scripts')) {
            $script = wp_scripts()->registered['wp-block-library'] ?? null;
            $ver = is_object($script) && is_string($script->ver ?? null) ? $script->ver : '';
        }
        return $this->library = $ver;
    }

    /**
     * The fingerprint of a block.json-shaped metadata array (02 §4): first 16 hex of
     * sha256(canonical_json({attributes, supports, parent, ancestor, allowedBlocks, styles, selectors})),
     * missing `attributes`/`styles` as [], the others as null (the reference file's convention).
     *
     * @param array<string,mixed> $metadata
     */
    public static function fingerprintOf(array $metadata): string
    {
        $shape = [
            'attributes' => $metadata['attributes'] ?? [],
            'supports' => $metadata['supports'] ?? null,
            'parent' => $metadata['parent'] ?? null,
            'ancestor' => $metadata['ancestor'] ?? null,
            'allowedBlocks' => $metadata['allowedBlocks'] ?? null,
            'styles' => $metadata['styles'] ?? [],
            'selectors' => $metadata['selectors'] ?? null,
        ];
        return substr(hash('sha256', (new BaseHash())->canonicalJson($shape)), 0, BaseHash::LENGTH);
    }

    /**
     * The style schema a block's supports allow (02 §6.2–§6.5): which attributes and attrs.style paths it may
     * carry, the responsive and pseudo states, custom CSS and section-style classes.
     *
     * @param array<string,mixed> $supports
     * @param array{responsive:array<string,string>,pseudo:array<string,list<string>>,custom_css:bool,edit_css:bool,visibility:bool} $ctx
     * @return array<string,mixed>
     */
    public static function styleSchema(string $block, array $supports, array $ctx): array
    {
        $props = [];
        foreach (self::STYLE_ROWS as [$keys, $attr, $style, $preset]) {
            $support = null;
            foreach (explode('|', $keys) as $key) {
                if (self::supportOn($supports, $key)) {
                    $support = $key;
                    break;
                }
            }
            if ($support === null) {
                continue;
            }
            $row = ['support' => $support];
            if ($attr !== null) {
                $row['attribute'] = $attr;
            }
            if ($style !== null) {
                $row['style'] = $style;
            }
            if ($preset !== null) {
                $row['preset'] = $preset;
                $row['preset_ref'] = 'var:preset|' . $preset . '|<slug>';
            }
            $row['serialized'] = !self::skipsSerialization($supports, $support);
            $props[] = $row;
        }
        if ($align = self::supportValue($supports, 'align')) {
            foreach ($props as &$row) {
                if ($row['support'] === 'align') {
                    $row['values'] = is_array($align) ? array_values($align) : ['left', 'center', 'right', 'wide', 'full'];
                }
            }
            unset($row);
        }

        $pseudo = $ctx['pseudo'][$block] ?? [];
        $out = [
            'properties' => $props,
            'class_name' => self::supportOn($supports, 'customClassName', true),
            'states' => [
                // block-supports/states.php (7.1): every block; media queries from settings.viewport.
                'responsive' => $ctx['responsive'] === [] ? [] : array_map(
                    static fn (string $state, string $query): array => ['state' => $state, 'path' => 'style.' . $state, 'media' => $query],
                    array_keys($ctx['responsive']),
                    array_values($ctx['responsive'])
                ),
                // WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS (7.1.5: core/button, core/navigation-link).
                'pseudo' => $pseudo,
            ],
            'custom_css' => [
                // block-supports/custom-css.php:48 (7.0); stripped on save without edit_css (:195, :303).
                'supported' => $ctx['custom_css'] && self::supportOn($supports, 'customCSS', true),
                'path' => 'style.css',
                'capability' => 'edit_css',
                'stripped_for_acting_user' => $ctx['custom_css'] && !$ctx['edit_css'],
            ],
            // block-supports/block-visibility.php (6.9): metadata.blockVisibility.
            'visibility' => [
                'supported' => $ctx['visibility'] && self::supportOn($supports, 'visibility', true),
                'path' => 'metadata.blockVisibility',
            ],
        ];
        return $out;
    }

    // -----------------------------------------------------------------
    // Facts
    // -----------------------------------------------------------------

    /** @return array<string,\WP_Block_Type> */
    private function registered(): array
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return [];
        }
        $all = \WP_Block_Type_Registry::get_instance()->get_all_registered();
        return array_filter(is_array($all) ? $all : [], static fn ($t): bool => $t instanceof \WP_Block_Type);
    }

    /** @return array<string,mixed> */
    private function facts(\WP_Block_Type $type): array
    {
        $name = (string) $type->name;
        if (isset($this->facts[$name])) {
            return $this->facts[$name];
        }
        $supports = is_array($type->supports) ? $type->supports : [];
        $metadata = self::metadata($type);
        $fingerprint = $this->fingerprint($metadata);
        $generator = in_array($name, self::generatorBlocks(), true);
        $proven = $generator && $this->proven($name, $fingerprint);
        $save = $this->saveRecord($type, $fingerprint, $metadata);
        $path = in_array($save, ['none', 'inner_only'], true) ? 'dynamic' : ($proven ? 'generator' : 'materializer');

        return $this->facts[$name] = [
            'name' => $name,
            'title' => (string) ($type->title ?: $name),
            'category' => is_string($type->category) && $type->category !== '' ? $type->category : null,
            'parent' => self::listOrNull($type->parent ?? null),
            'ancestor' => self::listOrNull($type->ancestor ?? null),
            'allowed_blocks' => self::listOrNull($type->allowed_blocks ?? null),
            'save' => $save,
            'markup_path' => $path,
            'render' => self::render($type),
            'generator' => $generator,
            'fingerprint' => $fingerprint,
            'generator_proven' => $proven,
            'inserter' => self::supportOn($supports, 'inserter', true),
        ];
    }

    private function fingerprint(array $metadata): string
    {
        try {
            return Fingerprint::of($metadata);
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        return self::fingerprintOf($metadata);
    }

    private function proven(string $name, string $fingerprint): bool
    {
        try {
            return $this->fingerprints->proven($name, $fingerprint, $this->blockLibraryVersion());
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
            // No proof data before GB-GEN-PROOF: nothing is proven (02 §3).
            return false;
        }
    }

    /**
     * The block.json-shaped metadata of a registered type (see the class doc).
     *
     * @return array<string,mixed>
     */
    private static function metadata(\WP_Block_Type $type): array
    {
        $registered = is_array($type->attributes) ? $type->attributes : [];
        $supports = $type->supports;
        $core = self::coreMetadata()[(string) $type->name] ?? null;
        $attributes = null;
        if ($core !== null && ($core['supports'] ?? null) == $supports) {
            $coreAttrs = is_array($core['attributes'] ?? null) ? $core['attributes'] : [];
            $consistent = true;
            foreach ($coreAttrs as $k => $schema) {
                if (!isset($registered[$k]) || $registered[$k] != $schema) {
                    $consistent = false;
                    break;
                }
            }
            if ($consistent) {
                $attributes = $coreAttrs;
            }
        }
        if ($attributes === null) {
            $attributes = $registered;
            foreach (self::injected($type) as $k => $schema) {
                if (isset($attributes[$k]) && $attributes[$k] == $schema) {
                    unset($attributes[$k]);
                }
            }
        }
        $selectors = is_array($type->selectors ?? null) && $type->selectors !== [] ? $type->selectors : null;

        return [
            'attributes' => $attributes,
            'supports' => $supports,
            'parent' => $type->parent ?? null,
            'ancestor' => $type->ancestor ?? null,
            'allowedBlocks' => $type->allowed_blocks ?? null,
            'styles' => is_array($type->styles ?? null) ? $type->styles : [],
            'selectors' => $selectors,
        ];
    }

    /**
     * The attributes core and the block supports add to $type: WP_Block_Type::GLOBAL_ATTRIBUTES and what
     * each support's register_attribute callback adds to an attribute-less copy of the type
     * (class-wp-block-supports.php:169; the callbacks are kept in the private $block_supports).
     *
     * @return array<string,mixed>
     */
    private static function injected(\WP_Block_Type $type): array
    {
        $out = defined('\WP_Block_Type::GLOBAL_ATTRIBUTES') ? \WP_Block_Type::GLOBAL_ATTRIBUTES : [];
        if (!class_exists('\WP_Block_Supports')) {
            return $out;
        }
        try {
            $prop = new \ReflectionProperty(\WP_Block_Supports::class, 'block_supports');
            $supports = (array) $prop->getValue(\WP_Block_Supports::get_instance());
        } catch (\ReflectionException $e) {
            return $out;
        }
        $probe = clone $type;
        $probe->attributes = [];
        foreach ($supports as $config) {
            if (isset($config['register_attribute']) && is_callable($config['register_attribute'])) {
                call_user_func($config['register_attribute'], $probe);
            }
        }
        return (array) $probe->attributes + $out;
    }

    /** @return array<string,array<string,mixed>> */
    private static function coreMetadata(): array
    {
        if (self::$coreMetadata !== null) {
            return self::$coreMetadata;
        }
        self::$coreMetadata = [];
        // wp-includes/blocks/index.php:46: core registers its blocks from this generated metadata file.
        $file = defined('ABSPATH') && defined('WPINC') ? ABSPATH . WPINC . '/blocks/blocks-json.php' : '';
        if ($file !== '' && is_readable($file)) {
            $all = require $file;
            foreach (is_array($all) ? $all : [] as $meta) {
                if (is_array($meta) && isset($meta['name'])) {
                    self::$coreMetadata[(string) $meta['name']] = $meta;
                }
            }
        }
        return self::$coreMetadata;
    }

    /**
     * What save() returns, from records (02 §4). The only record before the oracle: blocks auto-registered
     * in the editor with ServerSideRender and no save (blocks.php:3299 _wp_enqueue_auto_register_blocks, 7.0).
     *
     * @param array<string,mixed> $metadata the block.json-shaped metadata of $type (self::metadata())
     */
    private function saveRecord(\WP_Block_Type $type, string $fingerprint, array $metadata): string
    {
        // The recorded save() of the core block with this fingerprint (Markup\CoreSave, P3-M 61).
        $recorded = CoreSave::save((string) $type->name, $fingerprint);
        if ($recorded !== null) {
            return $recorded;
        }
        // A core block whose registration differs from its block.json only in `supports` (a block_type_metadata
        // or register_block_type_args filter: Ipsum, the WordPress 7.2 default theme, turns on ariaLabel for
        // core/search, so the attribute that support adds comes with it) still saves nothing when the release's
        // save() returns null: supports only add props to the element save() returns
        // (blocks.getSaveContent.extraProps), and there is none. Every block.json attribute must still be
        // registered as shipped, and parent, ancestor, allowedBlocks, styles and selectors must match the
        // record (the fingerprint). Any other save kind can change with supports, so it stays unknown.
        $core = self::coreMetadata()[(string) $type->name] ?? null;
        if ($core !== null && ($core['supports'] ?? null) != ($metadata['supports'] ?? null)) {
            $registered = is_array($type->attributes) ? $type->attributes : [];
            $coreAttrs = is_array($core['attributes'] ?? null) ? $core['attributes'] : [];
            $asShipped = true;
            foreach ($coreAttrs as $k => $schema) {
                if (!isset($registered[$k]) || $registered[$k] != $schema) {
                    $asShipped = false;
                    break;
                }
            }
            $shipped = $asShipped ? $this->fingerprint(['attributes' => $coreAttrs, 'supports' => $core['supports'] ?? null] + $metadata) : null;
            if ($shipped !== null && CoreSave::save((string) $type->name, $shipped) === CoreSave::NONE) {
                return CoreSave::NONE;
            }
        }
        $supports = is_array($type->supports) ? $type->supports : [];
        if (function_exists('_wp_enqueue_auto_register_blocks') && !empty($supports['autoRegister']) && !empty($type->render_callback)) {
            return 'none';
        }
        return 'unknown';
    }

    private static function render(\WP_Block_Type $type): ?string
    {
        $cb = $type->render_callback ?? null;
        if (empty($cb) || !is_callable($cb)) {
            return null;
        }
        if ($cb instanceof \Closure) {
            // blocks.php:629: a block.json `render` file becomes a closure over $template_path.
            $vars = (new \ReflectionFunction($cb))->getStaticVariables();
            if (array_key_exists('template_path', $vars)) {
                return 'file';
            }
        }
        return 'callback';
    }

    private function matches(\WP_Block_Type $type, string $search): bool
    {
        $hay = strtolower(implode(' ', array_merge(
            [(string) $type->name, (string) $type->title, (string) ($type->description ?? '')],
            array_map('strval', (array) ($type->keywords ?? []))
        )));
        return str_contains($hay, $search);
    }

    /** @return list<array<string,mixed>> */
    private function styles(\WP_Block_Type $type): array
    {
        $out = [];
        foreach ((array) ($type->styles ?? []) as $style) {
            if (is_array($style) && isset($style['name'])) {
                $out[(string) $style['name']] = ['name' => (string) $style['name'], 'label' => (string) ($style['label'] ?? $style['name']), 'is_default' => !empty($style['isDefault']), 'source' => 'block', 'has_style_data' => false];
            }
        }
        if (class_exists('\WP_Block_Styles_Registry')) {
            foreach ((array) \WP_Block_Styles_Registry::get_instance()->get_registered_styles_for_block((string) $type->name) as $name => $style) {
                $out[(string) $name] = [
                    'name' => (string) $name,
                    'label' => (string) ($style['label'] ?? $name),
                    'is_default' => !empty($style['is_default']),
                    'source' => 'registered',
                    'has_style_data' => !empty($style['style_data']),
                ];
            }
        }
        foreach ($out as &$row) {
            $row['class'] = 'is-style-' . $row['name'];
        }
        unset($row);
        return array_values($out);
    }

    /** @return list<array<string,mixed>> */
    private function variations(\WP_Block_Type $type): array
    {
        $all = method_exists($type, 'get_variations') ? $type->get_variations() : ($type->variations ?? []);
        $out = [];
        foreach ((array) $all as $v) {
            if (!is_array($v) || !isset($v['name'])) {
                continue;
            }
            $row = ['name' => (string) $v['name'], 'title' => (string) ($v['title'] ?? $v['name'])];
            foreach (['description', 'scope', 'isDefault', 'attributes', 'innerBlocks', 'isActive', 'keywords'] as $k) {
                if (array_key_exists($k, $v)) {
                    $row[$k === 'isDefault' ? 'is_default' : ($k === 'innerBlocks' ? 'inner_blocks' : ($k === 'isActive' ? 'is_active' : $k))] = $v[$k];
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The site's responsive states, pseudo states and custom-CSS facts for the style schema (all detected).
     *
     * @return array{responsive:array<string,string>,pseudo:array<string,list<string>>,custom_css:bool,edit_css:bool,visibility:bool}
     */
    public static function stateContext(): array
    {
        $responsive = [];
        $pseudo = [];
        if (class_exists('\WP_Theme_JSON')) {
            if (method_exists('\WP_Theme_JSON', 'get_viewport_media_queries') && function_exists('wp_render_block_states_support')) {
                // class-wp-theme-json.php:720 (7.1): media queries from settings.viewport.
                $viewport = function_exists('wp_get_global_settings') ? wp_get_global_settings(['viewport']) : null;
                $responsive = (array) \WP_Theme_JSON::get_viewport_media_queries($viewport);
                // class-wp-theme-json.php:664 VALID_BLOCK_PSEUDO_SELECTORS (7.1).
                if (defined('\WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS')) {
                    $pseudo = (array) \WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS;
                }
            }
        }
        return [
            'responsive' => array_map('strval', $responsive),
            'pseudo' => array_map(static fn ($l): array => array_values(array_map('strval', (array) $l)), $pseudo),
            'custom_css' => function_exists('wp_render_custom_css_support_styles'),
            'edit_css' => function_exists('current_user_can') && current_user_can('edit_css'),
            'visibility' => function_exists('wp_render_block_visibility_support'),
        ];
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /** block_has_support() semantics (wp-includes/blocks.php): on when the value is true or an array. */
    private static function supportOn(array $supports, string $path, bool $default = false): bool
    {
        $v = self::supportValue($supports, $path, $default);
        return $v === true || is_array($v);
    }

    /** @return mixed */
    private static function supportValue(array $supports, string $path, bool $default = false)
    {
        $node = $supports;
        $parts = explode('.', $path);
        foreach ($parts as $i => $part) {
            if (!is_array($node)) {
                // `color: true` turns on color.text / color.background (colors.php:9).
                return $node === true && $i === 1 && in_array($parts[0], ['color'], true) && in_array($part, ['text', 'background'], true);
            }
            if (!array_key_exists($part, $node)) {
                // An array `color` without a text/background key keeps them on (colors.php:11).
                if ($i === 1 && $parts[0] === 'color' && in_array($part, ['text', 'background'], true)) {
                    return true;
                }
                return $i === 0 ? (self::DEFAULT_ON[$part] ?? $default) : $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    /** wp_should_skip_block_supports_serialization() (block-supports/utils.php:23). */
    private static function skipsSerialization(array $supports, string $support): bool
    {
        $parts = explode('.', $support);
        $set = $parts[0];
        $feature = $parts[1] ?? null;
        $skip = $supports[$set]['__experimentalSkipSerialization'] ?? false;
        if (is_array($skip)) {
            return $feature !== null && in_array($feature, $skip, true);
        }
        return (bool) $skip;
    }

    private static function listOrNull($v): ?array
    {
        return is_array($v) ? array_values(array_map('strval', $v)) : null;
    }

    /** An array that encodes as a JSON object even when empty. */
    private static function object(array $v): array|\stdClass
    {
        return $v === [] ? new \stdClass() : $v;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
