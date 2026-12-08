# Elementor 4.3+ native building

**Deprecated.** The `elementor_*` tools below are aliases of the engine's `el_*` tools; their results
carry an `el_deprecated` warning naming the replacement. Build with the `el_*` tools (guide
`elementor-engine`): `el_build` with `format: xml` for V4, `el_apply` for edits, `el_publish` to go live,
`el_ability` for any other Elementor ability. This guide stays for reading older transcripts.

Use when `wpos_site_info.elementor_native.available` is `true` (Elementor 4.3 or newer on
WordPress 6.9 or newer). It replaces the element-tree tools in the `elementor-pages` guide
for everything V4: what you build here opens and edits in the Elementor editor exactly as if
a designer had made it, with Elementor's own validation, autosave staging and conflict guard.

## The model

Elementor 4.3 ships its editor as abilities. WPOS reaches them in Elementor's own ability registry
and runs them in-process, as the administrator, under your token's scope. Elementor's "Elementor
MCP" setting does not matter: it only decides whether Elementor also registers them with WordPress
and serves its own MCP server. There is no second connection and no application password involved.
V4 building needs the Atomic Editor on (`elementor_capabilities` says so in `blockers`); do not
turn it on yourself, it changes the editor for every user: ask the site owner.

A V4 page is a tree of **atomic elements**: `e-flexbox` / `e-grid` / `e-div-block` containers
holding `e-heading`, `e-paragraph`, `e-image`, `e-svg`, `e-button`, `e-youtube`,
`e-self-hosted-video`, `e-divider`, compound elements (`e-tabs`, `e-accordion`,
`e-background-video`, `e-form`, `e-collection-loop`) and `<e-component/>` instances.
Styling is plain CSS that Elementor converts into native atomic styles: `&:hover`,
`&:focus`, `&:active` nesting and `@media(--mobile)` / `@media(--tablet)` blocks. Design tokens
are **global variables** (`var(--label)`); reusable styles are **global classes** (by label).

## Workflow

1. `elementor_capabilities` — version, Atomic Editor on or off, blockers, abilities present.
2. `elementor_read_resource` for `elementor://global-variables`, `elementor://global-classes`
   and `elementor://style/best-practices`. Reuse before you invent.
3. `elementor_list_widget_schemas` (`summary:true`), then `elementor_get_widget_schema` for
   each type you will place. The schema is the `element_config` contract; `llm_guidance`
   carries default styles and required children.
4. Tokens and classes first: `elementor_manage_variables`, `elementor_manage_classes`.
5. `elementor_build_composition(post_id, xml_structure, element_config, style, classes)`.
   - XML: widget tags with a unique `configuration-id` each and nothing else. Nest containers.
   - `element_config`: configuration-id → settings from the schema. Inline HTML is allowed in
     text (`<strong>`, `<em>`, `<a>`, `<span>`, `<br>` …).
   - `style`: configuration-id → CSS string. No fixed heights; let flex and content size things.
   - `mode: replace_children` with `parent_id` to redesign a container in place.
   - `dry_run: true` validates and returns the resolved tree without saving.
   - The reply's `resolved_xml` carries the real element ids. Use those, never older ones.
6. `elementor_manage_elements` for follow-ups: update settings/CSS/classes, delete, move,
   duplicate, up to 50 operations saved once.
7. `elementor_create_preview_link` and fetch the URL to check the render (never share that
   URL; share `edit_url`). `elementor_publish_document` to go live.

Everything before publish is a draft or an autosave revision. Builds on an already published
page do not change what visitors see until you publish.

## Pages and documents

- New page: `wp_create_page(title, elementor:true)`; use `template:"elementor_canvas"` for a
  blank canvas or `elementor_header_footer` for theme header and footer.
- `elementor_get_page_structure(post_id)` shows the tree. Nodes with `version: 3` are legacy
  widgets: they render, but only V4 nodes accept these tools. Rebuild a V3 section with
  `elementor_build_composition` if it must change.
- `elementor_update_page_settings` for document settings (layout, title visibility).
- Site-wide defaults per HTML tag: `elementor_manage_default_styles` / `elementor_get_default_styles`.
- Components: `elementor_list_components`, `elementor_manage_component`; place with
  `<e-component configuration-id="x"/>` and `element_config {"x": {"component_id": 12}}`.

## Elementor Pro

