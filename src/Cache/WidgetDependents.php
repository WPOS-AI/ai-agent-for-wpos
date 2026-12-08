<?php
/**
 * Pages that render a widget, refreshed when the widget changes.
 *
 * A page stores only a reference to a widget (Elementor: widgetType, Gutenberg:
 * a block comment), never its definition, so a widget-only change leaves the
 * page row untouched. What WordPress and Elementor keep ABOUT the page then
 * goes stale: Elementor's element cache (`_elementor_element_cache`) holds the
 * RENDERED html of every widget on a page for a day, keyed by element and
 * settings, not by the widget's template. The agent edits the widget, re-reads
 * the page and sees the old render; the visitor sees it too.
 *
 * @package WPOS
 */

namespace WPOS\Cache;

defined('ABSPATH') || exit;

use WPOS\Database\Schema;
use WPOS\Widget\WidgetUsage;

class WidgetDependents {

    /** More than this many pages: refresh them all rather than list them. */
    private const PAGE_LIMIT = 500;

    /**
     * Drop the rendered/cached state of every page that places the widget.
     *
     * @param string|null $name Widget name, or null when unknown (a deleted widget): then every
     *                          page's Elementor element cache goes.
     * @return int[] The post ids refreshed (empty when everything was purged blind).
     */
    public static function refresh(?string $name): array {
        global $wpdb;

        $pages = [];
        $blind = $name === null || $name === '';
        if (!$blind) {
            $usage = WidgetUsage::find($name, self::PAGE_LIMIT);
            $blind = !empty($usage['unknown']) || count($usage['elementor']) >= self::PAGE_LIMIT;
            $pages = array_values(array_unique(array_merge($usage['elementor'], $usage['gutenberg'], $usage['divi'])));
        }

        if ($blind) {
            // Cannot say which pages: the element cache regenerates on the next view.
            $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_element_cache'");
            if (function_exists('wp_cache_flush_group')) {
                @wp_cache_flush_group('post_meta');
            }
        }

        foreach ($pages as $postId) {
            delete_post_meta($postId, '_elementor_element_cache');
            clean_post_cache($postId);
        }

        // The host page cache / CDN (PageCachePurge, at the end of the request).
        // A widget in a site part (the site header or footer, a template) renders
        // on every page, not only on the page that places it, and a blind refresh
        // cannot say which pages changed: both purge everything.
        $sitePart = null;
        foreach ($pages as $postId) {
            if (PageCachePurge::isSitePart((int) $postId)) {
                $sitePart = (int) $postId;
                break;
            }
        }
        $label = ($name !== null && $name !== '') ? sprintf('widget "%s"', $name) : 'a widget';
        if ($blind) {
            PageCachePurge::queueAll($label . ' changed on unknown pages');
        } elseif ($sitePart !== null) {
            PageCachePurge::queueAll(sprintf('%s changed in site part #%d', $label, $sitePart));
        } else {
            PageCachePurge::queuePosts($pages, $label . ' changed');
        }

        /**
         * Fires after a widget change refreshed the pages that place it.
         *
         * @param int[]       $pages Post ids (empty when purged blind).
         * @param string|null $name  Widget name, when known.
         * @param bool        $blind True when the pages could not be determined (deleted widget, unknown usage, too many pages).
         */
        do_action('wpos_widget_dependents_refreshed', $pages, $name, $blind);

        return $pages;
    }
}
