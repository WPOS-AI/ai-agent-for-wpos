<?php
/**
 * el_settings `popup` (03 §1, §4.2; 01 §1): Elementor Pro popup triggers and
 * timing, typed and validated, written through Pro's own popup document API.
 *
 * Where Pro keeps them (Elementor Pro 4.3.2):
 *  - post meta `_elementor_popup_display_settings` (modules/popup/document.php:22
 *    DISPLAY_SETTINGS_META_KEY) = ['triggers' => [...], 'timing' => [...]], each
 *    a flat map of control values. Pro reads it with get_display_settings_data()
 *    = get_main_meta() and writes it with save_display_settings_data() =
 *    update_main_meta() (document.php:111-117; Elementor core/base/document.php
 *    get_main_meta/update_main_meta: get/update_post_meta on get_main_id(), the
 *    parent of a revision). So there is one copy, on the main post: no draft.
 *    Pro's editor writes it through the ajax action pro_popup_save_display_settings
 *    (popup/module.php:227-239: save_display_settings_data on the editor's
 *    document) after every document save, autosaves included (Pro
 *    assets/js/editor.js PopupSave hook on document/save/save; Elementor's
 *    document/save/auto runs document/save/save with status autosave), and a
 *    template import writes it the same way (document.php:150-154).
 *    get_display_settings() reads `$settings['triggers']` and
 *    `$settings['timing']` without isset (document.php:54-80), so both keys are
 *    always written.
 *  - The controls are Pro's DisplaySettings\Triggers and DisplaySettings\Timing
 *    stacks (display-settings/triggers.php, timing.php). Each "group" is a
 *    SWITCHER control named after the group, value 'yes' when on, preceded by
 *    a HEADING `<group>_heading` (display-settings/base.php:16-38); a group's
 *    options are controls `<group>_<option>` whose condition holds
 *    `<group> => 'yes'` (base.php:40-57). Group names cannot be told apart by
 *    prefix (`scrolling` and `scrolling_to`), so groups and options are read
 *    from the registered controls, never from key prefixes.
 *  - On the front end the triggers only run where the popup is printed by its
 *    display conditions (document.php:119-135 get_frontend_settings).
 *
 * The typed shape: `{triggers?: {<group>: G}, timing?: {<group>: G}}`, where G is
 * `true` (on; options unchanged, Pro's defaults where none are stored), an
 * object of options (on; each option set, `null` resets one to Pro's default),
 * or `false` / `null` (off: the switch and the group's stored options are
 * removed). Groups not named are kept. The read shape (el_get view full
 * `popup`) lists the groups that are on with their stored options.
 *
 * Elementor drops control `options` outside the editor, the preview and REST
 * requests (includes/base/controls-stack.php:453-491 add_control,
 * core/frontend/performance.php should_optimize_controls, Elementor 4.3.5),
 * so the allowed values of a select are taken from the registered control
 * when it kept them, else from the same source Pro builds them from
 * (fallbackOptions()).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Document\BaseHash;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class PopupDisplay
{
    /** Elementor Pro's popup document type (modules/popup/document.php:29-31 get_type, Pro 4.3.2). */
    public const DOC_TYPE = 'popup';

    /** modules/popup/document.php:22 DISPLAY_SETTINGS_META_KEY (Pro 2.4-4.3.2). */
    public const META = '_elementor_popup_display_settings';

    /** The two parts of the meta, also the keys of el_settings `popup` (document.php:54-80). */
    public const PARTS = ['triggers', 'timing'];

    /** Pro's popup document class (modules/popup/document.php, Pro 4.3.2). */
    private const PRO_DOCUMENT = '\\ElementorPro\\Modules\\Popup\\Document';

    /**
     * Select option keys Pro 4.3.2 defines statically, for when Elementor has
     * trimmed `options` from the registered control (see the class docblock):
     * display-settings/triggers.php:53-59 and timing.php:72-152, :232-256.
     * Roles and devices are built at runtime as Pro builds them (fallbackOptions()).
     */
    private const STATIC_OPTIONS = [
        'triggers' => [
            'scrolling_direction' => ['down', 'up'],
        ],
        'timing' => [
            'times_period' => ['', 'session', 'day', 'week', 'month'],
            'times_count' => ['', 'close'],
            'url_action' => ['show', 'hide', 'regex'],
            'sources_sources' => ['search', 'external', 'internal'],
            'logged_in_users' => ['all', 'custom'],
            'browsers_browsers' => ['all', 'custom'],
            'browsers_browsers_options' => ['ie', 'chrome', 'edge', 'firefox', 'safari'],
            'schedule_timezone' => ['site', 'visitor'],
        ],
    ];

    /** Elementor's control types (includes/managers/controls.php constants, Elementor 3.0-4.3.5). */
    private const SWITCHER = 'switcher';
    private const HEADING = 'heading';
    private const HIDDEN = 'hidden';

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * The shape of el_settings `popup`, before Pro is asked: an object holding
     * only `triggers` and/or `timing`, each a non-empty object of group =>
     * true | false | null | object.
     *
     * @param mixed $popup
     * @throws EngineError el_invalid_input
     */
    public static function checkShape($popup): void
    {
        if (!is_array($popup) || $popup === [] || array_is_list($popup)) {
            throw EngineError::invalidInput('popup must be an object with triggers and/or timing', ['path' => 'popup']);
        }
        foreach ($popup as $part => $groups) {
            $part = (string) $part;
            if (!in_array($part, self::PARTS, true)) {
                throw EngineError::invalidInput("popup.{$part} is not a part of Pro's popup display settings (valid: triggers, timing)", ['path' => "popup.{$part}", 'valid' => self::PARTS]);
            }
            if (!is_array($groups) || $groups === [] || array_is_list($groups)) {
                throw EngineError::invalidInput("popup.{$part} must be an object keyed by {$part} name", ['path' => "popup.{$part}"]);
            }
            foreach ($groups as $group => $value) {
                if ($value === null || is_bool($value) || (is_array($value) && ($value === [] || !array_is_list($value)))) {
                    continue;
                }
                throw EngineError::invalidInput("popup.{$part}.{$group} must be true, false, null or an object of its options", ['path' => "popup.{$part}.{$group}"]);
            }
        }
    }

    /**
     * Refuse `triggers` / `timing` as plain page settings of a popup: Pro never
     * reads them from `_elementor_page_settings` (they live in their own meta,
     * document.php:111-117), so the save would do nothing visible. A null (removing
     * such a key, e.g. one an earlier write left) is allowed, and so is a value
     * equal to the stored one (a pulled document pushed back unchanged).
     *
     * @param array<string,mixed>|null $patch
     * @param array<string,mixed> $current the page settings the patch applies to
     * @throws EngineError el_invalid_input
     */
    public static function refuseStraySettings(?array $patch, array $current = []): void
    {
        foreach (self::PARTS as $part) {
            if (!is_array($patch) || !array_key_exists($part, $patch) || $patch[$part] === null) {
                continue;
            }
            if (array_key_exists($part, $current) && (new BaseHash())->canonicalJson($current[$part]) === (new BaseHash())->canonicalJson($patch[$part])) {
                continue;
            }
            throw EngineError::invalidInput(
                "settings.{$part} is not a page setting of a popup: Elementor Pro keeps popup {$part} in their own meta and never reads them from page settings. Use the popup field (popup.{$part})",
                ['key' => $part, 'path' => 'settings.' . $part, 'hint' => "el_settings {\"popup\": {\"{$part}\": {...}}}"]
            );
        }
    }

    /**
     * The groups and options of one part, from Pro's registered controls
     * (Controls_Stack::get_controls() of DisplaySettings\Triggers / Timing).
     *
     * @param array<string,array<string,mixed>> $controls control name => args
     * @param array<string,list<string>> $fallback option name (prefixed) => allowed keys, for selects whose options Elementor trimmed
     * @return array<string,array<string,array{type:string,multiple:bool,options:list<string>|null,min:int|float|null,max:int|float|null}>> group => option => rule
     */
    public static function registryFromControls(array $controls, array $fallback = []): array
    {
        $groups = [];
        foreach ($controls as $name => $control) {
            $name = (string) $name;
            if (($control['type'] ?? null) === self::SWITCHER && isset($controls[$name . '_heading']) && ($controls[$name . '_heading']['type'] ?? null) === self::HEADING) {
                $groups[$name] = [];
            }
        }
        foreach ($controls as $name => $control) {
            $name = (string) $name;
            $type = (string) ($control['type'] ?? '');
            if ($type === self::HIDDEN || $type === self::SWITCHER || $type === self::HEADING || isset($groups[$name])) {
                continue;
            }
            $condition = isset($control['condition']) && is_array($control['condition']) ? $control['condition'] : [];
            foreach ($groups as $group => $_) {
                $prefix = $group . '_';
                if (($condition[$group] ?? null) !== 'yes' || !str_starts_with($name, $prefix)) {
                    continue;
                }
                $options = isset($control['options']) && is_array($control['options']) && $control['options'] !== []
                    ? array_map('strval', array_keys($control['options']))
                    : ($fallback[$name] ?? null);
                $groups[$group][substr($name, strlen($prefix))] = [
                    'type' => $type,
                    'multiple' => !empty($control['multiple']),
                    'options' => $options,
                    'min' => isset($control['min']) && is_numeric($control['min']) ? $control['min'] + 0 : null,
                    'max' => isset($control['max']) && is_numeric($control['max']) ? $control['max'] + 0 : null,
                ];
                break;
            }
        }
        return $groups;
    }

    /**
     * Stored meta as both parts, each a map (a missing or malformed meta reads
     * as empty, as document.php:54-63 reads it).
     *
     * @param mixed $stored
     * @return array{triggers:array<string,mixed>,timing:array<string,mixed>}
     */
    public static function normalise($stored): array
    {
        $out = ['triggers' => [], 'timing' => []];
        if (!is_array($stored)) {
            return $out;
        }
        foreach (self::PARTS as $part) {
            if (isset($stored[$part]) && is_array($stored[$part])) {
                $out[$part] = $stored[$part];
            }
        }
        return $out;
    }

    /**
     * Apply a typed patch to the stored meta, validating every group and
     * option against the registry. Keys of the stored meta the patch does not
     * touch are kept as they are.
     *
     * @param array{triggers:array<string,mixed>,timing:array<string,mixed>} $stored normalise()d
     * @param array<string,array<string,mixed>> $patch checkShape()d
     * @param array<string,array<string,array<string,array<string,mixed>>>> $registry part => registryFromControls()
     * @return array{triggers:array<string,mixed>,timing:array<string,mixed>}
     * @throws EngineError el_invalid_input
     */
    public static function merge(array $stored, array $patch, array $registry): array
    {
        $out = $stored;
        foreach ($patch as $part => $groups) {
            $part = (string) $part;
            $known = $registry[$part] ?? [];
            foreach ($groups as $group => $value) {
                $group = (string) $group;
                if (!isset($known[$group])) {
                    throw EngineError::invalidInput(
                        "popup.{$part}.{$group} is not one of Elementor Pro's popup {$part}: " . implode(', ', array_keys($known)),
                        ['path' => "popup.{$part}.{$group}", 'valid' => array_keys($known)]
                    );
                }
                $options = $known[$group];
                if ($value === null || $value === false) {
                    unset($out[$part][$group]);
                    foreach (array_keys($options) as $option) {
                        unset($out[$part][$group . '_' . $option]);
                    }
                    continue;
                }
                $out[$part][$group] = 'yes';
                if (!is_array($value)) {
                    continue;
                }
                foreach ($value as $option => $v) {
                    $option = (string) $option;
                    $path = "popup.{$part}.{$group}.{$option}";
                    if (!isset($options[$option])) {
                        $valid = array_keys($options);
                        throw EngineError::invalidInput(
                            "{$path} is not an option of {$group}" . ($valid === [] ? " ({$group} has no options: pass true)" : ': ' . implode(', ', $valid)),
                            ['path' => $path, 'valid' => $valid]
                        );
                    }
                    if ($v === null) {
                        unset($out[$part][$group . '_' . $option]);
                        continue;
                    }
                    $out[$part][$group . '_' . $option] = self::checkValue($path, $v, $options[$option]);
                }
            }
        }
        self::checkSchedule($out['timing'] ?? []);
        return $out;
    }

    /**
     * The read shape: per part, the groups that are on, each with its stored
     * options (unprefixed). Unknown stored keys are left out.
     *
     * @param array{triggers:array<string,mixed>,timing:array<string,mixed>} $stored normalise()d
     * @param array<string,array<string,array<string,array<string,mixed>>>> $registry
     * @return array<string,array<string,array<string,mixed>>>
     */
    public static function typed(array $stored, array $registry): array
    {
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = [];
            foreach ($registry[$part] ?? [] as $group => $options) {
                if (($stored[$part][$group] ?? null) !== 'yes') {
                    continue;
                }
                $row = [];
                foreach (array_keys($options) as $option) {
                    $key = $group . '_' . $option;
                    if (array_key_exists($key, $stored[$part])) {
                        $row[$option] = $stored[$part][$key];
                    }
                }
                $out[$part][$group] = $row;
            }
        }
        return $out;
    }

    /**
     * One option value against its control (Pro 4.3.2 uses number, select,
     * select2, text and date_time; any other type takes a scalar or a list of
     * scalars).
     *
     * @param mixed $v
     * @param array<string,mixed> $rule
     * @return mixed the value to store
     * @throws EngineError el_invalid_input
     */
    public static function checkValue(string $path, $v, array $rule)
    {
        $type = (string) $rule['type'];
        $options = $rule['options'];
        $bad = static fn (string $what, array $data = []): EngineError => EngineError::invalidInput("{$path} {$what}", ['path' => $path] + $data);

        switch ($type) {
            case 'number':
                if (!is_int($v) && !is_float($v)) {
                    throw $bad('must be a number');
                }
                if ($rule['min'] !== null && $v < $rule['min']) {
                    throw $bad("must be at least {$rule['min']}");
                }
                if ($rule['max'] !== null && $v > $rule['max']) {
                    throw $bad("must be at most {$rule['max']}");
                }
                return $v;

            case 'select':
            case 'select2':
                if (!empty($rule['multiple'])) {
                    if (!is_array($v) || ($v !== [] && !array_is_list($v))) {
                        throw $bad('must be a list' . ($options !== null ? ' of: ' . self::showOptions($options) : ''), $options !== null ? ['valid' => $options] : []);
                    }
                    foreach ($v as $item) {
                        if (!is_string($item) || ($options !== null && !in_array($item, $options, true))) {
                            throw $bad('holds ' . json_encode($item) . ($options !== null ? ', not one of: ' . self::showOptions($options) : ', not a string'), $options !== null ? ['valid' => $options] : []);
                        }
                    }
                    return array_values(array_unique($v));
                }
                if (!is_string($v) || ($options !== null && !in_array($v, $options, true))) {
                    throw $bad('must be one of: ' . ($options !== null ? self::showOptions($options) : 'a string'), $options !== null ? ['valid' => $options] : []);
                }
                return $v;

            case 'text':
                if (!is_string($v)) {
                    throw $bad('must be a string');
                }
                return $v;

            case 'date_time':
                // Elementor's date_time control is a flatpickr with enableTime (editor control view, assets/js/editor.js,
                // Elementor 4.3.5), whose default format is "Y-m-d H:i".
                if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v) !== 1) {
                    throw $bad('must be a date and time "YYYY-MM-DD HH:MM"');
                }
                return $v;

            default:
                if (is_scalar($v) || (is_array($v) && array_is_list($v) && array_filter($v, static fn ($x): bool => !is_scalar($x)) === [])) {
                    return $v;
                }
                throw $bad('must be a scalar or a list of scalars');
        }
    }

    /**
     * Pro's schedule end must not be before its start (timing.php:258-288,
     * the controls' `validation` date_time rule, enforced by Pro's editor only).
     *
     * @param array<string,mixed> $timing
     * @throws EngineError el_invalid_input
     */
    public static function checkSchedule(array $timing): void
    {
        $start = $timing['schedule_start_date'] ?? null;
        $end = $timing['schedule_end_date'] ?? null;
        if (($timing['schedule'] ?? null) === 'yes' && is_string($start) && is_string($end) && $start !== '' && $end !== '' && strcmp($start, $end) > 0) {
            throw EngineError::invalidInput('popup.timing.schedule.end_date must not be before start_date', ['path' => 'popup.timing.schedule.end_date']);
        }
    }

    /**
     * Same meta, ignoring key order (01 §5 canonical JSON).
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function same(array $a, array $b): bool
    {
        $hash = new BaseHash();
        return $hash->canonicalJson($a) === $hash->canonicalJson($b);
    }

    /** @param list<string> $options */
    private static function showOptions(array $options): string
    {
        return implode(', ', array_map(static fn (string $o): string => $o === '' ? '"" (empty)' : $o, $options));
    }

    // ------------------------------------------------------------------
    // Elementor Pro
    // ------------------------------------------------------------------

    /** Whether $doc is a popup document (its Elementor type, `_elementor_template_type`). */
    public static function isPopup(DocumentRef $doc): bool
    {
        return $doc->docType === self::DOC_TYPE;
    }

    /**
     * Pro's popup document object for $doc, the one its editor ajax saves
     * through (module.php:234-239). Refuses a document that is not a popup, and
     * a popup Pro did not load as its popup document (Pro inactive, or an
     * unlicensed Pro on a site that had no popup at boot, module.php:44, :309-311).
     *
     * @throws EngineError el_invalid_input
     */
    public function document(DocumentRef $doc): object
    {
        if (!self::isPopup($doc)) {
            throw EngineError::invalidInput(
                'popup (triggers and timing) is only for Elementor Pro popup documents; this document is ' . ($doc->docType ?? 'not typed'),
                ['path' => 'popup', 'doc_type' => $doc->docType]
            );
        }
        $class = self::PRO_DOCUMENT;
        $document = class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->documents)
            ? \Elementor\Plugin::$instance->documents->get($doc->postId)
            : null;
        if (!class_exists($class) || !($document instanceof $class) || !method_exists($document, 'save_display_settings_data') || !method_exists($document, 'get_display_settings')) {
            throw EngineError::invalidInput(
                'Elementor Pro did not load this popup as its popup document (Pro inactive, or Pro\'s popup module is off on this site), so its triggers and timing cannot be written',
                ['path' => 'popup', 'doc_type' => $doc->docType]
            );
        }
        return $document;
    }

    /**
     * Groups and options of both parts from the document's DisplaySettings
     * stacks (document.php:54-80 get_display_settings, :82-101 the editor config).
     *
     * @return array<string,array<string,array<string,array<string,mixed>>>>
     */
    public function registry(object $document): array
    {
        /** @var array<string,object> $stacks */
        $stacks = $document->get_display_settings();
        $out = [];
        foreach (self::PARTS as $part) {
            $controls = isset($stacks[$part]) && method_exists($stacks[$part], 'get_controls') ? (array) $stacks[$part]->get_controls() : [];
            $out[$part] = self::registryFromControls($controls, self::fallbackOptions($part));
        }
        return $out;
    }

    /** The stored meta, as Pro reads it (document.php:111-113), normalised. */
    public function stored(object $document): array
    {
        $id = method_exists($document, 'get_main_id') ? (int) $document->get_main_id() : 0;
        if ($id > 0 && function_exists('wp_cache_delete')) {
            wp_cache_delete($id, 'post_meta');
        }
        return self::normalise($document->get_display_settings_data());
    }

    /**
     * Save through Pro's own document API (document.php:115-117, the call its
     * editor ajax makes, module.php:234-239): update_main_meta on the main post.
     *
     * @param array{triggers:array<string,mixed>,timing:array<string,mixed>} $merged
     */
    public function save(object $document, array $merged): void
    {
        $document->save_display_settings_data(['triggers' => $merged['triggers'], 'timing' => $merged['timing']]);
    }

    /**
     * The select options of $part as Pro builds them, for controls Elementor
     * trimmed: the static ones (STATIC_OPTIONS), roles from $wp_roles
     * (timing.php:158-164) and devices = desktop + the active breakpoints
     * (timing.php:192-202), Pro 4.3.2.
     *
     * @return array<string,list<string>>
     */
    public static function fallbackOptions(string $part): array
    {
        $out = self::STATIC_OPTIONS[$part] ?? [];
        if ($part !== 'timing') {
            return $out;
        }
        $roles = function_exists('wp_roles') ? wp_roles() : null;
        if (is_object($roles) && isset($roles->roles) && is_array($roles->roles)) {
            $out['logged_in_roles'] = array_map('strval', array_keys($roles->roles));
        }
        $devices = ['desktop'];
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->breakpoints)) {
            foreach (array_keys((array) \Elementor\Plugin::$instance->breakpoints->get_active_breakpoints()) as $key) {
                $devices[] = (string) $key;
            }
        }
        $out['devices_devices'] = $devices;
        return $out;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
