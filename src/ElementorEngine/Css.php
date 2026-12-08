<?php
/**
 * CSS after a save (04 §5). Element saves rely on Elementor's own
 * per-document invalidation inside Document::save(); the engine additionally
 * deletes _elementor_element_cache on the saved document and, when a
 * document holding V4 nodes was saved by the V3 driver, primes atomic styles
 * by rendering it once server-side (port of ULTRA class-css-primer.php).
 * The engine NEVER calls files_manager->clear_cache() (03 §4.4 rule 4).
 *
 * Differences from the ULTRA primer, all so that a save touches only the
 * saved document's CSS (04 §5, 08 §3 "site CSS of another page untouched"):
 *  - ULTRA fires `elementor/atomic-widgets/styles/clear` with ['local'],
 *    ['global'] and ['base'], which deletes the atomic CSS files of EVERY
 *    post (Atomic_Styles_Manager::clear_styles() walks the whole subtree,
 *    elementor 4.3.5 modules/atomic-widgets/styles/atomic-styles-manager.php:238).
 *    The engine clears only this post's frontend leaves (primeClearPaths()).
 *  - ULTRA fires the global `wp` action and rewrites the global $post /
 *    $wp_query; neither is needed: the atomic render resolves the document
 *    by id (Utils::traverse_post_elements, elementor 4.3.5
 *    modules/atomic-widgets/utils/utils.php:38) and its context from
 *    Preview::is_editor_or_preview() (includes/preview.php:211), not from
 *    the main query.
 *  - No loopback HTTP, no font normalisation and no post-render file
 *    assertion: priming is best effort, and a failure never fails a write
 *    that is already saved (el_verify reports what did not render).
 *
 * Without Elementor every method is a safe no-op apart from the meta delete.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

final class Css
{
    /** Document::CACHE_META_KEY (elementor 4.3.5 core/base/document.php:48). */
    public const ELEMENT_CACHE_META = '_elementor_element_cache';

    /**
     * Context segment of a server-side (non-preview) render:
     * Atomic_Widget_Styles::CONTEXT_FRONTEND (elementor 4.3.5
     * modules/atomic-widgets/styles/atomic-widget-styles.php) and
     * Global_Classes_Repository::CONTEXT_FRONTEND. A REST or MCP request is
     * never in preview mode, so a prime always renders this context.
     */
    public const CONTEXT_FRONTEND = 'frontend';

    /**
     * Cache roots of per-post atomic CSS: Atomic_Widget_Styles::STYLES_KEY
     * 'local' and Atomic_Global_Styles::STYLES_KEY 'global' (elementor 4.3.5
     * modules/global-classes/atomic-global-styles.php:10). 'base' is shared
     * by every page and is never cleared here.
     */
    public const STYLE_ROOTS = ['local', 'global'];

    /** Source_Local::TYPE_META_KEY (elementor 4.3.5 includes/template-library/sources/local.php:57). */
    private const TEMPLATE_TYPE_META = '_elementor_template_type';

    /** Pro's global widget template type (Module::TEMPLATE_TYPE, elementor-pro/modules/global-widget/module.php:23, Pro 4.3.2). */
    private const GLOBAL_WIDGET_TEMPLATE_TYPE = 'widget';

    /** Module::INCLUDED_POSTS_LIST_META_KEY (elementor-pro/modules/global-widget/module.php:27, Pro 4.3.2): post id => true. */
    private const GLOBAL_WIDGET_USERS_META = '_elementor_global_widget_included_posts';

    /** Post CSS meta (elementor 4.3.5 core/files/css/post.php:30 META_KEY). */
    private const POST_CSS_META = '_elementor_css';

    /**
     * Per-document cleanup after a save of $savedId (autosave or main id).
     *
     * @see spec/elementor-engine/04-lifecycle.md §5
     */
    public function afterSave(int $savedId, bool $holdsV4, bool $savedByV3): void
    {
        if ($savedId <= 0) {
            return;
        }
        $this->clearElementCache($savedId);
        if (!$this->isRevision($savedId)) {
            $this->refreshGlobalWidgetUsers($savedId);
        }
        if (self::shouldPrime($holdsV4, $savedByV3, $this->isRevision($savedId))) {
            $this->primeAtomic($savedId);
        }
    }

    /** Delete _elementor_element_cache of one document. */
    public function clearElementCache(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }
        // Document::delete_cache() deletes the same key inside save()
        // (elementor 4.3.5 core/base/document.php:887); deleted again here so
        // a save path that skips it still leaves no stale render (04 §5).
        // delete_metadata(), like Document::delete_meta() (document.php:1551):
        // delete_post_meta() redirects a revision id (the autosave) to its
        // parent and would clear the live post's cache instead.
        delete_metadata('post', $postId, self::ELEMENT_CACHE_META);
    }

    /**
     * After the live save of an Elementor Pro global widget template, the per-document caches of
     * the posts that use it: their post CSS holds the widget's styles (Global_Widget renders from
     * the template, elementor-pro/modules/global-widget/widgets/global-widget.php:289-299, Pro 4.3.2)
     * and Document::save() of the template clears only its own. Pro does the same when its editor
     * updates the template (Module::on_template_update() / delete_included_posts_css(),
     * elementor-pro/modules/global-widget/module.php:96-102, 193-203), from the posts its
     * set_global_widget_included_posts_list() recorded on each save (:171-191, the
     * `_elementor_global_widget_included_posts` meta). Those posts' element caches go too. Only
     * documents that use the template are touched (04 §5).
     */
    public function refreshGlobalWidgetUsers(int $templateId): void
    {
        if ($templateId <= 0 || get_post_meta($templateId, self::TEMPLATE_TYPE_META, true) !== self::GLOBAL_WIDGET_TEMPLATE_TYPE) {
            return;
        }
        $users = get_post_meta($templateId, self::GLOBAL_WIDGET_USERS_META, true);
        if (!is_array($users)) {
            return;
        }
        foreach (array_keys($users) as $postId) {
            $postId = (int) $postId;
            if ($postId <= 0 || $postId === $templateId) {
                continue;
            }
            // Post_CSS's meta (Base CSS file META_KEY '_elementor_css', elementor 4.3.5
            // core/files/css/post.php:30), deleted as Pro deletes it; the file is rewritten on the next view.
            delete_metadata('post', $postId, self::POST_CSS_META);
            $this->clearElementCache($postId);
        }
    }

    /** Render $postId once server-side so atomic styles exist (ULTRA CSS_Primer). */
    public function primeAtomic(int $postId): void
    {
        if ($postId <= 0 || !self::atomicStylesAvailable()) {
            return;
        }
        try {
            // Invalidate this post's frontend leaves first: CSS_Files_Manager::get()
            // hands back the existing file without regenerating while the
            // cache-validity leaf is valid (elementor 4.3.5
            // modules/atomic-widgets/styles/css-files-manager.php:33).
            // Atomic_Styles_Manager::clear_styles() deletes only the files under
            // the given path (atomic-styles-manager.php:238).
            foreach (self::primeClearPaths($postId) as $path) {
                do_action('elementor/atomic-widgets/styles/clear', $path);
            }
            // The two hooks of Frontend::enqueue_styles() (elementor 4.3.5
            // includes/frontend.php:690, :703): the first queues the id in
            // Atomic_Styles_Manager::$post_ids, the second runs enqueue_styles(),
            // which fires elementor/atomic-widgets/styles/register and writes the
            // per-breakpoint local-<id>-frontend-*.css / global-<id>-frontend-*.css
            // files (atomic-styles-manager.php:48-80).
            do_action('elementor/post/render', $postId);
            do_action('elementor/frontend/after_enqueue_post_styles');
        } catch (\Throwable $e) {
            // Best effort (see the class comment): the document is already saved.
            unset($e);
        }
    }

    /**
     * Whether a save needs an atomic prime: V4 nodes written by the V3 driver
     * (an ability save renders through Elementor itself), main document only.
     * An autosave's styles are only read by a preview render, which builds
     * them in its own context (Elementor's `preview` context, or a
     * revision-scoped path for a WPOS preview link, src/Security/PreviewToken.php);
     * a frontend render of the autosave id would write files nobody reads.
     */
    public static function shouldPrime(bool $holdsV4, bool $savedByV3, bool $savedIsRevision): bool
    {
        return $holdsV4 && $savedByV3 && !$savedIsRevision;
    }

    /**
     * The cache paths a prime of $postId invalidates: this post's frontend
     * leaves of the 'local' and 'global' roots, nothing wider. A one-segment
     * path (['local']) would delete every post's files.
     *
     * @return list<array{0:string,1:int,2:string}>
     */
    public static function primeClearPaths(int $postId): array
    {
        $paths = [];
        foreach (self::STYLE_ROOTS as $root) {
            $paths[] = [$root, $postId, self::CONTEXT_FRONTEND];
        }

        return $paths;
    }

    /**
     * Whether a tree holds atomic (V4) content (port of ULTRA
     * Css_Primer::tree_has_atomic): an `e-` elType or widgetType, a non-empty
     * `styles` map, or a typed `classes` envelope that references a class.
     * A pure helper for callers that do not classify nodes themselves.
     *
     * @param array<int|string,mixed> $elements
     */
    public static function treeHoldsAtomic(array $elements): bool
    {
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $elType = isset($element['elType']) && is_string($element['elType']) ? $element['elType'] : '';
            $widgetType = isset($element['widgetType']) && is_string($element['widgetType']) ? $element['widgetType'] : '';
            if (strpos($elType, 'e-') === 0 || strpos($widgetType, 'e-') === 0) {
                return true;
            }
            if (isset($element['styles']) && is_array($element['styles']) && $element['styles'] !== []) {
                return true;
            }
            $classes = $element['settings']['classes'] ?? null;
            if (is_array($classes) && ($classes['$$type'] ?? '') === 'classes'
                && isset($classes['value']) && is_array($classes['value']) && $classes['value'] !== []) {
                return true;
            }
            if (isset($element['elements']) && is_array($element['elements']) && self::treeHoldsAtomic($element['elements'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Atomic styles are wired: the atomic-widgets module calls
     * Atomic_Styles_Manager::register_hooks() only when it is active
     * (elementor 4.3.5 modules/atomic-widgets/module.php:213, :309).
     */
    private static function atomicStylesAvailable(): bool
    {
        return function_exists('did_action') && did_action('elementor/loaded') > 0
            && class_exists('\Elementor\Modules\AtomicWidgets\Styles\Atomic_Styles_Manager')
            && function_exists('has_action') && has_action('elementor/frontend/after_enqueue_post_styles') !== false;
    }

    private function isRevision(int $postId): bool
    {
        return function_exists('wp_is_post_revision') && wp_is_post_revision($postId) !== false;
    }
}
