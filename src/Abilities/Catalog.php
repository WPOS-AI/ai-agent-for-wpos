<?php
/**
 * Every ability on the site, grouped the way people think about them.
 *
 * The registry is flat (`elementor/build-composition`, `core/get-site-info`).
 * Owners and agents think in groups: "what can Elementor do", "what can
 * WooCommerce do". A group is a namespace, labelled from the categories the
 * plugin registered, with every ability under it carrying what a caller
 * needs to decide and to call: annotations, the scope a token needs, whether
 * the owner switched it off, the tool name the site MCP gives it, and (on
 * request) its schemas.
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

use WPOS\Introspect\AbilitiesBridge;
use WPOS\SiteMcp\Abilities as SiteMcpAbilities;

final class Catalog
{
    /** Namespaces whose products have a name people know. Anything else is title-cased. */
    private const GROUP_LABELS = [
        'core'        => 'WordPress',
        'elementor'   => 'Elementor',
        'woocommerce' => 'WooCommerce',
        'mcp-adapter' => 'MCP adapter',
        'wpcursor'    => 'WPOS', // abilities registered under the pre-rename namespace (old-name alias)
        'wpos'        => 'WPOS',
        'jetpack'     => 'Jetpack',
        'yoast'       => 'Yoast SEO',
        'acf'         => 'ACF',
    ];

    public static function supported(): bool
    {
        return function_exists('wp_get_abilities') && function_exists('wp_get_ability');
    }

    /**
     * @param bool $withSchemas Include input/output schemas per ability (large).
     * @return array<string,mixed>
     */
    public static function snapshot(bool $withSchemas = false): array
    {
        $groups = [];
        $total = 0;
        $enabledTotal = 0;
        $stats = RunLog::stats();
        $categories = self::categoryLabels();

        if (self::supported()) {
            foreach (wp_get_abilities() as $ability) {
                if (!$ability instanceof \WP_Ability) {
                    continue;
                }
                $row = self::describe($ability, $withSchemas, $stats, $categories);
                $ns = $row['namespace'];

                if (!isset($groups[$ns])) {
                    $groups[$ns] = [
                        'namespace'     => $ns,
                        'label'         => self::groupLabel($ns, $row['category_label']),
                        'enabled'       => Settings::isGroupEnabled($ns),
                        'count'         => 0,
                        'enabled_count' => 0,
                        'mutating_count' => 0,
                        'categories'    => [],
                        'abilities'     => [],
                    ];
                }
                $groups[$ns]['count']++;
                $groups[$ns]['enabled_count'] += $row['enabled'] ? 1 : 0;
                $groups[$ns]['mutating_count'] += $row['mutating'] ? 1 : 0;
                if ($row['category'] !== '' && !in_array($row['category_label'], $groups[$ns]['categories'], true)) {
                    $groups[$ns]['categories'][] = $row['category_label'];
                }
                $groups[$ns]['abilities'][] = $row;

                $total++;
                $enabledTotal += $row['enabled'] ? 1 : 0;
            }
        }

        foreach ($groups as &$group) {
            usort($group['abilities'], static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        }
        unset($group);
        uksort($groups, static function (string $a, string $b): int {
            // Known products first, in the order people expect; the rest alphabetically.
            $rank = static fn (string $ns): int => array_search($ns, array_keys(self::GROUP_LABELS), true) ?: 99;
            return [$rank($a), $a] <=> [$rank($b), $b];
        });

        $settings = Settings::read();

        return [
            'supported'     => self::supported(),
            'wp_version'    => isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '',
            'total'         => $total,
            'enabled_total' => $enabledTotal,
            'groups'        => array_values($groups),
            'settings'      => $settings,
            'recent_runs'   => array_slice(RunLog::rows(), 0, 25),
            'elementor'     => class_exists(SiteMcpAbilities::class) ? SiteMcpAbilities::elementorStatus() : null,
            // What is installed but not registering, and what WPOS can do about it.
            'gates'         => Providers\Gates::status(),
        ];
    }

    /**
     * One ability, fully described.
     *
     * @return array<string,mixed>|null
     */
    public static function one(string $name): ?array
    {
        if (!self::supported() || !AbilitiesBridge::isValidName($name) || !wp_has_ability($name)) {
            return null;
        }
        $ability = wp_get_ability($name);
        if (!$ability instanceof \WP_Ability) {
            return null;
        }

        return self::describe($ability, true, RunLog::stats(), self::categoryLabels());
    }

    /**
     * The site MCP tool name an ability gets when it is registered dynamically.
     */
    public static function toolName(string $name): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name) ?? $name);

        return 'ability_' . trim($slug, '_');
    }

    /**
     * @param array<string,array<string,mixed>> $stats
     * @param array<string,string> $categories
     * @return array<string,mixed>
     */
    private static function describe(\WP_Ability $ability, bool $withSchemas, array $stats, array $categories): array
    {
        $name = (string) $ability->get_name();
        $meta = (array) $ability->get_meta();
        $annotations = AbilitiesBridge::annotations($meta);
        $category = (string) $ability->get_category();
        $description = (string) $ability->get_description();
        $input = $ability->get_input_schema();
        $mutating = $annotations['readonly'] !== true;

        $row = [
            'name'           => $name,
            'namespace'      => Settings::namespaceOf($name),
            'label'          => (string) $ability->get_label(),
            'description'    => $description,
            'summary'        => self::summary($description),
            'category'       => $category,
            'category_label' => $categories[$category] ?? ucwords(str_replace('-', ' ', $category)),
            'annotations'    => $annotations,
            'exposed'        => AbilitiesBridge::isExposed($meta),
            'mutating'       => $mutating,
            'scope'          => class_exists(SiteMcpAbilities::class) ? SiteMcpAbilities::scopeFor($name) : ($mutating ? 'admin' : 'read'),
            'enabled'        => Settings::isAbilityEnabled($name),
            'has_input'      => is_array($input) && $input !== [],
            'tool_name'      => self::toolName($name),
            'stats'          => $stats[$name] ?? null,
        ];

        if ($withSchemas) {
            $row['input_schema'] = is_array($input) && $input !== [] ? $input : null;
            $output = $ability->get_output_schema();
            $row['output_schema'] = is_array($output) && $output !== [] ? $output : null;
        }

        return $row;
    }

    /** The first sentence or line of a description, for list rows. */
    private static function summary(string $description): string
    {
        $text = trim(preg_replace('/^#+\s*[^\n]*\n?/m', '', $description) ?? $description);
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if (preg_match('/^(.{8,220}?[.!?])(\s|$)/u', $text, $m)) {
            return $m[1];
        }
        $len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($len <= 220) {
            return $text;
        }

        return rtrim(function_exists('mb_substr') ? mb_substr($text, 0, 220) : substr($text, 0, 220)) . '…';
    }

    private static function groupLabel(string $namespace, string $categoryLabel): string
    {
        if (isset(self::GROUP_LABELS[$namespace])) {
            return self::GROUP_LABELS[$namespace];
        }

        return ucwords(str_replace(['-', '_'], ' ', $namespace));
    }

    /** @return array<string,string> slug → label */
    private static function categoryLabels(): array
    {
        if (!function_exists('wp_get_ability_categories')) {
            return [];
        }
        $out = [];
        foreach ((array) wp_get_ability_categories() as $slug => $category) {
            $label = is_object($category) && method_exists($category, 'get_label') ? (string) $category->get_label() : '';
            $out[(string) $slug] = $label !== '' ? $label : ucwords(str_replace('-', ' ', (string) $slug));
        }

        return $out;
    }
}
