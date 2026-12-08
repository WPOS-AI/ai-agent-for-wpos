<?php
/**
 * gb_patterns: registered patterns (WP_Block_Patterns_Registry) and synced patterns (wp_block) with
 * categories and override slots (03 §1.3).
 *
 * - Registered: WP_Block_Patterns_Registry::get_all_registered() (class-wp-block-patterns-registry.php:229;
 *   content is read from `filePath` and has block hooks applied there). Categories:
 *   WP_Block_Pattern_Categories_Registry::get_all_registered(). Remote core and directory patterns are only
 *   registered by the REST patterns controller (`_load_remote_block_patterns`, an outbound request); this
 *   read lists what is registered in the request and never fetches them.
 * - Synced: `wp_block` posts the acting user can read (published, plus drafts/private they may edit), sync
 *   status from meta `wp_pattern_sync_status` ("unsynced", or empty for synced; post.php:8856, 6.3),
 *   categories from the `wp_pattern_category` taxonomy (taxonomy.php:227, 6.3).
 * - Overrides: for a synced pattern, every inner block with `metadata.name` and a
 *   `core/pattern-overrides` binding; `__default` binds every attribute
 *   get_block_bindings_supported_attributes() allows (block-bindings.php:142), otherwise the listed ones.
 *
 * Owner: GB-CATALOG. Spec: 03 §1.3.
 *
 * @package WPOS\GutenbergEngine\Catalog
 */

namespace WPOS\GutenbergEngine\Catalog;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Patterns
{
    /** Synced patterns read per request at most (the list is paged after filtering). */
    private const MAX_SYNCED = 1000;

    public function __construct(private readonly BindingSources $bindings = new BindingSources())
    {
    }

