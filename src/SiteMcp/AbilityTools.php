<?php
/**
 * Every enabled ability on the site, as its own MCP tool.
 *
 * `wp_run_ability` can run anything, but a tool the client can see in
 * tools/list, with the ability's own input schema and annotations, is what
 * lets an agent plan with it. So each exposed, enabled ability outside the
 * namespaces that already have hand-typed tools (Elementor) is registered
 * as `ability_<namespace>_<name>` at build time. Turn an ability off on the
 * Abilities page and its tool is gone on the next connection; the bridge
 * refuses it in the meantime.
 *
 * The ability's arguments travel inside one `input` object. The SDK maps
 * tool arguments onto handler parameters by name, and an ability's
 * parameter names are only known at runtime, so the wrapper is the honest
 * shape: the schema says exactly what `input` takes.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use WPOS\Abilities\Catalog;
use WPOS\Abilities\SchemaSanitizer;
use WPOS\Abilities\Settings;
use WPOS\Introspect\AbilitiesBridge;

final class AbilityTools
{
    /** Namespaces served by typed tools instead (see ElementorAbilityTools). */
    public const TYPED_NAMESPACES = ['elementor'];

    /**
     * Ability id prefixes served by typed tools instead: the Gutenberg engine's
     * own abilities are its gb_* tools (spec/gutenberg-engine/06 §2-§3).
     */
    public const TYPED_PREFIXES = ['wpos/gb-'];

    private const DESCRIPTION_MAX = 1200;

    public static function register(Builder $builder): Builder
    {
        foreach (self::definitions() as $def) {
            $name = $def['ability'];
            $builder->addTool(
                handler: static function (?array $input = null) use ($name) {
                    return Abilities::run($name, $input);
                },
                name: $def['tool'],
                description: $def['description'],
                annotations: new ToolAnnotations(
                    readOnlyHint: $def['readonly'],
                    destructiveHint: $def['destructive'],
                    idempotentHint: $def['idempotent']
                ),
                inputSchema: $def['input_schema']
            );
        }

        return $builder;
    }

    /**
     * The tools that would be registered right now, without a Builder: what
     * the Abilities page shows as "tool name" and what tests assert on.
     *
     * @return list<array{ability:string, tool:string, description:string, readonly:bool, destructive:bool, idempotent:bool, input_schema:array<string,mixed>}>
     */
    public static function definitions(): array
    {
        if (!Catalog::supported() || !function_exists('wp_get_abilities')) {
            return [];
        }

        $out = [];
        foreach (wp_get_abilities() as $ability) {
            if (!$ability instanceof \WP_Ability) {
                continue;
            }
            $name = (string) $ability->get_name();
            $meta = (array) $ability->get_meta();
            $namespace = Settings::namespaceOf($name);

            if (in_array($namespace, self::TYPED_NAMESPACES, true)) {
                continue;
            }
            foreach (self::TYPED_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }
            if (!AbilitiesBridge::isExposed($meta) || !Settings::isAbilityEnabled($name)) {
                continue;
            }

            $annotations = AbilitiesBridge::annotations($meta);
            $readonly = $annotations['readonly'] === true;
            $scope = Abilities::scopeFor($name);
            $schema = $ability->get_input_schema();
            // Plugins write schemas WordPress accepts and strict MCP clients
            // reject (and then drop the tool); see SchemaSanitizer.
            $schema = is_array($schema) && $schema !== []
                ? SchemaSanitizer::clean($schema)
                : ['type' => 'object', 'description' => 'This ability takes no input; send {}.'];

            $out[] = [
                'ability'      => $name,
                'tool'         => Catalog::toolName($name),
                'description'  => self::description($ability, $name, $readonly, $annotations['destructive'] === true, $scope),
                'readonly'     => $readonly,
                'destructive'  => $annotations['destructive'] === true,
                'idempotent'   => $annotations['idempotent'] === true,
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'input' => $schema,
                    ],
                    'required'   => self::requiresInput($schema) ? ['input'] : [],
                ],
            ];
        }

        return $out;
    }

    private static function description(\WP_Ability $ability, string $name, bool $readonly, bool $destructive, string $scope): string
    {
        $label = trim((string) $ability->get_label());
        $text = trim((string) $ability->get_description());
        $len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($len > self::DESCRIPTION_MAX) {
            $text = rtrim(function_exists('mb_substr') ? mb_substr($text, 0, self::DESCRIPTION_MAX) : substr($text, 0, self::DESCRIPTION_MAX)) . '…';
        }

        $kind = $readonly ? 'read-only' : ($destructive ? 'mutating, destructive' : 'mutating');

        return sprintf(
            '%s%s [WordPress ability %s; %s; needs %s scope]. Pass the ability\'s arguments inside "input".',
            $label !== '' ? $label . ' — ' : '',
            $text,
            $name,
            $kind,
            $scope
        );
    }

    /** @param array<string,mixed> $schema */
    private static function requiresInput(array $schema): bool
    {
        return !empty($schema['required']) && is_array($schema['required']);
    }
}
