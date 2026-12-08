<?php
/**
 * el_verify and verify:true (04 §6): render the document the source points
 * at with frontend->get_builder_content( $target_id ) (the autosave id for a
 * draft), with a post_password_required filter returning false for that
 * post during the render only, and report every node whose data-id wrapper
 * is absent. Never fails a write; writes add el_not_rendered warnings.
 *
 * Reasons on a missing row (verify_result.missing[].reason):
 *  - unknown_type: Elementor has no element/widget type for the node
 *    (elements_manager->create_element_instance() returns null and the node
 *    is skipped, includes/managers/elements.php:79-86, Elementor 4.3.5);
 *  - parent_not_rendered: an ancestor is missing, so the node cannot be there;
 *  - no_output: the type exists but printed nothing (Element_Base::print_element()
 *    skips the wrapper of an element whose content is empty,
 *    includes/base/element-base.php:525-541, Elementor 4.3.5), or it was
 *    misplaced and its parent did not print it;
 *  - render_error: the render threw; every node is reported.
 * A node whose type cannot be checked (Elementor's managers unavailable)
 * carries no reason.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Verify
{
    public const REASON_UNKNOWN_TYPE = 'unknown_type';
    public const REASON_PARENT_NOT_RENDERED = 'parent_not_rendered';
    public const REASON_NO_OUTPUT = 'no_output';
    public const REASON_RENDER_ERROR = 'render_error';

    /**
     * @param \Closure|null $render override of the render (tests): fn(DocumentRef): string, the HTML
     * @param \Closure|null $isRegistered override of the type check (tests): fn(string $elType, ?string $widgetType): ?bool, null = cannot tell
     * @param \Closure|null $elements override of the tree source (tests): fn(DocumentRef): list<array>; default DocumentResolver::elements
     */
    public function __construct(
        private readonly DocumentResolver $resolver = new DocumentResolver(),
        private readonly ?\Closure $render = null,
        private readonly ?\Closure $isRegistered = null,
        private readonly ?\Closure $elements = null,
    ) {
    }

    /**
     * @return array<string,mixed> a Result::verify() array {rendered, missing[], html_bytes}
     *
     * @see spec/elementor-engine/04-lifecycle.md §6
     */
    public function verify(DocumentRef $doc): array
    {
        $tree = $this->elements !== null ? (array) ($this->elements)($doc) : $this->resolver->elements($doc);

        try {
            $html = $this->render !== null ? (string) ($this->render)($doc) : $this->renderTarget($doc);
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            // The front end would fail the same way: nothing of this tree is shown.
            return Result::verify(false, $this->allNodes($tree, self::REASON_RENDER_ERROR));
        }

        // An empty tree renders to '' (includes/frontend.php:1177-1181, Elementor
        // 4.3.5) and still rendered fine; a non-empty tree that gives '' did not.
        $rendered = $html !== '' || $this->allNodes($tree, null) === [];

        return Result::verify($rendered, $this->missing($tree, $html), strlen($html));
    }

    /**
     * Nodes of $tree whose data-id="<id>" wrapper is absent from $html.
     *
     * @param list<array<string,mixed>> $tree
     * @return list<array{id:string,type?:string,reason?:string}>
     */
    public function missing(array $tree, string $html): array
    {
        $present = self::renderedIds($html);
        $out = [];
        $this->walkMissing($tree, $present, false, $out);
        return $out;
    }

    /**
     * el_not_rendered warnings for a verify result.
     *
     * @param array<string,mixed> $verify
     * @return list<array<string,mixed>>
     */
    public function warnings(array $verify): array
    {
        $out = [];
        foreach ((array) ($verify['missing'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_string($row['id']) || $row['id'] === '') {
                continue;
            }
            $type = isset($row['type']) && is_string($row['type']) && $row['type'] !== '' ? $row['type'] : 'unknown';
            $out[] = Result::warning(ErrorCodes::EL_NOT_RENDERED, ['type' => $type], null, $row['id']);
        }
        return Result::dedupe($out);
    }

    /**
     * Every id carried by a data-id or data-interaction-id attribute in $html.
     * Pure (no WordPress, no Elementor).
     *
     * Atomic (V4) widgets print no data-id: their template carries only
     * data-interaction-id, which is the node id unless the node is a component
     * override (origin_id; modules/atomic-widgets/elements/atomic-heading/
     * atomic-heading.html.twig and elements/base/atomic-widget-base.php:103-105,
     * Elementor 4.3.5), so that attribute counts as the wrapper too.
     *
     * @return array<string,true>
     */
    public static function renderedIds(string $html): array
    {
        if ($html === '') {
            return [];
        }
        // Elementor prints wrappers with Utils::print_html_attributes(), which
        // double-quotes esc_attr()'d values (core/utils.php, Elementor 4.3.5);
        // single quotes are accepted for third-party wrappers.
        preg_match_all('/(?<![\w-])data-(?:interaction-)?id\s*=\s*(["\'])([^"\']*)\1/i', $html, $m);
        $ids = [];
        foreach ($m[2] as $raw) {
            $ids[html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')] = true;
        }
        return $ids;
    }

    /**
     * The type a missing row reports: widgetType for widgets, else elType. Pure.
     *
     * @param array<string,mixed> $node
     */
    public static function nodeType(array $node): ?string
    {
        $elType = isset($node['elType']) && is_string($node['elType']) ? $node['elType'] : null;
        if ($elType === 'widget' && isset($node['widgetType']) && is_string($node['widgetType']) && $node['widgetType'] !== '') {
            return $node['widgetType'];
        }
        return $elType !== null && $elType !== '' ? $elType : null;
    }

    /**
     * @param array<int|string,mixed> $nodes
     * @param array<string,true> $present
     * @param list<array{id:string,type?:string,reason?:string}> $out
     */
    private function walkMissing(array $nodes, array $present, bool $parentMissing, array &$out): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
            $missing = $parentMissing;
            if ($id !== '' && !isset($present[$id])) {
                $missing = true;
                $row = ['id' => $id];
                $type = self::nodeType($node);
                if ($type !== null) {
                    $row['type'] = $type;
                }
                $reason = $this->reasonFor($node, $parentMissing);
                if ($reason !== null) {
                    $row['reason'] = $reason;
                }
                $out[] = $row;
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                $this->walkMissing($node['elements'], $present, $missing, $out);
            }
        }
    }

    /** @param array<string,mixed> $node */
    private function reasonFor(array $node, bool $parentMissing): ?string
    {
        $elType = isset($node['elType']) && is_string($node['elType']) ? $node['elType'] : '';
        $widgetType = isset($node['widgetType']) && is_string($node['widgetType']) ? $node['widgetType'] : null;
        $registered = $elType === '' ? false : $this->registered($elType, $widgetType);
        if ($registered === false) {
            return self::REASON_UNKNOWN_TYPE;
        }
        if ($parentMissing) {
            return self::REASON_PARENT_NOT_RENDERED;
        }
        return $registered === true ? self::REASON_NO_OUTPUT : null;
    }

    /** Whether Elementor knows the type; null when it cannot be asked. */
    private function registered(string $elType, ?string $widgetType): ?bool
    {
        if ($this->isRegistered !== null) {
            $r = ($this->isRegistered)($elType, $widgetType);
            return $r === null ? null : (bool) $r;
        }
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance)) {
            return null;
        }
        $elements = \Elementor\Plugin::$instance->elements_manager ?? null;
        if (!is_object($elements) || !method_exists($elements, 'get_element')) {
            return null;
        }
        if ($elType === 'widget' && ($widgetType === null || $widgetType === '')) {
            return false;
        }
        // The lookup Elementor's renderer does before skipping a node:
        // Elements_Manager::get_element( $el_type, $widget_type ) → widget or
        // element type, falsy when unregistered (includes/managers/elements.php:101-111, Elementor 4.3.5).
        return (bool) $elements->get_element($elType, $widgetType);
    }

    /**
     * Every node of $tree as a missing row with $reason.
     *
     * @param array<int|string,mixed> $tree
     * @return list<array{id:string,type?:string,reason?:string}>
     */
    private function allNodes(array $tree, ?string $reason): array
    {
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out, $reason): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
                if ($id !== '') {
                    $row = ['id' => $id];
                    $type = self::nodeType($node);
                    if ($type !== null) {
                        $row['type'] = $type;
                    }
                    if ($reason !== null) {
                        $row['reason'] = $reason;
                    }
                    $out[] = $row;
                }
                if (isset($node['elements']) && is_array($node['elements'])) {
                    $walk($node['elements']);
                }
            }
        };
        $walk($tree);
        return $out;
    }

    /**
     * Render $doc->targetId the way its front-end page renders it, with three
     * effects scoped to this call and undone in every case:
     *  - post_password_required → false for the post and its autosave, since
     *    get_builder_content() returns '' for a protected post (includes/frontend.php:1135, Elementor 4.3.5);
     *  - the element cache off (pre_option_elementor_element_cache_ttl = 'disable'), so the render
     *    reflects the stored data, not a cached copy, and a read writes no _elementor_element_cache
     *    meta (core/base/document.php:1834-1890, Elementor 4.3.5);
     *  - global $post set to the main post, as on its front-end page (widgets read get_the_ID());
     *  - for a Pro Theme Builder document (header, single, archive, popup, loop item, …), the main query
     *    switched to the document's preview query, as Pro's preview renders it (Preview_Manager
     *    on_atomic_before_render / switch_to_preview_query, modules/theme-builder/classes/preview-manager.php:28-98;
     *    Theme_Document::get_preview_as_query_args, theme-builder/documents/theme-document.php:601-696,
     *    Pro 4.3.2). A theme part has no page of its own: without it, context tags such as Page Title or
     *    Archive Title print nothing and the widget reads as not rendered.
     */
    private function renderTarget(DocumentRef $doc): string
    {
        // Plugin::$instance->frontend is Elementor's Frontend (includes/plugin.php, Elementor 4.3.5).
        $frontend = class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance)
            ? (\Elementor\Plugin::$instance->frontend ?? null)
            : null;
        if (!is_object($frontend) || !method_exists($frontend, 'get_builder_content')) {
            throw new EngineError(ErrorCodes::EL_ELEMENTOR_INACTIVE);
        }

        $ids = array_values(array_unique([$doc->postId, $doc->targetId]));
        $unlock = static function ($required, $post = null) use ($ids) {
            $id = $post instanceof \WP_Post ? (int) $post->ID : (is_numeric($post) ? (int) $post : 0);
            return in_array($id, $ids, true) ? false : $required;
        };
        $noCache = static fn () => 'disable';

        global $post;
        $previousPost = $post;
        $main = get_post($doc->postId);

        // post_password_required passes ( $required, $post ) (wp-includes/post-template.php, WP 4.7+).
        add_filter('post_password_required', $unlock, PHP_INT_MAX, 2);
        add_filter('pre_option_elementor_element_cache_ttl', $noCache, PHP_INT_MAX);
        $level = ob_get_level();
        ob_start();
        try {
            if ($main instanceof \WP_Post) {
                $post = $main; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
                setup_postdata($main);
            }
            $previewed = $this->switchToPreviewQuery($doc->targetId);
            try {
                // Frontend::get_builder_content( $post_id, $with_css = false ) renders the
                // document of that id; an autosave renders its own elements
                // (includes/frontend.php:1134-1245, core/documents-manager.php:757-761, Elementor 4.3.5).
                $html = (string) $frontend->get_builder_content($doc->targetId, false);
            } finally {
                if ($previewed) {
                    // DB::restore_current_query (includes/db.php, Elementor 2.0-4.3.5).
                    \Elementor\Plugin::$instance->db->restore_current_query();
                }
            }
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean(); // stray widget output is not part of the content
            }
            remove_filter('post_password_required', $unlock, PHP_INT_MAX);
            remove_filter('pre_option_elementor_element_cache_ttl', $noCache, PHP_INT_MAX);
            $post = $previousPost; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            if ($previousPost instanceof \WP_Post) {
                setup_postdata($previousPost);
            }
        }

        return $html;
    }

    /**
     * Switch the main query to a Pro theme document's preview query (renderTarget()); true when switched.
     * DB::switch_to_query( $query_vars, $force_global_post ) (includes/db.php, Elementor 2.0-4.3.5).
     */
    private function switchToPreviewQuery(int $targetId): bool
    {
        $themeDocument = '\\ElementorPro\\Modules\\ThemeBuilder\\Documents\\Theme_Document';
        if (!class_exists($themeDocument) || !isset(\Elementor\Plugin::$instance->documents, \Elementor\Plugin::$instance->db)) {
            return false;
        }
        $document = \Elementor\Plugin::$instance->documents->get($targetId);
        if (!$document instanceof $themeDocument || !method_exists($document, 'get_preview_as_query_args')) {
            return false;
        }
        $args = $document->get_preview_as_query_args();
        if (!is_array($args)) {
            return false;
        }
        \Elementor\Plugin::$instance->db->switch_to_query($args, true);
        if (method_exists($document, 'after_preview_switch_to_query')) {
            $document->after_preview_switch_to_query();
        }
        return true;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
