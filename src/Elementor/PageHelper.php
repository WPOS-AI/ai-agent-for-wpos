<?php
/**
 * Elementor Page Helper
 *
 * Handles adding widgets to Elementor pages programmatically. Every element
 * write goes through the WPOS Elementor Engine (Engine::run el_apply / el_push),
 * so it is saved by the engine's writer through Document::save(), in the
 * acting user's draft for published and private pages, recorded for undo and
 * with per-document CSS (spec/elementor-engine/03 §4.4). Nothing here writes
 * `_elementor_data` itself.
 *
 * @package WPOS\Elementor
 */

namespace WPOS\Elementor;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Engine;
use WPOS\ElementorEngine\EngineError;

/**
 * Helper class for manipulating Elementor page data
 */
class PageHelper
{
    /**
     * Option name for preview page ID
     */
    const PREVIEW_PAGE_OPTION = 'wpos_preview_page_id';

    /**
     * Get the configured preview page ID
     *
     * @return int|null Page ID or null if not set
     */
    public static function getPreviewPageId(): ?int
    {
        $page_id = get_option(self::PREVIEW_PAGE_OPTION, 0);
        return $page_id ? (int) $page_id : null;
    }

    /**
     * Set the preview page ID
     *
     * @param int $page_id The page ID to use for widget preview
     * @return bool Whether the option was updated
     */
    public static function setPreviewPageId(int $page_id): bool
    {
        // Validate the page exists
        $post = get_post($page_id);
        if (!$post) {
            return false;
        }

        // Initialize as Elementor page if needed, through the engine (best
        // effort: the choice of preview page is stored either way). An
        // unpublished page is converted in place; a published or private one
        // only in the acting user's draft (spec 03 §4.4 rule 3), so its live
        // copy stays a WordPress-editor page until that draft is published.
        // Without Elementor nothing is converted (marking the page builder
        // would blank its live render once Elementor is activated); a refused conversion (corrupt
        // Elementor data) leaves the page as it is, and adding a widget to
        // it later answers the refusal.
        if (self::isElementorActive() && !self::isElementorPage($page_id)) {
            self::initializeElementorPage($page_id);
        }

        return update_option(self::PREVIEW_PAGE_OPTION, $page_id);
    }

    /**
     * Clear the preview page ID
     *
     * @return bool Whether the option was deleted
     */
    public static function clearPreviewPageId(): bool
    {
        return delete_option(self::PREVIEW_PAGE_OPTION);
    }

    /**
     * Check if a page is built with Elementor
     *
     * @param int $page_id The page ID to check
     * @return bool Whether the page uses Elementor
     */
    public static function isElementorPage(int $page_id): bool
    {
        $post = get_post($page_id);
        if (!$post) {
            return false;
        }

        // Check if Elementor edit mode is enabled
        $edit_mode = get_post_meta($page_id, '_elementor_edit_mode', true);
        return $edit_mode === 'builder';
    }

    /**
     * Whether Elementor is loaded on this request. Legacy writers refuse
     * without it: `_elementor_data` written on a site without Elementor renders
     * nothing and was reported as success.
     */
    public static function isElementorActive(): bool
    {
        // elementor/elementor.php fires 'elementor/loaded' once
        // elementor/includes/plugin.php has set Plugin::$instance.
        return did_action('elementor/loaded') > 0
            && class_exists('\Elementor\Plugin')
            && isset(\Elementor\Plugin::$instance);
    }

    /** The 409 every legacy Elementor writer answers when Elementor is not loaded. */
    public static function inactiveError(): \WP_Error
    {
        return new \WP_Error(
            'elementor_inactive',
            'Elementor is not active on this site, so Elementor content cannot be written. Nothing was changed.',
            ['status' => 409]
        );
    }

    /**
     * Whether $type is a widget Elementor has registered on this site. An
     * unregistered type is saved happily and then silently dropped at render.
     */
    public static function isRegisteredWidgetType(string $type): bool
    {
        if (!self::isElementorActive() || !isset(\Elementor\Plugin::$instance->widgets_manager)) {
            return false;
        }

        // elementor/includes/managers/widgets.php get_widget_types($name): the
        // widget instance, or null when no widget of that name is registered.
        return \Elementor\Plugin::$instance->widgets_manager->get_widget_types($type) !== null;
    }

