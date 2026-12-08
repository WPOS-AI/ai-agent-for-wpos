<?php
/**
 * Elementor's own ability registry, reached without WordPress's.
 *
 * Elementor 4.3 registers its abilities with the WordPress Abilities API only
 * when its "Elementor MCP" setting is on (option `elementor_mcp_enabled`,
 * default off: modules/mcp/module.php:152-154 and
 * vendor/elementor/elementor-mcp-composer/src/Admin/McpSettingsController.php:131-139,
 * Elementor 4.3.5). The ability objects exist either way: the MCP module builds
 * its registry in its constructor, before it reads the setting
 * (module.php:137, `registry()` at :158-160), and Elementor Pro adds its
 * abilities to that same registry (elementor-pro/modules/mcp/module.php:27-55,
 * Pro 4.3.2). Elementor's own REST proxy reaches them the same way
 * (modules/mcp/rest-api/mcp-proxy-rest-api.php:111-123).
 *
 * This is rung 1 of the access ladder: the registry. Each ability is turned
 * into a WP_Ability built from Elementor's own definition, exactly as
 * Abstract_Ability::register() would hand it to wp_register_ability()
 * (abstract-ability.php:56-73), but never put in WordPress's registry. So
 * running it is WordPress's own WP_Ability::execute(): the input is validated
 * against Elementor's schema, the permission callback is called WITH the input
 * (Abstract_Ability::check_permission() passes none, so a callback that needs
 * post_id, such as create-preview-link's, always refuses through it), the
 * before/after hooks fire (the ElementorStaging and ElementorWrites fixes hang
 * on them), and the result is validated. Tools run through execute_guarded()
 * (the Atomic Editor gate, the editor-conflict guard and the editor-sync
 * marker, abstract-ability.php:27-51); resources through execute(), as
 * Elementor's proxy and read-resource do (mcp-proxy-rest-api.php:98,
 * read-resource-ability.php:86-90).
 *
 * Everything here is feature-detected: no Elementor, an Elementor without the
 * MCP module (before 4.3), or a future one that renames the pieces, and every
 * method answers "not here".
 *
 * @package WPOS\Introspect
 */

namespace WPOS\Introspect;

defined('ABSPATH') || exit;

final class ElementorRegistry
{
    /** Elementor 4.3.5: Abstract_Ability::KIND_RESOURCE (abstract-ability.php:14). */
    public const KIND_RESOURCE = 'resource';
    public const KIND_TOOL = 'tool';

    /** @var array<string,\WP_Ability> */
    private static array $built = [];

    /**
     * Elementor's Ability_Registry, or null.
     *
     * @return object|null \Elementor\Modules\Mcp\Registry\Ability_Registry
     */
    public static function registry(): ?object
    {
        // The module exists only where Module::is_active() held, which needs
        // wp_register_ability() (core/modules-manager.php:63, modules/mcp/module.php:124-128).
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->modules_manager)) {
            return null;
        }
        try {
            $module = \Elementor\Plugin::$instance->modules_manager->get_modules('mcp');
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_object($module) || !method_exists($module, 'registry')) {
            return null;
        }
        try {
            $registry = $module->registry();
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($registry) && method_exists($registry, 'find_by_id') && method_exists($registry, 'all')
            ? $registry
            : null;
    }

    public static function available(): bool
    {
        return self::registry() !== null && class_exists('\WP_Ability');
    }

    /** @return list<string> every ability id in the registry, sorted */
    public static function ids(): array
    {
        $registry = self::registry();
        if ($registry === null) {
            return [];
        }
        $ids = [];
        foreach ((array) $registry->all() as $ability) {
            if (is_object($ability) && method_exists($ability, 'get_id')) {
                $ids[] = (string) $ability->get_id();
            }
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    public static function has(string $id): bool
    {
        return self::source($id) !== null;
    }

    /** tool or resource, null when the id is not in the registry. */
    public static function kind(string $id): ?string
    {
        $source = self::source($id);
        if ($source === null || !method_exists($source, 'get_kind')) {
            return null;
        }

        return (string) $source->get_kind() === self::KIND_RESOURCE ? self::KIND_RESOURCE : self::KIND_TOOL;
    }

    /**
     * The ability as a WP_Ability that WordPress never registered, or null.
     */
    public static function ability(string $id): ?\WP_Ability
    {
        if (isset(self::$built[$id])) {
            return self::$built[$id];
        }
        if (!class_exists('\WP_Ability')) {
            return null;
        }
        $source = self::source($id);
        if ($source === null) {
            return null;
        }

        $definition = self::definition($source);
        if ($definition === null || !method_exists($definition, 'to_array')) {
            return null;
        }

        try {
            $args = (array) $definition->to_array();

            // As Abstract_Ability::register() does (abstract-ability.php:57-72), minus the
            // MCP exposure flag, which belongs to Elementor's own MCP server.
            $args['execute_callback'] = self::kind($id) === self::KIND_RESOURCE
                ? [$source, 'execute']
                : [$source, 'execute_guarded'];
            if (method_exists($source, 'get_description_for_llm')) {
                $args['description'] = (string) $source->get_description_for_llm();
            }
            $meta = is_array($args['meta'] ?? null) ? $args['meta'] : [];
            $meta['show_in_rest'] = true;
            $args['meta'] = $meta;

            // The filter WordPress runs on every registration
            // (WP_Abilities_Registry::register()), so the owner's exposure override applies too.
            $filtered = apply_filters('wp_register_ability_args', $args, $id);
            if (is_array($filtered)) {
                $args = $filtered;
            }

            $ability = new \WP_Ability($id, $args);
        } catch (\Throwable $e) {
            return null;
        }

        return self::$built[$id] = $ability;
    }

    /** Forget what was built (tests, or after Elementor's registry changed). */
    public static function reset(): void
    {
        self::$built = [];
    }

    /** @return object|null \Elementor\Modules\Mcp\Abilities\Abstract_Ability */
    private static function source(string $id): ?object
    {
        $registry = self::registry();
        if ($registry === null) {
            return null;
        }
        try {
            $ability = $registry->find_by_id($id);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($ability) && method_exists($ability, 'execute_guarded') && method_exists($ability, 'execute')
            ? $ability
            : null;
    }

    /**
     * Elementor's Ability_Definition for an ability. definition() is protected
     * (abstract-ability.php:160-166) and nothing public carries the permission
     * callback or the schemas, so it is read from inside the object's scope.
     *
     * @return object|null \Elementor\Modules\Mcp\Abilities\Ability_Definition
     */
    private static function definition(object $source): ?object
    {
        if (!method_exists($source, 'definition')) {
            return null;
        }
        try {
            $definition = (function () {
                return $this->definition();
            })->call($source);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($definition) ? $definition : null;
    }
}
