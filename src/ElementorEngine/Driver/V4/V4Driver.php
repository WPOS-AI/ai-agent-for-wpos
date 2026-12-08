<?php
/**
 * The V4 driver (02 §2): every V4 operation is one of Elementor's own
 * abilities reached through AbilityLadder; nothing is reimplemented.
 *
 * | Engine operation             | Ability                                        |
 * |------------------------------|------------------------------------------------|
 * | el_build format=xml          | elementor/build-composition                    |
 * | el_apply V4 set              | elementor/manage-elements (update, <= 50 ops)  |
 * | el_get view=v4               | elementor/get-page-structure (include_content) |
 * | el_widgets / el_schema (V4)  | list-widget-schemas / get-widget-schemas (4.4+) or get-widget-schema (4.3) |
 * | el_kit_get (V4)              | global-classes, global-variables resources; get-default-styles |
 * | el_kit V4 ops                | manage-classes, reorder-classes, manage-global-variable, manage-default-styles |
 *
 * Every input the driver sends is built by a pure static helper
 * (buildCompositionInput, manageElementsOperations, kitOpCall, ...) so the
 * payloads are unit-tested without WordPress; the instance methods only gate,
 * call the ladder and map the result.
 *
 * Ability ids, input fields and result shapes below are those of Elementor
 * 4.3.5 (modules/mcp/abilities/*.php) and Pro 4.3.2, as extracted in
 * spec/elementor-engine/reference/elementor-4.3.5-abilities.json, plus the
 * 4.4 changes in reference/elementor-4.4-ability-changes.json.
 *
 * @package WPOS\ElementorEngine\Driver\V4
 */

namespace WPOS\ElementorEngine\Driver\V4;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Limits;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class V4Driver
{
    // Ability ids (Elementor 4.3.5 modules/mcp/module.php:210-242 get_core_abilities()).
    public const BUILD_COMPOSITION = 'elementor/build-composition';
    public const MANAGE_ELEMENTS = 'elementor/manage-elements';
    public const GET_PAGE_STRUCTURE = 'elementor/get-page-structure';
    public const LIST_WIDGET_SCHEMAS = 'elementor/list-widget-schemas';
    public const GET_WIDGET_SCHEMA = 'elementor/get-widget-schema';
    /**
     * Elementor 4.4's replacement of GET_WIDGET_SCHEMA (4.4.0-4.4.3 modules/mcp/abilities/
     * get-widget-schema-ability.php:15-17): widget_type is a list, the answer {schemas, errors}
     * keyed by type. Used when the registry has it (widgetSchemaCall()), never by version.
     */
    public const GET_WIDGET_SCHEMAS = 'elementor/get-widget-schemas';
    public const GLOBAL_CLASSES = 'elementor/global-classes-resource';
    public const GLOBAL_VARIABLES = 'elementor/global-variables-resource';
    public const GET_DEFAULT_STYLES = 'elementor/get-default-styles';
    public const MANAGE_CLASSES = 'elementor/manage-classes';
    public const REORDER_CLASSES = 'elementor/reorder-classes';
    public const MANAGE_VARIABLES = 'elementor/manage-global-variable';
    public const MANAGE_DEFAULT_STYLES = 'elementor/manage-default-styles';

    /**
     * Abilities the driver uses that need the Atomic Editor (Elementor 4.3.5
     * modules/mcp/utils/mcp-v4-gate.php:14-32 Mcp_V4_Gate::GATED_IDS; 4.4.3 the same file
     * lists get-widget-schemas instead of get-widget-schema).
     * get-page-structure is not gated: it also reads V3 pages.
     */
    public const GATED = [
        self::BUILD_COMPOSITION, self::MANAGE_ELEMENTS, self::LIST_WIDGET_SCHEMAS, self::GET_WIDGET_SCHEMA, self::GET_WIDGET_SCHEMAS,
        self::GLOBAL_CLASSES, self::GLOBAL_VARIABLES, self::GET_DEFAULT_STYLES, self::MANAGE_CLASSES,
        self::REORDER_CLASSES, self::MANAGE_VARIABLES, self::MANAGE_DEFAULT_STYLES,
    ];

    /** Extras of build-composition (Elementor 4.3.5 build-composition-ability.php input_schema). */
    public const BUILD_EXTRAS = ['element_config', 'style', 'classes', 'interactions'];

    /** Keys a V4 set op may carry: the el_apply `set` op (03 §2) or the driver's own row shape. */
    private const SET_OP_KEYS = ['op', 'i', 'id', 'element_id', 'settings', 'mode', 'style', 'style_mode', 'style_apply_mode', 'classes', 'interactions'];

    /**
     * Per-op Elementor codes of manage-elements (Elementor 4.3.5 manage-elements-ability.php,
     * reference "errors") that are Elementor's own validation of the V4 node: el_v4_invalid.
     */
    private const V4_INVALID_CODES = [
        'elementor_invalid_settings', 'elementor_invalid_styles', 'elementor_invalid_interactions',
        'elementor_invalid_component_instance', 'elementor_unknown_global_class',
    ];

    /** Short variable types accepted by variable.create (Elementor 4.3.5 manage-variable-ability.php:299-308). */
    public const VARIABLE_TYPES = [
        'color' => 'global-color-variable',
        'font' => 'global-font-variable',
        'size' => 'global-size-variable',
        'custom-size' => 'global-custom-size-variable',
    ];

