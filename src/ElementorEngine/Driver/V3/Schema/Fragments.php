<?php
/**
 * Model controls → JSON Schema property fragments (02 §3.3; port of V3
 * Abilities src/Schema/Fragments.php, detailed form).
 *
 * A fragment is the stored value shape plus `x-*` hints:
 *  - x-control      Elementor control type
 *  - x-tab, x-section, title (label), default
 *  - x-responsive   devices whose `{key}_{device}` copies exist (base key)
 *  - x-device, x-responsive-of   on a device copy (value shape + own default only)
 *  - x-global       `colors`, `typography` or true: the key may be bound in `__globals__`
 *  - x-dynamic      dynamic tag categories: the key may be bound in `__dynamic__`
 *  - x-group        prefix of the group control instance (`{prefix}{field}`)
 *  - x-condition, x-conditions   Elementor's visibility conditions, verbatim
 *  - x-lookup, x-lookup-object   value is an id looked up on the site
 *  - x-css-unit     unit fixed by the selectors (the stored `unit` is inert)
 *  - x-enum-count   option count when the list is too long to inline
 *  - x-opaque       value shape unknown: kept as stored, never checked
 *
 * Every value shape accepts the values Elementor itself stores: the
 * control's default, each device default, "" (inherit) on a device copy of
 * an option control, and the values of a repeater's default rows (admit()).
 * Integer option keys accept the int and its numeric string.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\SchemaValidator;

final class Fragments
{
    /** Most enum values inlined; above, `x-enum-count` (a site's font list has ~1,000 entries). */
    public const ENUM_LIMIT = 100;

    /**
     * Dynamic tag text (Elementor 4.3.5 core/dynamic-tags/manager.php:136-138
     * tag_to_text(): `[elementor-tag id="…" name="…" settings="<urlencoded JSON>"]`),
     * or "" for an unbound key.
     */
    public const DYNAMIC_PATTERN = '^(\[elementor-tag id="[^"]*" name="[^"]+" settings="[^"]*"\])?$';

    /**
     * Global references (Elementor 4.3.5 core/kits/documents/tabs/global-colors.php:14,
     * global-typography.php:15: `globals/colors?id=primary`), or "" for unbound.
     */
    private const GLOBAL_PATTERNS = [
        'colors' => '^(globals/colors\?id=[^&\s]+)?$',
        'typography' => '^(globals/typography\?id=[^&\s]+)?$',
        '' => '^(globals/[a-z_-]+\?id=[^&\s]+)?$',
    ];

    /** @param array<string,array<string,mixed>> $custom add-on value shapes by type name */
    public function __construct(private readonly array $custom = [])
    {
    }

    /**
     * The properties of a set of model controls: one per control and one per
     * responsive device copy, plus `__globals__` / `__dynamic__` when any key
     * may be bound, and `__fa4_migrated` when an icons control migrates.
     *
     * @param array<string,array<string,mixed>> $controls model controls
     * @param bool $row properties of a repeater row (adds `_id`)
     * @return array<string,array<string,mixed>>
     */
    public function properties(array $controls, bool $row = false): array
    {
        $props = $row ? ['_id' => ['type' => 'string', 'x-control' => 'hidden']] : [];
        $globals = [];
        $dynamic = [];
        $fa4 = [];
        foreach ($controls as $key => $control) {
            $key = (string) $key;
            if ($row && $key === '_id') {
                // Elementor's own row id control (Elementor 4.3.5 includes/elements/repeater.php:55-60).
                continue;
            }
            $props[$key] = $this->control($control);
            $keys = [$key];
            foreach ($control['responsive_devices'] as $device) {
                $copy = $key . '_' . $device;
                $props[$copy] = $this->copy($control, $device);
                $keys[] = $copy;
            }
            foreach ($keys as $k) {
                if ($control['global']['active']) {
                    $globals[$k] = [
                        'type' => 'string',
                        'pattern' => self::GLOBAL_PATTERNS[(string) $control['global']['kind']] ?? self::GLOBAL_PATTERNS[''],
                    ];
                }
                if ($control['dynamic']['active']) {
                    $dynamic[$k] = ['type' => 'string', 'pattern' => self::DYNAMIC_PATTERN];
                    if ($control['dynamic']['categories'] !== []) {
                        $dynamic[$k]['x-categories'] = $control['dynamic']['categories'];
                    }
                }
            }
            if (is_string($control['fa4compatibility'] ?? null)) {
                $fa4[$key] = ['type' => 'boolean'];
            }
        }
        if ($globals !== []) {
            // Stored as settings.__globals__ (Elementor 4.3.5 core/files/css/base.php:834
            // reads $values["__globals__"][ $control["name"] ]).
            $props['__globals__'] = ['type' => 'object', 'properties' => $globals, 'additionalProperties' => false];
        }
        if ($dynamic !== []) {
            // Stored as settings.__dynamic__ (Elementor 4.3.5 core/dynamic-tags/manager.php:22,
            // read by includes/base/controls-stack.php:1337-1342 parse_dynamic_settings()).
            $props['__dynamic__'] = ['type' => 'object', 'properties' => $dynamic, 'additionalProperties' => false];
        }
        if ($fa4 !== []) {
            // `__fa4_migrated[key]` written when an FA4 icon is migrated (Elementor 4.3.5
            // includes/widgets/icon.php:468).
            $props['__fa4_migrated'] = ['type' => 'object', 'properties' => $fa4];
        }
        return $props;
    }

    /**
     * The fragment of one model control (desktop / base key).
     *
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    public function control(array $control): array
    {
        $fragment = $control['default'] !== null ? self::admit($this->value($control), [$control['default']]) : $this->value($control);
        if ($control['label'] !== null) {
            $fragment['title'] = $control['label'];
        }
        if ($control['default'] !== null) {
            $fragment['default'] = $control['default'];
        }
        $fragment['x-control'] = (string) $control['type'];
        foreach (['tab' => 'x-tab', 'section' => 'x-section', 'lookup' => 'x-lookup', 'lookup_object' => 'x-lookup-object', 'css_unit' => 'x-css-unit', 'fa4compatibility' => 'x-fa4'] as $field => $hint) {
            if (($control[$field] ?? null) !== null) {
                $fragment[$hint] = $control[$field];
            }
        }
        if ($control['responsive_devices'] !== []) {
            $fragment['x-responsive'] = $control['responsive_devices'];
        }
        return $this->hints($fragment, $control);
    }

    /**
     * The fragment of a responsive device copy `{key}_{device}`: its value
     * shape and own default; every other hint is the base key's
     * (`x-responsive-of`), so it is not repeated.
     *
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    public function copy(array $control, string $device): array
    {
        $fragment = $this->value($control);
        if (isset($fragment['enum']) && !in_array('', $fragment['enum'], true)) {
            // "" on a device copy inherits the next larger device: Elementor moves
            // `default` to desktop_default and gives a copy only its {device}_default
            // (Elementor 4.3.5 includes/base/controls-stack.php:924-928, 970-972), so a
            // copy without one stores the control type default "".
            $fragment = self::admit($fragment, ['']);
        }
        if (array_key_exists($device, $control['device_defaults']) && $control['device_defaults'][$device] !== null) {
            $fragment = self::admit($fragment, [$control['device_defaults'][$device]]);
            $fragment['default'] = $control['device_defaults'][$device];
        }
        $fragment['x-device'] = $device;
        $fragment['x-responsive-of'] = (string) $control['key'];
        return $fragment;
    }

    /**
     * @param array<string,mixed> $fragment
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    private function hints(array $fragment, array $control): array
    {
        if ($control['global']['active']) {
            $fragment['x-global'] = $control['global']['kind'] ?? true;
        }
        if ($control['dynamic']['active']) {
            $fragment['x-dynamic'] = $control['dynamic']['categories'] !== [] ? $control['dynamic']['categories'] : true;
        }
        if ($control['group'] !== null) {
            // The instance prefix; its group type is in the schema's `x-groups`.
            $fragment['x-group'] = $control['group']['prefix'];
        }
        if ($control['condition'] !== null && $control['condition'] !== []) {
            $fragment['x-condition'] = $control['condition'];
        }
        if ($control['conditions'] !== null && $control['conditions'] !== []) {
            $fragment['x-conditions'] = $control['conditions'];
        }
        return $fragment;
    }

    /**
     * The stored value shape of a control.
     *
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    public function value(array $control): array
    {
        $type = (string) $control['type'];
        if (isset($this->custom[$type])) {
            return $this->custom[$type];
        }
        $shape = TypeMap::BUILTIN[$type] ?? 'opaque';
        if ($shape === 'select2' && $control['lookup'] !== null) {
            $shape = 'lookup';
        }
        switch ($shape) {
            case 'string':
                return ['type' => 'string'];
            case 'number':
                $number = ['type' => 'number'];
                if ($control['min'] !== null) {
                    $number['minimum'] = $control['min'];
                }
                if ($control['max'] !== null) {
                    $number['maximum'] = $control['max'];
                }
                // Elementor stores a number, a numeric string or "" (empty field).
                return ['anyOf' => [$number, ['type' => 'string']]];
            case 'option':
                return self::withEnum(['type' => 'string'], $this->optionValues($control));
            case 'select2':
                if ($control['multiple'] === true) {
                    return ['type' => 'array', 'items' => self::withEnum(['type' => 'string'], $control['options'])];
                }
                return self::withEnum(['type' => 'string'], $control['options']);
            case 'switch':
                // On when the value is return_value; any other value (often a "no"
                // default) is off (Elementor 4.3.5 includes/controls/switcher.php
                // get_default_settings(): return_value "yes"). control() admits the default.
                return ['type' => 'string', 'enum' => [$control['return_value'] ?? 'yes', '']];
            case 'lookup':
                return ['anyOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'array', 'items' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]]]]];
            case 'opaque':
                return ['x-opaque' => true];
            case 'repeater':
                return $this->rows($control);
        }
        return self::compound($shape, $control);
    }

    /**
     * Repeater rows: `_id` plus the fields' fragments.
     *
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    private function rows(array $control): array
    {
        $fields = is_array($control['fields']) ? $control['fields'] : [];
        $properties = $this->properties($fields, true);
        // Values of the repeater's default rows (e.g. Pro 4.3.2 loop-grid
        // `alternate_templates` rows with template_id null) are stored as they are.
        $seen = [];
        foreach (is_array($control['default']) && array_is_list($control['default']) ? $control['default'] : [] as $row) {
            foreach (is_array($row) ? $row : [] as $key => $value) {
                $key = (string) $key;
                if (isset($properties[$key]) && !str_starts_with($key, '__')) {
                    $seen[$key][] = $value;
                }
            }
        }
        foreach ($seen as $key => $values) {
            $properties[$key] = self::admit($properties[$key], $values);
        }
        foreach (TypeMap::ROW_EDITOR_KEYS[(string) $control['type']] ?? [] as $key => $shape) {
            $properties[$key] ??= $shape + ['x-editor' => true];
        }
        $fragment = [
            'type' => 'array',
            'items' => ['type' => 'object', 'properties' => $properties],
        ];
        if (is_int($control['max_items']) && $control['max_items'] > 0) {
            $fragment['maxItems'] = $control['max_items'];
        }
        if (is_int($control['min_items']) && $control['min_items'] > 0) {
            $fragment['minItems'] = $control['min_items'];
        }
        if ($control['title_field'] !== null) {
            $fragment['x-title-field'] = $control['title_field'];
        }
        return $fragment;
    }

    /**
     * Object shapes (Elementor 4.3.5 includes/controls/*.php get_default_value()).
     *
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    private static function compound(string $shape, array $control): array
    {
        $side = ['anyOf' => [['type' => 'number'], ['type' => 'string']]];
        $unit = self::withEnum(['type' => 'string'], $control['size_units']);
        $link = ['anyOf' => [['type' => 'boolean'], ['type' => 'string']]];
        $num = ['anyOf' => [['type' => 'number'], ['type' => 'string']]];
        $str = ['type' => 'string'];
        $flag = ['anyOf' => [['type' => 'string'], ['type' => 'boolean']]];
        switch ($shape) {
            case 'slider':
                // includes/controls/slider.php: {unit, size, sizes}.
                return self::object(['unit' => $unit, 'size' => $side, 'sizes' => ['anyOf' => [['type' => 'array'], ['type' => 'object']]]]);
            case 'dimensions':
                // includes/controls/dimensions.php: {unit, top, right, bottom, left, isLinked}.
                return self::object(['unit' => $unit, 'top' => $side, 'right' => $side, 'bottom' => $side, 'left' => $side, 'isLinked' => $link]);
            case 'gaps':
                // includes/controls/gaps.php: {column, row, unit, isLinked}.
                return self::object(['column' => $side, 'row' => $side, 'unit' => $unit, 'isLinked' => $link]);
            case 'url':
                // includes/controls/url.php: {url, is_external, nofollow, custom_attributes}.
                return self::object(['url' => $str, 'is_external' => $flag, 'nofollow' => $flag, 'custom_attributes' => $str]);
            case 'icons':
                // includes/controls/icons.php: {value: string | {id, url} (SVG), library}.
                return self::object([
                    'value' => ['anyOf' => [$str, self::object(['id' => ['anyOf' => [['type' => 'integer'], $str]], 'url' => $str])]],
                    'library' => $str,
                ]);
            case 'box_shadow':
                return self::object(['horizontal' => $num, 'vertical' => $num, 'blur' => $num, 'spread' => $num, 'color' => $str]);
            case 'text_shadow':
                return self::object(['horizontal' => $num, 'vertical' => $num, 'blur' => $num, 'color' => $str]);
            case 'image_dimensions':
                return self::object(['width' => $str, 'height' => $str]);
            case 'gallery':
                return ['type' => 'array', 'items' => self::media()];
        }
        return self::media();
    }

    /** includes/controls/media.php: {id, url, alt, source, size}. @return array<string,mixed> */
    private static function media(): array
    {
        $str = ['type' => 'string'];
        return self::object(['id' => ['anyOf' => [['type' => 'integer'], $str]], 'url' => $str, 'alt' => $str, 'source' => $str, 'size' => $str]);
    }

    /**
     * Option keys, plus "" when a choose / visual_choice value may be deselected.
     *
     * @param array<string,mixed> $control
     * @return list<string>|null
     */
    private function optionValues(array $control): ?array
    {
        $options = $control['options'];
        if (!is_array($options) || $options === []) {
            return null;
        }
        // premium-image-choose stores "" until a shape is picked (Base_Data_Control default; its paste check
        // accepts "": Premium Addons 4.11.117 assets/editor/js/controls-handlers.js:530-532).
        if (in_array($control['type'], ['choose', 'visual_choice', 'premium-image-choose'], true) && $control['toggle'] === true && !in_array('', $options, true)) {
            $options[] = '';
        }
        return $options;
    }

    /**
     * `enum` (or `x-enum-count` above the limit); nothing when unknown or empty.
     *
     * @param array<string,mixed> $fragment
     * @param list<string>|null $values
     * @return array<string,mixed>
     */
    private static function withEnum(array $fragment, ?array $values): array
    {
        if ($values === null || $values === []) {
            return $fragment;
        }
        if (count($values) > self::ENUM_LIMIT) {
            $fragment['x-enum-count'] = count($values);
            return $fragment;
        }
        $enum = [];
        $int = false;
        foreach ($values as $value) {
            $enum[] = $value;
            if (is_string($value) && preg_match('/\A(?:0|-?[1-9][0-9]{0,17})\z/', $value) === 1) {
                // A PHP array key "4" is the int 4: Elementor's own default for
                // such an option is often the int (Elementor 4.3.5
                // includes/widgets/image-gallery.php:154-163 gallery_columns, default 4),
                // the editor stores the string.
                $enum[] = (int) $value;
                $int = true;
            }
        }
        if ($int && ($fragment['type'] ?? null) === 'string') {
            $fragment['type'] = ['string', 'integer'];
        }
        $fragment['enum'] = $enum;
        return $fragment;
    }

    /**
     * The fragment widened, when needed, so each value validates against it:
     * an enum gains the value (and its JSON type), any other shape becomes
     * `anyOf` [shape, {const: value}]. Values it accepts change nothing.
     *
     * @param array<string,mixed> $fragment
     * @param list<mixed> $values
     * @return array<string,mixed>
     */
    public static function admit(array $fragment, array $values): array
    {
        static $validator = null;
        $validator ??= new SchemaValidator([]);
        foreach ($values as $value) {
            if ($validator->validate($value, $fragment)[1] === []) {
                continue;
            }
            if (isset($fragment['enum']) && is_array($fragment['enum']) && ($value === null || is_scalar($value))) {
                $fragment['enum'][] = $value;
                if (isset($fragment['type'])) {
                    $types = (array) $fragment['type'];
                    $type = self::jsonType($value);
                    if (!in_array($type, $types, true) && !($type === 'integer' && in_array('number', $types, true))) {
                        $types[] = $type;
                    }
                    $fragment['type'] = count($types) === 1 ? $types[0] : $types;
                }
                continue;
            }
            if (array_keys($fragment) === ['anyOf']) {
                $fragment['anyOf'][] = ['const' => $value];
                continue;
            }
            $fragment = ['anyOf' => [$fragment, ['const' => $value]]];
        }
        return $fragment;
    }

    /** @param mixed $value */
    private static function jsonType($value): string
    {
        if (is_string($value)) {
            return 'string';
        }
        if (is_int($value)) {
            return 'integer';
        }
        if (is_float($value)) {
            return 'number';
        }
        if (is_bool($value)) {
            return 'boolean';
        }
        return 'null';
    }

    /**
     * @param array<string,array<string,mixed>> $properties
     * @return array<string,mixed>
     */
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties];
    }
}
