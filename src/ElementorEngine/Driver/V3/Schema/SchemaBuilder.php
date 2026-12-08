<?php
/**
 * A registered V3 widget's controls → JSON Schema (02 §3.3), including
 * groups, responsive suffixes, repeaters, __globals__ and __dynamic__.
 * Port of V3 Abilities src/Schema/ (SchemaBuilder, ControlModel, TypeMap,
 * Fragments, ElementorSource, Source; Compat/ResponsiveNormaliser as
 * Responsive; TransientKeys as SchemaCache + CacheStore) under
 * Driver/V3/Schema/; cached by SchemaCache per Elementor version + active
 * plugin set. Visibility conditions are passed through verbatim
 * (x-condition / x-conditions) instead of V3 Abilities Conditions::words().
 *
 * The schema of a type is an object schema whose `properties` hold every
 * setting key Elementor stores for it:
 *  - one property per control (own, style and common controls), UI-only
 *    controls left out;
 *  - one per responsive device copy, `{key}_{device}` for every active
 *    non-desktop device (`x-device`, `x-responsive-of`);
 *  - group members under their own keys (`{prefix}{field}`), tagged
 *    `x-group` / `x-group-prefix`; `x-groups` lists the instances;
 *  - repeaters as arrays of row objects (row keys built the same way);
 *  - `__globals__` and `__dynamic__` objects listing the keys that may be
 *    bound to a kit global or a dynamic tag, with the reference format.
 *  - keys the editor stores without a control (`_title`; container
 *    `presetTitle`, `presetIcon`), tagged `x-editor` (editorKeys()).
 * `additionalProperties: false`: a key that is not listed is unknown to the
 * widget. Top-level `x-*` fields describe the type (`x-type`, `x-elType`,
 * `x-source`, `x-categories`, `x-devices`, `x-quality`, `x-completeness`).
 * Fragment hints are documented in Fragments.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class SchemaBuilder
{
    /** Filter registering value shapes of add-on control types: type => JSON Schema fragment. */
    public const TYPE_MAP_FILTER = 'wpos_el_schema_type_map';

    /** @var array<string,array<string,mixed>> schemas built or read in this instance */
    private array $schemas = [];

    /** @var list<string>|null */
    private ?array $widgetNames = null;

    /** @var list<string>|null */
    private ?array $elementTypes = null;

    /** @var list<string>|null */
    private ?array $devices = null;

    private ?bool $trimmed = null;

    /** @var array<string,array<string,mixed>|null> */
    private array $typeSettings = [];

    /** @var array<string,array<string,mixed>>|null */
    private ?array $customTypes = null;

    /** @var \Closure(string,mixed):mixed|null */
    private ?\Closure $filter;

    /**
     * @param callable|null $filter callable(string $hook, $value): mixed; null = WordPress apply_filters()
     */
    public function __construct(
        private readonly SchemaCache $cache = new SchemaCache(),
        private readonly Source $source = new ElementorSource(),
        ?callable $filter = null,
    ) {
        $this->filter = $filter !== null ? \Closure::fromCallable($filter) : null;
    }

    /**
     * JSON Schema of a V3 widget or layout element's settings.
     *
     * @return array<string,mixed>
     * @throws EngineError el_unknown_type
     *
     * @see spec/elementor-engine/02-drivers.md §3.3
     */
    public function schema(string $type): array
    {
        if (isset($this->schemas[$type])) {
            return $this->schemas[$type];
        }
        if (!$this->source->available()) {
            throw EngineError::make(ErrorCodes::EL_ELEMENTOR_INACTIVE);
        }
        $elType = $this->elTypeOf($type);
        if ($elType === null) {
            throw EngineError::make(ErrorCodes::EL_UNKNOWN_TYPE, ['type' => $type]);
        }
        $cached = $this->cache->get($type);
        if ($cached !== null) {
            return $this->schemas[$type] = $cached;
        }
        $schema = $this->build($type, $elType);
        if ($schema['x-quality'] === 'ok' && $schema['x-source'] !== 'wpos') {
            // WPOS widgets are defined in the database and change without any
            // plugin update; a trimmed (degraded) schema is never stored.
            $this->cache->put($type, $schema);
        }
        return $this->schemas[$type] = $schema;
    }

    /**
     * V3 widget catalogue rows: {type, title, categories, version: 3, source}.
     * Rows also carry `elType` (widget, section, column, container) and
     * `show_in_panel`. Layout elements come first, then widgets in
     * registration order. `$search` matches type, title or keywords,
     * case-insensitively.
     *
     * @return list<array<string,mixed>>
     */
    public function catalogue(?string $search = null): array
    {
        if (!$this->source->available()) {
            return [];
        }
        $search = $search !== null ? trim($search) : '';
        $rows = [];
        $types = array_merge(
            array_map(static fn (string $t): array => [$t, $t], $this->elementTypes()),
            array_map(static fn (string $t): array => [$t, 'widget'], $this->widgetNames()),
        );
        foreach ($types as [$type, $elType]) {
            try {
                $meta = $this->source->meta($type);
            } catch (\Throwable $e) {
                $meta = ['title' => $type, 'categories' => [], 'keywords' => [], 'show_in_panel' => false, 'source' => 'unknown'];
            }
            $row = self::row($type, $elType, $meta);
            if ($search !== '' && !self::matches($search, array_merge([$type, $row['title']], $meta['keywords'] ?? []))) {
                continue;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * One catalogue row from panel metadata (pure).
     *
     * @param array<string,mixed> $meta Source::meta()
     * @return array{type:string,title:string,categories:list<string>,version:int,source:string,elType:string,show_in_panel:bool}
     */
    public static function row(string $type, string $elType, array $meta): array
    {
        $title = is_scalar($meta['title'] ?? null) ? ControlModel::clean((string) $meta['title'], ControlModel::LABEL_MAX) : '';
        $source = is_scalar($meta['source'] ?? null) ? ControlModel::clean((string) $meta['source'], ControlModel::LABEL_MAX) : '';
        $categories = [];
        foreach (is_array($meta['categories'] ?? null) ? $meta['categories'] : [] as $category) {
            $category = is_scalar($category) ? ControlModel::clean((string) $category, ControlModel::LABEL_MAX) : '';
            if ($category !== '') {
                $categories[] = $category;
            }
        }
        return [
            'type' => $type,
            'title' => $title === '' ? $type : $title,
            'categories' => $categories,
            'version' => 3,
            'source' => $source === '' ? 'unknown' : $source,
            'elType' => $elType,
            'show_in_panel' => !empty($meta['show_in_panel']),
        ];
    }

    /**
     * Case-insensitive substring match against any haystack (pure).
     *
     * @param list<mixed> $haystacks
     */
    public static function matches(string $needle, array $haystacks): bool
    {
        foreach ($haystacks as $haystack) {
            if (is_scalar($haystack) && mb_stripos((string) $haystack, $needle, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    /** `widget`, the element type itself, or null when not a registered V3 type. */
    private function elTypeOf(string $type): ?string
    {
        if ($type === '') {
            return null;
        }
        if (in_array($type, $this->elementTypes(), true)) {
            return $type;
        }
        return in_array($type, $this->widgetNames(), true) ? 'widget' : null;
    }

    /**
     * @return array<string,mixed>
     * @throws EngineError el_internal when the type's controls cannot be read
     */
    private function build(string $type, string $elType): array
    {
        try {
            $meta = $this->source->meta($type);
            $raw = $this->source->controls($type);
        } catch (\Throwable $e) {
            // A widget whose controls registration fails (02 §3.3 port of V3
            // Abilities 02 §1.2): the error names the type, never the exception text.
            throw EngineError::make(ErrorCodes::EL_INTERNAL, ['type' => $type, 'reason' => 'controls_unreadable']);
        }
        $degraded = $this->trimmed();
        $devices = $this->devices();
        $model = (new ControlModel(fn (string $t): ?array => $this->typeSettings($t), $devices, $degraded))->controls($raw);
        $custom = $this->customTypes();
        $row = self::row($type, $elType, $meta);

        $groups = [];
        foreach ($model as $control) {
            if ($control['group'] !== null) {
                $groups[$control['group']['prefix']] ??= $control['group']['type'];
            }
        }

        $schema = [
            'type' => 'object',
            'title' => $row['title'],
            'x-type' => $type,
            'x-elType' => $elType,
            'x-source' => $row['source'],
            'x-categories' => $row['categories'],
            'x-devices' => $devices,
            'x-quality' => $degraded ? 'degraded' : 'ok',
            'x-completeness' => TypeMap::completeness($model, $custom),
            'x-groups' => $groups,
            'properties' => self::editorKeys((new Fragments($custom))->properties($model), $elType),
            'additionalProperties' => false,
        ];
        if ($degraded) {
            $schema['description'] = 'Elementor trimmed the control arguments in this request: labels, tabs, option '
                . 'lists, units and ranges are unknown and left out. Keys and value shapes are complete.';
        }
        return $schema;
    }

    /**
     * Setting keys the editor stores without a control of the stack:
     *  - `_title`, the Navigator name of any V3 element (Elementor 4.3.5
     *    assets/js/editor.js:29809-29815 exitTitleEditing(); section and column
     *    declare it as a hidden control, includes/elements/section.php:238,
     *    column.php:125, container does not);
     *  - container `presetTitle` / `presetIcon`, written by the grid preset
     *    (includes/elements/container.php:104-105) and by the grid upgrade
     *    (core/upgrade/upgrades.php:1001-1002).
     * Keys a stack declares keep their own fragment.
     *
     * @param array<string,array<string,mixed>> $properties
     * @return array<string,array<string,mixed>>
     */
    private static function editorKeys(array $properties, string $elType): array
    {
        $keys = ['_title'];
        if ($elType === 'container') {
            $keys[] = 'presetTitle';
            $keys[] = 'presetIcon';
        }
        foreach ($keys as $key) {
            $properties[$key] ??= ['type' => 'string', 'x-control' => 'hidden', 'x-editor' => true];
        }
        return $properties;
    }

    /** @return list<string> */
    private function widgetNames(): array
    {
        return $this->widgetNames ??= $this->source->widgetNames();
    }

    /** @return list<string> */
    private function elementTypes(): array
    {
        return $this->elementTypes ??= $this->source->elementTypes();
    }

    /** @return list<string> */
    private function devices(): array
    {
        return $this->devices ??= $this->source->devices();
    }

    private function trimmed(): bool
    {
        if ($this->trimmed === null) {
            try {
                $this->trimmed = $this->source->trimmed();
            } catch (\Throwable $e) {
                $this->trimmed = true; // A probe that fails counts as trimmed: fail closed.
            }
        }
        return $this->trimmed;
    }

    /** @return array<string,mixed>|null */
    private function typeSettings(string $type): ?array
    {
        if (!array_key_exists($type, $this->typeSettings)) {
            try {
                $this->typeSettings[$type] = $this->source->controlType($type);
            } catch (\Throwable $e) {
                $this->typeSettings[$type] = null;
            }
        }
        return $this->typeSettings[$type];
    }

    /** @return array<string,array<string,mixed>> */
    private function customTypes(): array
    {
        if ($this->customTypes === null) {
            if ($this->filter !== null) {
                $filtered = ($this->filter)(self::TYPE_MAP_FILTER, []);
            } elseif (function_exists('apply_filters')) {
                /**
                 * Value shapes of add-on control types this driver does not
                 * know: control type name => JSON Schema fragment of the stored
                 * value (type, enum, properties, items, anyOf, pattern, …).
                 * Built-in types cannot be replaced; invalid entries are ignored.
                 * Schemas are cached: register the same shapes on every request.
                 *
                 * @param array<string,array<string,mixed>> $map
                 */
                $filtered = apply_filters(self::TYPE_MAP_FILTER, []);
            } else {
                $filtered = [];
            }
            $this->customTypes = TypeMap::customEntries($filtered);
        }
        return $this->customTypes;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
