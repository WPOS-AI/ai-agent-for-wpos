<?php
/**
 * Where a widget is placed.
 *
 * A widget is referenced by NAME in the content that uses it: an Elementor page
 * stores `"widgetType":"ewb_<name>"` in `_elementor_data`, a Gutenberg page
 * stores `<!-- wp:wpos/<slug> {"_ewbWidgetId":…} /-->` (older pages: BlockNames::LEGACY_NS) in post_content,
 * a Divi 4 page `[et_pb_wpc_<safeName> …]` and a Divi 5 page
 * `<!-- wp:divi/wpc-<safe-name> … -->`, both in post_content (Divi's theme
 * builder layouts and library items are posts too).
 * Rename the widget and every one of those references stops resolving: Elementor
 * shows a "missing widget" placeholder, Gutenberg drops the block, and the page
 * renders blank where the widget was (H3, GB-RENAME). The repository asks this
 * class before it lets a name change.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

use WPOS\BuilderBridge\Divi\DiviNames;

class WidgetUsage {

    /** Gutenberg block namespace (GutenbergRegistry::BLOCK_NAMESPACE). */
    private const BLOCK_NAMESPACE = \WPOS\Gutenberg\BlockNames::NS;

    /**
     * Posts that place the widget with this name, by builder.
     *
     * Revisions and autosaves are included for Elementor (they are postmeta
     * rows of their own) but not for Gutenberg. When a query fails the widget
     * is reported as in use: refusing a rename costs a retry, allowing one can
     * cost a page.
     *
     * @return array{elementor:int[], gutenberg:int[], divi:int[], total:int, unknown:bool}
     */
    public static function find(string $name, int $limit = 20): array {
        global $wpdb;

        $empty = ['elementor' => [], 'gutenberg' => [], 'divi' => [], 'total' => 0, 'unknown' => false];
        if ($name === '') {
            return $empty;
        }
        if (!is_object($wpdb) || empty($wpdb->postmeta) || empty($wpdb->posts) || !method_exists($wpdb, 'get_col')) {
            return ['unknown' => true, 'total' => 1] + $empty;
        }

        $limit = max(1, $limit);
        $wpdb->last_error = '';

        // Classic widgets are "ewb_<name>"; a V4 (atomic) element is its
        // compiled type, "ewb-<dashed-name>", as a widgetType or an elType
        // (a compound's rows carry the parent type as a prefix, so the parent
        // is always there too).
        $elementor = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_data' AND (meta_value LIKE %s OR meta_value LIKE %s) LIMIT %d",
            '%' . $wpdb->esc_like('"ewb_' . $name . '"') . '%',
            '%' . $wpdb->esc_like('"' . Atomic::elementType($name) . '"') . '%',
            $limit
        ));
        $failed = !empty($wpdb->last_error);

        // The block comment names the block and is followed by a space or the
        // end of the comment: "wp:wpos/<slug> " (open, self-closing)
        // and "/wp:wpos/<slug> " (close) both match; so does the pre-rename
        // namespace, still saved in older content (BlockNames::LEGACY_NS).
        $slug = self::blockSlug($name);
        $gutenberg = $slug === '' ? [] : $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status <> 'trash' AND (post_content LIKE %s OR post_content LIKE %s) LIMIT %d",
            '%' . $wpdb->esc_like('wp:' . self::BLOCK_NAMESPACE . '/' . $slug . ' ') . '%',
            '%' . $wpdb->esc_like('wp:' . \WPOS\Gutenberg\BlockNames::LEGACY_NS . '/' . $slug . ' ') . '%',
            $limit
        ));
        $failed = $failed || !empty($wpdb->last_error);

        // Divi: the shortcode tag is followed by a space, "]" or "/"; the
        // block name, like Gutenberg's, by a space. Both spelled the way
        // DiviModuleRegistry mints them, so "card" does not match "card_grid".
        $diviPatterns = [];
        $tag = DiviNames::shortcodeTag($name);
        if ($tag !== '') {
            foreach ([' ', ']', '/'] as $end) {
                $diviPatterns[] = '%' . $wpdb->esc_like('[' . $tag . $end) . '%';
            }
            $diviPatterns[] = '%' . $wpdb->esc_like('wp:' . DiviNames::blockName($name) . ' ') . '%';
        }
        $divi = $diviPatterns === [] ? [] : $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status <> 'trash' AND ("
                . implode(' OR ', array_fill(0, count($diviPatterns), 'post_content LIKE %s'))
                . ') LIMIT %d',
            ...array_merge($diviPatterns, [$limit])
        ));
        $failed = $failed || !empty($wpdb->last_error);

        $elementor = array_map('intval', (array) $elementor);
        $gutenberg = array_map('intval', (array) $gutenberg);
        $divi      = array_map('intval', (array) $divi);

        return [
            'elementor' => $elementor,
            'gutenberg' => $gutenberg,
            'divi'      => $divi,
            'total'     => count($elementor) + count($gutenberg) + count($divi) + ($failed ? 1 : 0),
            'unknown'   => $failed,
        ];
    }

    /**
     * The block-name slug for a widget name — GutenbergRegistry::sanitizeBlockName().
     */
    public static function blockSlug(string $name): string {
        $slug = preg_replace('/[^a-z0-9-]/', '-', strtolower($name));
        $slug = preg_replace('/-+/', '-', $slug);
        return trim($slug, '-');
    }
}
