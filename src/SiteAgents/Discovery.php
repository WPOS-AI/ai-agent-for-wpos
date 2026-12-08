<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * What an assistant could be connected to on this site, for WPOS to read before
 * it writes a skill (CustomSkills::save). Start with overview(), then drill into
 * one ability namespace, REST namespace or post type.
 */
final class Discovery
{
    private const CORE_NS = ['oembed/1.0', 'wp/v2', 'wp-site-health/v1', 'wp-block-editor/v1', \WPOS\Core\LegacyProtocol::NS_V1, \WPOS\Core\LegacyProtocol::NS_EWB_V1, \WPOS\Core\LegacyProtocol::NS_EWB_V2, \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1, 'wp-abilities/v1', 'mcp'];

    public static function overview(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = [];
        foreach ((array) get_option('active_plugins', []) as $file) {
            $data = get_plugins()[$file] ?? null;
            if ($data) {
                $plugins[] = ['name' => $data['Name'], 'version' => $data['Version'], 'slug' => dirname($file)];
            }
        }
        $abilityNs = [];
        foreach (function_exists('wp_get_abilities') ? wp_get_abilities() : [] as $a) {
            $ns = explode('/', $a->get_name())[0];
            if ($ns === 'wpos-site-agents') {
                continue;
            }
            $abilityNs[$ns] ??= ['namespace' => $ns, 'read_only' => 0, 'writes' => 0];
            $abilityNs[$ns][empty($a->get_meta()['annotations']['readonly']) ? 'writes' : 'read_only']++;
        }
        $rest = [];
        foreach (rest_get_server()->get_routes() as $route => $handlers) {
            $ns = self::namespaceOf($route);
            if ($ns === '' || in_array($ns, self::CORE_NS, true)) {
                continue;
            }
            $rest[$ns] ??= ['namespace' => $ns, 'get_routes' => 0];
            foreach ($handlers as $h) {
                if (!empty($h['methods']['GET'])) {
                    $rest[$ns]['get_routes']++;
                    break;
                }
            }
        }
        $types = [];
        foreach (get_post_types(['public' => true], 'objects') as $type) {
            if (in_array($type->name, ['attachment', SiteAgents::LEAD_POST_TYPE], true)) {
                continue;
            }
            $count = wp_count_posts($type->name);
            $types[] = [
                'post_type'   => $type->name,
                'label'       => $type->label,
                'published'   => (int) ($count->publish ?? 0),
                'in_index'    => in_array($type->name, SiteAgents::syncPostTypes(), true),
                'taxonomies'  => array_values(get_object_taxonomies($type->name)),
            ];
        }
        return [
            'plugins'        => $plugins,
            'skills'         => Skills::catalog(),
            'abilities'      => array_values($abilityNs),
            'rest'           => array_values($rest),
            'content_types'  => $types,
            'how_to_connect' => 'Drill in with focus=abilities|rest|content and the namespace or post_type, then wpos-site-agents/save-skill. Prefer, in order: an ability, a REST route, a content query, reading a page as the visitor. Every tool runs as the visitor, so test it with try-skill-tool as a logged-out visitor AND as a real user before switching it on.',
        ];
    }

    public static function abilities(string $namespace): array
    {
        $out = [];
        foreach (function_exists('wp_get_abilities') ? wp_get_abilities() : [] as $a) {
            if (!str_starts_with($a->get_name(), $namespace . '/') || $namespace === 'wpos-site-agents') {
                continue;
            }
            $out[] = [
                'ability'      => $a->get_name(),
                'description'  => mb_substr((string) $a->get_description(), 0, 300),
                'read_only'    => !empty($a->get_meta()['annotations']['readonly']),
                'input_schema' => self::clip($a->get_input_schema()),
            ];
        }
        return ['namespace' => $namespace, 'abilities' => $out, 'note' => 'Only read_only abilities can become visitor tools. They run as the visitor; check with try-skill-tool what a student or a logged-out visitor actually gets.'];
    }

    public static function rest(string $namespace): array
    {
        $out = [];
        foreach (rest_get_server()->get_routes($namespace) as $route => $handlers) {
            foreach ($handlers as $h) {
                if (empty($h['methods']['GET'])) {
                    continue;
                }
                $args = [];
                foreach ((array) ($h['args'] ?? []) as $name => $spec) {
                    $args[$name] = array_filter([
                        'type'        => is_string($spec['type'] ?? null) ? $spec['type'] : null,
                        'required'    => !empty($spec['required']) ?: null,
                        'description' => isset($spec['description']) ? mb_substr((string) $spec['description'], 0, 120) : null,
                        'enum'        => isset($spec['enum']) ? array_slice((array) $spec['enum'], 0, 12) : null,
                    ]);
                }
                // Regex placeholders become {name}, the form save-skill takes.
                $out[] = ['route' => preg_replace('#\(\?P<([a-z_]+)>[^)]+\)#i', '{$1}', $route), 'args' => array_slice($args, 0, 25, true)];
                break;
            }
            if (count($out) >= 60) {
                break;
            }
        }
        return ['namespace' => $namespace, 'get_routes' => $out];
    }

    public static function content(string $postType): array
    {
        $object = get_post_type_object($postType);
        if (!$object || !$object->public) {
            return ['error' => "\"{$postType}\" is not a public post type."];
        }
        $posts = get_posts(['post_type' => $postType, 'post_status' => 'publish', 'numberposts' => 5]);
        $meta = [];
        foreach ($posts as $p) {
            foreach (get_post_meta($p->ID) as $key => $values) {
                if (preg_match('/^_(edit_|wp_|elementor|thumbnail_id$|oembed)/', $key) || isset($meta[$key])) {
                    continue;
                }
                $value = maybe_unserialize($values[0] ?? '');
                $meta[$key] = is_scalar($value) ? mb_substr((string) $value, 0, 80) : '(' . gettype($value) . ')';
            }
        }
        $taxonomies = [];
        foreach (get_object_taxonomies($postType, 'objects') as $tax) {
            $terms = get_terms(['taxonomy' => $tax->name, 'number' => 8, 'hide_empty' => true]);
            $taxonomies[$tax->name] = is_array($terms) ? wp_list_pluck($terms, 'name') : [];
        }
        return [
            'post_type'        => $postType,
            'label'            => $object->label,
            'sample_titles'    => array_map(static fn($p) => html_entity_decode(get_the_title($p), ENT_QUOTES), $posts),
            'sample_meta'      => array_slice($meta, 0, 40, true),
            'taxonomies'       => $taxonomies,
            'in_public_index'  => in_array($postType, SiteAgents::syncPostTypes(), true),
            'note'             => 'Query fields: title, url, excerpt, content, date, author, price, meta:<key>, tax:<taxonomy>. If some of this content is for members or students only, list the post type in the skill\'s private_post_types so it never enters the public index, and read it with a page tool (as the visitor) instead.',
        ];
    }

    private static function namespaceOf(string $route): string
    {
        $parts = explode('/', trim($route, '/'));
        if (count($parts) < 2) {
            return '';
        }
        $ns = $parts[0] . '/' . $parts[1];
        return rest_get_server()->get_namespaces() && in_array($ns, rest_get_server()->get_namespaces(), true) ? $ns : $parts[0];
    }

    private static function clip($schema)
    {
        $json = (string) wp_json_encode($schema);
        return strlen($json) > 1500 ? json_decode(substr((string) wp_json_encode(['type' => $schema['type'] ?? 'object', 'properties' => array_keys((array) ($schema['properties'] ?? []))]), 0, 1500), true) : $schema;
    }
}