    /**
     * The page's stored element tree: [] when there is none, a WP_Error (409)
     * when `_elementor_data` is not a JSON array. Callers must refuse on the
     * error: treating corrupt data as [] replaced the whole page.
     *
     * @return array|\WP_Error
     */
    public static function readTree(int $page_id)
    {
        $raw = get_post_meta($page_id, '_elementor_data', true);
        if ($raw === '' || $raw === null || $raw === false) {
            return [];
        }
        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return new \WP_Error(
                'elementor_data_invalid',
                sprintf(
                    "This page's Elementor data is not valid JSON, so nothing was changed (page %d). Repair it in Elementor or restore an earlier revision first.",
                    $page_id
                ),
                ['status' => 409]
            );
        }

        return $decoded;
    }

    /** Whether the post carries Elementor data other than an empty list (corrupt data counts). */
    public static function hasStoredElementorData(int $page_id): bool
    {
        $raw = get_post_meta($page_id, '_elementor_data', true);
        if (is_array($raw)) {
            return $raw !== [];
        }
        $raw = trim((string) $raw);

        return $raw !== '' && $raw !== '[]';
    }

    /**
     * The 409 for adding Elementor content to a page that is not in builder mode
     * but already has content: switching it would hide that content (WordPress
     * renders `_elementor_data` instead of post_content once the edit mode is
     * `builder`). Null when the page is an Elementor page or has nothing to hide.
     */
    public static function conversionRequiredError(int $page_id): ?\WP_Error
    {
        if (self::isElementorPage($page_id)) {
            return null;
        }
        $post = get_post($page_id);
        if (!$post) {
            return null;
        }

        $has = [];
        if (trim((string) $post->post_content) !== '') {
            $has[] = 'WordPress editor content';
        }
        if (self::hasStoredElementorData($page_id)) {
            $has[] = 'an earlier Elementor layout';
        }
        if ($has === []) {
            return null;
        }

        return new \WP_Error(
            'elementor_conversion_required',
            sprintf(
                'Page %d is not an Elementor page and already has %s. Adding Elementor elements would switch it to Elementor without carrying that over. Convert it first with wp_convert_page_to_elementor (WordPress editor content is carried over and an earlier Elementor layout is resumed), or repeat this call with convert: true. Nothing was changed.',
                $page_id,
                implode(' and ', $has)
            ),
            ['status' => 409]
        );
    }

    /**
     * Put a page into Elementor builder mode without losing anything, through
     * the engine (el_apply convert, spec/elementor-engine/03 §2): the page's
     * post_content becomes one text-editor widget in a container (section >
     * column without containers), saved by the engine's writer through
     * Document::save(); a published or private page is converted in the acting
     * user's draft (03 §4.4 rule 3) and stays a WordPress-editor page live
     * until that draft is published.
     *
     * Refuses (WP_Error with a status, nothing written) when Elementor is not
     * active, on corrupt Elementor data (409 elementor_data_invalid), and,
     * while Convert::RESUME is false, when the post still holds an earlier
     * Elementor layout (earlierLayoutError()). An earlier layout is otherwise
     * resumed, ids kept.
     *
     * @return true|\WP_Error
     */
    public static function initializeElementorPage(int $page_id)
    {
        $result = self::convertPage($page_id);

        return is_wp_error($result) ? $result : true;
    }

    // ------------------------------------------------------------------
    // Legacy writes through the WPOS Elementor Engine
    // ------------------------------------------------------------------

    /** Refs the legacy add writes put on the nodes they insert, so the result's refs name their ids. */
    public const REF_CONTAINER = 'container';
    public const REF_ELEMENT = 'element';

    /**
     * Run $body as $userId, putting the current user back afterwards. Elementor
     * saves a document only for a user who may edit it, and the engine's draft
     * is the acting user's (01 §4.2). 0 keeps the current user.
     *
     * @template T
     * @param \Closure(): T $body
     * @return T
     */
    public static function asUser(int $userId, \Closure $body)
    {
        $previous = get_current_user_id();
        $switch = $userId > 0 && $userId !== $previous;
        if ($switch) {
            wp_set_current_user($userId);
        }
        try {
            return $body();
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The refusal for converting a post that is not an Elementor page but
     * still holds an earlier Elementor layout (switched back to the WordPress
     * editor). Elementor resumes such a layout (Elementor 4.3.5
     * core/base/document.php:1139-1167, get_elements_data converts only a
     * document without elements), and so does the engine's convert
     * (03 §2, Convert::RESUME); the legacy REST routes now resume it too, as
     * the site-MCP aliases do: null, the convert op keeps the layout and its
     * ids. Still refused (nothing written):
     * - 409 elementor_data_invalid when the stored `_elementor_data` is not a
     *   JSON array, or the layout convert would resume (the acting user's
     *   draft when it has elements, else the main post: Convert::storedLayout,
     *   DocumentResolver::elements) is not a list of element objects
     *   (DocumentResolver::corruption, the engine's el_corrupt_data, 01 §1).
     *   Checked as the write resolves the post (resolveForWrite), so convert
     *   and add refuse a corrupt draft with the same code;
     * - 409 elementor_earlier_layout (the P0-3 contract) while resume is held
     *   back (Convert::RESUME false), since convert would then replace the layout.
     * Null when there is no such layout.
     */
    public static function earlierLayoutError(int $page_id): ?\WP_Error
    {
        // readTree() reads empty data as [], so this is null when nothing is stored.
        if (($corrupt = self::corruptDataError($page_id)) !== null) {
            return $corrupt;
        }
        $resolver = new DocumentResolver();
        try {
            $corruption = $resolver->corruption($resolver->resolve($page_id, DocumentResolver::INTENT_WRITE, 'auto', true));
        } catch (EngineError $e) {
            // Not found / forbidden: the caller's own resolve answers that.
            $corruption = null;
        }
        if ($corruption !== null) {
            return new \WP_Error(
                'elementor_data_invalid',
                sprintf(
                    "This page's Elementor data is not a list of elements (%s), so nothing was changed (page %d). Repair it in Elementor or restore an earlier revision first.",
                    $corruption['reason'],
                    $page_id
                ),
                ['status' => 409]
            );
        }
        if (!self::hasStoredElementorData($page_id)) {
            return null;
        }
        if (\WPOS\ElementorEngine\Ops\Convert::RESUME) {
            return null;
        }

        return new \WP_Error(
            'elementor_earlier_layout',
            sprintf(
                'Page %d is not an Elementor page but still holds an earlier Elementor layout, which converting its content would replace. Open it with "Edit with Elementor" to restore that layout. Nothing was changed.',
                $page_id
            ),
            ['status' => 409]
        );
    }

    /**
     * The 409 for a document whose stored `_elementor_data` (the main post's,
     * or that of the draft the engine would edit) is not a JSON array. The
     * engine refuses such data too (el_corrupt_data, 01 §1); this check keeps
     * the legacy routes' own 409 elementor_data_invalid answer.
     */
    public static function corruptDataError(int $page_id, ?int $draft_id = null): ?\WP_Error
    {
        $ids = [$page_id];
        if ($draft_id !== null && $draft_id !== $page_id) {
            $ids[] = $draft_id;
        }
        foreach ($ids as $id) {
            // get_post_meta() on an autosave id reads that revision's own meta (reads are not redirected to the parent).
            if (is_wp_error(self::readTree($id))) {
                return new \WP_Error(
                    'elementor_data_invalid',
                    sprintf(
                        "This page's Elementor data is not valid JSON, so nothing was changed (page %d). Repair it in Elementor or restore an earlier revision first.",
                        $page_id
                    ),
                    ['status' => 409]
                );
            }
        }

        return null;
    }

    /**
     * An engine refusal as the WP_Error the legacy routes answer: the engine's
     * code, message and status, its hint appended, the 07 envelope in the data
     * (`engine_error`). Elementor inactive keeps the legacy elementor_inactive 409.
     */
    public static function engineError(EngineError $e): \WP_Error
    {
        if ($e->errorCode() === ErrorCodes::EL_ELEMENTOR_INACTIVE) {
            return self::inactiveError();
        }
        $message = $e->getMessage();
        $hint = $e->hint();
        if ($hint !== null && $hint !== '') {
            $message .= ' ' . $hint;
        }

        return new \WP_Error($e->errorCode(), $message, [
            'status' => $e->status(),
            'engine_error' => $e->envelope()['error'],
        ]);
    }

    /**
     * The document as an engine write sees it (non-Elementor posts resolve).
     *
     * @throws EngineError el_not_found, el_forbidden
     */
    private static function resolveForWrite(int $page_id): DocumentRef
    {
        return (new DocumentResolver())->resolve($page_id, DocumentResolver::INTENT_WRITE, 'auto', true);
    }

    /**
     * Convert a non-Elementor post through the engine (el_apply convert).
     *
     * @return array{converted:bool,result:?array<string,mixed>}|\WP_Error
     *   converted false (result null) when the post already is an Elementor
     *   document for the acting user
     */
    public static function convertPage(int $page_id)
    {
        if (!self::isElementorActive()) {
            return self::inactiveError();
        }
        try {
            $doc = self::resolveForWrite($page_id);
            if ($doc->isElementor) {
                return ['converted' => false, 'result' => null];
            }
            if (($refusal = self::earlierLayoutError($doc->postId)) !== null) {
                return $refusal;
            }
            $result = (new Engine())->run('el_apply', [
                'post_id' => $doc->postId,
                'ops' => [['op' => 'convert', 'from' => 'content']],
            ]);
            // An empty post converts to [] and is still saved and marked by the writer (it counts
            // converting a non-Elementor post as a change, Driver/V3/Writer.php lockedOn).
            return ['converted' => true, 'result' => $result];
        } catch (EngineError $e) {
            return self::engineError($e);
        }
    }

    /**
     * Append one top-level node (no ids: the engine mints them; `ref`s name
     * them in the result) through the engine: el_apply add at the root's end,
     * after a convert op when the post is not an Elementor document yet.
     *
     * Refusals, nothing written: Elementor inactive (409), corrupt data (409),
     * a non-Elementor post with content and $convert false (409,
     * conversionRequiredError()), an earlier Elementor layout (409,
     * earlierLayoutError()), and every engine refusal (engineError()).
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>|\WP_Error the el_apply result
     */
    public static function appendElement(int $page_id, array $node, bool $convert = false)
    {
        if (!self::isElementorActive()) {
            return self::inactiveError();
        }
        try {
            $doc = self::resolveForWrite($page_id);
            if (($refusal = self::corruptDataError($doc->postId, $doc->targetId)) !== null) {
                return $refusal;
            }
            $ops = [];
            if (!$doc->isElementor) {
                if (!$convert && ($refusal = self::conversionRequiredError($doc->postId)) !== null) {
                    return $refusal;
                }
                if (($refusal = self::earlierLayoutError($doc->postId)) !== null) {
                    return $refusal;
                }
                $ops[] = ['op' => 'convert', 'from' => 'content'];
            }
            $ops[] = ['op' => 'add', 'parent' => null, 'position' => 'last', 'node' => $node];

            return (new Engine())->run('el_apply', ['post_id' => $doc->postId, 'ops' => $ops]);
        } catch (EngineError $e) {
            return self::engineError($e);
        }
    }

    /**
     * Remove elements by id through the engine (el_apply, one remove op each),
     * guarded by $base_hash when given.
     *
     * @param list<string> $ids
     * @return array<string,mixed>|\WP_Error the el_apply result
     */
    public static function removeElements(int $page_id, array $ids, ?string $base_hash = null)
    {
        if (!self::isElementorActive()) {
            return self::inactiveError();
        }
        try {
            $doc = self::resolveForWrite($page_id);
            if (($refusal = self::corruptDataError($doc->postId, $doc->targetId)) !== null) {
                return $refusal;
            }
            $input = [
                'post_id' => $doc->postId,
                'ops' => array_map(static fn (string $id): array => ['op' => 'remove', 'id' => $id], array_values($ids)),
            ];
            if ($base_hash !== null) {
                $input['base_hash'] = $base_hash;
            }

            return (new Engine())->run('el_apply', $input);
        } catch (EngineError $e) {
            return self::engineError($e);
        }
    }

    /**
     * Empty the document through the engine (el_push with no elements, guarded
     * by the base_hash of the tree it counted). An already empty document is
     * not written. The writer refuses to empty the draft of a published or
     * private page whose live tree is not empty (Elementor shows live for an
     * empty draft); that refusal comes through.
     *
     * @return array{count:int,result:?array<string,mixed>}|\WP_Error count:
     *   elements removed, nested ones included; result null when nothing was written
     */
    public static function clearPage(int $page_id)
    {
        if (!self::isElementorActive()) {
            return self::inactiveError();
        }
        try {
            $resolver = new DocumentResolver();
            $doc = $resolver->resolve($page_id, DocumentResolver::INTENT_WRITE, 'auto', true);
            if (($refusal = self::corruptDataError($doc->postId, $doc->targetId)) !== null) {
                return $refusal;
            }
            $count = self::countTree($resolver->elements($doc));
            if ($count === 0) {
                return ['count' => 0, 'result' => null];
            }
            $result = (new Engine())->run('el_push', [
                'post_id' => $doc->postId,
                'elements' => [],
                'base_hash' => $resolver->baseHash($doc),
            ]);

            return ['count' => $count, 'result' => $result];
        } catch (EngineError $e) {
            return self::engineError($e);
        }
    }

    /** Elements in $elements, nested ones included. */
    public static function countTree(array $elements): int
    {
        $count = 0;
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $count++;
            if (!empty($element['elements']) && is_array($element['elements'])) {
                $count += self::countTree($element['elements']);
            }
        }

        return $count;
    }

    /**
     * $node and its descendants without `id` keys (the engine mints ids).
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    public static function stripIds(array $node): array
    {
        unset($node['id']);
        if (isset($node['elements']) && is_array($node['elements'])) {
            $node['elements'] = array_map(static fn ($child) => is_array($child) ? self::stripIds($child) : $child, $node['elements']);
        }

        return $node;
    }

    /**
     * The top-level node a legacy add inserts: $widget in a layout
     * (wrapInLayout()), or the empty layout itself when $widget is null; ids
     * stripped, the layout carrying ref "container" and the widget ref "element".
     *
     * @param array<string,mixed>|null $widget
     * @param array<string,mixed> $layoutSettings
     * @return array<string,mixed>
     */
    public static function layoutNode(?array $widget, array $layoutSettings = []): array
    {
        $children = $widget === null ? [] : [['ref' => self::REF_ELEMENT] + self::stripIds($widget)];

        return ['ref' => self::REF_CONTAINER] + self::stripIds(self::wrapInLayout($children, $layoutSettings));
    }

    /**
     * Generate a unique Elementor element ID
     * Uses 8-character hex string like Elementor does
     *
     * @return string 8-character random hex string
     */
    public static function generateElementId(): string
    {
        return bin2hex(random_bytes(4));
    }

    /**
     * Get Elementor document for a page
     *
     * @param int $page_id The page ID
     * @return \Elementor\Core\Base\Document|null The document or null
     */
    public static function getDocument(int $page_id)
    {
        if (!class_exists('\Elementor\Plugin')) {
            return null;
        }

        return \Elementor\Plugin::$instance->documents->get($page_id);
    }

    /**
     * Add a WPOS widget to an Elementor page, in a full-width layout with zero
     * padding/margin, through the engine (appendElement()).
     *
     * Refuses (WP_Error with a status, nothing written) when the page does not
     * exist, Elementor is not active, the page has non-Elementor content and
     * $convert is false, its Elementor data is corrupt, and on every engine
     * refusal (e.g. el_unknown_type when Elementor has not registered the widget).
     *
     * @param int    $page_id     The Elementor page ID
     * @param string $widget_name The widget name (e.g., 'my_widget' or 'ewb_my_widget')
     * @param array  $settings    Optional widget settings
     * @param bool   $convert     Convert a page with existing content (carrying it over)
     * @return true|\WP_Error
     */
    public static function addWidgetToPage(int $page_id, string $widget_name, array $settings = [], bool $convert = false)
    {
        $result = self::addWidget($page_id, $widget_name, $settings, $convert);

        return is_wp_error($result) ? $result : true;
    }

    /**
     * addWidgetToPage() returning the engine's el_apply result (refs
     * "container" and "element" name the new layout and widget).
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function addWidget(int $page_id, string $widget_name, array $settings = [], bool $convert = false)
    {
        if (!get_post($page_id)) {
            return new \WP_Error('page_not_found', 'Page not found', ['status' => 404]);
        }

        return self::appendElement($page_id, self::layoutNode(self::ewbWidgetNode($widget_name, $settings)), $convert);
    }

    /**
     * Normalize EWB widget name.
     * Converts hyphens to underscores and ensures proper ewb_ prefix.
     *
     * @param string $widget_name The widget name
     * @return string Normalized widget name
     */
    public static function normalizeWidgetName(string $widget_name): string
    {
        // First, handle if it starts with ewb- (hyphen) - convert to ewb_
        if (strpos($widget_name, 'ewb-') === 0) {
            $widget_name = 'ewb_' . substr($widget_name, 4);
        }

        // Replace any hyphens in the name with underscores
        $widget_name = str_replace('-', '_', $widget_name);

        // Ensure widget name has 'ewb_' prefix
        if (strpos($widget_name, 'ewb_') !== 0) {
            $widget_name = 'ewb_' . $widget_name;
        }

        return $widget_name;
    }

    /**
     * Create a container element with a widget inside
     *
     * Uses Elementor Container (Flexbox) with full width and zero padding/margin.
     *
     * @param string $widget_name The widget name
     * @param array  $settings    Widget settings
     * @return array The container element structure
     */
    public static function createWidgetContainer(string $widget_name, array $settings = []): array
    {
        return self::wrapInLayout([['id' => self::generateElementId()] + self::ewbWidgetNode($widget_name, $settings)]);
    }

    /**
     * The WPOS widget node (no id) the legacy adds insert: the name normalised
     * (normalizeWidgetName()), zero _margin/_padding under $settings.
     *
     * @return array<string,mixed>
     */
    public static function ewbWidgetNode(string $widget_name, array $settings = []): array
    {
        $zero = ['unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true];

        return [
            'elType' => 'widget',
            'widgetType' => self::normalizeWidgetName($widget_name),
            'settings' => array_merge(['_margin' => $zero, '_padding' => $zero], $settings),
            'elements' => [],
        ];
    }

    /**
     * A top-level layout element holding $children: a flexbox container when
     * Elementor's container experiment is active, otherwise the legacy
     * section > column pair (elementor/includes/elements/container.php,
     * section.php, column.php). With no children it is an empty layout to add
     * widgets to. $settings are merged over the container's or section's own.
     */
    public static function wrapInLayout(array $children, array $settings = []): array
    {
        if (self::isFlexboxContainerActive()) {
            // Elementor 3.6+ Flexbox Container
            return [
                'id' => self::generateElementId(),
                'elType' => 'container',
                'settings' => array_merge([
                    'container_type' => 'flex',
                    'content_width' => 'full',
                    'flex_direction' => 'column',
                    'flex_justify_content' => 'flex-start',
                    'flex_align_items' => 'stretch',
                    'padding' => [
                        'unit' => 'px',
                        'top' => '0',
                        'right' => '0',
                        'bottom' => '0',
                        'left' => '0',
                        'isLinked' => true,
                    ],
                    'margin' => [
                        'unit' => 'px',
                        'top' => '0',
                        'right' => '0',
                        'bottom' => '0',
                        'left' => '0',
                        'isLinked' => true,
                    ],
                    'width' => [
                        'unit' => '%',
                        'size' => 100,
                    ],
                ], $settings),
                'elements' => $children,
                'isInner' => false,
            ];
        }

        // Legacy Section > Column > Widget layout (works on all Elementor sites)
        $column = [
            'id' => self::generateElementId(),
            'elType' => 'column',
            'settings' => [
                '_column_size' => 100,
                '_inline_size' => null,
                'padding' => [
                    'unit' => 'px',
                    'top' => '0',
                    'right' => '0',
                    'bottom' => '0',
                    'left' => '0',
                    'isLinked' => true,
                ],
            ],
            'elements' => $children,
            'isInner' => false,
        ];

        return [
            'id' => self::generateElementId(),
            'elType' => 'section',
            'settings' => array_merge([
                'layout' => 'full_width',
                'gap' => 'no',
                'structure' => '10',
                'padding' => [
                    'unit' => 'px',
                    'top' => '0',
                    'right' => '0',
                    'bottom' => '0',
                    'left' => '0',
                    'isLinked' => true,
                ],
                'margin' => [
                    'unit' => 'px',
                    'top' => '0',
                    'right' => '0',
                    'bottom' => '0',
                    'left' => '0',
                    'isLinked' => true,
                ],
            ], $settings),
            'elements' => [$column],
            'isInner' => false,
        ];
    }

    /**
     * Invalidate Elementor caches for a specific page
     *
     * @param int         $page_id    The page ID
     * @param string|null $element_id Optional specific element ID
     */
    /**
     * Check if the Elementor Flexbox Container experiment is active.
     *
     * Uses Elementor's own Experiments_Manager API when available,
     * falls back to reading the option directly.
     */
    public static function isFlexboxContainerActive(): bool
    {
        // Method 1: Use Elementor's own API (most reliable)
        if (class_exists('\Elementor\Plugin') && \Elementor\Plugin::$instance) {
            $experiments = \Elementor\Plugin::$instance->experiments ?? null;
            if ($experiments && method_exists($experiments, 'is_feature_active')) {
                return (bool) $experiments->is_feature_active('container');
            }
        }

        // Method 2: Read the option directly
        // Values: 'active' = enabled, 'inactive' = disabled, 'default' = use Elementor's default
        $status = get_option('elementor_experiment-container');

        if ($status === 'active') {
            return true;
        }

        if ($status === 'inactive') {
            return false;
        }

        // 'default' or empty — only true if Elementor 3.15+ where container is the default
        if (defined('ELEMENTOR_VERSION') && version_compare(ELEMENTOR_VERSION, '3.15', '>=')) {
            return true;
        }

        return false;
    }

    public static function invalidateCaches(int $page_id, ?string $element_id = null): void
    {
        // This page's Elementor CSS file, element cache, assets and atomic
        // styles only; never the whole site's. Global_CSS (gone in Elementor
        // 4.x) and files_manager->clear_cache() were dropped: the latter
        // deleted every page's CSS on every legacy write (see DocumentCss).
        DocumentCss::clear($page_id);

        // Clear WordPress object cache for this post
        clean_post_cache($page_id);

        // Clear any transients related to this page
        delete_transient('elementor_css_' . $page_id);
    }

    /**
     * Get all Elementor pages for selection dropdown
     *
     * @return array Array of page ID => title
     */
    public static function getElementorPages(): array
    {
        $pages = [];

        // Get all pages and posts that might be Elementor pages
        $posts = get_posts([
            'post_type' => ['page', 'post', 'elementor_library'],
            'post_status' => ['publish', 'draft', 'private'],
            'numberposts' => -1,
            'meta_query' => [
                [
                    'key' => '_elementor_edit_mode',
                    'value' => 'builder',
                    'compare' => '=',
                ],
            ],
        ]);

        foreach ($posts as $post) {
            $type_label = get_post_type_object($post->post_type)->labels->singular_name;
            $status = $post->post_status !== 'publish' ? " [{$post->post_status}]" : '';
            $pages[$post->ID] = sprintf('%s (#%d) - %s%s', $post->post_title, $post->ID, $type_label, $status);
        }

        return $pages;
    }

    /**
     * Remove all EWB widgets from a page
     *
     * @param int $page_id The page ID
     * @return bool|\WP_Error true when widgets were removed, false when there
     *   were none, a WP_Error (with a status) when nothing could be saved
     */
    public static function clearEwbWidgetsFromPage(int $page_id)
    {
        $result = self::clearEwbWidgets($page_id);

        return is_wp_error($result) ? $result : $result['removed'];
    }

    /**
     * Remove every top-level layout holding only EWB widgets
     * (isEwbOnlyContainer()) through the engine: one el_apply with a remove op
     * per layout, guarded by the base_hash of the tree they were found in. The
     * tree is the one an edit sees (the acting user's draft of a published or
     * private page). A post that is not an Elementor document has none.
     *
     * @return array{removed:bool,ids:list<string>,result:?array<string,mixed>}|\WP_Error
     */
    public static function clearEwbWidgets(int $page_id)
    {
        if (!self::isElementorActive()) {
            return self::inactiveError();
        }
        try {
            $resolver = new DocumentResolver();
            $doc = $resolver->resolve($page_id, DocumentResolver::INTENT_WRITE, 'auto', true);
            if (!$doc->isElementor) {
                return ['removed' => false, 'ids' => [], 'result' => null];
            }
            if (($refusal = self::corruptDataError($doc->postId, $doc->targetId)) !== null) {
                return $refusal;
            }
            $ids = [];
            foreach ($resolver->elements($doc) as $element) {
                if (self::isEwbOnlyContainer($element) && isset($element['id']) && is_string($element['id']) && $element['id'] !== '') {
                    $ids[] = $element['id'];
                }
            }
            if ($ids === []) {
                return ['removed' => false, 'ids' => [], 'result' => null];
            }
            $result = self::removeElements($doc->postId, $ids, $resolver->baseHash($doc));
            if (is_wp_error($result)) {
                return $result;
            }

            return ['removed' => true, 'ids' => $ids, 'result' => $result];
        } catch (EngineError $e) {
            return self::engineError($e);
        }
    }

    /**
     * Check if a top-level element is a layout holding only EWB widgets: a
     * container whose children are all EWB widgets, or a section whose columns
     * hold only EWB widgets (the two shapes createWidgetContainer() builds).
     *
     * @param array $element The element to check
     * @return bool Whether this is an EWB-only container
     */
    private static function isEwbOnlyContainer(array $element): bool
    {
        $type = $element['elType'] ?? '';

        if ($type === 'container') {
            return self::areOnlyEwbWidgets($element['elements'] ?? []);
        }

        if ($type !== 'section' || empty($element['elements']) || !is_array($element['elements'])) {
            return false;
        }

        $widgets = 0;
        foreach ($element['elements'] as $column) {
            if (!is_array($column) || ($column['elType'] ?? '') !== 'column') {
                return false;
            }
            $children = $column['elements'] ?? [];
            if (empty($children)) {
                continue;
            }
            if (!self::areOnlyEwbWidgets($children)) {
                return false;
            }
            $widgets += count($children);
        }

        return $widgets > 0;
    }

    /** Non-empty, and every element an EWB widget. */
    private static function areOnlyEwbWidgets($elements): bool
    {
        if (empty($elements) || !is_array($elements)) {
            return false;
        }

        foreach ($elements as $child) {
            if (!is_array($child) || ($child['elType'] ?? '') !== 'widget') {
                return false;
            }
            if (strpos((string) ($child['widgetType'] ?? ''), 'ewb_') !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find an element by ID recursively in the elements tree
     *
     * @param array  $elements   The elements array to search
     * @param string $element_id The ID to find
     * @param array  &$path      Optional path tracking
     * @return array|null The found element or null
     */
    public static function findElementRecursive(array $elements, string $element_id, array &$path = []): ?array
    {
        foreach ($elements as $index => $element) {
            if (($element['id'] ?? '') === $element_id) {
                $path[] = $index;
                return $element;
            }

            if (!empty($element['elements'])) {
                $path[] = $index;
                $found = self::findElementRecursive($element['elements'], $element_id, $path);
                if ($found !== null) {
                    return $found;
                }
                array_pop($path);
            }
        }

        return null;
    }
}
