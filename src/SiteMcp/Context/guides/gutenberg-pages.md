# Gutenberg (block editor) pages

Use when `wpos_site_info.editor` is `gutenberg` or the page reports `is_elementor: false` and
Elementor is not installed.

## The model

Page, blog post and custom post type content is block markup. The block tools take any post ID you
can edit (`id` is the post ID, not only a page ID); pass `post_type` (`post`, `page`, or a custom
type) to have the call refused if the ID is not that type. A blog post is edited exactly like a
page, and its draft or published status is left as it is. Custom types work when they are public and
publicly queryable. Templates, template parts, synced patterns, navigation, global styles, the
Elementor library and attachments are refused (not found), even for an administrator; a site owner
can opt a type in with the `wpos_gutenberg_block_post_types` filter. Reading a password-protected,
private, draft, pending, scheduled or trashed post needs permission to edit that post. The tools expose it as an array of blocks:

```json
{ "blockName": "core/heading", "attrs": { "level": 2, "textAlign": "center" },
  "innerHTML": "<h2 class=\"has-text-align-center\">Title</h2>", "innerBlocks": [] }
```

- `gutenberg_get_page_blocks(id)` parses the page. Each top-level block has an index.
- `gutenberg_set_page_blocks(id, blocks)` replaces the whole list. Fetch, edit, send back. Keep each
  block's `innerContent` and any `core/freeform` (classic content) entries as they came; a write that
  would not read back as the same blocks is refused with 422 and nothing is saved.
- `gutenberg_add_page_block(id, block, position)` inserts one block (appends by default).
- `gutenberg_remove_page_block(id, index)` removes a top-level block.
- `gutenberg_list_block_types(search)` lists the block types the editor knows, with attributes
  (and `source`/`selector` when a value lives in the HTML, not in `attrs`). Without `name` or
  `search` it answers a summary; pass `name` (and `include_children: true`) for one block in full.
- `gutenberg_validate_blocks(id)` checks saved blocks; `gutenberg_validate_blocks(blocks=…)` checks a
  draft list without saving. It never changes anything.
- `innerHTML` may be omitted for simple core blocks; the serializer fills a default. For
  anything with classes or nested markup, supply it: WordPress validates `innerHTML` against
  `attrs` on the next editor load and flags mismatches as "block recovery".

## Third-party blocks

Plugins such as PublishPress Blocks register many blocks (often the child blocks, e.g.
`advgb/accordion-item`, `advgb/tab`) only in JavaScript, or register server "stubs" whose attributes
do not match the editor. Each row of `gutenberg_list_block_types` says where it came from
(`registered_in`), how far to trust it (`schema_status`) and whether to check it (`verify_in_editor`);
`schema.incomplete_namespaces` names the plugins affected.

1. `gutenberg_list_block_types(name="advgb/accordions", include_children=true)`: the parent and its
   children in one call.
2. Build from `sample_markup` / `sample_with_children` when present: that is the block's own `save()`
   output, captured from the editor. Keep the HTML exactly; change only text and attributes the
   schema lists. Values with a `source` go in the HTML, not in `attrs`.
3. `gutenberg_validate_blocks(blocks=…)` (dry run), fix every lint, then `gutenberg_set_page_blocks`.
4. `gutenberg_validate_blocks(id)`. Never report the page as done while `status` is `invalid`; when
   it is `unverified` with third-party blocks, say the page is unverified and ask the user to open it in
   the editor once.

When a row is `client_only_unverified` (no editor snapshot yet), its attributes are unknown: the
snapshot is captured the next time an administrator opens the block editor.

## Layout blocks

- `core/group` (with `attrs.layout: {type:"constrained"}` for readable width, or
  `{type:"flex", justifyContent:"center"}`), `core/columns` › `core/column`, `core/cover`
  (background image/colour + overlay, `attrs.url`, `attrs.dimRatio`, `attrs.overlayColor`),
  `core/buttons` › `core/button`, `core/media-text`, `core/spacer` (`attrs.height`).
- `attrs.align: "full"` for edge-to-edge sections on block themes.
- Style through theme presets first: `attrs.backgroundColor`, `attrs.textColor`,
  `attrs.fontSize` use the theme's palette/size slugs (`wp_rest_call GET /wp/v2/global-styles/themes/{stylesheet}` or the theme.json). Fall back to `attrs.style.color.background` hex values.

## Designed sections, built from blocks

Build every design out of blocks, so the owner can edit it in the editor. **Do not use `core/html`
for layout or styling.** A section in `core/html` cannot be edited visually, gets no theme styles,
and is the first thing a site owner asks to have rebuilt. Use `core/html` only when the user
explicitly asks for raw HTML, or for an embed no block covers.

- **Sections.** Use `core/group` with `align: "full"` and `tagName: "section"`. Inner width comes
  from `layout`:
  - `{type:"constrained"}` for readable content;
  - `{type:"flex"}` for rows;
  - `{type:"grid", minimumColumnWidth:"16rem"}` for card grids that reflow on small screens, or
    `columnCount` for a fixed grid.

  `core/columns` stacks on mobile by default. Use `core/cover` for image or colour heroes with an
  overlay, and `core/media-text` for image beside text.
- **Gradients.** Use `attrs.gradient` (a theme gradient slug) or `attrs.style.color.gradient` (any
  CSS gradient) on a group, cover or button.
- **Cards.**
  - `attrs.style.border` sets radius, width and colour.
  - `attrs.style.shadow` takes a preset (`"var:preset|shadow|natural"`) or a CSS shadow.
  - `attrs.style.spacing.padding` sets padding.
- **Type.** Use the theme's `attrs.fontFamily` and `attrs.fontSize` slugs. For a font the theme
  lacks, install it through the Font Library (`wp_rest_call POST /wp/v2/font-families`), then use
  its slug.
- **What block settings cannot express** (backdrop blur, hover lifts, keyframe animation):
  - **WordPress 7.0+:** use per-block custom CSS, `attrs.style.css`. Plain declarations style the
    block itself, and `&` targets inside it, for example:

    ```
    "style": {"css": "backdrop-filter: blur(12px); & h3 { letter-spacing: .02em } &:hover { transform: translateY(-2px) }"}
    ```

    WordPress scopes the CSS to that one block when it renders. Saved markup does not change, so
    it cannot cause a block-validation error. `core/html` and classic blocks do not support it.
  - **Earlier versions:** give the block a `className` and add the CSS to the global styles post's
    `styles.css` (`wp_rest_call POST /wp/v2/global-styles/{id}`), or to a CSS snippet (`site-ops`
    guide).
- **Responsive values.**
  - **WordPress 7.1+:** `attrs.style` also takes `@tablet` and `@mobile` keys, holding the same
    style structure, for example `{"spacing": {...}, "@mobile": {"spacing": {...}}}`.
  - **Earlier versions:** rely on columns stacking, responsive grids, fluid font sizes and
    `clamp()` in custom CSS.

Convert a page to Elementor (`wp_convert_page_to_elementor`) only when the user asks for it.

On a block theme the page shows the theme header and footer. Hide them for a landing page with
a CSS snippet (`site-ops` guide, `wp_head` hook) scoped to `body.page-id-{id}`.

## Verify

`gutenberg_get_page_blocks` after writing, then `wp_get_page` for the URL. A block that failed
validation still renders, but the editor will show a recovery prompt; when in doubt fetch
`/wp/v2/pages/{id}?context=edit` and check `content.raw` parses cleanly.
