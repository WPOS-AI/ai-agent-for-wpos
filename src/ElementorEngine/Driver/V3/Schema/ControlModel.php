<?php
/**
 * Normalised control model of one raw Elementor control stack (02 §3.3;
 * port of V3 Abilities src/Schema/ControlModel.php without its option
 * catalogue shim and add-on bindings).
 *
 * Input is the shape Controls_Stack::get_controls() returns (Elementor 4.3.5
 * includes/base/controls-stack.php:314-334; each control filled by
 * Controls_Manager::add_control_to_stack(), includes/managers/controls.php:798-850):
 *  - each control is merged with its control type's settings, args winning,
 *    deeply (the editor does the same: jQuery.extend(true, {}, controlType,
 *    control), Elementor 4.3.5 assets/js/editor.js:53394);
 *  - responsive copies are folded into their base key (Responsive);
 *  - groups are detected from `classes` (Group_Control_Base::add_group_args_to_field(),
 *    includes/controls/groups/base.php:286-292) or `groupType`/`groupPrefix`
 *    (typography and popover starters, includes/controls/groups/typography.php:405-440);
 *  - in a trimmed request (Elementor drops `label`, `options`, `tab`,
 *    `size_units`, `range`, `toggle`, `classes`… outside the editor and REST,
 *    includes/base/controls-stack.php:453-490 and core/frontend/performance.php:20-31)
 *    those arguments are reported as unknown (null), never as Elementor's
 *    fallbacks (`tab: content`, includes/managers/controls.php:819).
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class ControlModel
{
    /**
     * Group classes: `elementor-group-control-{type} elementor-group-control
     * elementor-group-control-{field}` (Elementor 4.3.5 includes/controls/groups/base.php:290).
     */
    private const GROUP_CLASSES = '/elementor-group-control-([a-z0-9_-]+) elementor-group-control elementor-group-control-(\S+)/';

    /** Most characters of a label (add-on and translation text is untrusted). */
    public const LABEL_MAX = 200;

    /** @var \Closure(string):?array<string,mixed> */
    private \Closure $typeSettings;

    /** @var array<string,list<string>|null> option keys of a type's own settings */
    private array $typeOptions = [];

    /**
     * @param callable(string):?array<string,mixed> $typeSettings control type => its settings, null when unregistered
     * @param list<string> $devices active non-desktop devices
     * @param bool $degraded whether control args are trimmed in this request
     */
    public function __construct(callable $typeSettings, private readonly array $devices, private readonly bool $degraded = false)
    {
        $this->typeSettings = \Closure::fromCallable($typeSettings);
    }

    /**
     * Setting key => model control, in stack order; UI controls and device
     * copies are left out (copies become `responsive_devices` of their base).
     *
     * @param array<int|string,mixed> $stack raw controls (keyed by name, or a list with `name`)
     * @return array<string,array<string,mixed>>
     */
    public function controls(array $stack): array
    {
        $keyed = self::keyed($stack);
        $devs = Responsive::normalise($keyed, $this->devices);
        $copies = self::copyDefaults($keyed, $devs);
        $groups = self::groups($keyed);

        $out = [];
        foreach ($devs as $key => $devices) {
            $control = $keyed[$key];
            $type = is_scalar($control['type'] ?? null) ? (string) $control['type'] : '';
            if (in_array($type, TypeMap::UI_TYPES, true)) {
                continue;
            }
            $out[$key] = $this->control($key, $type, $control, $devices, $copies[$key] ?? [], $groups[$key] ?? null);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $control
     * @param list<string> $devices
     * @param array<string,mixed> $copies device => default of the expanded copy
     * @param array{type:string,prefix:string,field:string}|null $group
     * @return array<string,mixed>
     */
    private function control(string $key, string $type, array $control, array $devices, array $copies, ?array $group): array
    {
        $settings = $type === '' ? null : ($this->typeSettings)($type);
        $merged = is_array($settings) ? array_replace_recursive($settings, $control) : $control;
        $known = !$this->degraded;

        $globalActive = !empty($merged['global']['active']);
        $dynamic = is_array($merged['dynamic'] ?? null) ? $merged['dynamic'] : [];
        $options = $known ? $this->options($type, $control, $merged) : null;
        $isRepeater = in_array($type, TypeMap::REPEATER_TYPES, true) || !empty($merged['is_repeater']);
        $fields = $isRepeater && is_array($merged['fields'] ?? null) ? $this->controls($merged['fields']) : null;
        $condition = is_array($control['condition'] ?? null) ? $control['condition'] : null;
        $lookup = null;
        if (in_array($type, TypeMap::LOOKUP_TYPES, true)) {
            $lookup = $type;
        } elseif ($type === 'select2' && $known && ($options === null || $options === [])) {
            // Options known to be empty: filled by AJAX in the editor (Pro's query controls).
            $lookup = 'select2';
        }
        $deviceDefaults = self::deviceDefaults($control, $devices, $copies);

        return [
            'key' => $key,
            'type' => $type,
            'tab' => $known ? self::text($control['tab'] ?? null) : null,
            'section' => self::text($control['section'] ?? null),
            'label' => $known ? self::label($merged['label'] ?? null) : null,
            'default' => $control['default'] ?? ($control['desktop_default'] ?? null),
            'device_defaults' => $deviceDefaults,
            'responsive_devices' => $devices,
            'options' => $options,
            'return_value' => is_scalar($merged['return_value'] ?? null) ? (string) $merged['return_value'] : null,
            'multiple' => isset($merged['multiple']) ? (bool) $merged['multiple'] : null,
            'size_units' => $known && is_array($merged['size_units'] ?? null) ? self::units($merged['size_units'], $merged['default'] ?? null, $deviceDefaults) : null,
            'range' => $known && is_array($merged['range'] ?? null) ? $merged['range'] : null,
            'min' => self::number($merged['min'] ?? null),
            'max' => self::number($merged['max'] ?? null),
            'step' => self::number($merged['step'] ?? null),
            'fields' => $fields,
            'title_field' => $isRepeater ? self::text($merged['title_field'] ?? null) : null,
            'min_items' => $isRepeater && isset($merged['min_items']) && is_numeric($merged['min_items']) ? (int) $merged['min_items'] : null,
            'max_items' => $isRepeater && isset($merged['max_items']) && is_numeric($merged['max_items']) ? (int) $merged['max_items'] : null,
            'condition' => $condition,
            'conditions' => is_array($control['conditions'] ?? null) ? $control['conditions'] : null,
            'global' => [
                'active' => $globalActive,
                'kind' => $globalActive ? self::globalKind($type, $group) : null,
            ],
            'dynamic' => [
                'active' => !empty($dynamic['active']),
                'categories' => is_array($dynamic['categories'] ?? null) ? array_values(array_map('strval', array_filter($dynamic['categories'], 'is_scalar'))) : [],
            ],
            'group' => $group,
            'lookup' => $lookup,
            // Elementor Pro's Query control `autocomplete.object` (post, tax, user, library_template…).
            'lookup_object' => $lookup !== null ? self::lookupObject($type, $merged) : null,
            // Whether a choose / visual_choice value may be deselected to ""
            // (`toggle`, default true: Elementor 4.3.5 includes/controls/choose.php get_default_settings()).
            'toggle' => $known ? (!isset($merged['toggle']) || (bool) $merged['toggle']) : null,
            // The legacy FA4 key an icons control migrates from (e.g. Elementor 4.3.5 includes/widgets/icon.php:120).
            'fa4compatibility' => $type === 'icons' ? self::text($merged['fa4compatibility'] ?? null) : null,
            'css_unit' => $type === 'slider' && $known ? self::cssUnit($control['selectors'] ?? null) : null,
        ];
    }

    /**
     * What a lookup control's ids name: Pro's Query control `autocomplete.object` (post, tax, user,
     * library_template…); Premium Addons' `premium-post-filter` lists posts of its `source` post types
     * (or of the widget's post type filter), so `post` (Premium Addons 4.11.117
     * assets/editor/js/controls-handlers.js:226-260).
     *
     * @param array<string,mixed> $merged
     */
    private static function lookupObject(string $type, array $merged): ?string
    {
        if (is_string($merged['autocomplete']['object'] ?? null)) {
            return $merged['autocomplete']['object'];
        }
        return $type === 'premium-post-filter' ? 'post' : null;
    }

    /**
     * Units a control accepts: its `size_units`, plus units Elementor itself
     * stores by default that are missing from them (rotate/skew device copies
     * default to `deg`: Elementor 4.3.5 includes/base/element-base.php:871-887).
     *
     * @param array<int|string,mixed> $sizeUnits
     * @param mixed $fallback
     * @param array<string,mixed> $devices
     * @return list<string>
     */
    private static function units(array $sizeUnits, $fallback, array $devices): array
    {
        $units = array_values(array_map('strval', array_filter($sizeUnits, 'is_scalar')));
        foreach (array_merge([$fallback], array_values($devices)) as $value) {
            $unit = is_array($value) && is_string($value['unit'] ?? null) ? $value['unit'] : '';
            if (preg_match('/\A(?:[a-z]{1,8}|%)\z/', $unit) === 1 && !in_array($unit, $units, true)) {
                $units[] = $unit;
            }
        }
        return $units;
    }

    /**
     * The CSS unit a slider's selectors hard-code after `{{SIZE}}` while
     * never using `{{UNIT}}` (e.g. rotate `{{SIZE}}deg`, Elementor 4.3.5
     * includes/base/element-base.php:943); the stored `unit` is then inert.
     *
     * @param mixed $selectors
     */
    private static function cssUnit($selectors): ?string
    {
        if (!is_array($selectors) || $selectors === []) {
            return null;
        }
        $found = null;
        foreach ($selectors as $css) {
            if (!is_string($css) || str_contains($css, '{{UNIT}}')) {
                return null;
            }
            if (!preg_match_all('/\{\{SIZE\}\}([a-z]{1,8}|%)?/', $css, $m)) {
                continue;
            }
            foreach ($m[1] as $unit) {
                if ($unit === '' || ($found !== null && $found !== $unit)) {
                    return null;
                }
                $found = $unit;
            }
        }
        return $found;
    }

    /**
     * Option keys as strings: `options` keys, `groups[].options` flattened;
     * null for types without options. `url` options are feature switches.
     *
     * @param array<string,mixed> $control
     * @param array<string,mixed> $merged
     * @return list<string>|null
     */
    private function options(string $type, array $control, array $merged): ?array
    {
        if ($type === 'url') {
            return null;
        }
        if (!array_key_exists('options', $control) && !array_key_exists('groups', $control)) {
            // Only the type's own options: shared by every control of the type (the font list is long).
            if (!array_key_exists($type, $this->typeOptions)) {
                $this->typeOptions[$type] = self::optionKeys($merged);
            }
            return $this->typeOptions[$type];
        }
        return self::optionKeys($merged);
    }

    /**
     * @param array<string,mixed> $merged
     * @return list<string>|null
     */
    private static function optionKeys(array $merged): ?array
    {
        $keys = null;
        $animations = in_array($merged['type'] ?? null, ['animation', 'exit_animation', 'hover_animation'], true);
        if (is_array($merged['options'] ?? null)) {
            $keys = [];
            foreach ($merged['options'] as $option => $label) {
                if ($animations && is_array($label)) {
                    // Grouped animations: group label => [key => title]
                    // (Elementor 4.3.5 includes/controls/animation.php:80-125).
                    foreach (array_keys($label) as $inner) {
                        $keys[] = (string) $inner;
                    }
                    continue;
                }
                $keys[] = (string) $option;
            }
        }
        if (is_array($merged['groups'] ?? null)) {
            foreach ($merged['groups'] as $group) {
                if (is_array($group) && is_array($group['options'] ?? null)) {
                    $keys ??= [];
                    foreach (array_keys($group['options']) as $option) {
                        $keys[] = (string) $option;
                    }
                }
            }
        }
        return $keys === null ? null : array_values(array_unique($keys));
    }

    /**
     * Device defaults: the default of each expanded copy, or
     * `{device}_default` of a single responsive control (Elementor 4.3.5
     * includes/base/controls-stack.php:924-977).
     *
     * @param array<string,mixed> $control
     * @param list<string> $devices
     * @param array<string,mixed> $copies
     * @return array<string,mixed>
     */
    private static function deviceDefaults(array $control, array $devices, array $copies): array
    {
        $out = [];
        foreach ($devices as $device) {
            if (array_key_exists($device, $copies)) {
                $out[$device] = $copies[$device];
            } elseif (array_key_exists($device . '_default', $control)) {
                $out[$device] = $control[$device . '_default'];
            }
        }
        return $out;
    }

    /**
     * Defaults of the expanded device copies, by base key and device.
     *
     * @param array<string,array<string,mixed>> $keyed
     * @param array<string,list<string>> $devs
     * @return array<string,array<string,mixed>>
     */
    private static function copyDefaults(array $keyed, array $devs): array
    {
        $out = [];
        foreach ($keyed as $key => $control) {
            if (isset($devs[$key]) || !array_key_exists('default', $control)) {
                continue;
            }
            $device = Responsive::copyDevice($key, $control);
            if ($device === null) {
                continue;
            }
            $base = substr($key, 0, -strlen('_' . $device));
            if (isset($devs[$base])) {
                $out[$base][$device] = $control['default'];
            }
        }
        return $out;
    }

    /**
     * Groups by key: from `classes`, from `groupType` + `groupPrefix`, and
     * popover starters (`groupPrefix` only) typed after their fields.
     *
     * @param array<string,array<string,mixed>> $keyed
     * @return array<string,array{type:string,prefix:string,field:string}>
     */
    private static function groups(array $keyed): array
    {
        $out = [];
        $prefixes = [];
        foreach ($keyed as $key => $control) {
            $group = self::groupOf($key, $control);
            if ($group !== null) {
                $out[$key] = $group;
                $prefixes[$group['prefix']] ??= $group['type'];
            }
        }
        foreach ($keyed as $key => $control) {
            $prefix = is_string($control['groupPrefix'] ?? null) ? $control['groupPrefix'] : '';
            if (isset($out[$key]) || $prefix === '' || !isset($prefixes[$prefix]) || !str_starts_with($key, $prefix) || $key === $prefix) {
                continue;
            }
            $out[$key] = ['type' => $prefixes[$prefix], 'prefix' => $prefix, 'field' => substr($key, strlen($prefix))];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $control
     * @return array{type:string,prefix:string,field:string}|null
     */
    private static function groupOf(string $key, array $control): ?array
    {
        if (is_string($control['classes'] ?? null) && preg_match(self::GROUP_CLASSES, $control['classes'], $m)) {
            $field = $m[2];
            if (strlen($key) > strlen($field) && str_ends_with($key, $field)) {
                return ['type' => $m[1], 'prefix' => substr($key, 0, -strlen($field)), 'field' => $field];
            }
        }
        $type = is_string($control['groupType'] ?? null) ? $control['groupType'] : '';
        $prefix = is_string($control['groupPrefix'] ?? null) ? $control['groupPrefix'] : '';
        if ($type !== '' && $prefix !== '' && str_starts_with($key, $prefix) && $key !== $prefix) {
            return ['type' => $type, 'prefix' => $prefix, 'field' => substr($key, strlen($prefix))];
        }
        return null;
    }

    /**
     * `colors` for a colour control, `typography` for a typography group's
     * starter (the only key a typography global is stored on: Elementor 4.3.5
     * includes/controls/groups/typography.php:434-444).
     *
     * @param array{type:string,prefix:string,field:string}|null $group
     */
    private static function globalKind(string $type, ?array $group): ?string
    {
        if ($type === 'color') {
            return 'colors';
        }
        if ($group !== null && $group['type'] === 'typography' && $type === 'popover_toggle') {
            return 'typography';
        }
        return null;
    }

    /**
     * @param array<int|string,mixed> $stack
     * @return array<string,array<string,mixed>>
     */
    private static function keyed(array $stack): array
    {
        $out = [];
        foreach ($stack as $key => $control) {
            if (!is_array($control)) {
                continue;
            }
            if (is_int($key)) {
                if (!is_scalar($control['name'] ?? null)) {
                    continue;
                }
                $key = (string) $control['name'];
            }
            $out[(string) $key] = $control;
        }
        return $out;
    }

    /** @param mixed $value */
    private static function text($value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @param mixed $value */
    private static function label($value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }
        $text = self::clean($text, self::LABEL_MAX);
        return $text === '' ? null : $text;
    }

    /** Plain one-line text (wp_strip_all_tags steps without WordPress), capped. */
    public static function clean(string $text, int $max): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure helper that also runs without WordPress; it repeats wp_strip_all_tags' steps (script/style removed above).
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text, 'UTF-8') > $max) {
            $text = rtrim(mb_substr($text, 0, max(0, $max - 1), 'UTF-8')) . '…';
        }
        return $text;
    }

    /**
     * A number or null (`''` is Elementor's "no limit").
     *
     * @param mixed $value
     * @return int|float|null
     */
    private static function number($value)
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        return is_string($value) && is_numeric($value) ? $value + 0 : null;
    }
}
