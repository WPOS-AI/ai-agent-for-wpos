<?php
/**
 * Page builders: Gutenberg blocks, Elementor element trees, the site-wide
 * header/footer, and WPOS's own Elementor widgets.
 *
 * The Elementor element-tree tools (elementor_get_page_elements, elementor_add_element,
 * elementor_remove_element, elementor_clear_page, wp_convert_page_to_elementor) are
 * deprecated aliases of the WPOS Elementor Engine (spec/elementor-engine/09 §3): see
 * ElementorAliases. Their REST routes in WpEndpoints are unchanged.
 *
 * The gutenberg_* tools are deprecated aliases of the Gutenberg Engine while its flag
 * wpos_gb_engine is on (spec/gutenberg-engine/09 §3): see GutenbergAliases. While it is off
 * they call their REST routes as before.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class BuilderTools
{
    private const V2 = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    // -------------------------------------------------------------- gutenberg

    /**
     * @param string|null $category Block category slug (text, media, design, widgets, theme, embed, ...).
     * @param string|null $search Substring of the block name or title.
     * @param string|null $name Exact block name, e.g. "advgb/accordions".
     * @param bool|null $include_children With name: also every block whose parent or ancestor is that block (e.g. advgb/accordion-item).
     * @param string|null $detail "summary" (attribute names and types only; the default without name or search) or "full" (attributes with source/selector, supports, sample_markup; the default with name or search).
     * @param int|null $limit Rows per page, 1-500 (default 500).
     * @param int|null $offset Rows to skip (default 0).
     */
    #[McpTool(
        name: 'gutenberg_list_block_types',
        description: 'List block types the editor knows, with attributes (including where each value lives: comment JSON, or HTML via source/selector), parents/children and, when captured, sample_markup produced by the block\'s own save(). Merges the server registry, the block.json and JavaScript files of active plugins (finds blocks registered only in JavaScript, such as child blocks) and a snapshot of the block editor. Each block says schema_status and registered_in; when verify_in_editor is true the schema may be wrong or incomplete (plugins that register blocks in JavaScript), so copy sample_markup and run gutenberg_validate_blocks after writing. schema.complete and schema.incomplete_namespaces say which plugins are affected. While the Gutenberg engine is on (gb_status engine.enabled) this is a deprecated alias of gb_blocks; rows also carry its markup_path.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listBlockTypes(
        ?string $category = null,
        ?string $search = null,
        ?string $name = null,
        ?bool $include_children = null,
        ?string $detail = null,
        ?int $limit = null,
        ?int $offset = null
    ) {
        $args = array_filter(compact('name', 'include_children', 'detail', 'limit', 'offset'), static fn ($v): bool => $v !== null);
        if (GutenbergAliases::active()) {
            // Alias of gb_blocks (spec/gutenberg-engine/09 §3) over the merged schema (EWB #668).
            return GutenbergAliases::listBlockTypes($category, $search, $args);
        }
        return RestBridge::get(self::V2 . '/gutenberg/block-types', compact('category', 'search') + $args);
    }

    /**
     * @param int $id Post ID: any page, blog post or custom post type entry you may edit.
     * @param string|null $post_type Optional post type slug (post, page, or a custom type) to double-check the ID is what you expect; the call is refused if the ID is a different type.
     */
    #[McpTool(
        name: 'gutenberg_get_page_blocks',
        description: 'Parse any page, blog post or custom post type entry into its block tree: each block\'s name, attributes, inner HTML, inner blocks and innerContent (where the inner blocks sit in the HTML), with an index for positional edits. Classic content between blocks is returned as core/freeform. While the Gutenberg engine is on this is a deprecated alias of gb_get: it reads the draft of a published page when there is one (source, has_draft, base_hash), lists classic content as rows with blockName null, and marks where inner blocks sit in innerHTML with <!--wpos:inner-->.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPageBlocks(int $id, ?string $post_type = null)
    {
        if (GutenbergAliases::active()) {
            // Alias of gb_get on post:<id> (09 §3).
            return GutenbergAliases::getPageBlocks($id, $post_type);
        }
        return RestBridge::get(self::V2 . "/gutenberg/pages/{$id}/blocks", compact('post_type'));
    }

    /**
     * @param int $id Post ID: any page, blog post or custom post type entry you may edit.
     * @param string|null $post_type Optional post type slug (post, page, or a custom type) to double-check the ID is what you expect; the call is refused if the ID is a different type.
     * @param array<int,array<string,mixed>> $blocks Full block list to write. Each item is {"blockName":"core/paragraph","attrs":{},"innerHTML":"<p>..</p>","innerBlocks":[]} or a serialized block string.
     */
    #[McpTool(
        name: 'gutenberg_set_page_blocks',
        description: 'Replace the whole block list of a page, blog post or custom post type entry. Fetch it first with gutenberg_get_page_blocks and send the edited array back, keeping innerContent and core/freeform entries as they came. A write whose markup would not read back as the same blocks is refused (422) and nothing is saved. While the Gutenberg engine is on this is a deprecated alias of gb_push (force): a published or private page is changed in its draft, not live, and visitors see it only after gb_publish (the result says has_draft and source "draft").'
    )]
    public function setPageBlocks(int $id, array $blocks, ?string $post_type = null)
    {
        if (GutenbergAliases::active()) {
            // Alias of gb_push force: true; published pages land in the draft (09 §3).
            return GutenbergAliases::setPageBlocks($id, $blocks, $post_type);
        }
        return RestBridge::put(self::V2 . "/gutenberg/pages/{$id}/blocks", array_filter(['blocks' => $blocks, 'post_type' => $post_type], static fn($v) => $v !== null));
    }

    /**
     * @param int $id Post ID: any page, blog post or custom post type entry you may edit.
     * @param string|null $post_type Optional post type slug (post, page, or a custom type) to double-check the ID is what you expect; the call is refused if the ID is a different type.
     * @param array<string,mixed> $block The block to insert: {"blockName":"core/heading","attrs":{"level":2},"innerHTML":"<h2>Title</h2>"} or a serialized block string.
     * @param int|null $position Zero-based index to insert at; appends when omitted.
     */
    #[McpTool(name: 'gutenberg_add_page_block', description: 'Insert one block into a page, blog post or custom post type entry at a position (appends by default). While the Gutenberg engine is on this is a deprecated alias of gb_apply insert: a published or private page is changed in its draft, live only after gb_publish.')]
    public function addPageBlock(
        int $id,
        #[Schema(type: 'object')] array $block,
        ?int $position = null,
        ?string $post_type = null
    ) {
        if (GutenbergAliases::active()) {
            // Alias of gb_apply insert at the root (09 §3).
            return GutenbergAliases::addPageBlock($id, $block, $position, $post_type);
        }
        return RestBridge::post(self::V2 . "/gutenberg/pages/{$id}/blocks", compact('block', 'position', 'post_type'));
    }

    /**
     * @param int $id Post ID: any page, blog post or custom post type entry you may edit.
     * @param string|null $post_type Optional post type slug (post, page, or a custom type) to double-check the ID is what you expect; the call is refused if the ID is a different type.
     * @param int $index Zero-based index of the top-level block to remove.
     */
    #[McpTool(name: 'gutenberg_remove_page_block', description: 'Remove one top-level block from a page, blog post or custom post type entry by index. While the Gutenberg engine is on this is a deprecated alias of gb_apply remove: a published or private page is changed in its draft, live only after gb_publish.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function removePageBlock(int $id, int $index, ?string $post_type = null)
    {
        if (GutenbergAliases::active()) {
            // Alias of gb_apply remove of the index-th named top-level block (09 §3).
            return GutenbergAliases::removePageBlock($id, $index, $post_type);
        }
        return RestBridge::delete(self::V2 . "/gutenberg/pages/{$id}/blocks/{$index}", array_filter(['post_type' => $post_type], static fn($v) => $v !== null));
    }

    // -------------------------------------------------------------- elementor

    /**
     * @param int $page_id Page ID.
     * @param bool $flat Return a flat list with parent ids instead of a nested tree.
     * @param bool $include_settings Include every element's settings (default true). Turn off for a cheap structure-only outline.
     */
    #[McpTool(
        name: 'elementor_get_page_elements',
        description: 'Read an Elementor page\'s element tree: containers/sections, columns and widgets with their ids, types and settings.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPageElements(int $page_id, bool $flat = false, bool $include_settings = true)
    {
        // Alias of el_get view tree (spec/elementor-engine/09 §3); flat = the outline view.
        return ElementorAliases::getPageElements($page_id, $flat, $include_settings);
    }

    /**
     * @param int $page_id Page ID.
     * @param string $widget_type Elementor widget type, e.g. "heading", "text-editor", "image", "button", or "container" for a layout container.
     * @param array<string,mixed>|null $settings Elementor settings for the widget, e.g. {"title":"Hello","header_size":"h2"}.
     * @param bool $convert Convert a page that has WordPress-editor content to Elementor first (its content is carried over). Without it such a page is refused.
     */
    #[McpTool(
        name: 'elementor_add_element',
        description: 'Append an Elementor widget or container to a page. Settings follow Elementor\'s own control names for that widget type.'
    )]
    public function addElement(
        int $page_id,
        string $widget_type,
        #[Schema(type: 'object')] ?array $settings = null,
        bool $convert = false
    ) {
        // Alias of el_apply with one add (09 §3), preceded by convert when asked (P0-3).
        return ElementorAliases::addElement($page_id, $widget_type, $settings ?? [], $convert);
    }

    /**
     * @param int $page_id Page ID.
     * @param string $element_id The element id from elementor_get_page_elements.
     */
    #[McpTool(name: 'elementor_remove_element', description: 'Remove one element (and its children) from an Elementor page.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function removeElement(int $page_id, string $element_id)
    {
        // Alias of el_apply remove (09 §3).
        return ElementorAliases::removeElement($page_id, $element_id);
    }

    /**
     * @param int $page_id Page ID.
     */
    #[McpTool(name: 'elementor_clear_page', description: 'Remove every element from an Elementor page, leaving it empty. A published or private page with live elements is refused (its draft cannot be empty): rebuild it with el_push and el_publish, or empty it live with el_push target live.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function clearPage(int $page_id)
    {
        // Alias of an empty el_push (09 §3; WORKPLAN disagreement 2).
        return ElementorAliases::clearPage($page_id);
    }

    /**
     * @param int $id Page ID.
     */
    #[McpTool(name: 'wp_convert_page_to_elementor', description: 'Convert a classic or Gutenberg page into an Elementor page, carrying its content over.')]
    public function convertToElementor(int $id)
    {
        // Alias of el_apply convert (09 §3).
        return ElementorAliases::convertToElementor($id);
    }

    // -------------------------------------------------------------- site header / footer

    #[McpTool(
        name: 'wp_get_site_header_footer',
        description: 'Show which Elementor pages act as the site-wide header and footer, and where they display.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getSiteHeaderFooter()
    {
        return RestBridge::get(self::V2 . '/site-header-footer');
    }

    /**
     * @param int $page_id Elementor page to use as the header.
     * @param bool $enabled Turn the header on or off.
     * @param string|null $display_targets Where to show it, comma-separated: entire_site, front_page, blog, all_pages, all_posts, all_archives, search, 404, all_products, all_woo (aliases all/pages/posts/products/woo are accepted). Unknown values are refused. Block themes cannot show it; the reply says so.
     * @param array<int,int>|null $include_pages Page IDs to always show it on.
     * @param array<int,int>|null $exclude_pages Page IDs to never show it on.
     * @param bool|null $sticky Pin the header to the top while the page scrolls (below the admin bar); in-page anchor links land below it. Has no effect on themes that set overflow-x:hidden on both html and body.
     * @param bool|null $animation Hide the header on scroll down and show it on scroll up. This also pins the header, as if sticky were on.
     */
    #[McpTool(name: 'wp_set_site_header', description: 'Use an Elementor page as the site-wide header and choose where it shows. sticky pins it to the top while scrolling; animation hides it on scroll down and shows it on scroll up, and also pins it. Sticky does nothing if the theme sets overflow-x:hidden on both html and body.')]
    public function setSiteHeader(int $page_id, bool $enabled = true, ?string $display_targets = null, ?array $include_pages = null, ?array $exclude_pages = null, ?bool $sticky = null, ?bool $animation = null)
    {
        return RestBridge::post(self::V2 . '/site-header', compact('page_id', 'enabled', 'display_targets', 'include_pages', 'exclude_pages', 'sticky', 'animation'));
    }

    /**
     * @param int $page_id Elementor page to use as the footer.
     * @param bool $enabled Turn the footer on or off.
     * @param string|null $display_targets Where to show it, comma-separated: entire_site, front_page, blog, all_pages, all_posts, all_archives, search, 404, all_products, all_woo (aliases all/pages/posts/products/woo are accepted). Unknown values are refused. Block themes cannot show it; the reply says so.
     * @param array<int,int>|null $include_pages Page IDs to always show it on.
     * @param array<int,int>|null $exclude_pages Page IDs to never show it on.
     */
    #[McpTool(name: 'wp_set_site_footer', description: 'Use an Elementor page as the site-wide footer and choose where it shows.')]
    public function setSiteFooter(int $page_id, bool $enabled = true, ?string $display_targets = null, ?array $include_pages = null, ?array $exclude_pages = null)
    {
        return RestBridge::post(self::V2 . '/site-footer', compact('page_id', 'enabled', 'display_targets', 'include_pages', 'exclude_pages'));
    }

    /**
     * @param int $page_id Page (block editor or Elementor) to show on every missing URL. It may be a draft or private: it is rendered by id and needs no public URL.
     * @param int|null $cache_max_age Seconds logged-out visitors and CDNs may cache a 404 (default 300, max 86400; 0 keeps WordPress's no-cache).
     */
    #[McpTool(name: 'wp_set_404_page', description: 'Use a page as the site 404 page: every missing URL renders it inside the site header and footer, full width, with status 404, noindex and a short public cache. The page is left out of the sitemap. wp_clear_404_page undoes it.')]
    public function setSite404Page(int $page_id, ?int $cache_max_age = null)
    {
        return RestBridge::post(self::V2 . '/site-404', compact('page_id', 'cache_max_age'));
    }

    #[McpTool(
        name: 'wp_clear_404_page',
        description: 'Stop using a page as the site 404 page; the theme 404 template is used again. The page itself is not deleted.',
        annotations: new ToolAnnotations(idempotentHint: true)
    )]
    public function clearSite404Page()
    {
        return RestBridge::post(self::V2 . '/site-404/clear', []);
    }

    // -------------------------------------------------------------- WPOS widgets

    /**
     * @param string|null $search Name/title search.
     * @param string|null $status active or inactive.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(
        name: 'wpos_list_widgets',
        description: 'List custom Elementor widgets built with WPOS (the Widget Builder), with their names, status and where they are used.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listWidgets(?string $search = null, ?string $status = null, int $per_page = 20, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/widgets', compact('search', 'status', 'per_page', 'page'));
    }

    /**
     * @param int $id Widget ID.
     */
    #[McpTool(
        name: 'wpos_get_widget',
        description: 'Fetch one WPOS custom widget: its Twig/HTML template, CSS, JS, controls and datasource.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getWidget(int $id)
    {
        return RestBridge::get(self::V2 . "/widgets/{$id}");
    }

    /**
     * @param string $name Unique snake_case name; the Elementor widget type becomes ewb_<name>.
     * @param string $title Human title shown in the Elementor panel.
     * @param string $html_template Twig template reading settings.* (autoescape on; wysiwyg, or text/textarea with HTML in the default, print as sanitised markup; no raw filter; never write "{#").
     * @param string $css_template CSS with every selector starting with #{{ uc_id }} (also inside @media, with a newline after the opening brace).
     * @param array<int,array<string,mixed>> $controls Control sections: [{type:"section",name,label,tab:"content",controls:[{type,name,label,default,...}]}]. Repeaters take fields and default items.
     * @param string|null $js_template Optional JS scoped to document.getElementById('{{ uc_id }}').
     * @param string|null $icon Elementor icon class, e.g. "eicon-banner".
     */
    #[McpTool(
        name: 'wpos_create_widget',
        description: 'Create a reusable WPOS custom widget (Twig template + scoped CSS + Elementor controls). Put real content in control defaults so the page stays editable. Read the wpos-widgets guide first; test-render after creating.'
    )]
    public function createWidget(
        string $name,
        string $title,
        string $html_template,
        string $css_template,
        array $controls,
        ?string $js_template = null,
        ?string $icon = null
    ) {
        $created = RestBridge::post(self::V2 . '/widgets', [
            'name'          => $name,
            'title'         => $title,
            'icon'          => $icon ?? 'eicon-code',
            'html_template' => $html_template,
            'css_template'  => $css_template,
            'js_template'   => $js_template ?? '',
            'controls'      => $controls,
        ]);
        if (is_array($created)) {
            $created['elementor_type'] = 'ewb_' . $name;

            // The summary decides `next` too: which type to place and how,
            // from the compile result and what this Elementor can run.
            $created = array_merge($created, self::atomicSummary($name));
        }
        return $created;
    }

    /**
     * @param int $id Widget ID.
     */
    #[McpTool(
        name: 'wpos_test_render_widget',
        description: 'Render a WPOS widget with its default settings and return the HTML or the template error. A widget that errors renders empty on the page, so run this after every create or code update.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function testRenderWidget(int $id)
    {
        return RestBridge::post(self::V2 . "/widgets/{$id}/test-render", ['id' => $id]);
    }

    /**
     * @param int $id Widget ID.
     * @param string|null $html New Twig/HTML template.
     * @param string|null $css New CSS.
     * @param string|null $js New JavaScript.
     */
    #[McpTool(name: 'wpos_update_widget_code', description: 'Replace the template, CSS and/or JS of a WPOS custom widget. Each part is validated before it is saved.')]
    public function updateWidgetCode(int $id, ?string $html = null, ?string $css = null, ?string $js = null)
    {
        $out = [];
        if ($html !== null) {
            $out['html'] = RestBridge::put(self::V2 . "/widgets/{$id}/html", ['html_template' => $html]);
        }
        if ($css !== null) {
            $out['css'] = RestBridge::put(self::V2 . "/widgets/{$id}/css", ['css_template' => $css]);
        }
        if ($js !== null) {
            $out['js'] = RestBridge::put(self::V2 . "/widgets/{$id}/js", ['js_template' => $js]);
        }
        if ($out === []) {
            return ['message' => 'Nothing to update: pass html, css or js.'];
        }

        /* The edit changes the widget's hash, so its V4 element recompiles.
           Report the result here, as wpos_create_widget does: an edit can
           just as easily make a widget stop compiling (a new unsupported
           control reference, say), and the agent would otherwise go on
           placing a type that no longer registers. */
        try {
            $definition = \WPOS\Core\Plugin::instance()
                ->get(\WPOS\Database\WidgetRepository::class)
                ->find($id);
        } catch (\Throwable $e) {
            $definition = null;
        }
        if ($definition !== null) {
            $out = array_merge($out, self::atomicSummary((string) $definition->getName()));
        }

        return $out;
    }

    /**
     * The V4 atomic compile result for a widget, in the shape both the create
     * and the update tool report, plus the `next` step that follows from it.
     * Gathers the two runtime inputs — the registry's status and whether this
     * Elementor's abilities can place a V4 element at all — and hands them
     * to atomicDecision(), which is the part worth testing.
     */
    private static function atomicSummary(string $name): array
    {
        try {
            $atomic = \WPOS\Widget\Atomic::registry()->status($name);
        } catch (\Throwable $e) {
            $atomic = null;
        }

        try {
            $elementor = \WPOS\SiteMcp\Abilities::elementorStatus();
        } catch (\Throwable $e) {
            $elementor = ['available' => false, 'blockers' => ['Elementor\'s abilities could not be queried: ' . $e->getMessage()]];
        }

        // A null status has three causes — the site switch off, the switch
        // on but Elementor unable to host V4, no such widget — and only the
        // registry can tell them apart.
        $availability = null;
        if ($atomic === null) {
            try {
                $availability = \WPOS\Widget\Atomic::registry()->availability();
            } catch (\Throwable $e) {
                $availability = null;
            }
        }

        return self::atomicDecision($atomic, $elementor, $name, $availability);
    }

    /**
     * The decision table behind atomic_ready and `next`. Pure: takes the
     * registry's status (null when the atomic path is off for the site), the
     * relevant part of Abilities::elementorStatus() and the widget name.
     *
     * atomic_ready is true only when placing the V4 type through
     * elementor_build_composition will work and give the agent the widget it
     * just saved. Each thing that breaks that promise is a reason in
     * atomic_blocked_by, in the order the agent can act on it:
     *
     *  - the widget is inactive (nothing of it is registered in Elementor);
     *  - the compile failed, or the latest edit did not compile and the type
     *    is still serving the previous version (atomic_serving_previous_version);
     *  - Elementor's abilities are not available here (4.0–4.2 with the
     *    Atomic Editor on, or 4.3 on WordPress before 6.9): the element
     *    exists, but the tool that places it would fail.
     *
     * Controls the V4 panel cannot edit (a compound repeater's rows, a
     * slider, a one-field repeater of a non-text type) do not block placing:
     * they are listed in atomic_panel_uneditable, and `next` leads with the
     * classic type when the owner is expected to edit those, leaving the
     * choice to the agent.
     *
     * Keys other than atomic_type / atomic_ready / next appear only when they
     * apply, as before; nothing here changes the meaning of an existing key.
     *
     * @param array<string,mixed>|null $atomic AtomicRegistry::status() result: ok, stale, type, reasons, warnings, kind, child, and — when the registry provides them — active, uneditable, placeholder.
     * @param array<string,mixed> $elementor Abilities::elementorStatus() (only available, atomic_editor_active and blockers are read).
     * @param array<string,mixed>|null $availability AtomicRegistry::availability() (available, enabled, elementor, reasons), read only when $atomic is null; null when it could not be asked.
     * @return array<string,mixed>
     */
    public static function atomicDecision(?array $atomic, array $elementor, string $name, ?array $availability = null): array
    {
        $classic = 'ewb_' . $name;
        $place   = sprintf('place the classic type with elementor_add_element(page_id, "%s")', $classic);
        $test    = 'Call wpos_test_render_widget with this widget_id';

        $abilitiesAvailable = !empty($elementor['available']);
        $abilitiesBlockers  = array_values(array_filter((array) ($elementor['blockers'] ?? []), 'is_string'));

        // No status. The registry's availability says which of three it
        // is — the site switch off (say how to turn it on), the switch on
        // but an Elementor that cannot host V4 (then `enable` is not the
        // answer), or a site that could compile it but has no such widget —
        // and an answer with no atomic keys would read as "nothing to
        // report". Without the availability, the old best guess.
        if ($atomic === null) {
            $why = self::nullStatusReason($availability, $elementor, $name);

            return [
                'elementor_type'    => $classic,
                'atomic_ready'      => false,
                'atomic_blocked_by' => [$why],
                'next'              => sprintf('%s, then %s. There is no V4 type to place.', $test, $place),
            ];
        }

        $type     = (string) ($atomic['type'] ?? '');
        $ok       = (bool) ($atomic['ok'] ?? false);
        $stale    = !empty($atomic['stale']);
        $placeholder = $stale && !empty($atomic['placeholder']);
        $active   = (bool) ($atomic['active'] ?? true);
        $reasons  = array_values(array_filter((array) ($atomic['reasons'] ?? []), 'is_string'));
        $warnings = array_values(array_filter((array) ($atomic['warnings'] ?? []), 'is_string'));
        $isCompound = $ok && ($atomic['kind'] ?? 'widget') === 'compound' && !empty($atomic['child']);
        $child      = $isCompound ? (string) $atomic['child'] : null;

        // AtomicRegistry::status() gives control name => why the V4 panel
        // cannot edit it. A plain list of names (optionally followed by a
        // note: "items (rows are child elements)") is accepted too.
        // Sentences use the name alone; the list reports name and reason.
        $uneditable = [];
        $uneditableNames = [];
        foreach ((array) ($atomic['uneditable'] ?? []) as $control => $item) {
            if (!is_string($item) || trim($item) === '') {
                continue;
            }
            if (is_string($control) && $control !== '') {
                $uneditable[] = $control . ': ' . trim($item);
                $uneditableNames[] = $control;
            } else {
                $uneditable[] = $item;
                $uneditableNames[] = (string) preg_replace('/[\s(:].*$/s', '', trim($item));
            }
        }
        $uneditableList = implode(', ', $uneditableNames);

        $blockedBy = [];
        if (!$active) {
            $blockedBy[] = 'The widget is inactive: neither its classic nor its V4 type is registered in Elementor, so nothing can place it. Activate it with wpos_toggle_widget(id, true) first.';
        }
        if (!$ok) {
            $blockedBy = array_merge($blockedBy, $reasons !== [] ? $reasons : ['The widget did not compile to a V4 element.']);
        }
        if (!$abilitiesAvailable) {
            $blockedBy[] = 'Elementor\'s abilities are not available on this site'
                . ($abilitiesBlockers !== [] ? ': ' . implode(' ', $abilitiesBlockers) : '.')
                . ' elementor_build_composition and elementor_manage_elements would fail, so the V4 element cannot be placed through these tools'
                . ($ok ? ' (it is registered, and appears under V4 Elements in the editor)' : '')
                . '. Elementor 4.3+ on WordPress 6.9+ makes them available.';
        }

        $summary = [
            'elementor_type' => $classic,
            'atomic_type'    => $type,
            'atomic_ready'   => $blockedBy === [],
        ];
        if ($blockedBy !== []) {
            $summary['atomic_blocked_by'] = $blockedBy;
        }
        /* The type still exists — the version from before the edit that
           failed, rendering, or (built before URL checking) showing a safe
           placeholder. Placing it now would not give the edit. */
        if ($stale) {
            $summary['atomic_serving_previous_version'] = true;
        }
        if ($warnings !== []) {
            $summary['atomic_warnings'] = $warnings;
        }
        /* A control with more than one field ("items", "stats", ...)
           compiled to a real child element instead of a settings list — see
           the compound repeater section of the wpos-widgets guide. The agent
           places rows by nesting this child type inside the parent in the
           XML skeleton. */
        if ($isCompound) {
            $summary['atomic_child_type'] = $child;
        }
        if ($uneditable !== []) {
            $summary['atomic_panel_uneditable'] = $uneditable;
            $summary['atomic_panel_note'] = sprintf(
                'The V4 panel has no control for %s: in the V4 element the site owner cannot change %s from the editor panel (the agent still can, through element_config and elementor_manage_elements). The classic type %s keeps every control editable in its panel.',
                $uneditableList,
                count($uneditable) === 1 ? 'it' : 'them',
                $classic
            );
        }

        // `next`, from the most limiting condition down.
        if (!$active) {
            $summary['next'] = sprintf('Activate the widget with wpos_toggle_widget(id, true), then %s. Until then no type of it can be placed.', lcfirst($test));
        } elseif ($stale) {
            $summary['next'] = sprintf(
                '%s. The latest edit did not compile for V4 (atomic_blocked_by says why): fix the template so it compiles, or %s, which renders this edit now. Do not place <%s/> expecting the edit — %s',
                $test,
                $place,
                $type,
                $placeholder
                    ? 'elements already placed show a safe placeholder, since the version from before it predates URL checking; their saved content is kept.'
                    : 'elements already placed keep rendering the version from before it.'
            );
        } elseif (!$ok) {
            $summary['next'] = sprintf('%s, then %s. There is no V4 element for it (atomic_blocked_by says why).', $test, $place);
        } elseif (!$abilitiesAvailable) {
            $summary['next'] = sprintf(
                '%s, then %s. Do not call elementor_build_composition for <%s/> on this site: Elementor\'s abilities are not available here (atomic_blocked_by says why).',
                $test,
                $place,
                $type
            );
        } else {
            $v4 = $isCompound
                ? sprintf(
                    'place it as <%1$s>...<%2$s/>...</%1$s> — one <%2$s/> per row, each with its own settings in element_config — inside an elementor_build_composition XML skeleton',
                    $type,
                    $child
                )
                : sprintf('place it as <%s/> inside an elementor_build_composition XML skeleton, like any native V4 widget', $type);

            $summary['next'] = $uneditable === []
                ? sprintf('%s, then %s.', $test, $v4)
                : sprintf(
                    '%s, then choose: if the site owner will edit %s in the editor panel, %s. Otherwise %s (see atomic_panel_note).',
                    $test,
                    $uneditableList,
                    $place,
                    $v4
                );
        }

        return $summary;
    }

    /**
     * Why AtomicRegistry::status() had nothing to say, in the order the
     * agent can act on it.
     *
     * @param array<string,mixed>|null $availability AtomicRegistry::availability(), or null when unknown.
     * @param array<string,mixed> $elementor Abilities::elementorStatus().
     */
    private static function nullStatusReason(?array $availability, array $elementor, string $name): string
    {
        // This edition of the plugin has no atomic widgets at all (the
        // WordPress.org package): nothing to switch on, so say only that.
        if (is_array($availability) && array_key_exists('edition', $availability) && $availability['edition'] === false) {
            return \WPOS\Widget\NullAtomicRegistry::REASON;
        }

        if ($availability === null) {
            return ($elementor['atomic_editor_active'] ?? null) === false
                ? 'Elementor\'s Atomic Editor is off on this site, so no V4 element is compiled for this widget.'
                : 'The V4 atomic path is not on for this site: it is opt-in (off by default; the site owner turns it on with `wp wpos-atomic enable`) and needs Elementor 4.3+ with the Atomic Editor on. No V4 element is compiled for this widget.';
        }

        $enabled   = !empty($availability['enabled']);
        $elementorOk = !empty($availability['elementor']);
        $reasons   = implode(' ', array_values(array_filter((array) ($availability['reasons'] ?? []), 'is_string')));

        if (!$enabled) {
            // The registry's own reason names the option, the CLI command
            // and the filter; Elementor's state is secondary until the
            // switch is on, and is mentioned only when it would block too.
            $how = 'The V4 atomic path is switched off on this site (it is opt-in, off by default). The site owner turns it on with `wp wpos-atomic enable`, by setting the option `'
                . \WPOS\Widget\Atomic::ENABLED_OPTION . '` to 1, or with the filter `'
                . \WPOS\Widget\Atomic::ENABLED_FILTER . '`. No V4 element is compiled for this widget until then.';

            return $elementorOk
                ? $how
                : $how . ' Switching it on will not be enough on its own: this site\'s Elementor cannot host V4 elements (its atomic module is off, or it is older than 4.0).';
        }

        if (!$elementorOk) {
            return 'The V4 atomic path is switched on for this site, but this site\'s Elementor cannot host V4 elements: '
                . ($reasons !== '' ? $reasons : 'its atomic (V4) elements are switched off (the e_atomic_elements experiment), or it is older than 4.0.')
                . ' No V4 element is compiled for this widget until Elementor can; there is nothing to enable on the WPOS side.';
        }

        return sprintf(
            'The V4 atomic path is on for this site, but no widget named "%s" was found to compile (it may have been renamed or deleted, or the widget table could not be read), so there is no V4 element for it.',
            $name
        );
    }

    /**
     * @param int $id Widget ID.
     * @param bool $active True to activate, false to deactivate.
     */
    #[McpTool(name: 'wpos_toggle_widget', description: 'Activate or deactivate a WPOS custom widget.')]
    public function toggleWidget(int $id, bool $active = true)
    {
        return RestBridge::post(self::V2 . "/widgets/{$id}/toggle", ['active' => $active]);
    }
}
