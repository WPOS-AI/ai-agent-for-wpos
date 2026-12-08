<?php
/**
 * The active kit (03 §6; el_kit_get, el_kit): V4 global classes,
 * variables and default styles through the V4 driver; V3 global colours and
 * fonts in the kit's system_/custom_colors and system_/custom_typography with
 * one Kit::save() per batch. Results of ops that make Elementor clear the
 * site CSS carry el_site_css_cleared.
 *
 * el_kit runs in three steps:
 *  1. Checks, nothing saved: op fields (only the fields 03 §6 lists), the
 *     whole V3 plan (applied in memory to the kit's four lists), and a dry run
 *     of every V4 op through the driver (field checks, label lookups and the
 *     ability gate: el_invalid_input / el_v4_unavailable). A V4 label lookup
 *     that fails only because an earlier op of the same batch creates that
 *     label is checked for shape instead and resolved when it runs.
 *  2. dry_run: the rows of step 1 (V4 rows add el_dry_run_shallow: Elementor's
 *     kit abilities have no dry run).
 *  3. Run in op order. V4 ops are one ability call each. The V3 ops are one
 *     group saved with one Kit::save() when the run reaches the first V3 op
 *     (03 §6 "one kit save() for the batch"); a batch that changes nothing in
 *     V3 does not save the kit. The first failure stops the run: when nothing
 *     was saved yet it is thrown (the call is refused); otherwise the failed
 *     op reports its error, later ops come back skipped and the outcome is
 *     partial (as el_apply, 03 §2).
 *
 * V3 globals: colours are rows {_id, title, color}; fonts are rows {_id,
 * title, typography_typography: custom, typography_<field>...} (Elementor
 * 4.3.5 core/kits/documents/tabs/global-colors.php:40-132,
 * global-typography.php:40-191; Group_Control_Typography fields,
 * includes/controls/groups/typography.php). A system list the kit never
 * stored starts from its control default (as the editor does). New custom
 * rows get an id in Elementor's format (7 lowercase hex characters). System
 * globals can be changed but not deleted (the editor's item_actions).
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Driver\V4\V4Driver;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Kit
{
    public const V4_OPS = ['class.create', 'class.update', 'class.delete', 'class.reorder', 'variable.create', 'variable.update', 'variable.delete', 'default_style.set'];
    public const V3_OPS = ['color.set', 'color.delete', 'font.set', 'font.delete'];

    /** el_kit_get parts (contracts/tools/el_kit_get.json). */
    public const PARTS = ['all', 'classes', 'variables', 'colors', 'fonts', 'styles'];

    /** The fields each op may carry besides `op` (03 §6). */
    public const OP_FIELDS = [
        'class.create' => ['label', 'css', 'mode'],
        'class.update' => ['id', 'label', 'css', 'new_label', 'mode'],
        'class.delete' => ['id', 'label'],
        'class.reorder' => ['labels'],
        'variable.create' => ['label', 'type', 'value'],
        'variable.update' => ['id', 'label', 'value', 'new_label'],
        'variable.delete' => ['id', 'label'],
        'default_style.set' => ['tag', 'css', 'mode'],
        'color.set' => ['id', 'title', 'value'],
        'color.delete' => ['id'],
        'font.set' => ['id', 'title', 'typography'],
        'font.delete' => ['id'],
    ];

    /**
     * The kit's V3 global lists (Elementor 4.3.5 core/kits/documents/tabs/global-colors.php:104-131,
     * global-typography.php:164-191; Elementor 3.0 the same control names).
     */
    public const SYSTEM_COLORS = 'system_colors';
    public const CUSTOM_COLORS = 'custom_colors';
    public const SYSTEM_FONTS = 'system_typography';
    public const CUSTOM_FONTS = 'custom_typography';
    public const LISTS = [self::SYSTEM_COLORS, self::CUSTOM_COLORS, self::SYSTEM_FONTS, self::CUSTOM_FONTS];

    /** Kit settings meta (Elementor 4.3.5 core/settings/page/manager.php:31 META_KEY); read only, written by Kit::save(). */
    private const SETTINGS_META = '_elementor_page_settings';

    /** Group_Control_Typography fields (Elementor 4.3.5 includes/controls/groups/typography.php:100-340). */
    private const TYPOGRAPHY_FIELDS = ['font_family', 'font_size', 'font_weight', 'text_transform', 'font_style', 'text_decoration', 'line_height', 'letter_spacing', 'word_spacing'];

    /** Its responsive SLIDER fields (typography.php:133, 214, 240, 270: 'responsive' => true). */
    private const SIZE_FIELDS = ['font_size', 'line_height', 'letter_spacing', 'word_spacing'];

    /** Breakpoint suffixes of responsive controls (Elementor 4.3.5 core/breakpoints/manager.php:17-23; desktop has none). */
    private const BREAKPOINT_SUFFIXES = ['mobile', 'mobile_extra', 'tablet', 'tablet_extra', 'laptop', 'widescreen'];

    /** The group toggle a global font row stores (global-typography.php: Group_Control_Typography 'typography' => 'custom'). */
    private const FONT_TOGGLE = 'typography_typography';

    /**
     * @param \Closure|null $readKit test seam: fn(): array{id:int, settings:array<string,mixed>, defaults:array<string,list<array<string,mixed>>>}
     *                              (the active kit's stored settings and the control defaults of its system lists)
     * @param \Closure|null $saveKit test seam: fn(int $kitId, array $settings): void, in place of Kit::save()
     * @param \Closure|null $runId test seam: fn(): ?string, the undo run of this request
     * @param \Closure|null $mint test seam: fn(): string, a new global id
     */
    public function __construct(
        private readonly V4Driver $v4 = new V4Driver(),
        private readonly ?\Closure $readKit = null,
        private readonly ?\Closure $saveKit = null,
        private readonly ?\Closure $runId = null,
        private readonly ?\Closure $mint = null,
    ) {
    }

    /**
     * el_kit_get.
     *
     * Keys of $part: classes / variables (Elementor's global-classes and
     * global-variables resources, as the driver returns them), colors
     * ([{id, title, value, system}]), fonts ([{id, title, typography: {field:
     * value}, system}]), styles ({tag: css}). With part "all" on a site
     * without V4 the V4 keys are null and v4_unavailable says why; asking for
     * a V4 part there is el_v4_unavailable.
     *
     * @param string $part all | classes | variables | colors | fonts | styles
     * @return array<string,mixed> el_kit_get output_schema
     *
     * @see spec/elementor-engine/03-operations.md §6
     */
    public function get(string $part, ?string $tag): array
    {
        if (!in_array($part, self::PARTS, true)) {
            throw EngineError::invalidInput('part must be one of ' . implode(', ', self::PARTS));
        }
        if ($tag !== null && !in_array($part, ['all', 'styles'], true)) {
            throw EngineError::invalidInput('tag selects a default style: use it with part styles (or all)');
        }

        $v4 = [];
        $v4Note = null;
        if ($part === 'all') {
            try {
                $v4 = $this->v4->kit('all', $tag);
            } catch (EngineError $e) {
                if ($e->errorCode() !== ErrorCodes::EL_V4_UNAVAILABLE) {
                    throw $e;
                }
                $v4 = ['classes' => null, 'variables' => null, 'styles' => null];
                $v4Note = $e->getMessage();
            }
        } elseif (in_array($part, ['classes', 'variables', 'styles'], true)) {
            $v4 = $this->v4->kit($part, $tag);
        }

        $lists = null;
        if (in_array($part, ['all', 'colors', 'fonts'], true)) {
            $kit = $this->kit();
            $lists = self::lists($kit['settings'], $kit['defaults']);
        }

        $out = [];
        if (array_key_exists('classes', $v4)) {
            $out['classes'] = $v4['classes'];
        }
        if (array_key_exists('variables', $v4)) {
            $out['variables'] = $v4['variables'];
        }
        if ($lists !== null && $part !== 'fonts') {
            $out['colors'] = self::colorRows($lists);
        }
        if ($lists !== null && $part !== 'colors') {
            $out['fonts'] = self::fontRows($lists);
        }
        if (array_key_exists('styles', $v4)) {
            $out['styles'] = $v4['styles'];
        }
        if ($v4Note !== null) {
            $out['v4_unavailable'] = $v4Note;
        }
        return $out;
    }

    /**
     * el_kit: a batch of kit ops (at most Limits::maxOps('el_kit')).
     *
     * @param list<array<string,mixed>> $ops validated op rows
     * @return array<string,mixed> el_kit output_schema
     * @throws EngineError el_invalid_input (op fields), el_v4_unavailable, el_ability_error
     *
     * @see spec/elementor-engine/03-operations.md §6
     */
    public function apply(array $ops, bool $dryRun): array
    {
        $ops = array_values($ops);
        if ($ops === []) {
            throw EngineError::invalidInput('ops is empty');
        }

        // 1. Checks (nothing saved).
        $v3 = [];
        foreach ($ops as $i => $op) {
            self::checkFields($i, $op);
            if (in_array($op['op'], self::V3_OPS, true)) {
                $v3[$i] = $op;
            }
        }
        $kit = null;
        $plan = null;
        if ($v3 !== []) {
            $kit = $this->kit();
            $plan = self::planV3(self::lists($kit['settings'], $kit['defaults']), $v3, $this->mint);
            $plan['settings'] = self::settingsWith($kit['settings'], $plan['lists'], $plan['changed']);
        }
        $pre = [];
        foreach ($ops as $i => $op) {
            if (!isset($v3[$i])) {
                $pre[$i] = $this->preflight($i, $op, $ops);
            }
        }

        // 2. Dry run.
        if ($dryRun) {
            $rows = [];
            $warnings = [];
            foreach ($ops as $i => $op) {
                if (isset($v3[$i])) {
                    $rows[] = self::v3Row($i, $op['op'], $plan['rows'][$i], 'dry_run');
                    continue;
                }
                $row = Result::op($i, $op['op'], 'dry_run', 'v4');
                if (is_array($pre[$i])) {
                    $row['ability'] = $pre[$i]['ability'] ?? null;
                    $row['input'] = $pre[$i]['input'] ?? null;
                }
                $rows[] = $row;
                $warnings[] = Result::warning(ErrorCodes::EL_DRY_RUN_SHALLOW, [], $i);
            }
            return ['outcome' => Result::outcomeOf($rows), 'ops' => $rows, 'warnings' => Result::dedupe($warnings)];
        }

        // 3. Run.
        $rows = [];
        $saved = false;
        $cssCleared = false;
        $stopped = false;
        $v3Done = false;
        $v3Error = null;
        foreach ($ops as $i => $op) {
            $name = (string) $op['op'];
            if (isset($v3[$i])) {
                if (!$v3Done && !$stopped) {
                    $v3Done = true;
                    if ($plan['changed'] !== []) {
                        try {
                            $this->saveKit($kit, $plan['settings']);
                            $saved = true;
                            // Kit::save() clears the CSS of the whole site after every save
                            // (Elementor 4.3.5 core/kits/documents/kit.php:101-104).
                            $cssCleared = true;
                        } catch (EngineError $e) {
                            if (!$saved) {
                                throw self::withIndex($e, $i);
                            }
                            $v3Error = self::withIndex($e, $i);
                        }
                    }
                }
                if ($v3Error !== null) {
                    $rows[] = Result::failedOp($i, $name, $v3Error, 'v3', $plan['rows'][$i]['id']);
                    $stopped = true;
                } elseif (!$v3Done) {
                    $rows[] = Result::op($i, $name, 'skipped', 'v3');
                } else {
                    // A batch whose V3 lists end where they started saves nothing: every row is noop.
                    $rows[] = self::v3Row($i, $name, $plan['rows'][$i], $plan['changed'] !== [] ? 'saved' : 'noop');
                }
                continue;
            }
            if ($stopped) {
                $rows[] = Result::op($i, $name, 'skipped', 'v4');
                continue;
            }
            try {
                $out = $this->v4->kitOp($op, false);
            } catch (EngineError $e) {
                $e = self::withIndex($e, $i);
                if (!$saved) {
                    throw $e;
                }
                $rows[] = Result::failedOp($i, $name, $e, 'v4');
                $stopped = true;
                continue;
            }
            $outcome = ($out['outcome'] ?? 'saved') === 'noop' ? 'noop' : 'saved';
            if ($outcome === 'saved') {
                $saved = true;
            }
            if (!empty($out['site_css_cleared'])) {
                $cssCleared = true;
            }
            $row = Result::op($i, $name, $outcome, 'v4', self::resultId($out['result'] ?? null));
            $row['ability'] = $out['ability'] ?? null;
            if (isset($out['result'])) {
                $row['result'] = $out['result'];
            }
            if (!empty($out['warnings']) && is_array($out['warnings'])) {
                $row['notices'] = array_values($out['warnings']);
            }
            $rows[] = $row;
        }

        $warnings = $cssCleared ? [Result::warning(ErrorCodes::EL_SITE_CSS_CLEARED)] : [];
        $result = ['outcome' => Result::outcomeOf($rows), 'ops' => $rows, 'warnings' => $warnings];
        $run = $saved ? $this->currentRunId() : null;
        if ($run !== null && $run !== '') {
            $result['undo'] = ['run_id' => $run];
        }
        return $result;
    }

    // ------------------------------------------------------------ pure helpers

    /**
     * The four V3 lists of a kit: the stored list, or the control default for
     * a list the kit never stored (custom lists default to empty).
     *
     * @param array<string,mixed> $settings stored kit settings
     * @param array<string,mixed> $defaults list name => default rows
     * @return array<string,list<array<string,mixed>>>
     */
    public static function lists(array $settings, array $defaults = []): array
    {
        $out = [];
        foreach (self::LISTS as $name) {
            $rows = is_array($settings[$name] ?? null) ? $settings[$name] : (is_array($defaults[$name] ?? null) ? $defaults[$name] : []);
            $out[$name] = array_values(array_filter($rows, 'is_array'));
        }
        return $out;
    }

    /**
     * el_kit_get colors: [{id, title, value, system}].
     *
     * @param array<string,list<array<string,mixed>>> $lists
     * @return list<array<string,mixed>>
     */
    public static function colorRows(array $lists): array
    {
        $out = [];
        foreach ([self::SYSTEM_COLORS => true, self::CUSTOM_COLORS => false] as $name => $system) {
            foreach ($lists[$name] ?? [] as $row) {
                $out[] = [
                    'id' => (string) ($row['_id'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                    'value' => isset($row['color']) && is_scalar($row['color']) ? (string) $row['color'] : '',
                    'system' => $system,
                ];
            }
        }
        return $out;
    }

    /**
     * el_kit_get fonts: [{id, title, typography: {field: value}, system}],
     * fields without their typography_ prefix (the form font.set takes).
     *
     * @param array<string,list<array<string,mixed>>> $lists
     * @return list<array<string,mixed>>
     */
    public static function fontRows(array $lists): array
    {
        $out = [];
        foreach ([self::SYSTEM_FONTS => true, self::CUSTOM_FONTS => false] as $name => $system) {
            foreach ($lists[$name] ?? [] as $row) {
                $fields = [];
                foreach ($row as $key => $value) {
                    $key = (string) $key;
                    if ($key !== self::FONT_TOGGLE && str_starts_with($key, 'typography_')) {
                        $fields[substr($key, strlen('typography_'))] = $value;
                    }
                }
                $out[] = [
                    'id' => (string) ($row['_id'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                    'typography' => (object) $fields,
                    'system' => $system,
                ];
            }
        }
        return $out;
    }

    /**
     * Apply the V3 ops to the four lists in memory, in order.
     *
     * @param array<string,list<array<string,mixed>>> $lists from lists()
     * @param array<int,array<string,mixed>> $ops op index => V3 op
     * @param \Closure|null $mint fn(): string, a candidate new id (default: 7 random hex characters)
     * @return array{lists:array<string,list<array<string,mixed>>>, rows:array<int,array{id:string,changed:bool,created:bool}>, changed:list<string>}
     * @throws EngineError el_invalid_input naming the op
     */
    public static function planV3(array $lists, array $ops, ?\Closure $mint = null): array
    {
        $lists = self::lists($lists);
        $before = $lists;
        $rows = [];
        foreach ($ops as $i => $op) {
            $name = is_string($op['op'] ?? null) ? $op['op'] : '';
            $colors = str_starts_with($name, 'color.');
            [$system, $custom] = $colors ? [self::SYSTEM_COLORS, self::CUSTOM_COLORS] : [self::SYSTEM_FONTS, self::CUSTOM_FONTS];
            $noun = $colors ? 'global colour' : 'global font';
            $id = self::optId($i, $name, $op);
            $found = $id !== null ? self::find($lists, [$system, $custom], $id) : null;

            if ($name === 'color.delete' || $name === 'font.delete') {
                if ($id === null) {
                    throw self::opInvalid($i, $name, 'needs id');
                }
                if ($found === null) {
                    throw self::opInvalid($i, $name, "the kit has no {$noun} with id {$id}", ['id' => $id]);
                }
                if ($found[0] === $system) {
                    throw self::opInvalid($i, $name, "{$id} is a system {$noun}; system globals can be changed but not deleted", ['id' => $id]);
                }
                array_splice($lists[$found[0]], $found[1], 1);
                $rows[$i] = ['id' => $id, 'changed' => true, 'created' => false];
                continue;
            }
            if ($name !== 'color.set' && $name !== 'font.set') {
                throw self::opInvalid($i, $name, 'is not a V3 kit op');
            }

            $title = self::optTitle($i, $name, $op);
            if ($colors) {
                $value = self::optColor($i, $name, $op);
                if ($found !== null) {
                    if ($title === null && $value === null) {
                        throw self::opInvalid($i, $name, 'changes nothing: give title or value');
                    }
                    $row = $lists[$found[0]][$found[1]];
                    $old = $row;
                    if ($title !== null) {
                        $row['title'] = $title;
                    }
                    if ($value !== null) {
                        $row['color'] = $value;
                    }
                    $lists[$found[0]][$found[1]] = $row;
                    $rows[$i] = ['id' => (string) $id, 'changed' => $row !== $old, 'created' => false];
                    continue;
                }
                if ($title === null || $value === null) {
                    throw self::opInvalid($i, $name, 'a new global colour needs title and value' . ($id !== null ? " (the kit has no colour {$id})" : ''));
                }
                $id ??= self::mintId($lists, $mint);
                $lists[$custom][] = ['_id' => $id, 'title' => $title, 'color' => $value];
                $rows[$i] = ['id' => $id, 'changed' => true, 'created' => true];
                continue;
            }

            $fields = array_key_exists('typography', $op) ? self::typographyFields($i, $name, $op['typography']) : null;
            if ($found !== null) {
                if ($title === null && $fields === null) {
                    throw self::opInvalid($i, $name, 'changes nothing: give title or typography');
                }
                $row = $lists[$found[0]][$found[1]];
                $old = $row;
                if ($title !== null) {
                    $row['title'] = $title;
                }
                foreach ($fields ?? [] as $key => $value) {
                    if ($value === null) {
                        unset($row[$key]);
                    } else {
                        $row[$key] = $value;
                    }
                }
                if (self::hasTypography($row)) {
                    $row[self::FONT_TOGGLE] = 'custom';
                }
                $lists[$found[0]][$found[1]] = $row;
                $rows[$i] = ['id' => (string) $id, 'changed' => $row !== $old, 'created' => false];
                continue;
            }
            $set = array_filter($fields ?? [], static fn ($v): bool => $v !== null);
            if ($title === null || $set === []) {
                throw self::opInvalid($i, $name, 'a new global font needs title and typography' . ($id !== null ? " (the kit has no font {$id})" : ''));
            }
            $id ??= self::mintId($lists, $mint);
            $lists[$custom][] = ['_id' => $id, 'title' => $title, self::FONT_TOGGLE => 'custom'] + $set;
            $rows[$i] = ['id' => $id, 'changed' => true, 'created' => true];
        }

        $changed = [];
        foreach (self::LISTS as $name) {
            $lists[$name] = array_values($lists[$name]);
            if ($lists[$name] !== $before[$name]) {
                $changed[] = $name;
            }
        }
        return ['lists' => $lists, 'rows' => $rows, 'changed' => $changed];
    }

    /**
     * The settings Kit::save() is given: the stored settings with the changed
     * lists replaced. Elementor saves settings whole (core/settings/base/manager.php:168-185
     * save_settings() writes exactly what it is given), so every other key goes back as stored.
     *
     * @param array<string,mixed> $settings stored settings
     * @param array<string,list<array<string,mixed>>> $lists
     * @param list<string> $changed
     * @return array<string,mixed>
     */
    public static function settingsWith(array $settings, array $lists, array $changed): array
    {
        foreach ($changed as $name) {
            $settings[$name] = $lists[$name];
        }
        return $settings;
    }

    /**
     * Fields check of one op (03 §6): the op is known and carries only its fields.
     *
     * @param mixed $op
     * @throws EngineError el_invalid_input
     */
    public static function checkFields(int $i, $op): void
    {
        if (!is_array($op)) {
            throw EngineError::invalidInput("ops[{$i}] must be an object", ['i' => $i]);
        }
        $name = $op['op'] ?? null;
        if (!is_string($name) || !isset(self::OP_FIELDS[$name])) {
            throw EngineError::invalidInput("ops[{$i}].op is not an el_kit op", ['i' => $i]);
        }
        $extra = array_values(array_diff(array_map('strval', array_keys($op)), ['op'], self::OP_FIELDS[$name]));
        if ($extra !== []) {
            throw self::opInvalid($i, $name, 'has unknown field ' . implode(', ', $extra) . '; it takes ' . implode(', ', self::OP_FIELDS[$name]), ['fields' => $extra]);
        }
    }

    /**
     * True when a V4 op's failed label lookup ($data of its el_invalid_input)
     * names only labels that an earlier op of the batch creates or renames to.
     *
     * @param array<string,mixed> $op
     * @param list<array<string,mixed>> $earlier
     * @param array<string,mixed> $data
     */
    public static function labelFromBatch(array $op, array $earlier, array $data): bool
    {
        $name = $op['op'] ?? null;
        $classLabels = [];
        $variableLabels = [];
        foreach ($earlier as $e) {
            $n = $e['op'] ?? null;
            if ($n === 'class.create' && is_string($e['label'] ?? null)) {
                $classLabels[] = $e['label'];
            } elseif ($n === 'class.update') {
                $l = $e['new_label'] ?? (isset($e['id']) ? ($e['label'] ?? null) : null);
                if (is_string($l)) {
                    $classLabels[] = $l;
                }
            } elseif ($n === 'variable.create' && is_string($e['label'] ?? null)) {
                $variableLabels[] = $e['label'];
            } elseif ($n === 'variable.update' && is_string($e['new_label'] ?? null)) {
                $variableLabels[] = $e['new_label'];
            }
        }
        if ($name === 'class.reorder') {
            $missing = $data['labels'] ?? null;
            return is_array($missing) && $missing !== [] && array_diff($missing, $classLabels) === [];
        }
        if ($name === 'variable.update' || $name === 'variable.delete') {
            $label = $data['label'] ?? null;
            return is_string($label) && !isset($data['ids']) && in_array($label, $variableLabels, true);
        }
        return false;
    }

    // ----------------------------------------------------------------- private

    /**
     * The V4 check of one op: the driver's dry run (fields, lookups, gate).
     *
     * @param array<string,mixed> $op
     * @param list<array<string,mixed>> $ops
     * @return array<string,mixed>|null the driver's dry-run row; null when the op's labels come from earlier ops
     */
    private function preflight(int $i, array $op, array $ops): ?array
    {
        try {
            return $this->v4->kitOp($op, true);
        } catch (EngineError $e) {
            if ($e->errorCode() === ErrorCodes::EL_INVALID_INPUT && self::labelFromBatch($op, array_slice($ops, 0, $i), $e->data())) {
                // Shape check with every label resolvable; the lookup runs when the op does.
                $labels = is_array($op['labels'] ?? null) ? array_values($op['labels']) : [];
                $classes = [];
                foreach ($labels as $k => $l) {
                    $classes[] = ['id' => 'pending-' . $k, 'label' => $l];
                }
                $variables = is_string($op['label'] ?? null) ? ['pending' => ['label' => $op['label']]] : [];
                try {
                    V4Driver::kitOpCall($op, $classes, $variables);
                } catch (EngineError $shape) {
                    throw self::withIndex($shape, $i);
                }
                return null;
            }
            throw self::withIndex($e, $i);
        }
    }

    /**
     * The active kit: id, stored settings, defaults of its system lists.
     *
     * @return array{id:int, settings:array<string,mixed>, defaults:array<string,mixed>, document?:object}
     */
    private function kit(): array
    {
        if ($this->readKit !== null) {
            $kit = ($this->readKit)();
            return ['id' => (int) ($kit['id'] ?? 0), 'settings' => (array) ($kit['settings'] ?? []), 'defaults' => (array) ($kit['defaults'] ?? [])];
        }
        $plugin = class_exists('\Elementor\Plugin') ? (\Elementor\Plugin::$instance ?? null) : null;
        $manager = is_object($plugin) ? ($plugin->kits_manager ?? null) : null;
        // Elementor 3.0+ core/kits/manager.php get_active_kit() (4.3.5 :46-48): an empty kit instance when there is none.
        if (!is_object($manager) || !method_exists($manager, 'get_active_kit')) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'Elementor has no kits manager']);
        }
        $document = $manager->get_active_kit();
        $post = is_object($document) && method_exists($document, 'get_post') ? $document->get_post() : null;
        if (!$post instanceof \WP_Post || (int) $post->ID < 1) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'the site has no active Elementor kit']);
        }
        $id = (int) $post->ID;
        // As Elementor reads them (core/settings/page/manager.php:244-249 get_saved_settings()).
        $stored = get_post_meta($id, self::SETTINGS_META, true);
        $defaults = [];
        foreach ([self::SYSTEM_COLORS, self::SYSTEM_FONTS] as $name) {
            // Controls_Stack::get_controls($id) (Elementor 4.3.5 includes/base/controls-stack.php:314-324):
            // the system lists' 'default' (global-colors.php:74-111, global-typography.php:123-169).
            $control = method_exists($document, 'get_controls') ? $document->get_controls($name) : null;
            $defaults[$name] = is_array($control) && is_array($control['default'] ?? null) ? $control['default'] : [];
        }
        return ['id' => $id, 'settings' => is_array($stored) ? $stored : [], 'defaults' => $defaults, 'document' => $document];
    }

    /**
     * One Kit::save() with the whole settings (Elementor 4.3.5 core/kits/documents/kit.php:81-108;
     * Elementor 3.0 kit.php:76-99): the tabs' before_save/on_save, kses for users
     * without unfiltered_html (core/base/document.php:856-858), and Elementor's own
     * site-wide CSS clear (kit.php:104). Never a raw meta write.
     *
     * @param array{id:int, settings:array<string,mixed>, defaults:array<string,mixed>, document?:object} $kit
     * @param array<string,mixed> $settings
     */
    private function saveKit(array $kit, array $settings): void
    {
        if ($this->saveKit !== null) {
            ($this->saveKit)($kit['id'], $settings);
            return;
        }
        $document = $kit['document'] ?? null;
        if (!is_object($document) || !method_exists($document, 'save')) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'the active kit cannot be saved']);
        }
        try {
            $ok = $document->save(['settings' => $settings]);
        } catch (\Throwable $e) {
            // Page settings manager refusals (core/settings/page/manager.php:97-106: 'Access denied.', code 403).
            if ((int) $e->getCode() === 403) {
                throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $kit['id'], 'reason' => 'Elementor refused to save the kit'], null, $e);
            }
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'Kit::save() failed', 'exception' => get_class($e)], null, $e);
        }
        if ($ok === false) {
            // Document::save() answers false when the user may not edit the kit (document.php:838-840;
            // the kit's edit_capability is edit_theme_options, kit.php:33).
            throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $kit['id'], 'reason' => 'the acting user may not edit the kit']);
        }
    }

    private function currentRunId(): ?string
    {
        if ($this->runId !== null) {
            $run = ($this->runId)();
            return is_string($run) ? $run : null;
        }
        return class_exists(\WPOS\Undo\UndoRecorder::class) ? \WPOS\Undo\UndoRecorder::currentRunId() : null;
    }

    /**
     * @param array{id:string,changed:bool,created:bool} $plan
     * @return array<string,mixed>
     */
    private static function v3Row(int $i, string $name, array $plan, string $done): array
    {
        $row = Result::op($i, $name, $plan['changed'] ? $done : 'noop', 'v3', $plan['id']);
        if ($plan['created']) {
            $row['created'] = true;
        }
        return $row;
    }

    /**
     * The id of what a kit ability changed (results[0].id of manage-classes / manage-global-variable), if any.
     *
     * @param mixed $result
     */
    private static function resultId($result): ?string
    {
        $first = is_array($result) && is_array($result['results'] ?? null) ? ($result['results'][0] ?? null) : null;
        return is_array($first) && is_string($first['id'] ?? null) && $first['id'] !== '' ? $first['id'] : null;
    }

    /** $e with the op index in its data. */
    private static function withIndex(EngineError $e, int $i): EngineError
    {
        if (array_key_exists('i', $e->data())) {
            return $e;
        }
        return new EngineError($e->errorCode(), $e->data() + ['i' => $i], $e->getMessage(), $e);
    }

    /** @param array<string,mixed> $data */
    private static function opInvalid(int $i, string $name, string $reason, array $data = []): EngineError
    {
        return EngineError::invalidInput("ops[{$i}] ({$name}) {$reason}", ['i' => $i] + $data);
    }

    /**
     * @param array<string,list<array<string,mixed>>> $lists
     * @param list<string> $names
     * @return array{0:string,1:int}|null
     */
    private static function find(array $lists, array $names, string $id): ?array
    {
        foreach ($names as $name) {
            foreach ($lists[$name] ?? [] as $index => $row) {
                if (isset($row['_id']) && is_scalar($row['_id']) && (string) $row['_id'] === $id) {
                    return [$name, $index];
                }
            }
        }
        return null;
    }

    /** @param array<string,list<array<string,mixed>>> $lists */
    private static function mintId(array $lists, ?\Closure $mint): string
    {
        $used = [];
        foreach ($lists as $rows) {
            foreach ($rows as $row) {
                if (isset($row['_id']) && is_scalar($row['_id'])) {
                    $used[(string) $row['_id']] = true;
                }
            }
        }
        for ($try = 0; $try < 100; $try++) {
            // Elementor's ids: 7 lowercase hex characters (the editor's elementorCommon.helpers.getUniqueId()).
            $id = $mint !== null ? (string) $mint() : substr(bin2hex(random_bytes(4)), 0, 7);
            if ($id !== '' && !isset($used[$id])) {
                return $id;
            }
        }
        throw new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'could not mint a free global id']);
    }

    /** @param array<string,mixed> $op */
    private static function optId(int $i, string $name, array $op): ?string
    {
        if (!array_key_exists('id', $op) || $op['id'] === null) {
            return null;
        }
        // The id names the CSS variable --e-global-color-<id> / --e-global-typography-<id>-* (global-colors.php:66).
        if (!is_string($op['id']) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $op['id']) !== 1) {
            throw self::opInvalid($i, $name, 'id must be 1 to 40 letters, digits, - or _');
        }
        return $op['id'];
    }

    /** @param array<string,mixed> $op */
    private static function optTitle(int $i, string $name, array $op): ?string
    {
        if (!array_key_exists('title', $op) || $op['title'] === null) {
            return null;
        }
        $t = $op['title'];
        if (!is_string($t) || trim($t) === '' || mb_strlen($t) > 100 || preg_match('/[<>\x00-\x1F\x7F]/', $t) === 1) {
            throw self::opInvalid($i, $name, 'title must be plain text on one line, 1 to 100 characters');
        }
        return $t;
    }

    /** @param array<string,mixed> $op */
    private static function optColor(int $i, string $name, array $op): ?string
    {
        if (!array_key_exists('value', $op) || $op['value'] === null) {
            return null;
        }
        $v = $op['value'];
        // The colour lands in a CSS declaration (--e-global-color-<id>: <value>, global-colors.php:66).
        $ok = is_string($v) && (
            preg_match('/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $v) === 1
            || preg_match('/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.,%\s\/+-]+\)$/i', $v) === 1
            || preg_match('/^[a-z]{3,20}$/i', $v) === 1
        );
        if (!$ok) {
            throw self::opInvalid($i, $name, 'value must be a CSS colour: #rgb, #rrggbb, #rrggbbaa, rgb()/rgba()/hsl()/hsla() or a colour name');
        }
        return $v;
    }

    /**
     * The typography fields of font.set as stored keys (typography_<field>);
     * null removes a field.
     *
     * @param mixed $typography
     * @return array<string,mixed>
     */
    private static function typographyFields(int $i, string $name, $typography): array
    {
        if (!is_array($typography) || $typography === [] || array_is_list($typography)) {
            throw self::opInvalid($i, $name, 'typography must be a non-empty object of typography fields (' . implode(', ', self::TYPOGRAPHY_FIELDS) . ')');
        }
        $suffix = '(?:_(?:' . implode('|', self::BREAKPOINT_SUFFIXES) . '))?';
        $out = [];
        foreach ($typography as $field => $value) {
            $field = (string) $field;
            $bare = str_starts_with($field, 'typography_') ? substr($field, strlen('typography_')) : $field;
            $base = null;
            foreach (self::TYPOGRAPHY_FIELDS as $f) {
                $pattern = in_array($f, self::SIZE_FIELDS, true) ? '/^' . $f . $suffix . '$/' : '/^' . $f . '$/';
                if (preg_match($pattern, $bare) === 1) {
                    $base = $f;
                    break;
                }
            }
            if ($base === null) {
                throw self::opInvalid($i, $name, "typography field {$field} is not one of " . implode(', ', self::TYPOGRAPHY_FIELDS) . ' (sizes may end in a breakpoint suffix such as _tablet)', ['field' => $field]);
            }
            if ($value !== null && !self::typographyValueOk($base, $value)) {
                $want = in_array($base, self::SIZE_FIELDS, true) ? 'an object {unit, size}' : 'a plain string';
                throw self::opInvalid($i, $name, "typography field {$field} must be {$want}", ['field' => $field]);
            }
            $out['typography_' . $bare] = $value;
        }
        return $out;
    }

    /** @param mixed $value */
    private static function typographyValueOk(string $base, $value): bool
    {
        $plain = static fn ($s): bool => is_string($s) && strlen($s) <= 200 && preg_match('/[;{}<>\x00-\x1F]/', $s) !== 1;
        if (in_array($base, self::SIZE_FIELDS, true)) {
            // SLIDER values {unit, size, sizes} (Elementor 4.3.5 includes/controls/slider.php get_default_value()).
            if (!is_array($value) || $value === [] || array_is_list($value) || array_diff(array_keys($value), ['unit', 'size', 'sizes']) !== []) {
                return false;
            }
            $unit = $value['unit'] ?? '';
            $size = $value['size'] ?? '';
            return is_string($unit) && preg_match('/^[a-z%]{0,10}$/', $unit) === 1
                && (is_int($size) || is_float($size) || $plain($size))
                && (!isset($value['sizes']) || is_array($value['sizes']));
        }
        if ($base === 'font_weight' && (is_int($value) || is_float($value))) {
            return true;
        }
        return $plain($value);
    }

    /** @param array<string,mixed> $row */
    private static function hasTypography(array $row): bool
    {
        foreach (array_keys($row) as $key) {
            if ((string) $key !== self::FONT_TOGGLE && str_starts_with((string) $key, 'typography_')) {
                return true;
            }
        }
        return false;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