Pro 4.3 adds two abilities to the same registry: `elementor/list-site-parts` and
`elementor/manage-site-parts` (headers, footers, singles, archives with display conditions).
They have no typed tool yet; `elementor_capabilities` lists them and `wp_run_ability(name, input)`
runs them. Scopes: reads and resources need read; build-composition, manage-elements,
create-preview-link, publish-document and update-page-settings need write; kit-level abilities
(classes, variables, default styles, components, site parts) and create-page need admin. Read `elementor://wordpress/best-practices`
for how site parts and dynamic tags are meant to be used.

## Traps (each one cost a real run its context)

- **Template first.** A new page on the default template puts your sections in the theme's narrow
  content column under a page title. Create it with `template:"elementor_canvas"` (landing pages)
  or `"elementor_header_footer"` (site pages) before you design anything.
- **Build on a draft, section by section.** One `elementor_build_composition` per section appended
  to a root wrapper (`flex-direction: column; padding: 0px; gap: 0px; width: 100%`). Keep the
  `configuration-id → id` pairs from each `resolved_xml`; do not re-read the page to find what you
  just made, and never read a whole page with `include_content:true`.
- **Staging.** On a published page every build and edit is a staged autosave: the live page does
  not change, and reads (`elementor_get_page_structure`, the preview link) show the published tree
  and its ids while writes use the staged tree. A read says so in `staged_edits_notice`.
  `elementor_publish_document` merges the staged edits (Elementor 4.3.4+ itself; WPOS on older
  releases); `promoted_staged_edits: true` means the staged tree is now live. If a read and a write disagree
  about an id, publish; do not rebuild, and never set a live page back to draft. WPOS also keeps the
  page template through staged edits and rebuilds the page's stylesheet after every write; you do
  not need to re-apply the template or clear Elementor's cache.
- **Fonts.** One family name only: `font-family: JetBrains Mono;` works and the Google Font is
  enqueued. A stack (`ui-monospace, Menlo, monospace`) is stored as one quoted string, which is
  invalid CSS and falls back silently. For body text set no font-family.
- **Variables by label.** `var(--brand-ink)`, never `var(--e-gv-…)`. Font variables take one
  Google Font name; size variables need Pro.
- **Defaults to override.** `e-flexbox` is `row` with `padding: 10px`; `e-button` is `#375EFB`
  with 2px radius; `e-grid` needs `grid-template-columns` and `grid-template-rows: auto`;
  `e-div-block` has `min-width: 30px`, so set `min-width: 0px` on a thin rule or bar.
- **One-side borders: three longhands, never `border-top:`.** `border-top: 2px solid #c9a24b` keeps
  the width and silently drops the style and colour, so it renders as nothing, with no warning. Write
  `border-width: 2px 0px 0px 0px; border-style: solid; border-color: #c9a24b;` (top right bottom
  left). Uniform `border: 1px solid …` is fine, and so is `box-shadow: inset 0px 2px 0px 0px #c9a24b`.
  Do not build divider elements to work around this.
- **No child selectors.** Only `&:hover`, `&:focus`, `&:active` and the `@media(--…)` blocks convert.
  `& em {…}`, `& a {…}`, `& > *` are dropped with no warning. To colour part of a heading, make it
  its own element, or accept the inline `<em>`/`<strong>` as it renders.
- **Judge a render once, with a fresh link.** A preview link is pinned to the snapshot it was made
  from: after any edit call `elementor_create_preview_link` again. If a section you just built looks
  unstyled, read its stored styles before rewriting it; do not start swapping CSS properties on the
  strength of one screenshot.
- **Settings come from the schema only.** Unknown keys are skipped with a warning or, like
  `_cssid`, stored and never rendered. Atomic elements have no anchor id: do not link to `#section`.
- **`replace_children` reassigns every id** under the parent. Use it on one section, not the root.
- **Read `warnings`** on every result, and if you cannot open the preview link in a browser, say
  you verified structure only. Do not claim the page looks right.

## Refusals you will meet

- `elementor_v4_required`: the Atomic Editor is off. Ask the owner to enable it under
  Elementor → Settings → Atomic Editor; only page-level abilities work until then.
- HTTP 409 `elementor_editor_unsaved_changes`: someone has the page open in the editor with
  unsaved work. Ask them to save or discard, then retry.
- `insufficient_permissions` on components: the licence tier does not allow that action.
- On a site without the abilities every `elementor_*` V4 tool answers with the reason and the
  legacy tools to use instead.
