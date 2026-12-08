<?php
/**
 * Which post types a CPT template may target.
 *
 * The CPT template routes took ANY registered post type: one call with
 * `page` (or `attachment`, or Elementor's own `elementor_library`) as the
 * target replaced how every page, media page or template of the site renders
 * with a single Elementor page. A template target must be a public post type
 * that is not one of the site's own building blocks.
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

final class CptTargets
{
    /**
     * Public post types that are still not valid targets: retargeting them
     * changes the site itself, not "a custom post type".
     */
    public const DENIED = ['page', 'attachment', 'elementor_library'];

    /**
     * Whether $postType exists, is public, and is not a denied type.
     * The denied list is filterable: `wpos_cpt_template_denied_types`.
     */
    public static function isTemplateable(string $postType): bool
    {
        $object = get_post_type_object($postType);
        if (!$object || empty($object->public)) {
            return false;
        }

        $denied = apply_filters('wpos_cpt_template_denied_types', self::DENIED);

        return !in_array($postType, is_array($denied) ? $denied : self::DENIED, true);
    }

    /**
     * The message for a refused target.
     */
    public static function refusal(string $postType): string
    {
        return "Post type '{$postType}' cannot be given a CPT template: only public custom post types can (not "
            . implode(', ', self::DENIED) . ').';
    }

    /**
     * PG-040: a page without Elementor data renders through the_content, so it only
     * shows the visited post if it contains the post blocks. A static block page is
     * shown unchanged on every post (single) or instead of the post list (archive).
     *
     * Returns a warning for such a page, or null when the page is Elementor-built
     * or has the blocks it needs. $kind is 'single' or 'archive'.
     */
    public static function staticBlockPageWarning(int $pageId, string $kind): ?string
    {
        if (get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder') {
            return null;
        }
        $page = get_post($pageId);
        if (!$page) {
            return null;
        }

        $found = self::collectBlockSignals(parse_blocks((string) $page->post_content));
        if ($kind === 'archive') {
            if ($found['inherit_query']) {
                return null;
            }

            return "Page {$pageId} has no core/query block with inherit:true, so the archive shows this page's "
                . 'static content instead of the list of posts. Add a Query Loop that inherits the query from the template.';
        }
        if ($found['post_title'] || $found['post_content']) {
            return null;
        }

        return "Page {$pageId} has no core/post-title or core/post-content block, so every post of this type will "
            . "show this same static page instead of its own content. Add those blocks to the page.";
    }

    /** @return array{post_title: bool, post_content: bool, inherit_query: bool} */
    private static function collectBlockSignals(array $blocks): array
    {
        $found = ['post_title' => false, 'post_content' => false, 'inherit_query' => false];
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            if ($name === 'core/post-title') {
                $found['post_title'] = true;
            } elseif ($name === 'core/post-content') {
                $found['post_content'] = true;
            } elseif ($name === 'core/query' && !empty($block['attrs']['query']['inherit'])) {
                $found['inherit_query'] = true;
            }
            if (!empty($block['innerBlocks'])) {
                foreach (self::collectBlockSignals($block['innerBlocks']) as $key => $value) {
                    $found[$key] = $found[$key] || $value;
                }
            }
        }

        return $found;
    }
}
