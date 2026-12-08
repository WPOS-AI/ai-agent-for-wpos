<?php
/**
 * Elementor 4.3+ native abilities as first-class tools: DEPRECATED aliases.
 *
 * Every tool here kept its name, parameters and description, and is now an
 * alias of the WPOS Elementor Engine (spec/elementor-engine/09 §3): it runs
 * the matching el_* tool (el_status, el_build, el_settings, el_publish,
 * el_preview) or el_ability with the ability input it always sent (see
 * ElementorAliases::v4Call), under that tool's scope, and its result is the
 * engine's with an el_deprecated warning naming the replacement. Engine
 * refusals are isError results carrying the engine's error envelope (07).
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

final class ElementorAbilityTools
{
    // ------------------------------------------------------------ discovery

    /**
     * Whether this site has Elementor's native abilities, how WPOS reaches them, whether the Atomic Editor is on, and which abilities exist.
     */
    #[McpTool(
        name: 'elementor_capabilities',
        description: 'Check whether this site has Elementor 4.3+ native abilities (V4 atomic builder): version, how they are reached (access), Atomic Editor state, Elementor\'s own MCP setting (informational, not needed), blockers, and every elementor/* ability with the scope it needs (Pro 4.3 adds list-site-parts and manage-site-parts). Call before the other elementor_* V4 tools.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function capabilities()
    {
        return ElementorAliases::v4('elementor_capabilities', []);
    }

    /**
     * @param bool $summary true returns {widgets:[{type,description}]} for discovery; false returns every widget's full JSON schema (large).
     */
    #[McpTool(
        name: 'elementor_list_widget_schemas',
        description: 'List the V4 widget types elementor_build_composition can place (e-flexbox, e-grid, e-heading, e-paragraph, e-image, e-button, e-tabs, e-accordion, e-background-video, e-form, e-collection-loop, ...). Start with summary:true, then elementor_get_widget_schema per type you use.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listWidgetSchemas(bool $summary = true)
    {
        return ElementorAliases::v4('elementor_list_widget_schemas', compact('summary'));
    }

    /**
     * @param string $widget_type A type from elementor_list_widget_schemas, e.g. "e-heading".
     */
    #[McpTool(
        name: 'elementor_get_widget_schema',
        description: 'JSON schema of one V4 widget type\'s settings (element_config keys, allowed inline HTML, link shape, dynamic-tag binding) plus llm_guidance: default styles, whether it can have children, required children.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getWidgetSchema(string $widget_type)
    {
        return ElementorAliases::v4('elementor_get_widget_schema', compact('widget_type'));
    }

    /**
     * @param string|null $uri Resource URI. Omit to list every available URI.
     */
    #[McpTool(
        name: 'elementor_read_resource',
        description: 'Read Elementor design context before styling: elementor://global-variables (design tokens, reference in CSS as var(--label)), elementor://global-classes (reusable classes by label, highest priority first), elementor://style/best-practices, elementor://wordpress/best-practices (site parts, dynamic tags), elementor://interactions/schema, elementor://variables/tools/manage-global-variable-guide. Omit uri to list them.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function readResource(?string $uri = null)
    {
        return ElementorAliases::v4('elementor_read_resource', compact('uri'));
    }

    /**
     * @param int $post_id The Elementor document (page, post, template).
     * @param string|null $element_id Only the subtree rooted at this element.
     * @param bool $include_content With element_id: also return each V4 node's settings, styles as CSS, interactions, rendered tag and default styles.
     */
    #[McpTool(
        name: 'elementor_get_page_structure',
        description: 'Element tree of an Elementor document. Nodes carry id, elType, widgetType and version (4 = atomic, editable by these tools; 3 = legacy, read-only here). Use the ids with elementor_manage_elements and as parent_id for elementor_build_composition.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPageStructure(int $post_id, ?string $element_id = null, bool $include_content = false)
    {
        return ElementorAliases::v4('elementor_get_page_structure', compact('post_id', 'element_id', 'include_content'));
    }

    // ------------------------------------------------------------- building

    /**
     * @param int $post_id Document to build into (wp_create_page with elementor:true makes one).
     * @param string $xml_structure XML skeleton of widget tags, each with a unique configuration-id and nothing else: <e-flexbox configuration-id="hero"><e-heading configuration-id="title"></e-heading></e-flexbox>. Raw XML string, no CDATA or fences.
     * @param array<string,mixed>|null $element_config Map configuration-id → widget settings from elementor_get_widget_schema, e.g. {"title":{"tag":"h1","title":"Hello <strong>there</strong>"}}. For <e-component/> leaves: {component_id, overrides?}.
     * @param array<string,string>|null $style Map configuration-id → plain CSS: "padding: 6rem 4rem; color: #111; &:hover { color: #000; } @media(--mobile) { padding: 2rem; }". Variables by label: var(--label). No fixed heights; let flex size things.
     * @param array<string,array<int,string>>|null $classes Map configuration-id → existing global class labels to attach (create them first with elementor_manage_classes).
     * @param array<string,array<int,array<string,mixed>>>|null $interactions Map configuration-id → interaction items in the shape of elementor://interactions/schema.
     * @param string|null $parent_id Container element id to insert under; omit for the document root.
     * @param string $mode "append" (default) or "replace_children" to clear parent_id's children first.
     * @param bool $dry_run Validate and return the resolved tree without saving.
     */
    #[McpTool(
        name: 'elementor_build_composition',
        description: 'Build a section or a whole page as native Elementor V4 structure in one call: an XML skeleton plus parallel maps of settings, CSS and classes keyed by configuration-id. Saved as an autosave draft (publish with elementor_publish_document). Returns root element ids, resolved_xml with real ids, warnings and the edit URL. Read elementor://global-variables and elementor://global-classes first; dry_run:true when unsure.'
    )]
    public function buildComposition(
        int $post_id,
        string $xml_structure,
        #[Schema(type: 'object')] ?array $element_config = null,
        #[Schema(type: 'object')] ?array $style = null,
        #[Schema(type: 'object')] ?array $classes = null,
        #[Schema(type: 'object')] ?array $interactions = null,
        ?string $parent_id = null,
        string $mode = 'append',
        bool $dry_run = false
    ) {
        return ElementorAliases::v4('elementor_build_composition', compact('post_id', 'xml_structure', 'element_config', 'style', 'classes', 'interactions', 'parent_id', 'mode', 'dry_run'));
    }

    /**
     * @param int $post_id The document.
     * @param array<int,array<string,mixed>> $operations 1–50 operations applied in order, saved once. Each: {"action":"update|delete|move|duplicate","element_id":"..."} plus for update: settings (partial, null removes a key), style (CSS string, supports &:hover and @media(--mobile)), style_apply_mode "patch"|"replace", classes (labels), interactions; for move: new_parent_id ("document" for root), index.
     */
    #[McpTool(
        name: 'elementor_manage_elements',
        description: 'Surgical edits on existing V4 elements: update settings/CSS/classes, delete, move, duplicate, in bulk. Use ids from elementor_get_page_structure or the resolved_xml of your last elementor_build_composition. Partial success is reported per operation.'
    )]
    public function manageElements(int $post_id, array $operations)
    {
        return ElementorAliases::v4('elementor_manage_elements', compact('post_id', 'operations'));
    }

    // -------------------------------------------------------- design system

    /**
     * @param array<int,array<string,mixed>> $operations 1–50 operations: {"action":"create","label":"card","css":"padding: 2rem; border-radius: 12px; &:hover { box-shadow: 0 8px 24px rgba(0,0,0,.1); }"} | {"action":"update","id":"...","css":"...","mode":"patch|replace"} | {"action":"delete","id":"..."}.
     */
    #[McpTool(
        name: 'elementor_manage_classes',
        description: 'Create, update or delete V4 global CSS classes on the active kit from raw CSS. Read elementor://global-classes first to reuse what exists; attach classes to elements by label via elementor_build_composition classes or elementor_manage_elements.'
    )]
    public function manageClasses(array $operations)
    {
        return ElementorAliases::v4('elementor_manage_classes', compact('operations'));
    }

    /**
     * @param array<int,array<string,mixed>>|null $moves Sequential moves: {"id":"<class id>","position":"before|after|start|end","ref":"<class id when before/after>"}.
     * @param array<int,string>|null $order Complete or partial priority order of class ids; omitted classes keep their relative order after it.
     */
    #[McpTool(
        name: 'elementor_reorder_classes',
        description: 'Change global class priority: earlier classes win when two set the same property. Pass moves or a full order (ids from elementor://global-classes).'
    )]
    public function reorderClasses(?array $moves = null, ?array $order = null)
    {
        return ElementorAliases::v4('elementor_reorder_classes', compact('moves', 'order'));
    }

    /**
     * @param array<int,array<string,mixed>> $operations 1–50 operations: {"action":"create","type":"global-color-variable|global-font-variable|global-size-variable|global-custom-size-variable","label":"brand","value":"#0f172a"} | {"action":"update","id":"...","label":"...","value":"..."} | {"action":"delete","id":"..."}.
     */
    #[McpTool(
        name: 'elementor_manage_variables',
        description: 'Create, update or delete V4 global variables (design tokens: colors, fonts, sizes) on the active kit. Reference them in any CSS as var(--label). Read elementor://global-variables first; the guide resource explains value rules.'
    )]
    public function manageVariables(array $operations)
    {
        return ElementorAliases::v4('elementor_manage_variables', compact('operations'));
    }

    /**
     * @param array<int,array<string,mixed>> $operations Operations: {"action":"update","tag":"h2","css":"font-size: 2rem; @media(--mobile) { font-size: 1.5rem; }","mode":"patch|replace"} | {"action":"delete","tag":"p"}. Tags: h1..h6, p, a, button, div, section, article, aside, header, footer, nav, main, ...
     */
    #[McpTool(
        name: 'elementor_manage_default_styles',
        description: 'Set site-wide default styles per HTML tag (the Design System → Default Styles tab in Elementor 4.3). Every V4 element rendering that tag inherits them, beneath classes and local styles.'
    )]
    public function manageDefaultStyles(array $operations)
    {
        return ElementorAliases::v4('elementor_manage_default_styles', compact('operations'));
    }

    /**
     * @param string $tag HTML wrapper tag, e.g. "h2", "p", "a", "button", "section".
     */
    #[McpTool(
        name: 'elementor_get_default_styles',
        description: 'The active kit\'s site-wide default CSS for one HTML tag, as the frontend renders it (breakpoints and pseudo-states included).',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getDefaultStyles(string $tag)
    {
        return ElementorAliases::v4('elementor_get_default_styles', compact('tag'));
    }

    // ----------------------------------------------------------- components

    /**
     * @param array<int,int>|null $component_ids Fetch full detail (overridable props) for these ids; omit to list all.
     */
    #[McpTool(
        name: 'elementor_list_components',
        description: 'Reusable Elementor components on this site and what the current licence allows (create, edit, place). Place one in a composition with <e-component configuration-id="x"/> and element_config {"x":{"component_id":123,"overrides":{...}}}.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listComponents(?array $component_ids = null)
    {
        return ElementorAliases::v4('elementor_list_components', compact('component_ids'));
    }

    /**
     * @param string $action create, update, rename, archive or publish.
     * @param string|null $title create: the title; rename: the new title.
     * @param string|null $xml_structure create/update: XML skeleton as in elementor_build_composition (mutually exclusive with source_post_id).
     * @param array<string,mixed>|null $element_config As in elementor_build_composition.
     * @param array<string,string>|null $style As in elementor_build_composition.
     * @param array<string,array<int,string>>|null $classes As in elementor_build_composition.
     * @param array<string,mixed>|null $overridable_props Which props instances may override, keyed as the ability documents.
     * @param int|null $source_post_id create: copy an existing element subtree from this post (with element_id).
     * @param string|null $element_id create: the element to copy from source_post_id.
     * @param int|null $component_id update/rename/publish: the target component.
     * @param array<int,int>|null $component_ids archive: the targets.
     * @param string|null $publish_status "publish" (default) or "draft".
     */
    #[McpTool(
        name: 'elementor_manage_component',
        description: 'Create, update, rename, archive or publish a reusable Elementor component from an XML composition or from an existing element subtree. Creating, renaming and archiving need an active Elementor Pro licence; the ability reports insufficient_permissions otherwise.'
    )]
    public function manageComponent(
        string $action,
        ?string $title = null,
        ?string $xml_structure = null,
        #[Schema(type: 'object')] ?array $element_config = null,
        #[Schema(type: 'object')] ?array $style = null,
        #[Schema(type: 'object')] ?array $classes = null,
        #[Schema(type: 'object')] ?array $overridable_props = null,
        ?int $source_post_id = null,
        ?string $element_id = null,
        ?int $component_id = null,
        ?array $component_ids = null,
        ?string $publish_status = null
    ) {
        return ElementorAliases::v4('elementor_manage_component', compact('action', 'title', 'xml_structure', 'element_config', 'style', 'classes', 'overridable_props', 'source_post_id', 'element_id', 'component_id', 'component_ids', 'publish_status'));
    }

    // ------------------------------------------------------------ documents

    /**
     * @param int $post_id The document.
     * @param array<string,mixed> $settings Partial document settings merged into the existing ones (page layout, title visibility, custom settings).
     */
    #[McpTool(
        name: 'elementor_update_page_settings',
        description: 'Change Elementor document-level settings for a page or template; only the keys you pass change.'
    )]
    public function updatePageSettings(int $post_id, #[Schema(type: 'object')] array $settings)
    {
        return ElementorAliases::v4('elementor_update_page_settings', compact('post_id', 'settings'));
    }

    /**
     * @param int $post_id The document to publish.
     */
    #[McpTool(
        name: 'elementor_publish_document',
        description: 'Publish an Elementor document so staged edits go live. Builds and edits on a published page sit in an autosave until this runs; a draft page becomes public. Idempotent.'
    )]
    public function publishDocument(int $post_id)
    {
        return ElementorAliases::v4('elementor_publish_document', compact('post_id'));
    }

    /**
     * @param int $post_id The document to snapshot.
     */
    #[McpTool(
        name: 'elementor_create_preview_link',
        description: 'Mint a short-lived anonymous URL that renders the document\'s current (unpublished) Elementor content, for checking your own work with a fetch or screenshot. Do not hand this URL to people; give them edit_url instead.'
    )]
    public function createPreviewLink(int $post_id)
    {
        return ElementorAliases::v4('elementor_create_preview_link', compact('post_id'));
    }

    /**
     * @param string|null $search Keyword matched against attachment title and filename.
     * @param string $type all, image, svg or video.
     * @param int $page Page number.
     * @param int $per_page Page size (max 50).
     */
    #[McpTool(
        name: 'elementor_list_assets',
        description: 'Media Library images, SVGs and videos to reference by attachment id in e-image, e-svg, e-self-hosted-video and e-background-video settings.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listAssets(?string $search = null, string $type = 'all', int $page = 1, int $per_page = 20)
    {
        return ElementorAliases::v4('elementor_list_assets', compact('search', 'type', 'page', 'per_page'));
    }
}
