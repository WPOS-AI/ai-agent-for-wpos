<?php
/**
 * The Abilities API door of the Gutenberg Engine (spec/gutenberg-engine/06 §2):
 * one ability wpos/gb-<tool> per gb_* tool except gb_ability, registered on
 * wp_abilities_api_init only when wp_register_ability exists and the engine
 * flag wpos_gb_engine is on. Category wpos-gutenberg.
 *
 * Built from the contracts like the other doors: input_schema and
 * output_schema are the contract's with every $ref inlined;
 * meta.annotations maps readOnlyHint/destructiveHint/idempotentHint to
 * readonly/destructive/idempotent (so core's run controller wants GET for the
 * read-only ones); meta.show_in_rest is true (in-site JS callers use
 * /wp-abilities/v1/abilities/<id>/run). execute_callback calls Engine::run();
 * a refusal is a WP_Error with the envelope's code and message, and its data
 * plus `status`.
 *
 * permission_callback checks the capability of the tool's REST route for the
 * current user (GutenbergEngineEndpoints::capability); per-document checks
 * stay in the engine. WPOS token scope does not apply to this door (06 §2).
 *
 * MCP-adapter exposure (decision D7, default off): meta.mcp.public is
 * mcpPublic(). Two schema adjustments for WordPress's validator
 * (rest_validate_value_from_schema wants a `type` on every schema it checks
 * and arrays, not objects): see wpSchema().
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

use WPOS\Engine\Contract\ContractGenerator;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\GutenbergEngine\Engine;
use WPOS\GutenbergEngine\EngineError;
use WPOS\Rest\GutenbergEngineEndpoints;

final class GutenbergAbilities
{
    public const CATEGORY = 'wpos-gutenberg';

    /** Every type rest_validate_value_from_schema knows: the WordPress form of an empty (any-value) schema. */
    private const ANY_TYPE = ['array', 'object', 'string', 'number', 'integer', 'boolean', 'null'];

    /** Ability id prefix (D1). */
    public const PREFIX = 'wpos/gb-';

    /** gb_ability is not an ability: an ability that runs abilities adds nothing (06 §2). */
    public const EXCLUDED = ['gb_ability'];

    /**
     * Stand-in for a recursive $ref when inlining an output schema; equal to
     * spec/gutenberg-engine/tools/GbContractGenerator::RECURSION_STUB (the
     * generated input schemas use it; asserted by the unit tier).
     */
    public const RECURSION_STUB = [
        'type' => 'object',
        'description' => 'A block node, same shape as the enclosing node (name, attrs, inner, ...).',
        'additionalProperties' => true,
    ];

    public static function init(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'registerAbilities']);
    }

    /** Whether the door registers anything now: the Abilities API exists and the flag is on. */
    public static function available(): bool
    {
        return function_exists('wp_register_ability') && Engine::enabled();
    }

    /**
     * MCP-adapter exposure of the wpos/gb-* abilities (D7): off unless the
     * site owner switches it on.
     *
     * Delegates to WPOS\Abilities\McpExposure, the one setting for every
     * WPOS ability; the fallback reads the same option and filter.
     */
    public static function mcpPublic(): bool
    {
        $exposure = '\\WPOS\\Abilities\\McpExposure';
        if (class_exists($exposure) && method_exists($exposure, 'isPublic')) {
            return (bool) $exposure::isPublic();
        }
        if (!function_exists('get_option')) {
            return false;
        }
        $on = (bool) get_option('wpos_abilities_mcp_public', false);
        return function_exists('apply_filters') ? (bool) apply_filters('wpos_abilities_mcp_public', $on) : $on;
    }

    public static function registerCategory(): void
    {
        if (!self::available() || !function_exists('wp_register_ability_category')) {
            return;
        }
        wp_register_ability_category(self::CATEGORY, [
            'label' => 'WPOS Gutenberg engine',
            'description' => 'Read and edit block content, templates, patterns, navigation and global styles as native blocks, drafted until published.',
        ]);
    }

    public static function registerAbilities(): void
    {
        if (!self::available()) {
            return;
        }
        foreach (self::definitions() as $id => $args) {
            wp_register_ability($id, $args);
        }
    }

    /** The ability id of a tool: gb_kit_get → wpos/gb-kit-get. */
    public static function idOf(string $tool): string
    {
        return self::PREFIX . str_replace('_', '-', substr($tool, 3));
    }

    /** @return list<string> the tools this door registers, in Engine::TOOLS order */
    public static function tools(): array
    {
        return array_values(array_diff(Engine::TOOLS, self::EXCLUDED));
    }

    /**
     * The wp_register_ability() arguments by ability id.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function definitions(): array
    {
        $out = [];
        foreach (self::tools() as $tool) {
            $contract = ToolContracts::tool($tool);
            $a = $contract['annotations'];
            $input = self::wpSchema(ToolContracts::mcpInputSchema($tool));
            if (($input['required'] ?? []) === []) {
                // A call with no input (GET run with no query) is {} (WP_Ability::normalize_input).
                $input['default'] = [];
            }
            $out[self::idOf($tool)] = [
                'label' => self::label($tool),
                'description' => (string) $contract['description'],
                'category' => self::CATEGORY,
                'input_schema' => $input,
                'output_schema' => self::wpSchema(self::inlinedOutput($tool)),
                'execute_callback' => static fn ($in = null) => self::execute($tool, $in),
                'permission_callback' => static fn ($in = null): bool => self::permitted($tool),
                'meta' => [
                    'show_in_rest' => true,
                    'mcp' => ['public' => self::mcpPublic()],
                    'annotations' => [
                        'readonly' => (bool) $a['readOnlyHint'],
                        'destructive' => (bool) $a['destructiveHint'],
                        'idempotent' => (bool) $a['idempotentHint'],
                    ],
                ],
            ];
        }
        return $out;
    }

    /**
     * Run a tool for the Abilities door.
     *
     * @param mixed $in
     * @return array<string,mixed>|\WP_Error
     */
    public static function execute(string $tool, $in = null)
    {
        try {
            return (new Engine())->run($tool, is_array($in) ? $in : []);
        } catch (EngineError $e) {
            return new \WP_Error($e->errorCode(), $e->getMessage(), array_merge($e->data(), [
                'status' => $e->status(),
                'hint' => $e->hint(),
                'retryable' => $e->retryable(),
            ]));
        }
    }

    /** The REST route's capability for the current user (06 §2). */
    public static function permitted(string $tool): bool
    {
        return current_user_can(GutenbergEngineEndpoints::capability($tool)['cap']);
    }

    /**
     * A contract schema as WordPress's validator takes it: arrays instead of
     * objects, and a `type` on every `enum` / `const` schema that has none
     * (derived from the values), because rest_validate_value_from_schema
     * reports a missing type with _doing_it_wrong.
     *
     * @param mixed $schema
     * @return mixed
     */
    public static function wpSchema($schema)
    {
        $schema = json_decode((string) json_encode($schema), true);
        return self::typed($schema);
    }

    /** @return array<string,mixed> the tool's output_schema with every $ref inlined */
    private static function inlinedOutput(string $tool): array
    {
        $defs = json_decode((string) json_encode(ToolContracts::commonDefs()), false);
        $schema = json_decode((string) json_encode(ToolContracts::tool($tool)['output_schema']), false);
        return (array) json_decode((string) json_encode(ContractGenerator::inlineSchema($schema, $defs, self::RECURSION_STUB)), true);
    }

    /**
     * @param mixed $s
     * @return mixed
     */
    private static function typed($s)
    {
        if (!is_array($s)) {
            return $s;
        }
        // An empty schema ({} in the contract, any value; decoded as []) gets every type: WordPress has no
        // "any" and reports a schema without a type (6.9 rest_validate_value_from_schema warns on the missing
        // key, e.g. runtime.calls[].input of an unmaterialized write).
        if (isset($s['properties']) && is_array($s['properties'])) {
            foreach ($s['properties'] as $name => $sub) {
                if ($sub === []) {
                    $s['properties'][$name] = ['type' => self::ANY_TYPE];
                }
            }
        }
        foreach (['items', 'additionalProperties'] as $k) {
            if (array_key_exists($k, $s) && $s[$k] === []) {
                $s[$k] = ['type' => self::ANY_TYPE];
            }
        }
        foreach ($s as $k => $v) {
            if (is_array($v)) {
                $s[$k] = self::typed($v);
            }
        }
        if (!array_is_list($s) && !isset($s['type'])) {
            $values = isset($s['enum']) && is_array($s['enum']) ? $s['enum'] : (array_key_exists('const', $s) ? [$s['const']] : null);
            if ($values !== null) {
                $types = array_values(array_unique(array_map([self::class, 'jsonType'], $values)));
                $s['type'] = count($types) === 1 ? $types[0] : $types;
            }
        }
        return $s;
    }

    /** @param mixed $v */
    private static function jsonType($v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return 'boolean';
        }
        if (is_int($v)) {
            return 'integer';
        }
        if (is_float($v)) {
            return 'number';
        }
        if (is_array($v)) {
            return array_is_list($v) ? 'array' : 'object';
        }
        return 'string';
    }

    private static function label(string $tool): string
    {
        return 'Gutenberg engine: ' . str_replace('_', ' ', substr($tool, 3));
    }
}