    /**
     * Allowed wrapper tags of default styles (Elementor 4.3.5
     * modules/default-styles/default-styles-allowed-tags.php:11-42); used only
     * when that class is absent.
     */
    private const DEFAULT_STYLE_TAGS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'span', 'a', 'button', 'div', 'header', 'section', 'article',
        'aside', 'footer', 'main', 'nav', 'form', 'ul', 'li', 'img', 'video', 'hr', 'details', 'summary', 'input',
        'textarea', 'select', 'label',
    ];

    /** V3 widgets list-widget-schemas also lists (Elementor 4.3.5 widget-context-helper.php:33-40); fallback only. */
    private const V3_ALLOWLIST = ['nav-menu', 'theme-post-content', 'theme-post-title', 'theme-post-featured-image', 'theme-post-excerpt', 'theme-archive-title'];

    /**
     * @param \Closure|null $execute test seam: fn(string $abilityId, array $input): mixed in place of
     *                              AbilityLadder::execute (same contract: throws EngineError on failure)
     * @param \Closure|null $reachable test seam: fn(string $abilityId): ?string, the reason the ability
     *                                cannot run, or null when it can (default: ladder + Atomic Editor)
     */
    public function __construct(
        private readonly AbilityLadder $ladder = new AbilityLadder(),
        private readonly ?\Closure $execute = null,
        private readonly ?\Closure $reachable = null,
    ) {
    }

    /** v4.available of el_status: access is not none AND the Atomic Editor is on (02 §1). */
    public function available(): bool
    {
        return $this->ladder->access() !== AbilityLadder::RUNG_NONE && $this->atomicEditorActive();
    }

    /** Elementor's own check (Mcp_V4_Gate::is_atomic_editor_active(), experiment e_atomic_elements; 02 §1). */
    public function atomicEditorActive(): bool
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance)) {
            return false;
        }
        // Elementor 4.3.5 modules/mcp/utils/mcp-v4-gate.php:34-36.
        if (class_exists('\Elementor\Modules\Mcp\Utils\Mcp_V4_Gate')) {
            return (bool) \Elementor\Modules\Mcp\Utils\Mcp_V4_Gate::is_atomic_editor_active();
        }
        // Older Elementor: the same experiment (Elementor 4.3.5 modules/atomic-widgets/module.php:177
        // EXPERIMENT_NAME = 'e_atomic_elements'; core/experiments/manager.php is_feature_active()).
        $experiments = \Elementor\Plugin::$instance->experiments ?? null;
        return is_object($experiments) && method_exists($experiments, 'is_feature_active')
            && (bool) $experiments->is_feature_active('e_atomic_elements');
    }

    /**
     * elementor/build-composition (02 §2). parent_id "document" for root.
     *
     * Elementor stages the result itself (build-composition-ability.php,
     * Document_Mutation_Save::elements_preserving_live_status → Document_Mutator::save_as_draft,
     * Elementor 4.3.5): the acting user's autosave for publish/private posts,
     * else the post. So the main post id is sent whatever the source.
     *
     * @param array<string,mixed> $extras element_config, style, classes, interactions
     * @return array{root_element_ids:list<string>,result:array<string,mixed>}
     * @throws EngineError el_v4_unavailable, el_ability_error, el_locked
     */
    public function buildComposition(DocumentRef $doc, string $xml, array $extras, ?string $parentId, string $mode, bool $dryRun): array
    {
        $input = self::buildCompositionInput($doc->postId, $xml, $extras, $parentId, $mode, $dryRun);
        $result = $this->call(self::BUILD_COMPOSITION, $input);
        return self::buildResult($result);
    }

    /**
     * Consecutive V4 set ops as manage-elements update calls, split at
     * Limits::V4_GROUP_OPS (03 §2). Each op: {element_id, settings?, style?,
     * style_apply_mode?, classes?, interactions?}. A partial_error result maps
     * each failed operation to a failed op.
     *
     * Ops may also come in the el_apply `set` shape ({op, id, style_mode, mode});
     * manageElementsOperations() maps them. Rows: {ok, element_id, error?:
     * EngineError, skipped?: true, warnings?: list (Elementor's per-op
     * warnings, raw), site_css_cleared?: true (the call that carried this op
     * saved, and Elementor 4.3.5 then clears the site CSS:
     * manage-elements-ability.php:272)}. A call with a failure stops the run
     * (03 §2): later ops come back skipped (ok false, no error). A top-level
     * refusal of the first call is thrown (nothing saved); of a later call it
     * fails that call's ops, as earlier calls stay saved.
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array{ok:bool,element_id:string,error?:EngineError}> one row per op, in order
     * @throws EngineError el_v4_unavailable, el_ability_error, el_locked
     */
    public function manageElements(DocumentRef $doc, array $ops): array
    {
        $operations = self::manageElementsOperations($ops);
        if ($operations === []) {
            return [];
        }
        $this->gate(self::MANAGE_ELEMENTS);

        $rows = [];
        $stopped = false;
        foreach (self::chunks($operations) as $chunk) {
            if ($stopped) {
                foreach ($chunk as $op) {
                    $rows[] = ['ok' => false, 'element_id' => $op['element_id'], 'skipped' => true];
                }
                continue;
            }
            $input = ['post_id' => $doc->postId, 'operations' => $chunk];
            try {
                $result = $this->call(self::MANAGE_ELEMENTS, $input);
            } catch (EngineError $e) {
                $bulk = self::bulkResultOf($e);
                if ($bulk !== null) {
                    $result = $bulk;
                } elseif ($rows === []) {
                    throw $e;
                } else {
                    foreach ($chunk as $op) {
                        $rows[] = ['ok' => false, 'element_id' => $op['element_id'], 'error' => $e];
                    }
                    $stopped = true;
                    continue;
                }
            }
            try {
                $chunkRows = self::manageElementsRows($chunk, $result, $doc->postId);
            } catch (EngineError $e) {
                if ($rows === []) {
                    throw $e;
                }
                // Earlier calls stay saved: fail this call's ops instead of dropping their rows.
                foreach ($chunk as $op) {
                    $rows[] = ['ok' => false, 'element_id' => $op['element_id'], 'error' => $e];
                }
                $stopped = true;
                continue;
            }
            foreach ($chunkRows as $row) {
                $rows[] = $row;
                if (!$row['ok']) {
                    $stopped = true;
                }
            }
        }
        return $rows;
    }

    /**
     * elementor/get-page-structure with include_content (01 §6 view v4).
     *
     * Elementor reads the post it is given (get-structure-ability.php:353-354
     * documents->get( $post_id ), Elementor 4.3.5), so the driver passes the
     * source's target: the acting user's autosave for source draft, else the
     * main post. include_content requires element_id (get-structure-ability.php:99-104):
     * without one the skeleton of the whole document is returned.
     *
     * @return array<string,mixed>
     */
    public function pageStructure(DocumentRef $doc, ?string $elementId): array
    {
        $result = $this->call(self::GET_PAGE_STRUCTURE, self::pageStructureInput($doc->targetId, $elementId));
        if (!is_array($result) || !isset($result['elements']) || !is_array($result['elements'])) {
            throw self::unexpected(self::GET_PAGE_STRUCTURE, $result);
        }
        return $result;
    }

    /**
     * elementor/list-widget-schemas (summary): rows {type, v, description?}.
     *
     * The ability builds the config of EVERY registered widget to pick the eligible ones
     * (Widget_Context_Helper::get_llm_eligible_widgets(), modules/mcp/abilities/utils/
     * widget-context-helper.php:51-70, Elementor 4.3.5), so one add-on widget whose get_config()
     * throws fails the whole list: Essential Addons 6.8.5's Advanced Accordion reads settings it does
     * not have (includes/Elements/Adv_Accordion.php:82, a TypeError on PHP 8). When the ability
     * fails for any reason but V4 being unavailable, the rows are read from the registry instead
     * (registryWidgetRows()), so a broken add-on widget does not take the catalogue down (03 §1).
     *
     * @return list<array<string,mixed>>
     */
    public function widgetSchemas(): array
    {
        try {
            return self::widgetRows($this->call(self::LIST_WIDGET_SCHEMAS, ['summary' => true]), self::v3Allowlist());
        } catch (EngineError $e) {
            if ($e->errorCode() !== ErrorCodes::EL_ABILITY_ERROR) {
                throw $e;
            }
            $failure = $e;
        } catch (\Throwable $e) {
            $failure = $e;
        }
        $rows = $this->registryWidgetRows();
        if ($rows === null) {
            throw $failure;
        }

        return $rows;
    }

    /**
     * get-widget-schema's V4 answer built from the registry: Widget_Context_Helper::build_widget_schema()
     * with the parents index (widget-context-helper.php:74, :130, :150, Elementor 4.3.5) of the
     * eligible atomic and V3-allowlisted configs, the ones that declare allowed children; no
     * third-party V3 widget's config is built, and one that throws is left out. Null when the helper
     * is missing or $type is not an eligible atomic type (the ability then answers itself).
     *
     * @return array<string,mixed>|null
     */
    private function registrySchema(string $type): ?array
    {
        $helper = '\\Elementor\\Modules\\Mcp\\Abilities\\Utils\\Widget_Context_Helper';
        if (!class_exists('\\Elementor\\Plugin') || !class_exists($helper)
            || !method_exists($helper, 'build_parents_index') || !method_exists($helper, 'build_widget_schema')) {
            return null;
        }
        $config = $helper::get_widget_config($type);
        if (!is_array($config) || !$helper::is_widget_eligible_for_llm($config)
            || $helper::get_widget_version($config) === $helper::VERSION_V3) {
            return null;
        }
        $plugin = \Elementor\Plugin::$instance;
        $configs = [];
        $atomic = '\\Elementor\\Modules\\AtomicWidgets\\Utils\\Utils';
        foreach (array_merge((array) $plugin->widgets_manager->get_widget_types(), (array) $plugin->elements_manager->get_element_types()) as $name => $instance) {
            try {
                $v3 = $helper::is_v3_allowlisted((string) $name);
                if (!is_object($instance) || (!$v3 && !(class_exists($atomic) && $atomic::is_atomic($instance)))) {
                    continue;
                }
                if ($v3 && method_exists($instance, 'get_stack')) {
                    $instance->get_stack();
                }
                $c = (array) $instance->get_config();
                if ($helper::is_widget_eligible_for_llm($c)) {
                    $configs[(string) $name] = $c;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        $schema = $helper::build_widget_schema($type, $config, $helper::build_parents_index($configs));

        return is_array($schema) ? $schema : null;
    }

    /**
     * The rows list-widget-schemas answers, from Elementor's registry: the V3 allowlist types that are
     * registered (v 3) and the atomic types (v 4, Utils::is_atomic(), modules/atomic-widgets/utils/
     * utils.php:15), each kept only when Widget_Context_Helper::is_widget_eligible_for_llm() accepts its
     * config (widget-context-helper.php:88). Only those types' configs are built, never a third-party
     * V3 widget's. Null without Elementor's registry and helper.
     *
     * @return list<array<string,mixed>>|null
     */
    private function registryWidgetRows(): ?array
    {
        $helper = '\\Elementor\\Modules\\Mcp\\Abilities\\Utils\\Widget_Context_Helper';
        $atomic = '\\Elementor\\Modules\\AtomicWidgets\\Utils\\Utils';
        if (!class_exists('\\Elementor\\Plugin') || !class_exists($helper) || !class_exists($atomic)) {
            return null;
        }
        $plugin = \Elementor\Plugin::$instance;
        // Elementor 4.3.5 includes/managers/widgets.php get_widget_types(), includes/managers/elements.php get_element_types().
        $types = array_merge((array) $plugin->widgets_manager->get_widget_types(), (array) $plugin->elements_manager->get_element_types());
        $allow = self::v3Allowlist();
        $rows = [];
        foreach ($types as $type => $instance) {
            $type = (string) $type;
            if (!is_object($instance)) {
                continue;
            }
            $v3 = in_array($type, $allow, true);
            try {
                if (!$v3 && !$atomic::is_atomic($instance)) {
                    continue;
                }
                if ($v3 && method_exists($instance, 'get_stack')) {
                    $instance->get_stack();
                }
                if (!$helper::is_widget_eligible_for_llm((array) $instance->get_config())) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue;
            }
            $rows[] = ['type' => $type, 'v' => $v3 ? 3 : 4];
        }

        return $rows;
    }

    /**
     * One widget's schema: Elementor's answer for that type, untouched. The ability is
     * elementor/get-widget-schemas when the registry has it (Elementor 4.4+), else
     * elementor/get-widget-schema (4.3); see widgetSchemaCall() and singleWidgetSchema().
     * An unknown or ineligible type is el_unknown_type.
     *
     * For a V4 type the ability builds every widget's config for its parents index
     * (get-widget-schema-ability.php:88-91, Elementor 4.3.5), so it fails like the list does
     * (widgetSchemas()); then the same schema is built from the configs that can be read
     * (registrySchema()).
     *
     * @return array<string,mixed>
     */
    public function widgetSchema(string $type): array
    {
        if ($type === '') {
            throw EngineError::invalidInput('widget type is empty');
        }
        [$ability, $input] = self::widgetSchemaCall($type, fn (string $id): bool => $this->reachableId($id));
        try {
            try {
                $result = self::singleWidgetSchema($ability, $type, $this->call($ability, $input));
            } catch (EngineError $e) {
                throw $e;
            } catch (\Throwable $e) {
                $result = $this->registrySchema($type);
                if ($result === null) {
                    throw $e;
                }
            }
        } catch (EngineError $e) {
            // Elementor 4.3.5 get-widget-schema-ability.php: elementor_not_found for an unknown
            // or not LLM-eligible widget. elementor_v3_not_supported (a registered V3 widget with
            // no V4 schema) is not an unknown type and passes through as el_ability_error.
            if (self::elementorCode($e) === 'elementor_not_found') {
                throw new EngineError(ErrorCodes::EL_UNKNOWN_TYPE, ['type' => $type, 'elementor' => $e->data()['elementor'] ?? null], null, $e);
            }
            throw $e;
        }
        if (!is_array($result)) {
            throw self::unexpected($ability, $result);
        }
        return $result;
    }

    /**
     * [ability id, input] for one widget's schema. Feature detection, never a version check:
     * elementor/get-widget-schemas with widget_type as a one-item list when $has says the
     * registry has it (Elementor 4.4+; its input_schema declares an array, so the Abilities API
     * rung refuses a string), else elementor/get-widget-schema with widget_type as a string (4.3).
     *
     * @param callable(string): bool $has whether an ability id can be run here
     * @return array{0:string,1:array<string,mixed>}
     */
    public static function widgetSchemaCall(string $type, callable $has): array
    {
        return $has(self::GET_WIDGET_SCHEMAS)
            ? [self::GET_WIDGET_SCHEMAS, ['widget_type' => [$type]]]
            : [self::GET_WIDGET_SCHEMA, ['widget_type' => $type]];
    }

    /**
     * The single-schema answer of $ability for $type: get-widget-schema's as it is; from
     * get-widget-schemas' {schemas, errors} (keyed by sanitize_key(type), 4.4.3
     * get-widget-schema-ability.php:76, :96-110) the type's schema, or its error thrown as
     * el_ability_error with Elementor's code, which is how the 4.3 ability failed for one type.
     *
     * @param mixed $result
     * @return mixed get-widget-schema's answer, or the type's schema (an array)
     * @throws EngineError el_ability_error (the type's error), el_internal (an answer of neither shape)
     */
    public static function singleWidgetSchema(string $ability, string $type, $result)
    {
        if ($ability !== self::GET_WIDGET_SCHEMAS) {
            return $result;
        }
        if (!is_array($result) || !is_array($result['schemas'] ?? null)) {
            throw self::unexpected($ability, $result);
        }
        // WordPress sanitize_key(): lower case, then only a-z, 0-9, _ and -.
        $key = (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($type));
        if (is_array($result['schemas'][$key] ?? null)) {
            return $result['schemas'][$key];
        }
        $error = is_array($result['errors'] ?? null) ? ($result['errors'][$key] ?? null) : null;
        if (is_array($error)) {
            $code = is_string($error['code'] ?? null) && $error['code'] !== '' ? $error['code'] : 'elementor_error';
            throw self::abilityError($ability, $code, is_string($error['message'] ?? null) ? $error['message'] : '', ['type' => $type]);
        }
        throw self::unexpected($ability, $result);
    }

    /**
     * V4 kit: classes, variables (resources) and default styles (02 §2).
     *
     * Returns the keys of $part: classes ({priority_description, classes:
     * [{id,label}]} of the global-classes resource), variables ({variables:
     * {id: {...}}, total, watermark} of the global-variables resource), styles
     * ({tag: css} for $tag, or for every allowed tag that has a default style).
     *
     * @param string $part all | classes | variables | styles
     * @return array<string,mixed>
     */
    public function kit(string $part, ?string $tag = null): array
    {
        if (!in_array($part, ['all', 'classes', 'variables', 'styles'], true)) {
            throw EngineError::invalidInput("V4 kit part {$part} is not one of all, classes, variables, styles");
        }
        $out = [];
        if ($part === 'all' || $part === 'classes') {
            $out['classes'] = $this->classes();
        }
        if ($part === 'all' || $part === 'variables') {
            $out['variables'] = $this->variables();
        }
        if ($part === 'all' || $part === 'styles') {
            $out['styles'] = $this->defaultStyles($tag);
        }
        return $out;
    }

    /**
     * One V4 el_kit op (class.*, variable.*, default_style.set; 03 §6).
     *
     * Op fields: class.create {label, css, mode?}; class.update {id|label,
     * css?, new_label?, mode?}; class.delete {id|label}; class.reorder {labels}
     * (highest priority first); variable.create {label, type, value};
     * variable.update {id|label, value, new_label?}; variable.delete {id|label};
     * default_style.set {tag, css (null deletes), mode?}.
     *
     * Returns {op, ability, input, outcome: saved|dry_run|noop, result?,
     * site_css_cleared: bool, warnings: list<string> (Elementor's notices)}.
     * Elementor's kit abilities have no dry run: a dry run resolves labels and
     * builds the input but does not call the ability (the caller reports
     * el_dry_run_shallow).
     *
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    public function kitOp(array $op, bool $dryRun): array
    {
        $name = is_string($op['op'] ?? null) ? $op['op'] : '';
        $classes = null;
        $variables = null;
        if ($name === 'class.reorder') {
            $classes = $this->classes()['classes'] ?? [];
        }
        if (in_array($name, ['variable.update', 'variable.delete'], true)) {
            $variables = $this->variables()['variables'] ?? [];
        }
        $call = self::kitOpCall($op, $classes, is_array($variables) ? $variables : null);
        $out = ['op' => $name, 'ability' => $call['ability'], 'input' => $call['input']];
        if ($dryRun) {
            $this->gate($call['ability']);
            return $out + ['outcome' => 'dry_run', 'site_css_cleared' => false, 'warnings' => []];
        }

        try {
            $result = $this->call($call['ability'], $call['input']);
        } catch (EngineError $e) {
            $bulk = self::bulkResultOf($e);
            if ($bulk === null) {
                throw $e;
            }
            $result = $bulk;
        }
        if (!is_array($result)) {
            throw self::unexpectedAfterWrite($call['ability'], $result);
        }
        $failure = self::kitFailure($call['ability'], $result);
        if ($failure !== null) {
            throw $failure;
        }
        $changed = self::kitChanged($call['ability'], $result);
        return $out + [
            'outcome' => $changed ? 'saved' : 'noop',
            'result' => $result,
            // Elementor 4.3.5 clears the site CSS after a change: manage-classes-ability.php:187,
            // reorder-classes-ability.php:162, manage-variable-ability.php:176. manage-default-styles
            // does not (no clear_cache in manage-default-styles-ability.php).
            'site_css_cleared' => $changed && $call['ability'] !== self::MANAGE_DEFAULT_STYLES,
            'warnings' => self::kitWarnings($result),
        ];
    }

    // ------------------------------------------------------------ pure helpers

    /**
     * The build-composition input (Elementor 4.3.5 build-composition-ability.php input_schema):
     * post_id, xml_structure, non-empty extras maps, parent_id ("document" for
     * root), mode, dry_run.
     *
     * @param array<string,mixed> $extras
     * @return array<string,mixed>
     * @throws EngineError el_invalid_input
     */
    public static function buildCompositionInput(int $postId, string $xml, array $extras, ?string $parentId, string $mode, bool $dryRun): array
    {
        if (trim($xml) === '') {
            throw EngineError::invalidInput('content (composition XML) is empty');
        }
        if (!in_array($mode, ['append', 'replace_children'], true)) {
            throw EngineError::invalidInput("mode {$mode} is not append or replace_children");
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($extras)), self::BUILD_EXTRAS));
        if ($unknown !== []) {
            throw EngineError::invalidInput('extras holds unknown keys: ' . implode(', ', $unknown), ['keys' => $unknown]);
        }
        $input = ['post_id' => $postId, 'xml_structure' => $xml];
        foreach (self::BUILD_EXTRAS as $key) {
            if (!array_key_exists($key, $extras) || $extras[$key] === null) {
                continue;
            }
            $map = $extras[$key];
            if (is_object($map)) {
                $map = (array) $map;
            }
            if (!is_array($map) || ($map !== [] && array_is_list($map))) {
                throw EngineError::invalidInput("extras.{$key} must be an object keyed by configuration-id");
            }
            if ($map === []) {
                continue;
            }
            foreach ($map as $cid => $value) {
                if ($key === 'style' && !is_string($value)) {
                    throw EngineError::invalidInput("extras.style.{$cid} must be a CSS string");
                }
                if (($key === 'classes' || $key === 'interactions') && (!is_array($value) || !array_is_list($value))) {
                    throw EngineError::invalidInput("extras.{$key}.{$cid} must be a list");
                }
                if ($key === 'element_config' && !is_array($value) && !is_object($value)) {
                    throw EngineError::invalidInput("extras.element_config.{$cid} must be an object of settings");
                }
            }
            $input[$key] = $map;
        }
        $input['parent_id'] = ($parentId === null || $parentId === '') ? 'document' : $parentId;
        $input['mode'] = $mode;
        $input['dry_run'] = $dryRun;
        return $input;
    }

    /**
     * Read build-composition's answer: {success, post_id, root_element_ids, ...}.
     *
     * @param mixed $result
     * @return array{root_element_ids:list<string>,result:array<string,mixed>}
     */
    public static function buildResult($result): array
    {
        if (!is_array($result) || !isset($result['root_element_ids']) || !is_array($result['root_element_ids'])) {
            throw self::unexpectedAfterWrite(self::BUILD_COMPOSITION, $result);
        }
        $ids = array_values(array_map('strval', $result['root_element_ids']));
        return ['root_element_ids' => $ids, 'result' => $result];
    }

    /**
     * V4 set ops → manage-elements `update` operations (02 §2): style_mode →
     * style_apply_mode, settings always patched (null deletes; Elementor does
     * it), mode replace refused. Validates against the input schema of
     * manage-elements (Elementor 4.3.5 manage-elements-ability.php), which is
     * also the whole of a V4 dry run (03 §2).
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     * @throws EngineError el_invalid_input
     */
    public static function manageElementsOperations(array $ops): array
    {
        $out = [];
        foreach (array_values($ops) as $n => $op) {
            if (!is_array($op)) {
                throw EngineError::invalidInput("V4 set op {$n} is not an object");
            }
            $where = 'V4 set op ' . (isset($op['i']) && is_int($op['i']) ? $op['i'] : $n);
            $unknown = array_diff(array_map('strval', array_keys($op)), self::SET_OP_KEYS);
            if ($unknown !== []) {
                throw EngineError::invalidInput("{$where} has fields a V4 set does not take: " . implode(', ', $unknown));
            }
            if (isset($op['op']) && $op['op'] !== 'set') {
                $what = is_string($op['op']) ? $op['op'] : 'not set';
                throw EngineError::invalidInput("{$where} is {$what}; only set goes to manage-elements");
            }
            $id = $op['element_id'] ?? $op['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw EngineError::invalidInput("{$where} has no element id");
            }
            if (($op['mode'] ?? 'patch') !== 'patch') {
                throw EngineError::invalidInput("{$where}: mode replace is V3 only; V4 settings are always patched", ['id' => $id]);
            }
            $styleMode = $op['style_apply_mode'] ?? $op['style_mode'] ?? null;
            if ($styleMode !== null && !in_array($styleMode, ['patch', 'replace'], true)) {
                throw EngineError::invalidInput("{$where}: style_mode must be patch or replace", ['id' => $id]);
            }

            $row = ['action' => 'update', 'element_id' => $id];
            if (array_key_exists('settings', $op) && $op['settings'] !== null) {
                $settings = is_object($op['settings']) ? (array) $op['settings'] : $op['settings'];
                if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                    throw EngineError::invalidInput("{$where}: settings must be an object", ['id' => $id]);
                }
                if ($settings !== []) {
                    $row['settings'] = $settings;
                }
            }
            if (array_key_exists('style', $op) && $op['style'] !== null) {
                if (!is_string($op['style'])) {
                    throw EngineError::invalidInput("{$where}: style must be a CSS string", ['id' => $id]);
                }
                // An empty style only means something with replace (wipe all local variants;
                // manage-elements-ability.php input_schema style_apply_mode, Elementor 4.3.5).
                if ($op['style'] !== '' || $styleMode === 'replace') {
                    $row['style'] = $op['style'];
                }
            }
            if ($styleMode !== null && isset($row['style'])) {
                $row['style_apply_mode'] = $styleMode;
            }
            foreach (['classes', 'interactions'] as $key) {
                if (!array_key_exists($key, $op) || $op[$key] === null) {
                    continue;
                }
                if (!is_array($op[$key]) || !array_is_list($op[$key])) {
                    throw EngineError::invalidInput("{$where}: {$key} must be a list", ['id' => $id]);
                }
                if ($key === 'classes' && array_filter($op[$key], 'is_string') !== $op[$key]) {
                    throw EngineError::invalidInput("{$where}: classes must be class labels", ['id' => $id]);
                }
                $row[$key] = $op[$key];
            }
            if (count($row) === 2) {
                // Elementor 4.3.5 refuses an update with nothing to change (invalid_input).
                throw EngineError::invalidInput("{$where} changes nothing (no settings, style, classes or interactions)", ['id' => $id]);
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Split operations into manage-elements calls of at most Limits::V4_GROUP_OPS.
     *
     * @param list<array<string,mixed>> $operations
     * @return list<list<array<string,mixed>>>
     */
    public static function chunks(array $operations, int $size = Limits::V4_GROUP_OPS): array
    {
        return $operations === [] ? [] : array_chunk(array_values($operations), max(1, $size));
    }

    /**
     * Map one manage-elements answer ({status: ok|partial_error|error, results:
     * [{index, status, element_id?, warnings? | code, message}], save_error?};
     * Elementor 4.3.5 manage-elements-ability.php:203-281,
     * abilities/utils/bulk-operations-result.php) to one row per sent operation.
     *
     * @param list<array<string,mixed>> $sent the operations of this call
     * @param mixed $result
     * @return list<array<string,mixed>>
     */
    public static function manageElementsRows(array $sent, $result, int $postId): array
    {
        if (!is_array($result) || !isset($result['results']) || !is_array($result['results'])) {
            throw self::unexpectedAfterWrite(self::MANAGE_ELEMENTS, $result);
        }
        $byIndex = [];
        foreach ($result['results'] as $n => $r) {
            if (is_array($r)) {
                $byIndex[(int) ($r['index'] ?? $n)] = $r;
            }
        }
        // manage-elements-ability.php:263-268 (Elementor 4.3.5): the call's one save failed, so
        // nothing was kept, ok rows included.
        $saveError = isset($result['save_error']) ? (string) $result['save_error'] : null;
        $anyOk = false;
        foreach ($byIndex as $r) {
            $anyOk = $anyOk || ($r['status'] ?? '') === 'ok';
        }
        $saved = $anyOk && $saveError === null;

        $rows = [];
        foreach (array_values($sent) as $n => $op) {
            $id = (string) $op['element_id'];
            $r = $byIndex[$n] ?? null;
            if ($saveError !== null) {
                $rows[] = ['ok' => false, 'element_id' => $id, 'error' => self::abilityError(
                    self::MANAGE_ELEMENTS,
                    'elementor_save_failed',
                    $saveError,
                    ['post_id' => $postId, 'id' => $id]
                )];
                continue;
            }
            if ($r === null) {
                $rows[] = ['ok' => false, 'element_id' => $id, 'error' => self::abilityError(
                    self::MANAGE_ELEMENTS,
                    'missing_result',
                    "Elementor returned no result for operation {$n}",
                    ['post_id' => $postId, 'id' => $id]
                )];
                continue;
            }
            if (($r['status'] ?? '') === 'ok') {
                $row = ['ok' => true, 'element_id' => $id];
                if (!empty($r['warnings']) && is_array($r['warnings'])) {
                    $row['warnings'] = array_values($r['warnings']);
                }
                if ($saved) {
                    $row['site_css_cleared'] = true;
                }
                $rows[] = $row;
                continue;
            }
            $rows[] = ['ok' => false, 'element_id' => $id, 'error' => self::opError(
                (string) ($r['code'] ?? 'unknown'),
                (string) ($r['message'] ?? ''),
                $id,
                $postId
            )];
        }
        return $rows;
    }

    /**
     * True when any row says Elementor cleared the site CSS (the result then carries el_site_css_cleared).
     *
     * @param list<array<string,mixed>> $rows
     */
    public static function siteCssCleared(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!empty($row['site_css_cleared'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * One failed manage-elements operation as an engine error (02 §2, 03 §2):
     * element not found → el_element_not_found; invalid_input → el_invalid_input;
     * Elementor's own validation of the node → el_v4_invalid; anything else
     * el_ability_error. Elementor's code and message ride in data.elementor.
     */
    public static function opError(string $code, string $message, string $elementId, int $postId): EngineError
    {
        $elementor = ['ability' => self::MANAGE_ELEMENTS, 'code' => $code, 'message' => $message];
        if ($code === 'elementor_not_found') {
            return new EngineError(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $elementId, 'post_id' => $postId, 'elementor' => $elementor]);
        }
        if ($code === 'invalid_input') {
            return EngineError::invalidInput($message !== '' ? $message : 'Elementor refused the operation', ['id' => $elementId, 'elementor' => $elementor]);
        }
        if (in_array($code, self::V4_INVALID_CODES, true)) {
            return new EngineError(ErrorCodes::EL_V4_INVALID, ['id' => $elementId, 'details' => $message !== '' ? $message : $code, 'elementor' => $elementor]);
        }
        return self::abilityError(self::MANAGE_ELEMENTS, $code, $message, ['id' => $elementId, 'post_id' => $postId]);
    }

    /**
     * get-page-structure input (Elementor 4.3.5 get-structure-ability.php:62-80).
     *
     * @return array<string,mixed>
     */
    public static function pageStructureInput(int $postId, ?string $elementId): array
    {
        $input = ['post_id' => $postId];
        if ($elementId !== null && $elementId !== '') {
            $input['element_id'] = $elementId;
            $input['include_content'] = true;
        }
        return $input;
    }

    /**
     * list-widget-schemas summary ({widgets: [{type, description}]}, Elementor
     * 4.3.5 list-widget-schemas-ability.php:69-81) → rows {type, v, description?}.
     * The full-schema shape ({type: schema}) is read too.
     *
     * @param mixed $result
     * @param list<string> $v3Allowlist
     * @return list<array<string,mixed>>
     */
    public static function widgetRows($result, array $v3Allowlist = self::V3_ALLOWLIST): array
    {
        if (!is_array($result)) {
            throw self::unexpected(self::LIST_WIDGET_SCHEMAS, $result);
        }
        $list = $result['widgets'] ?? null;
        if (!is_array($list)) {
            $list = [];
            foreach ($result as $type => $schema) {
                $list[] = ['type' => (string) $type, 'description' => is_array($schema) ? ($schema['description'] ?? null) : null];
            }
        }
        $rows = [];
        foreach ($list as $w) {
            if (!is_array($w) || !isset($w['type']) || !is_string($w['type']) || $w['type'] === '') {
                continue;
            }
            $row = ['type' => $w['type'], 'v' => in_array($w['type'], $v3Allowlist, true) ? 3 : 4];
            if (isset($w['description']) && is_string($w['description']) && $w['description'] !== '') {
                $row['description'] = $w['description'];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Ability and input of one V4 el_kit op (03 §6). Labels are resolved to
     * ids from $classes ([{id,label}] of the global-classes resource) for
     * class.reorder and from $variables ({id: {label,...}} of the
     * global-variables resource) for variable.update / variable.delete by label.
     *
     * @param array<string,mixed> $op
     * @param list<array<string,mixed>>|null $classes
     * @param array<string,mixed>|null $variables
     * @return array{ability:string,input:array<string,mixed>}
     * @throws EngineError el_invalid_input
     */
    public static function kitOpCall(array $op, ?array $classes = null, ?array $variables = null): array
    {
        $name = is_string($op['op'] ?? null) ? $op['op'] : '';
        $str = static function (string $key, bool $required = false) use ($op, $name): ?string {
            $v = $op[$key] ?? null;
            if ($v === null) {
                if ($required) {
                    throw EngineError::invalidInput("{$name} needs {$key}");
                }
                return null;
            }
            if (!is_string($v) || ($required && trim($v) === '')) {
                throw EngineError::invalidInput("{$name}: {$key} must be a non-empty string");
            }
            return $v;
        };
        $mode = static function () use ($op, $name): ?string {
            $m = $op['mode'] ?? null;
            if ($m !== null && !in_array($m, ['patch', 'replace'], true)) {
                throw EngineError::invalidInput("{$name}: mode must be patch or replace");
            }
            return $m;
        };
        $idOrLabel = static function () use ($str, $name): array {
            $id = $str('id');
            $label = $str('label');
            if (($id === null || $id === '') && ($label === null || $label === '')) {
                throw EngineError::invalidInput("{$name} needs id or label");
            }
            return [$id !== '' ? $id : null, $label !== '' ? $label : null];
        };

        switch ($name) {
            case 'class.create':
                $one = ['action' => 'create', 'label' => $str('label', true), 'css' => $str('css', true)];
                if (($m = $mode()) !== null) {
                    $one['mode'] = $m;
                }
                return ['ability' => self::MANAGE_CLASSES, 'input' => ['operations' => [$one]]];

            case 'class.update':
                [$id, $label] = $idOrLabel();
                $newLabel = $str('new_label');
                $one = ['action' => 'update'];
                // manage-classes update: id or label identifies; a label sent with an id renames
                // (Elementor 4.3.5 manage-classes-ability.php input_schema description).
                if ($id !== null) {
                    $one['id'] = $id;
                    if (($newLabel ?? $label) !== null) {
                        $one['label'] = $newLabel ?? $label;
                    }
                } else {
                    if ($newLabel !== null) {
                        throw EngineError::invalidInput('class.update: renaming (new_label) needs the class id');
                    }
                    $one['label'] = $label;
                }
                if (($css = $str('css')) !== null) {
                    $one['css'] = $css;
                }
                if (($m = $mode()) !== null) {
                    $one['mode'] = $m;
                }
                if (!isset($one['css']) && !(isset($one['id']) && isset($one['label']))) {
                    throw EngineError::invalidInput('class.update changes nothing (no css or new label)');
                }
                return ['ability' => self::MANAGE_CLASSES, 'input' => ['operations' => [$one]]];

            case 'class.delete':
                [$id, $label] = $idOrLabel();
                $one = ['action' => 'delete'] + ($id !== null ? ['id' => $id] : ['label' => $label]);
                return ['ability' => self::MANAGE_CLASSES, 'input' => ['operations' => [$one]]];

            case 'class.reorder':
                $labels = $op['labels'] ?? null;
                if (!is_array($labels) || $labels === [] || !array_is_list($labels) || array_filter($labels, 'is_string') !== $labels) {
                    throw EngineError::invalidInput('class.reorder needs labels: a non-empty list of class labels, highest priority first');
                }
                if (count(array_unique($labels)) !== count($labels)) {
                    throw EngineError::invalidInput('class.reorder: labels repeat');
                }
                $byLabel = [];
                foreach ($classes ?? [] as $c) {
                    if (is_array($c) && isset($c['label'], $c['id'])) {
                        $byLabel[(string) $c['label']] = (string) $c['id'];
                    }
                }
                $ids = [];
                $missing = [];
                foreach ($labels as $l) {
                    if (isset($byLabel[$l])) {
                        $ids[] = $byLabel[$l];
                    } else {
                        $missing[] = $l;
                    }
                }
                if ($missing !== []) {
                    throw EngineError::invalidInput('class.reorder: no global class labelled ' . implode(', ', $missing), ['labels' => $missing]);
                }
                // reorder-classes `order`: omitted ids keep their relative order after it
                // (Elementor 4.3.5 reorder-classes-ability.php input_schema).
                return ['ability' => self::REORDER_CLASSES, 'input' => ['order' => $ids]];

            case 'variable.create':
                $type = (string) $str('type', true);
                $full = self::VARIABLE_TYPES[$type] ?? $type;
                if (!in_array($full, self::VARIABLE_TYPES, true)) {
                    throw EngineError::invalidInput('variable.create: type must be one of ' . implode(', ', array_keys(self::VARIABLE_TYPES)));
                }
                $one = ['action' => 'create', 'type' => $full, 'label' => $str('label', true), 'value' => self::variableValue($op, $name)];
                return ['ability' => self::MANAGE_VARIABLES, 'input' => ['operations' => [$one]]];

            case 'variable.update':
            case 'variable.delete':
                [$id, $label] = $idOrLabel();
                $existing = null;
                if ($id === null) {
                    [$id, $existing] = self::variableByLabel((string) $label, $variables ?? [], $name);
                } elseif (is_array($variables[$id] ?? null)) {
                    $existing = $variables[$id];
                }
                if ($name === 'variable.delete') {
                    return ['ability' => self::MANAGE_VARIABLES, 'input' => ['operations' => [['action' => 'delete', 'id' => $id]]]];
                }
                // manage-global-variable update needs id, label and value (Elementor 4.3.5
                // manage-variable-ability.php input_schema description).
                $newLabel = $str('new_label') ?? $label ?? (is_array($existing) ? ($existing['label'] ?? null) : null);
                if (!is_string($newLabel) || $newLabel === '') {
                    throw EngineError::invalidInput('variable.update needs label (the variable\'s current or new label)');
                }
                $one = ['action' => 'update', 'id' => $id, 'label' => $newLabel, 'value' => self::variableValue($op, $name)];
                return ['ability' => self::MANAGE_VARIABLES, 'input' => ['operations' => [$one]]];

            case 'default_style.set':
                $tag = $str('tag', true);
                if (!array_key_exists('css', $op)) {
                    throw EngineError::invalidInput('default_style.set needs css (null deletes the tag\'s default style)');
                }
                if ($op['css'] === null) {
                    $one = ['action' => 'delete', 'tag' => $tag];
                } else {
                    $one = ['action' => 'update', 'tag' => $tag, 'css' => $str('css', true)];
                    if (($m = $mode()) !== null) {
                        $one['mode'] = $m;
                    }
                }
                return ['ability' => self::MANAGE_DEFAULT_STYLES, 'input' => ['operations' => [$one]]];
        }
        throw EngineError::invalidInput(($name !== '' ? $name : 'op') . ' is not a V4 kit op');
    }

    /**
     * Decode a resource answer: Elementor's resources return a JSON string
     * (Elementor 4.3.5 global-classes-resource-ability.php:53, global-variables-resource-ability.php:53).
     *
     * @param mixed $result
     * @return array<string,mixed>
     */
    public static function decodeResource(string $abilityId, $result): array
    {
        if (is_string($result)) {
            $decoded = json_decode($result, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        if (is_array($result)) {
            return $result;
        }
        throw self::unexpected($abilityId, $result);
    }

    /**
     * The per-op results of a bulk ability answer that the ladder turned into
     * el_ability_error (an array with status "error", 02 §2), when the error
     * carries it; null otherwise.
     *
     * @return array<string,mixed>|null
     */
    public static function bulkResultOf(EngineError $e): ?array
    {
        if ($e->errorCode() !== ErrorCodes::EL_ABILITY_ERROR) {
            return null;
        }
        $d = $e->data();
        $el = is_array($d['elementor'] ?? null) ? $d['elementor'] : [];
        foreach ([$el['data'] ?? null, $el['result'] ?? null, $el, $d['result'] ?? null] as $candidate) {
            if (is_array($candidate) && isset($candidate['results']) && is_array($candidate['results'])) {
                return $candidate;
            }
        }
        return null;
    }

    /** Elementor's code inside an engine error (error.data.elementor.code), if any. */
    public static function elementorCode(EngineError $e): ?string
    {
        $el = $e->data()['elementor'] ?? null;
        return is_array($el) && is_string($el['code'] ?? null) ? $el['code'] : null;
    }

    // ----------------------------------------------------------------- private

    /**
     * Run an ability through the ladder (or the test seam) after the gate.
     *
     * @param array<string,mixed> $input
     * @return mixed
     */
    private function call(string $abilityId, array $input)
    {
        $this->gate($abilityId);
        if ($this->execute !== null) {
            return ($this->execute)($abilityId, $input);
        }
        // ElementorWrites::around: on the abilities-api rung core's ability hooks fire, and the Fixes must
        // stand aside for the engine (result untouched, 03 §7; 09 §3 the Fixes folded into the engine).
        return \WPOS\Abilities\Fixes\ElementorWrites::around($abilityId, $input, fn () => $this->ladder->execute($abilityId, $input));
    }

    /**
     * Whether $abilityId is in the registry on the current rung (the test seam's answer when set).
     * The Atomic Editor gate is left to gate(), so with it off the call names the id this
     * Elementor has and says why it cannot run.
     */
    private function reachableId(string $abilityId): bool
    {
        if ($this->reachable !== null) {
            return ($this->reachable)($abilityId) === null;
        }
        return $this->ladder->access() !== AbilityLadder::RUNG_NONE && $this->ladder->has($abilityId);
    }

    /** el_v4_unavailable when the ability cannot run here (02 §1, §2). */
    private function gate(string $abilityId): void
    {
        $reason = $this->reachable !== null ? ($this->reachable)($abilityId) : $this->unreachableReason($abilityId);
        if ($reason !== null) {
            throw new EngineError(ErrorCodes::EL_V4_UNAVAILABLE, ['reason' => $reason, 'ability' => $abilityId]);
        }
    }

    private function unreachableReason(string $abilityId): ?string
    {
        $rung = $this->ladder->access();
        if ($rung === AbilityLadder::RUNG_NONE) {
            return 'Elementor\'s abilities (Elementor 4.3 or later) are not reachable on this site';
        }
        if (in_array($abilityId, self::GATED, true) && !$this->atomicEditorActive()) {
            return 'the Atomic Editor is off (Elementor → Settings → Atomic Editor)';
        }
        if (!$this->ladder->has($abilityId)) {
            return "Elementor's ability {$abilityId} cannot be reached through the {$rung} access path";
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function classes(): array
    {
        return self::decodeResource(self::GLOBAL_CLASSES, $this->call(self::GLOBAL_CLASSES, []));
    }

    /** @return array<string,mixed> */
    private function variables(): array
    {
        return self::decodeResource(self::GLOBAL_VARIABLES, $this->call(self::GLOBAL_VARIABLES, []));
    }

    /** @return array<string,string> tag => CSS */
    private function defaultStyles(?string $tag): array
    {
        $one = $tag !== null && $tag !== '';
        $out = [];
        foreach ($one ? [$tag] : self::defaultStyleTags() as $t) {
            $r = $this->call(self::GET_DEFAULT_STYLES, ['tag' => $t]);
            if (!is_array($r)) {
                throw self::unexpected(self::GET_DEFAULT_STYLES, $r);
            }
            $css = is_string($r['default_styles'] ?? null) ? $r['default_styles'] : '';
            if ($css !== '' || $one) {
                $out[$t] = $css;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function defaultStyleTags(): array
    {
        // Elementor 4.3.5 modules/default-styles/default-styles-allowed-tags.php:11-42.
        if (class_exists('\Elementor\Modules\DefaultStyles\Default_Styles_Allowed_Tags')) {
            $tags = \Elementor\Modules\DefaultStyles\Default_Styles_Allowed_Tags::TAGS;
            if (is_array($tags) && $tags !== []) {
                return array_values(array_map('strval', $tags));
            }
        }
        return self::DEFAULT_STYLE_TAGS;
    }

    /** @return list<string> */
    private static function v3Allowlist(): array
    {
        // Elementor 4.3.5 modules/mcp/abilities/utils/widget-context-helper.php:33-40.
        $const = '\Elementor\Modules\Mcp\Abilities\Utils\Widget_Context_Helper::V3_ALLOWLIST';
        if (class_exists('\Elementor\Modules\Mcp\Abilities\Utils\Widget_Context_Helper') && defined($const)) {
            $list = constant($const);
            if (is_array($list)) {
                return array_values(array_map('strval', $list));
            }
        }
        return self::V3_ALLOWLIST;
    }

    /** @param array<string,mixed> $op */
    private static function variableValue(array $op, string $name): string
    {
        $v = $op['value'] ?? null;
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (!is_string($v) || $v === '') {
            throw EngineError::invalidInput("{$name} needs value (a string)");
        }
        return $v;
    }

    /**
     * @param array<string,mixed> $variables
     * @return array{0:string,1:array<string,mixed>}
     */
    private static function variableByLabel(string $label, array $variables, string $name): array
    {
        $hits = [];
        foreach ($variables as $id => $v) {
            if (is_array($v) && ($v['label'] ?? null) === $label && empty($v['deleted'])) {
                $hits[(string) $id] = $v;
            }
        }
        if ($hits === []) {
            throw EngineError::invalidInput("{$name}: no global variable labelled {$label}", ['label' => $label]);
        }
        if (count($hits) > 1) {
            throw EngineError::invalidInput("{$name}: several variables are labelled {$label}; give the id", ['label' => $label, 'ids' => array_keys($hits)]);
        }
        $id = (string) array_key_first($hits);
        return [$id, $hits[$id]];
    }

    /**
     * The first failed row of a one-op kit bulk answer as el_ability_error.
     *
     * @param array<string,mixed> $result
     */
    private static function kitFailure(string $ability, array $result): ?EngineError
    {
        foreach (($result['results'] ?? []) as $r) {
            if (is_array($r) && ($r['status'] ?? 'ok') !== 'ok') {
                return self::abilityError($ability, (string) ($r['code'] ?? 'unknown'), (string) ($r['message'] ?? ''));
            }
        }
        if (($result['status'] ?? null) === 'error') {
            return self::abilityError($ability, (string) ($result['code'] ?? 'error'), (string) ($result['message'] ?? 'Elementor refused the kit change'));
        }
        return null;
    }

    /** @param array<string,mixed> $result */
    private static function kitChanged(string $ability, array $result): bool
    {
        if ($ability === self::REORDER_CLASSES) {
            // Elementor 4.3.5 reorder-classes-ability.php:160-163: persists (and clears the CSS) only when changed.
            return !empty($result['changed']);
        }
        foreach (($result['results'] ?? []) as $r) {
            if (is_array($r) && ($r['status'] ?? '') === 'ok') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,mixed> $result
     * @return list<string>
     */
    private static function kitWarnings(array $result): array
    {
        $out = [];
        foreach (($result['results'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['modified_label']['original'], $r['modified_label']['modified'])) {
                // manage-classes auto-renames duplicate labels (DUP_ prefix; Elementor 4.3.5 manage-classes-ability.php).
                $out[] = "label {$r['modified_label']['original']} was taken; Elementor saved it as {$r['modified_label']['modified']}";
            }
            foreach (is_array($r['warnings'] ?? null) ? $r['warnings'] : [] as $w) {
                $out[] = is_string($w) ? $w : (string) json_encode($w, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $data */
    private static function abilityError(string $ability, string $code, string $message, array $data = []): EngineError
    {
        $message = $message !== '' ? $message : $code;
        return new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
            'elementor_message' => $message,
            'elementor' => ['ability' => $ability, 'code' => $code, 'message' => $message],
        ] + $data);
    }

    /**
     * An odd answer from a writing ability: it may already have saved, so this
     * is el_ability_error (not el_internal, whose message says nothing was saved).
     *
     * @param mixed $result
     */
    private static function unexpectedAfterWrite(string $ability, $result): EngineError
    {
        $message = 'unexpected answer from Elementor';
        return new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
            'elementor_message' => $message,
            'elementor' => [
                'ability' => $ability,
                'code' => 'unexpected_answer',
                'message' => $message,
                'got' => is_array($result) ? array_slice(array_map('strval', array_keys($result)), 0, 10) : get_debug_type($result),
            ],
        ]);
    }

    /** @param mixed $result */
    private static function unexpected(string $ability, $result): EngineError
    {
        return new EngineError(ErrorCodes::EL_INTERNAL, [
            'ability' => $ability,
            'reason' => 'unexpected answer from Elementor',
            'got' => is_array($result) ? array_slice(array_map('strval', array_keys($result)), 0, 10) : get_debug_type($result),
        ]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
