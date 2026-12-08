<?php
/**
 * Clear the rendered-output caches Elementor keeps for ONE document.
 *
 * The legacy writers used to call files_manager->clear_cache(), which deletes
 * every file under uploads/elementor/css and the cache meta of every post on
 * the site (elementor/core/files/manager.php clear_cache()), so one agent edit
 * made every Elementor page regenerate its CSS on its next view. This clears
 * only what belongs to the post that was written; Elementor rebuilds it on the
 * next render.
 *
 * Safe without Elementor: the meta deletes are plain WordPress calls, the CSS
 * file class is feature-detected, and an action nobody listens to is a no-op.
 *
 * @package WPOS\Elementor
 */

namespace WPOS\Elementor;

defined('ABSPATH') || exit;

final class DocumentCss
{
    public static function clear(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        // elementor/core/files/css/post.php: Post::create($id)->delete() removes
        // uploads/elementor/css/post-<id>.css and the `_elementor_css` meta
        // (core/files/base.php delete(), core/files/css/post.php delete_meta()).
        if (class_exists('\Elementor\Core\Files\CSS\Post')) {
            \Elementor\Core\Files\CSS\Post::create($postId)->delete();
        }
        // Post::META_KEY (core/files/css/post.php), deleted directly too so a
        // site without Elementor loaded does not keep a stale entry.
        delete_post_meta($postId, '_elementor_css');
        // Document::CACHE_META_KEY (elementor/core/base/document.php).
        delete_post_meta($postId, '_elementor_element_cache');
        // Assets::ASSETS_META_KEY (elementor/core/base/elements-iteration-actions/assets.php).
        delete_post_meta($postId, '_elementor_page_assets');

        // Atomic (V4) local styles of this post: the 'local' key is
        // Atomic_Widget_Styles::STYLES_KEY and the action is handled by
        // Atomic_Styles_Manager::clear_styles()
        // (elementor/modules/atomic-widgets/styles/atomic-widget-styles.php,
        // atomic-styles-manager.php).
        do_action('elementor/atomic-widgets/styles/clear', ['local', $postId]);
    }
}
