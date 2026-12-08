<?php
/**
 * Registered block binding sources and the attributes each block type lets them bind
 * (get_block_bindings_supported_attributes).
 *
 * - Sources: get_all_registered_block_bindings_sources() (wp-includes/block-bindings.php:117, 6.5+), a map
 *   name => WP_Block_Bindings_Source {name, label, uses_context}. WordPress 7.1.5 core registers
 *   core/pattern-overrides, core/post-data, core/post-meta and core/term-data
 *   (wp-includes/block-bindings/*.php).
 * - Bindable attributes: get_block_bindings_supported_attributes( $block_type )
 *   (wp-includes/block-bindings.php:142, 6.9.0): a fixed core table filtered through
 *   block_bindings_supported_attributes and block_bindings_supported_attributes_{$block_type}. Without that
 *   function (it is always present on 6.9+, the engine's floor, D4) nothing is bindable.
 *
 * Without WordPress (unit tier) both answer empty.
 *
 * Owner: GB-CATALOG. Spec: 03 §1.1 (bindings), §2.12.
 *
 * @package WPOS\GutenbergEngine\Catalog
 */

namespace WPOS\GutenbergEngine\Catalog;

defined('ABSPATH') || exit;

final class BindingSources
{
    /** The binding source that pattern overrides use (wp-includes/block-bindings/pattern-overrides.php). */
    public const PATTERN_OVERRIDES = 'core/pattern-overrides';

    /**
     * Registered binding source names, sorted.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_keys($this->sources());
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * Registered binding sources: [{name, label, uses_context}], sorted by name.
     *
     * @return list<array{name:string,label:string,uses_context:list<string>}>
     */
    public function describe(): array
    {
        $out = [];
        foreach ($this->sources() as $name => $source) {
            $out[] = [
                'name' => (string) $name,
                'label' => is_object($source) && isset($source->label) ? (string) $source->label : (string) $name,
                'uses_context' => is_object($source) && is_array($source->uses_context ?? null) ? array_values(array_map('strval', $source->uses_context)) : [],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * Whether $name is a registered binding source.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->sources());
    }

    /**
     * Attributes of $block that support bindings (after the core filters).
     *
     * @return list<string>
     */
    public function supportedAttributes(string $block): array
    {
        if (!function_exists('get_block_bindings_supported_attributes')) {
            return [];
        }
        // wp-includes/block-bindings.php:142 (6.9.0), filterable since 6.9.
        $attrs = get_block_bindings_supported_attributes($block);
        if (!is_array($attrs)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('strval', $attrs), static fn (string $a): bool => $a !== '')));
    }

    /** @return array<string,object> */
    private function sources(): array
    {
        if (!function_exists('get_all_registered_block_bindings_sources')) {
            return [];
        }
        // wp-includes/block-bindings.php:117 → WP_Block_Bindings_Registry::get_all_registered().
        $all = get_all_registered_block_bindings_sources();
        return is_array($all) ? $all : [];
    }
}