    /**
     * The gb_patterns result.
     *
     * @param array<string,mixed> $in schema-valid gb_patterns input (defaults applied)
     * @return array{total:int,categories:list<array<string,mixed>>,patterns:list<array<string,mixed>>}
     */
    public function list(array $in): array
    {
        $kind = (string) ($in['kind'] ?? 'any');
        $search = strtolower(trim((string) ($in['search'] ?? '')));
        $category = isset($in['category']) ? (string) $in['category'] : null;
        $blockType = isset($in['block_type']) ? (string) $in['block_type'] : null;
        $name = isset($in['name']) ? (string) $in['name'] : null;
        $content = !empty($in['include_content']);
        $page = max(1, (int) ($in['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($in['per_page'] ?? 50)));

        $rows = [];
        if ($kind !== 'synced') {
            foreach ($this->registered() as $p) {
                $rows[] = $p;
            }
        }
        if ($kind !== 'registered') {
            foreach ($this->synced($name !== null && ctype_digit($name) ? (int) $name : null) as $p) {
                $rows[] = $p;
            }
        }

        if ($name !== null) {
            $rows = array_values(array_filter($rows, static fn (array $p): bool => $p['name'] === $name
                || ($p['kind'] === 'synced' && ctype_digit($name) && $p['id'] === (int) $name)));
            if ($rows === []) {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'pattern', 'id' => $name]);
            }
        }
        $rows = array_values(array_filter($rows, static function (array $p) use ($search, $category, $blockType): bool {
            if ($category !== null && !in_array($category, $p['categories'], true)) {
                return false;
            }
            if ($blockType !== null && !in_array($blockType, $p['block_types'], true)) {
                return false;
            }
            if ($search !== '') {
                $hay = strtolower($p['name'] . ' ' . $p['title'] . ' ' . ($p['description'] ?? '') . ' ' . implode(' ', $p['keywords'] ?? []));
                if (!str_contains($hay, $search)) {
                    return false;
                }
            }
            return true;
        }));

        $total = count($rows);
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        foreach ($rows as &$p) {
            if ($p['kind'] === 'synced') {
                $p['overrides'] = $this->overrides((string) $p['content']);
            }
            if (!$content) {
                unset($p['content']);
            }
        }
        unset($p);

        return ['total' => $total, 'categories' => $this->categories($kind), 'patterns' => $rows];
    }

    /**
     * Override slots of a synced pattern's content (03 §1.3): [{name, block, path, attributes}].
     *
     * @return list<array{name:string,block:string,path:string,attributes:list<string>}>
     */
    public function overrides(string $content): array
    {
        if (!function_exists('parse_blocks')) {
            return [];
        }
        $out = [];
        $walk = function (array $blocks, string $prefix) use (&$walk, &$out): void {
            foreach (array_values($blocks) as $i => $b) {
                $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
                $name = (string) ($b['blockName'] ?? '');
                $meta = is_array($b['attrs']['metadata'] ?? null) ? $b['attrs']['metadata'] : [];
                $bindings = is_array($meta['bindings'] ?? null) ? $meta['bindings'] : [];
                if ($name !== '' && isset($meta['name']) && is_string($meta['name']) && $meta['name'] !== '') {
                    $attrs = [];
                    foreach ($bindings as $attr => $binding) {
                        if (is_array($binding) && ($binding['source'] ?? null) === BindingSources::PATTERN_OVERRIDES) {
                            if ($attr === '__default') {
                                $attrs = array_merge($attrs, $this->bindings->supportedAttributes($name));
                            } else {
                                $attrs[] = (string) $attr;
                            }
                        }
                    }
                    if ($attrs !== []) {
                        $out[] = ['name' => $meta['name'], 'block' => $name, 'path' => $path, 'attributes' => array_values(array_unique($attrs))];
                    }
                }
                if (!empty($b['innerBlocks']) && is_array($b['innerBlocks'])) {
                    $walk($b['innerBlocks'], $path);
                }
            }
        };
        // wp-includes/blocks.php parse_blocks(); nameless (freeform) chunks are skipped from the paths' view.
        $walk(array_values(array_filter(parse_blocks($content), static fn ($b): bool => is_array($b) && ($b['blockName'] ?? null) !== null)), '');
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function registered(): array
    {
        if (!class_exists('\WP_Block_Patterns_Registry')) {
            return [];
        }
        $out = [];
        foreach ((array) \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p) {
            if (!is_array($p) || !isset($p['name'])) {
                continue;
            }
            $out[] = [
                'kind' => 'registered',
                'name' => (string) $p['name'],
                'id' => null,
                'title' => (string) ($p['title'] ?? $p['name']),
                'description' => (string) ($p['description'] ?? ''),
                'categories' => array_values(array_map('strval', (array) ($p['categories'] ?? []))),
                'keywords' => array_values(array_map('strval', (array) ($p['keywords'] ?? []))),
                'block_types' => array_values(array_map('strval', (array) ($p['blockTypes'] ?? []))),
                'post_types' => array_values(array_map('strval', (array) ($p['postTypes'] ?? []))),
                'template_types' => array_values(array_map('strval', (array) ($p['templateTypes'] ?? []))),
                'inserter' => !isset($p['inserter']) || (bool) $p['inserter'],
                'source' => isset($p['source']) ? (string) $p['source'] : null,
                'sync_status' => null,
                'content' => (string) ($p['content'] ?? ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function synced(?int $id): array
    {
        if (!function_exists('get_posts')) {
            return [];
        }
        $args = [
            'post_type' => 'wp_block',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => self::MAX_SYNCED,
            'orderby' => 'title',
            'order' => 'ASC',
            'no_found_rows' => true,
            'suppress_filters' => false,
        ];
        if ($id !== null) {
            $args['p'] = $id;
        }
        $out = [];
        foreach (get_posts($args) as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }
            if ($post->post_status !== 'publish' && !current_user_can('edit_post', $post->ID)) {
                continue;
            }
            if ($post->post_status === 'publish' && !current_user_can('read_post', $post->ID)) {
                continue;
            }
            // post.php:8856 wp_pattern_sync_status: "unsynced", or not set for a synced pattern.
            $sync = get_post_meta($post->ID, 'wp_pattern_sync_status', true) === 'unsynced' ? 'unsynced' : 'synced';
            $terms = get_the_terms($post, 'wp_pattern_category');
            $out[] = [
                'kind' => 'synced',
                'name' => $post->post_name !== '' ? $post->post_name : (string) $post->ID,
                'id' => (int) $post->ID,
                'doc' => 'pattern:' . $post->ID,
                'title' => (string) $post->post_title,
                'status' => (string) $post->post_status,
                'categories' => is_array($terms) ? array_values(array_map(static fn ($t): string => (string) $t->slug, $terms)) : [],
                'block_types' => [],
                'sync_status' => $sync,
                'content' => (string) $post->post_content,
            ];
        }
        return $out;
    }

    /** @return list<array{name:string,label:string,kind:string,description?:string}> */
    private function categories(string $kind): array
    {
        $out = [];
        if ($kind !== 'synced' && class_exists('\WP_Block_Pattern_Categories_Registry')) {
            foreach ((array) \WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered() as $c) {
                if (is_array($c) && isset($c['name'])) {
                    $out[] = ['name' => (string) $c['name'], 'label' => (string) ($c['label'] ?? $c['name']), 'kind' => 'registered', 'description' => (string) ($c['description'] ?? '')];
                }
            }
        }
        if ($kind !== 'registered' && function_exists('get_terms') && taxonomy_exists('wp_pattern_category')) {
            $terms = get_terms(['taxonomy' => 'wp_pattern_category', 'hide_empty' => false]);
            foreach (is_array($terms) ? $terms : [] as $t) {
                $out[] = ['name' => (string) $t->slug, 'label' => (string) $t->name, 'kind' => 'synced', 'description' => (string) $t->description];
            }
        }
        return $out;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
