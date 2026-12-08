<?php
/**
 * Warnings for V3 settings (02 §3.3, 03 §4.3): every key is checked against
 * the widget's schema; unknown keys (el_setting_unknown), type mismatches
 * (el_setting_type) and __globals__ references to missing globals
 * (el_global_missing) are KEPT and reported, never coerced. String settings
 * of a user without unfiltered_html go through wp_kses_post (el_html_filtered).
 *
 * check() never changes the node: it only reads SchemaValidator::validate()'s
 * errors, never its normalised value (that applies `default`s).
 *
 * What is checked, per key of `settings` (and, the same way, per key of each
 * repeater row):
 *  - a key that is not a property of the schema is el_setting_unknown;
 *  - a value that does not validate against its property's fragment is
 *    el_setting_type (`expected` describes the fragment);
 *  - `__globals__` / `__dynamic__` entries: an entry for a key that cannot be
 *    bound is el_setting_unknown (key `__globals__.<key>`), a malformed
 *    reference el_setting_type, and a well-formed global reference to a
 *    color / typography the active kit does not hold el_global_missing.
 * Nodes whose type is not a registered V3 type (V4 atomic nodes, unknown
 * types) get no warnings here: AtomicValidator and the writer's
 * el_unknown_type check handle them.
 *
 * filterHtml() runs on any node (V3 or V4), as Elementor's own save does.
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Contract\SchemaValidator;
use WPOS\ElementorEngine\Driver\V3\Schema\SchemaBuilder;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Result;

final class SettingsCheck
{
    /**
     * A global reference (Elementor 4.3.5 core/kits/documents/tabs/global-colors.php:14,
     * global-typography.php:15: `globals/colors?id=primary`): kind and id.
     */
    private const GLOBAL_REF = '~\Aglobals/([a-z_-]+)\?id=([^&\s]+)\z~';

    /** Values listed before an enum description is cut. */
    private const ENUM_SHOWN = 8;

    /** Fill value of {id} for a node that has no id yet. */
    private const NO_ID = 'a new element';

    private SchemaValidator $validator;

    /** @var \Closure(): (array<string,list<string>>|null) */
    private \Closure $globalsLoader;

    /** @var array<string,list<string>>|null|false false = not loaded yet */
    private array|null|false $globals = false;

    /** @var \Closure(): bool */
    private \Closure $unfiltered;

    /** @var \Closure(string): string */
    private \Closure $kses;

    /** @var \Closure(): bool */
    private \Closure $ksesScalars;

    /**
     * @param \Closure|null $globals fn(): ?array — global ids of the active kit by kind
     *                               (`colors`, `typography`), null when they cannot be read;
     *                               default reads the active kit as Elementor's globals endpoints do
     * @param \Closure|null $unfiltered fn(): bool — whether the acting user may post unfiltered HTML;
     *                                  default current_user_can('unfiltered_html')
     * @param \Closure|null $kses fn(string): string; default wp_kses_post
     * @param \Closure|null $ksesScalars fn(): bool — whether the active Elementor filters every
     *                                   non-bool, non-null value rather than only strings (3.x);
     *                                   default: Elementor is loaded and has no Utils::kses_post_deep
     */
    public function __construct(
        private readonly SchemaBuilder $schemas = new SchemaBuilder(),
        ?\Closure $globals = null,
        ?\Closure $unfiltered = null,
        ?\Closure $kses = null,
        ?\Closure $ksesScalars = null,
    ) {
        $this->validator = new SchemaValidator([]);
        $this->globalsLoader = $globals ?? static fn (): ?array => self::elementorGlobals();
        $this->unfiltered = $unfiltered ?? static fn (): bool => function_exists('current_user_can') && current_user_can('unfiltered_html');
        $this->kses = $kses ?? static fn (string $value): string => wp_kses_post($value);
        // Elementor 3.35.9 core/base/document.php:839-843 has no Utils::kses_post_deep and
        // inlines map_deep + wp_kses_post on every non-bool, non-null value; Elementor 4.3.5
        // includes/utils.php:926-930 (Utils::kses_post_deep) filters strings only.
        $this->ksesScalars = $ksesScalars ?? static fn (): bool => class_exists('\Elementor\Utils')
            && !method_exists('\Elementor\Utils', 'kses_post_deep');
    }

    /**
     * Warnings (Result::warning rows) for one node's settings.
     *
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     *
     * @see spec/elementor-engine/02-drivers.md §3.3
     */
    public function check(array $node, ?int $opIndex = null): array
    {
        $settings = $node['settings'] ?? null;
        if (!is_array($settings) || $settings === []) {
            return [];
        }
        $type = self::typeOf($node);
        if ($type === null) {
            return [];
        }
        try {
            $schema = $this->schemas->schema($type);
        } catch (EngineError $e) {
            // Not a V3 type here (a V4 atomic node, an unregistered type) or no
            // Elementor: other checks own those cases (02 §3.2, §3.4).
            if (in_array($e->errorCode(), [ErrorCodes::EL_UNKNOWN_TYPE, ErrorCodes::EL_ELEMENTOR_INACTIVE], true)) {
                return [];
            }
            throw $e;
        }
        $ctx = [
            'type' => $type,
            'id' => is_string($node['id'] ?? null) && $node['id'] !== '' ? $node['id'] : null,
            'i' => $opIndex,
        ];
        $warnings = [];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $this->checkObject($settings, $properties, '', $ctx, $warnings);
        return $warnings;
    }

    /**
     * wp_kses_post on string settings when the acting user lacks
     * unfiltered_html; returns the filtered node and el_html_filtered warnings.
     *
     * Same rule as Elementor's own save (Elementor 4.3.5 core/base/document.php:856-858:
     * `if ( ! current_user_can( 'unfiltered_html' ) ) $data = Utils::kses_post_deep( $data );`,
     * includes/utils.php:926-930 map_deep + wp_kses_post on every string). Every string
     * at any depth of `settings` is filtered; one warning per changed value, keyed by its
     * path (`title`, `tabs[0].tab_content`). Child nodes are not touched (the writer calls
     * this per new or changed node).
     *
     * Elementor 3.x has no Utils::kses_post_deep: its save runs wp_kses_post on every
     * non-bool, non-null value (Elementor 3.35.9 core/base/document.php:839-843:
     * `map_deep( $data, fn => is_bool( $value ) || is_null( $value ) ? $value : wp_kses_post( $value ) )`),
     * so ints and floats are stored as strings (`3` becomes `"3"`). There the same is
     * predicted here, so the returned node is what Elementor stores. That conversion is
     * Elementor's, not the engine's, and changes no HTML: it gets no el_html_filtered
     * warning unless kses changed the value beyond its string form.
     *
     * @param array<string,mixed> $node
     * @return array{node:array<string,mixed>,warnings:list<array<string,mixed>>}
     */
    public function filterHtml(array $node, ?int $opIndex = null): array
    {
        if (!isset($node['settings']) || !is_array($node['settings']) || $node['settings'] === []) {
            return ['node' => $node, 'warnings' => []];
        }
        if (($this->unfiltered)()) {
            return ['node' => $node, 'warnings' => []];
        }
        $changed = [];
        $node['settings'] = $this->ksesDeep($node['settings'], '', $changed, ($this->ksesScalars)());
        $id = is_string($node['id'] ?? null) && $node['id'] !== '' ? $node['id'] : null;
        $warnings = [];
        foreach ($changed as $path) {
            $warnings[] = Result::warning(ErrorCodes::EL_HTML_FILTERED, $id === null ? ['id' => self::NO_ID] : [], $opIndex, $id, $path);
        }
        return ['node' => $node, 'warnings' => $warnings];
    }

    /**
     * Words for what a schema fragment accepts (pure), e.g. `string`,
     * `one of "h1", "h2"`, `number from 0 to 100 or string`,
     * `object {unit, size, sizes}`.
     *
     * @param array<string,mixed>|bool $fragment
     */
    public static function expected(array|bool $fragment, int $depth = 0): string
    {
        if (!is_array($fragment) || !empty($fragment['x-opaque'])) {
            return 'any value';
        }
        if (array_key_exists('const', $fragment)) {
            return self::show($fragment['const']);
        }
        if (isset($fragment['enum']) && is_array($fragment['enum'])) {
            $shown = [];
            foreach ($fragment['enum'] as $value) {
                $s = self::show($value);
                if (!in_array($s, $shown, true)) {
                    $shown[] = $s;
                }
            }
            $more = count($shown) > self::ENUM_SHOWN;
            return 'one of ' . implode(', ', array_slice($shown, 0, self::ENUM_SHOWN)) . ($more ? ', …' : '');
        }
        if (isset($fragment['anyOf']) && is_array($fragment['anyOf'])) {
            $parts = [];
            foreach ($fragment['anyOf'] as $branch) {
                $part = self::expected(is_array($branch) || is_bool($branch) ? $branch : [], $depth);
                if (!in_array($part, $parts, true)) {
                    $parts[] = $part;
                }
            }
            return implode(' or ', $parts);
        }
        if (!isset($fragment['type'])) {
            return 'any value';
        }
        $parts = [];
        foreach ((array) $fragment['type'] as $type) {
            $parts[] = self::typeWords((string) $type, $fragment, $depth);
        }
        return implode(' or ', $parts);
    }

    /**
     * The settings type of a node: widgetType for widgets, else elType (pure).
     *
     * @param array<string,mixed> $node
     */
    public static function typeOf(array $node): ?string
    {
        $elType = $node['elType'] ?? null;
        if (!is_string($elType) || $elType === '') {
            return null;
        }
        if ($elType !== 'widget') {
            return $elType;
        }
        $widgetType = $node['widgetType'] ?? null;
        return is_string($widgetType) && $widgetType !== '' ? $widgetType : null;
    }

    // ------------------------------------------------------------------

    /**
     * @param array<int|string,mixed> $values
     * @param array<string,mixed> $properties
     * @param array{type:string,id:?string,i:?int} $ctx
     * @param list<array<string,mixed>> $warnings
     */
    private function checkObject(array $values, array $properties, string $prefix, array $ctx, array &$warnings): void
    {
        foreach ($values as $key => $value) {
            $key = (string) $key;
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            if ($key === '__globals__' || $key === '__dynamic__') {
                $this->checkBindings($key, $value, $properties[$key] ?? null, $path, $ctx, $warnings);
            } elseif (!array_key_exists($key, $properties) || !is_array($properties[$key])) {
                $warnings[] = $this->unknown($path, $ctx);
            } else {
                $this->checkValue($value, $properties[$key], $path, $ctx, $warnings);
            }
        }
    }

    /**
     * @param mixed $value
     * @param array<string,mixed> $fragment
     * @param array{type:string,id:?string,i:?int} $ctx
     * @param list<array<string,mixed>> $warnings
     */
    private function checkValue($value, array $fragment, string $path, array $ctx, array &$warnings): void
    {
        $rows = self::rowProperties($fragment);
        if ($rows !== null && is_array($value) && array_is_list($value)) {
            // A repeater: each row's keys are checked like settings keys, so a
            // warning names the row field (`tabs[0].tab_title`).
            $shell = $fragment;
            unset($shell['items']);
            if ($this->validator->validate($value, $shell)[1] !== []) {
                $warnings[] = $this->mismatch($path, self::expected($fragment), $ctx);
            }
            foreach ($value as $i => $row) {
                $rowPath = "{$path}[{$i}]";
                if (!is_array($row) || ($row !== [] && array_is_list($row))) {
                    $warnings[] = $this->mismatch($rowPath, 'object', $ctx);
                    continue;
                }
                $this->checkObject($row, $rows, $rowPath, $ctx, $warnings);
            }
            return;
        }
        if ($this->validator->validate($value, $fragment)[1] !== []) {
            $warnings[] = $this->mismatch($path, self::expected($fragment), $ctx);
        }
    }

    /**
     * `__globals__` / `__dynamic__` (Elementor 4.3.5 core/files/css/base.php:834,
     * core/dynamic-tags/manager.php:22): an object from setting key to reference.
     *
     * @param mixed $value
     * @param mixed $fragment the schema's `__globals__` / `__dynamic__` property, if any
     * @param array{type:string,id:?string,i:?int} $ctx
     * @param list<array<string,mixed>> $warnings
     */
    private function checkBindings(string $kind, $value, $fragment, string $path, array $ctx, array &$warnings): void
    {
        $allowed = is_array($fragment) && is_array($fragment['properties'] ?? null) ? $fragment['properties'] : [];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $warnings[] = $fragment === null ? $this->unknown($path, $ctx) : $this->mismatch($path, 'object', $ctx);
            return;
        }
        $what = $kind === '__globals__'
            ? 'a global reference such as "globals/colors?id=primary", or ""'
            : 'a dynamic tag [elementor-tag id="…" name="…" settings="…"], or ""';
        foreach ($value as $key => $ref) {
            $key = (string) $key;
            $entry = $path . '.' . $key;
            if (!array_key_exists($key, $allowed) || !is_array($allowed[$key])) {
                $warnings[] = $this->unknown($entry, $ctx);
                continue;
            }
            if ($this->validator->validate($ref, $allowed[$key])[1] !== []) {
                $warnings[] = $this->mismatch($entry, $what, $ctx);
                continue;
            }
            if ($kind === '__globals__' && is_string($ref) && $ref !== '' && !$this->globalExists($ref)) {
                $warnings[] = Result::warning(
                    ErrorCodes::EL_GLOBAL_MISSING,
                    ['global' => $ref] + ($ctx['id'] === null ? ['id' => self::NO_ID] : []),
                    $ctx['i'],
                    $ctx['id'],
                    $entry,
                );
            }
        }
    }

    /** Whether a well-formed global reference names a global of the active kit. */
    private function globalExists(string $ref): bool
    {
        if ($this->globals === false) {
            try {
                $this->globals = ($this->globalsLoader)();
            } catch (\Throwable $e) {
                $this->globals = null;
            }
        }
        if ($this->globals === null) {
            return true; // The kit cannot be read: no claim either way.
        }
        if (preg_match(self::GLOBAL_REF, $ref, $m) !== 1) {
            return false;
        }
        // Only colors and typography globals exist (Elementor 4.3.5
        // core/editor/data/globals/endpoints/: colors.php, typography.php).
        return in_array($m[2], $this->globals[$m[1]] ?? [], true);
    }

    /**
     * @param array{type:string,id:?string,i:?int} $ctx
     * @return array<string,mixed>
     */
    private function unknown(string $path, array $ctx): array
    {
        return Result::warning(ErrorCodes::EL_SETTING_UNKNOWN, ['type' => $ctx['type']], $ctx['i'], $ctx['id'], $path);
    }

    /**
     * @param array{type:string,id:?string,i:?int} $ctx
     * @return array<string,mixed>
     */
    private function mismatch(string $path, string $expected, array $ctx): array
    {
        return Result::warning(ErrorCodes::EL_SETTING_TYPE, ['type' => $ctx['type'], 'expected' => $expected], $ctx['i'], $ctx['id'], $path);
    }

    /**
     * Row properties of a repeater fragment (Fragments::rows), null otherwise.
     *
     * @param array<string,mixed> $fragment
     * @return array<string,mixed>|null
     */
    private static function rowProperties(array $fragment): ?array
    {
        if (($fragment['type'] ?? null) !== 'array') {
            return null;
        }
        $items = $fragment['items'] ?? null;
        if (!is_array($items) || ($items['type'] ?? null) !== 'object' || !is_array($items['properties'] ?? null)) {
            return null;
        }
        return $items['properties'];
    }

    /**
     * @param mixed $value
     * @param list<string> $changed paths of values kses changed (beyond int/float to string)
     * @param bool $scalars Elementor 3.x rule: ints and floats go through kses too (see filterHtml())
     * @return mixed
     */
    private function ksesDeep($value, string $path, array &$changed, bool $scalars)
    {
        if (is_string($value) || ($scalars && (is_int($value) || is_float($value)))) {
            // wp_kses_post on an int or float works on its string form (wp_kses_no_null's
            // preg_replace), which is what the (string) cast gives.
            $string = (string) $value;
            $filtered = ($this->kses)($string);
            if ($filtered !== $string) {
                $changed[] = $path;
            }
            return $filtered;
        }
        if (!is_array($value)) {
            return $value;
        }
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            if ($path === '') {
                $sub = (string) $key;
            } elseif ($list) {
                $sub = "{$path}[{$key}]";
            } else {
                $sub = $path . '.' . $key;
            }
            $value[$key] = $this->ksesDeep($item, $sub, $changed, $scalars);
        }
        return $value;
    }

    /** @param array<string,mixed> $fragment */
    private static function typeWords(string $type, array $fragment, int $depth): string
    {
        switch ($type) {
            case 'number':
            case 'integer':
                $min = $fragment['minimum'] ?? null;
                $max = $fragment['maximum'] ?? null;
                if ($min !== null && $max !== null) {
                    return "{$type} from {$min} to {$max}";
                }
                if ($min !== null) {
                    return "{$type} of at least {$min}";
                }
                if ($max !== null) {
                    return "{$type} of at most {$max}";
                }
                return $type;
            case 'object':
                $keys = is_array($fragment['properties'] ?? null) ? array_keys($fragment['properties']) : [];
                return $keys === [] ? 'object' : 'object {' . implode(', ', $keys) . '}';
            case 'array':
                if ($depth < 1 && isset($fragment['items']) && (is_array($fragment['items']) || is_bool($fragment['items']))) {
                    return 'list of ' . self::expected($fragment['items'], $depth + 1);
                }
                return 'list';
        }
        return $type;
    }

    /** @param mixed $value */
    private static function show($value): string
    {
        return is_string($value) ? '"' . $value . '"' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Global ids of the active kit, read as Elementor's own globals endpoints
     * read them (the references settings resolve through):
     *  - colors: system_colors + custom_colors of get_settings_for_display(), filter
     *    `elementor/globals/colors/items` (Elementor 4.3.5 core/editor/data/globals/endpoints/colors.php:15-41);
     *  - typography: raw system_typography (or the control default when never saved) +
     *    custom_typography, filter `elementor/globals/typography/items`
     *    (Elementor 4.3.5 core/editor/data/globals/endpoints/typography.php:15-60).
     *
     * @return array<string,list<string>>|null
     */
    private static function elementorGlobals(): ?array
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->kits_manager)) {
            return null;
        }
        $manager = \Elementor\Plugin::$instance->kits_manager;
        // Kits manager (Elementor 3.0-4.3.5 core/kits/manager.php:52 get_active_kit_for_frontend()).
        if (!is_object($manager) || !method_exists($manager, 'get_active_kit_for_frontend')) {
            return null;
        }
        $kit = $manager->get_active_kit_for_frontend();
        if (!is_object($kit) || !method_exists($kit, 'get_settings_for_display')) {
            return null;
        }

        $colors = [];
        foreach (['system_colors', 'custom_colors'] as $key) {
            $items = $kit->get_settings_for_display($key);
            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && isset($item['_id']) && is_scalar($item['_id'])) {
                    $colors[(string) $item['_id']] = ['id' => (string) $item['_id']];
                }
            }
        }
        $colors = apply_filters('elementor/globals/colors/items', $colors);

        $raw = method_exists($kit, 'get_data') ? $kit->get_data('settings') : [];
        if (is_array($raw) && isset($raw['system_typography'])) {
            $system = $raw['system_typography'];
        } else {
            $control = method_exists($kit, 'get_controls') ? $kit->get_controls('system_typography') : null;
            $system = is_array($control) ? ($control['default'] ?? []) : [];
        }
        $custom = method_exists($kit, 'get_settings') ? $kit->get_settings('custom_typography') : [];
        $typography = [];
        foreach (array_merge(is_array($system) ? $system : [], is_array($custom) ? $custom : []) as $item) {
            if (is_array($item) && isset($item['_id']) && is_scalar($item['_id'])) {
                $typography[(string) $item['_id']] = ['id' => (string) $item['_id']];
            }
        }
        $typography = apply_filters('elementor/globals/typography/items', $typography);

        return [
            'colors' => array_map('strval', array_keys(is_array($colors) ? $colors : [])),
            'typography' => array_map('strval', array_keys(is_array($typography) ? $typography : [])),
        ];
    }
}
