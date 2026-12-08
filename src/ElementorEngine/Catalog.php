<?php
/**
 * el_widgets and el_schema (03 §1): the V3 catalogue and widget schemas
 * (Driver\V3\Schema) and the V4 ones (V4Driver list-widget-schemas /
 * get-widget-schemas, or get-widget-schema before Elementor 4.4), merged into
 * one list with a version per entry.
 *
 * Merge rules:
 * - V3 rows: SchemaBuilder::catalogue() as is (layout elements section,
 *   column, container first, then the V3 widgets; atomic widgets left out).
 *   Only the types SchemaBuilder can describe are listed, so every V3 row
 *   has an el_schema answer.
 * - V4 rows: the V4 entries of elementor/list-widget-schemas. That ability
 *   also lists a few V3 widgets (Widget_Context_Helper::V3_ALLOWLIST,
 *   Elementor 4.3.5 modules/mcp/abilities/utils/widget-context-helper.php:33);
 *   those stay V3 rows. A type listed by both drivers is a V4 row.
 * - When V4 is not available (V4Driver::available(), 02 §1) the V4 part is
 *   left out of el_widgets; el_schema of an atomic type answers el_v4_unavailable.
 * - search: one rule for every row, SchemaBuilder's: case-insensitive
 *   substring of the type, the title or a keyword (SchemaBuilder::matches).
 *   SchemaBuilder filters its own rows; V4 rows are matched here.
 * - Titles, categories and sources from Elementor's registry (add-on
 *   elements included) are cleaned like SchemaBuilder's (ControlModel::clean).
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Driver\V3\Schema\ControlModel;
use WPOS\ElementorEngine\Driver\V3\Schema\SchemaBuilder;
use WPOS\ElementorEngine\Driver\V4\V4Driver;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Catalog
{
    /** Elementor's code for an unknown widget type (get-widget-schema-ability.php: 4.3.5 :61, 4.4.3 :152). */
    private const V4_NOT_FOUND = 'elementor_not_found';

    /**
     * The V3 widgets elementor/list-widget-schemas lists besides the V4 ones
     * (Elementor 4.3.5 modules/mcp/abilities/utils/widget-context-helper.php:33
     * Widget_Context_Helper::V3_ALLOWLIST). Used only for an entry that carries
     * no version (the summary shape, list-widget-schemas-ability.php:72-80).
     */
    public const V3_ALLOWLIST = ['nav-menu', 'theme-post-content', 'theme-post-title', 'theme-post-featured-image', 'theme-post-excerpt', 'theme-archive-title'];

    /** @var array<string,\Closure> */
    private array $sources;

    /**
     * @param array<string,\Closure> $sources overrides of the data sources (unit tests):
     *   v3Catalogue fn(?string $search): list<array>, v3Schema fn(string $type): array,
     *   v4Available fn(): bool, v4List fn(): array, v4Schema fn(string $type): array,
     *   inspect fn(string $type): array (see registryMeta())
     */
    public function __construct(
        private readonly SchemaBuilder $v3 = new SchemaBuilder(),
        private readonly V4Driver $v4 = new V4Driver(),
        array $sources = [],
    ) {
        $this->sources = $sources + [
            'v3Catalogue' => fn (?string $search): array => $this->v3->catalogue($search),
            'v3Schema' => fn (string $type): array => $this->v3->schema($type),
            'v4Available' => fn (): bool => $this->v4->available(),
            'v4List' => fn (): array => $this->v4->widgetSchemas(),
            'v4Schema' => fn (string $type): array => $this->v4->widgetSchema($type),
            'inspect' => static fn (string $type): array => self::registryMeta($type),
        ];
    }

    /**
     * @param int|null $version 3, 4 or null for both
     * @return array<string,mixed> el_widgets output_schema
     *
     * @see spec/elementor-engine/03-operations.md §1
     */
    public function widgets(?int $version, ?string $search): array
    {
        $search = $search !== null && trim($search) !== '' ? trim($search) : null;

        $v3 = [];
        if ($version === null || $version === 3) {
            foreach (($this->sources['v3Catalogue'])($search) as $row) {
                $row = is_array($row) ? self::v3Row($row) : null;
                if ($row !== null) {
                    $v3[] = $row;
                }
            }
        }

        $v4 = [];
        if ($version === null || $version === 4) {
            $v4 = $this->v4Rows($search);
        }

        return ['widgets' => self::merge($v3, $v4)];
    }

    /**
     * @return array<string,mixed> el_schema output_schema
     * @throws EngineError el_unknown_type, el_v4_unavailable
     */
    public function schema(string $type): array
    {
        $meta = ($this->sources['inspect'])($type);
        if (($meta['registered'] ?? null) === false) {
            throw self::unknownType($type);
        }
        if (($meta['atomic'] ?? null) === true) {
            return $this->v4Schema($type, $meta);
        }

        try {
            $schema = ($this->sources['v3Schema'])($type);
        } catch (EngineError $e) {
            // Without a registry answer (atomic === null) the type may still be a V4 one.
            if ($e->errorCode() !== ErrorCodes::EL_UNKNOWN_TYPE || ($meta['atomic'] ?? null) !== null) {
                throw $e;
            }
            if (!($this->sources['v4Available'])()) {
                throw $e;
            }
            $result = $this->v4Schema($type, $meta);
            if (self::versionOf($result['schema']['widget_version'] ?? 4) === 3) {
                // Elementor's V3 fallback schema of an allowlisted widget: V3 schemas are the V3 driver's.
                throw $e;
            }

            return $result;
        }

        return self::schemaResult($type, 3, $meta['elType'] ?? null, $schema);
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /**
     * One V3 row of el_widgets from a SchemaBuilder catalogue row
     * ({type|name, title, categories|category, source, elType?}) or a layout
     * row of the elements manager.
     *
     * @param array<string,mixed> $row
     * @param string|null $defaultElType elType when the row has none; null: the type itself (layout elements)
     * @return array<string,mixed>|null null when the row has no type
     */
    public static function v3Row(array $row, ?string $defaultElType = 'widget'): ?array
    {
        $type = $row['type'] ?? $row['name'] ?? null;
        if (!is_string($type) || $type === '') {
            return null;
        }
        $elType = is_string($row['elType'] ?? null) && $row['elType'] !== '' ? $row['elType'] : ($defaultElType ?? $type);

        return self::row($type, 3, $elType, $row);
    }

    /**
     * Entries of elementor/list-widget-schemas, whatever shape the driver hands
     * over: Elementor's full output (map type => schema, `widget_version: v3`
     * on the V3 allowlist; Elementor 4.3.5 list-widget-schemas-ability.php:83,
     * widget-context-helper.php:160), its summary output ({widgets: [{type,
     * description}]}, no version; list-widget-schemas-ability.php:72-80), or
     * V4Driver::widgetRows() rows ({type, v, description?}).
     * The version is the entry's `v` / `version` / `widget_version`; without
     * one, a type on $v3Allowlist is V3 and any other type V4 (what Elementor's
     * ability lists: V4 widgets plus the allowlist). Only V4 entries are kept,
     * sorted by type.
     *
     * @param array<mixed> $raw
     * @param list<string> $v3Allowlist
     * @return array<string,array<string,mixed>> type => entry
     */
    public static function v4Entries(array $raw, array $v3Allowlist = self::V3_ALLOWLIST): array
    {
        if (isset($raw['widgets']) && is_array($raw['widgets'])) {
            $raw = $raw['widgets'];
        }
        $out = [];
        foreach ($raw as $key => $entry) {
            if (is_string($entry) && is_int($key)) {
                $entry = ['type' => $entry];
            }
            if (!is_array($entry)) {
                continue;
            }
            // In a map the key is the widget type; `type` of a full schema is the JSON Schema type ("object").
            $type = is_string($key) ? $key : ($entry['type'] ?? $entry['widget_type'] ?? null);
            if (!is_string($type) || $type === '') {
                continue;
            }
            $given = $entry['v'] ?? $entry['version'] ?? $entry['widget_version'] ?? null;
            $v = $given !== null ? self::versionOf($given) : (in_array($type, $v3Allowlist, true) ? 3 : 4);
            if ($v !== 4) {
                continue;
            }
            $out[$type] = $entry;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Merged el_widgets list: V3 rows (first occurrence of a type wins) without
     * the types V4 lists, then the V4 rows.
     *
     * @param list<array<string,mixed>> $v3
     * @param list<array<string,mixed>> $v4
     * @return list<array<string,mixed>>
     */
    public static function merge(array $v3, array $v4): array
    {
        $seen = [];
        foreach ($v4 as $row) {
            $seen[$row['type']] = true;
        }
        $out = [];
        foreach ($v3 as $row) {
            if (isset($seen[$row['type']])) {
                continue;
            }
            $seen[$row['type']] = true;
            $out[] = $row;
        }
        foreach ($v4 as $row) {
            $out[] = $row;
        }

        return $out;
    }

    /**
     * SchemaBuilder's search rule (SchemaBuilder::catalogue): case-insensitive
     * substring of the type, the title or a keyword; null or '' matches everything.
     *
     * @param array<string,mixed> $row
     * @param list<mixed> $keywords
     */
    public static function matches(?string $search, array $row, array $keywords = []): bool
    {
        if ($search === null || $search === '') {
            return true;
        }

        return SchemaBuilder::matches($search, array_merge([$row['type'] ?? null, $row['title'] ?? null], $keywords));
    }

    /**
     * The el_schema result.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    public static function schemaResult(string $type, int $v, ?string $elType, array $schema): array
    {
        $out = ['type' => $type, 'v' => $v];
        if (is_string($elType) && $elType !== '') {
            $out['elType'] = $elType;
        }
        // An empty PHP array would encode as a JSON list; the contract wants an object.
        $out['schema'] = $schema === [] ? new \stdClass() : $schema;
        $guidance = self::guidanceOf($schema);
        if ($guidance !== null) {
            $out['guidance'] = $guidance;
        }

        return $out;
    }

    /**
     * Elementor's V4 `llm_guidance.instructions` (4.3.5 modules/mcp/abilities/
     * utils/llm-guidance-builder.php:31) or a plain-string guidance.
     *
     * @param array<string,mixed> $schema
     */
    public static function guidanceOf(array $schema): ?string
    {
        $g = $schema['llm_guidance'] ?? null;
        if (is_string($g) && $g !== '') {
            return $g;
        }
        if (is_array($g) && is_string($g['instructions'] ?? null) && $g['instructions'] !== '') {
            return $g['instructions'];
        }

        return null;
    }

    /**
     * Source of a class file: `core` under Elementor's directory, `pro` under
     * Pro's, otherwise the plugin directory slug, `mu-plugins` or the theme
     * slug; `unknown` when none applies (same rule as V3 Abilities
     * src/Schema/ElementorSource.php source_of()). Never a path.
     *
     * @param array<string,string> $roots pro, core, plugin, mu, theme => directory
     */
    public static function sourceFromFile(string $file, array $roots): string
    {
        $norm = static fn (string $p): string => rtrim(str_replace('\\', '/', $p), '/') . '/';
        $file = str_replace('\\', '/', $file);
        foreach (['pro', 'core'] as $source) {
            if (($roots[$source] ?? '') !== '' && str_starts_with($file, $norm($roots[$source]))) {
                return $source;
            }
        }
        foreach (['plugin', 'mu', 'theme'] as $kind) {
            $dir = ($roots[$kind] ?? '') !== '' ? $norm($roots[$kind]) : '';
            if ($dir === '' || !str_starts_with($file, $dir)) {
                continue;
            }
            if ($kind === 'mu') {
                return 'mu-plugins';
            }
            $segment = explode('/', substr($file, strlen($dir)))[0];

            return $segment === '' ? 'unknown' : (string) preg_replace('/\.php$/', '', $segment);
        }

        return 'unknown';
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /** @return list<array<string,mixed>> V4 rows, or [] when V4 is not available */
    private function v4Rows(?string $search): array
    {
        if (!($this->sources['v4Available'])()) {
            return [];
        }
        try {
            $entries = self::v4Entries(($this->sources['v4List'])(), self::v3Allowlist());
        } catch (EngineError $e) {
            if ($e->errorCode() === ErrorCodes::EL_V4_UNAVAILABLE) {
                return [];
            }
            throw $e;
        }
        $rows = [];
        foreach ($entries as $type => $entry) {
            $type = (string) $type;
            $meta = ($this->sources['inspect'])($type);
            if (($meta['registered'] ?? null) === true && ($meta['atomic'] ?? null) === false
                && ($entry['v'] ?? $entry['version'] ?? $entry['widget_version'] ?? null) === null) {
                // No version given and the registry says it is not atomic: a V3 widget.
                continue;
            }
            $row = self::row($type, 4, is_string($meta['elType'] ?? null) ? $meta['elType'] : 'widget', $meta);
            $keywords = is_array($meta['keywords'] ?? null) ? array_values($meta['keywords']) : [];
            if (self::matches($search, $row, $keywords)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     * @throws EngineError el_v4_unavailable, el_unknown_type, el_ability_error
     */
    private function v4Schema(string $type, array $meta): array
    {
        if (!($this->sources['v4Available'])()) {
            throw new EngineError(ErrorCodes::EL_V4_UNAVAILABLE, [
                'type' => $type,
                'reason' => "\"{$type}\" is a V4 (atomic) type and the V4 driver is not available",
            ]);
        }
        try {
            $schema = ($this->sources['v4Schema'])($type);
        } catch (EngineError $e) {
            $elementorCode = $e->data()['elementor']['code'] ?? null;
            if ($e->errorCode() === ErrorCodes::EL_ABILITY_ERROR && $elementorCode === self::V4_NOT_FOUND) {
                throw self::unknownType($type);
            }
            throw $e;
        }

        return self::schemaResult($type, 4, is_string($meta['elType'] ?? null) ? $meta['elType'] : 'widget', $schema);
    }

    /**
     * @param array<string,mixed> $from
     * @return array<string,mixed>
     */
    private static function row(string $type, int $v, ?string $elType, array $from): array
    {
        $out = ['type' => $type, 'v' => $v];
        if (is_string($elType) && $elType !== '') {
            $out['elType'] = $elType;
        }
        // Registry text of any plugin: plain one-line text, capped (as SchemaBuilder::row).
        $clean = static fn ($v): string => is_string($v) ? ControlModel::clean($v, ControlModel::LABEL_MAX) : '';
        $title = $clean($from['title'] ?? null);
        if ($title !== '') {
            $out['title'] = $title;
        }
        $category = $clean($from['category'] ?? null);
        if ($category === '' && is_array($from['categories'] ?? null)) {
            foreach ($from['categories'] as $c) {
                $category = $clean($c);
                if ($category !== '') {
                    break;
                }
            }
        }
        if ($category !== '') {
            $out['category'] = $category;
        }
        $source = $clean($from['source'] ?? null);
        if ($source !== '') {
            $out['source'] = $source;
        }

        return $out;
    }

    /** @param mixed $v 3|4|"v3"|"v4"|"3"|"4" */
    private static function versionOf($v): ?int
    {
        if ($v === 3 || $v === '3' || $v === 'v3') {
            return 3;
        }
        if ($v === 4 || $v === '4' || $v === 'v4') {
            return 4;
        }

        return null;
    }

    private static function unknownType(string $type): EngineError
    {
        return new EngineError(ErrorCodes::EL_UNKNOWN_TYPE, ['type' => $type]);
    }

    /**
     * What Elementor's registry says of a type: {registered: ?bool, atomic: ?bool,
     * elType, title, categories, source}; registered and atomic are null when
     * the registry cannot be read.
     *
     * @return array<string,mixed>
     */
    private static function registryMeta(string $type): array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            return ['registered' => null, 'atomic' => null];
        }
        // Elementor 4.3.5 includes/managers/widgets.php:355 get_widget_types($name) and
        // includes/managers/elements.php:206 get_element_types($name): the instance or null
        // (the lookup of modules/global-classes/utils/atomic-elements-utils.php:55).
        $instance = $plugin->widgets_manager->get_widget_types($type) ?? $plugin->elements_manager->get_element_types($type);
        if (!is_object($instance)) {
            return ['registered' => false, 'atomic' => false];
        }

        return self::instanceMeta($instance);
    }

    /** @return array<string,mixed> */
    private static function instanceMeta(object $instance): array
    {
        // Elementor 4.3.5 modules/atomic-widgets/utils/utils.php:15 Utils::is_atomic():
        // Atomic_Element_Base or Atomic_Widget_Base. The class is absent before the atomic widgets module.
        $atomic = class_exists('\Elementor\Modules\AtomicWidgets\Utils\Utils')
            && \Elementor\Modules\AtomicWidgets\Utils\Utils::is_atomic($instance);
        $meta = ['registered' => true, 'atomic' => $atomic];
        // Elementor 4.3.5 includes/base/controls-stack.php:258 get_type() is a node's elType
        // (includes/base/element-base.php:1504 'elType' => $this->get_type()): "widget" for widgets.
        if (method_exists($instance, 'get_type')) {
            $meta['elType'] = (string) $instance->get_type();
        }
        // Elementor 4.3.5 includes/base/element-base.php:250 get_title(); includes/base/widget-base.php:106 get_categories().
        if (method_exists($instance, 'get_title')) {
            $meta['title'] = (string) $instance->get_title();
        }
        if (method_exists($instance, 'get_categories')) {
            $meta['categories'] = array_values(array_filter((array) $instance->get_categories(), 'is_string'));
        }
        // Elementor 4.3.5 includes/base/widget-base.php:241 get_keywords() (search, as SchemaBuilder).
        if (method_exists($instance, 'get_keywords')) {
            $meta['keywords'] = array_values(array_filter((array) $instance->get_keywords(), 'is_scalar'));
        }
        $file = (new \ReflectionClass($instance))->getFileName();
        if (is_string($file)) {
            $meta['source'] = self::sourceFromFile($file, self::roots());
        }

        return $meta;
    }

    /**
     * Elementor's own allowlist when it is loaded, else the copy above.
     *
     * @return list<string>
     */
    private static function v3Allowlist(): array
    {
        $const = '\Elementor\Modules\Mcp\Abilities\Utils\Widget_Context_Helper::V3_ALLOWLIST';
        if (class_exists('\Elementor\Modules\Mcp\Abilities\Utils\Widget_Context_Helper') && defined($const)) {
            $list = constant($const);
            if (is_array($list)) {
                return array_values(array_map('strval', $list));
            }
        }

        return self::V3_ALLOWLIST;
    }

    /** @return array<string,string> */
    private static function roots(): array
    {
        return [
            // ELEMENTOR_PRO_PATH (Pro 4.3.2 elementor-pro.php) and ELEMENTOR_PATH (4.3.5 elementor.php).
            'pro' => defined('ELEMENTOR_PRO_PATH') ? (string) constant('ELEMENTOR_PRO_PATH') : '',
            'core' => defined('ELEMENTOR_PATH') ? (string) constant('ELEMENTOR_PATH') : '',
            'plugin' => defined('WP_PLUGIN_DIR') ? (string) constant('WP_PLUGIN_DIR') : '',
            'mu' => defined('WPMU_PLUGIN_DIR') ? (string) constant('WPMU_PLUGIN_DIR') : '',
            'theme' => function_exists('get_theme_root') ? (string) get_theme_root() : '',
        ];
    }

    /** Elementor 4.3.5 includes/plugin.php Plugin::$instance with its managers, or null when Elementor is not loaded. */
    private static function plugin(): ?object
    {
        if (!class_exists('\Elementor\Plugin')) {
            return null;
        }
        $plugin = \Elementor\Plugin::$instance;
        if (!is_object($plugin) || !isset($plugin->widgets_manager, $plugin->elements_manager)) {
            return null;
        }

        return $plugin;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
