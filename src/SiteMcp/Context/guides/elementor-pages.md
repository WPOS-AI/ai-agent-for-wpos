# Elementor pages

**Deprecated.** The element-tree tools below are aliases of the engine's `el_*` tools
(`elementor_get_page_elements` → `el_get`, `elementor_add_element` / `elementor_remove_element` /
`wp_convert_page_to_elementor` → `el_apply`, `elementor_clear_page` → `el_push`); their results carry an
`el_deprecated` warning. Use the `el_*` tools and the `elementor-engine` guide instead. The WPOS widget
and design advice below still holds.

Use when `wpos_site_info.editor` is `elementor` or the page you are editing reports
`is_elementor: true`.

**Elementor 4.3 or newer?** When `wpos_site_info.elementor_native.available` is `true`, build with
the native V4 tools in the `elementor-native` guide (`elementor_build_composition`,
`elementor_manage_elements`) instead of the element-tree tools below; keep this guide for
older Elementor and for legacy V3 pages.

## The model

A page is a tree: **containers** (`elType: container`, flex or grid) hold **widgets**
(`elType: widget`, `widgetType: heading`, `button`, `ewb_<wpos widget>`, …) and other
containers. Each element has a short id, `settings`, and `elements` (children).

- `elementor_get_page_elements(page_id)` returns the tree with each element's `settings`;
  `flat:true` gives a list with depth and `parent_id`; `include_settings:false` is a cheap
  structure-only outline (ids, types, widget types).
- `elementor_add_element(page_id, widget_type, settings)` appends a **new full-width container
  holding one element** at the end of the page. It is the building block for sections.
- `elementor_remove_element(page_id, element_id)` removes an element and its children.
- `elementor_clear_page(page_id)` empties the page. A published or private page with live elements is
  refused (its draft cannot be empty, and emptying live would blank the public page).
- For anything positional (insert between sections, move, edit one setting in place) there is
  no single tool. Do the read-modify-write in ONE `wp_run_php` call (admin scope), on Elementor's
  own tree, so nothing you do not touch can be lost:
  `$doc = \Elementor\Plugin::$instance->documents->get($id); $tree = $doc->get_elements_data();`
  edit `$tree` (find the element by its id, change only what you mean to), then
  `$doc->save(['elements' => $tree]);`. Keep every setting you did not touch, and keep ids unique.
  Use `elementor_get_page_elements` to find the ids and see the current settings, not as the
  copy you save back: its elements are summaries (`type`, `children`), not Elementor's stored
  shape (`elType`, `elements`), and saving one would wipe the page. When you lack admin scope,
  rebuild a draft or unpublished page in order with `elementor_clear_page` + `elementor_add_element`,
  re-supplying every setting you read. For a published or private page, send the whole new layout
  with `el_push` (`base_hash` from `el_get`), check it, then `el_publish`: the live page keeps its
  elements until you publish.

## Creating a page

```
wp_create_page(title, status:"draft", elementor:true, template:"elementor_canvas")
```

- `elementor_canvas`: no theme header/footer (landing pages, full designs).
- `elementor_header_footer`: theme header/footer, full width content (inner pages).
- omit `template` for the theme's default page template.

## Building a section: two ways

**1. WPOS widget (preferred for anything designed).** One `elementor_add_element` per section
with `widget_type: "ewb_<name>"`. The widget owns its layout, CSS and copy; settings override
the control defaults. Check `wpos_list_widgets` first; create one with the `wpos-widgets` guide
when nothing fits. Seven well-made widgets beat seventy native elements.

**2. Native Elementor widgets.** Fine for simple inner pages. Common `widget_type` values and
their settings:

| widget_type | key settings |
|-------------|--------------|
| `heading` | `title`, `header_size` (h1…h6), `align` (left/center/right), `link.url` |
| `text-editor` | `editor` (HTML) |
| `button` | `text`, `link.url`, `align`, `size` (xs…xl) |
| `image` | `image.url`, `image.id`, `image_size`, `align`, `caption` |
| `icon-box` | `selected_icon.value` (e.g. `fas fa-check`), `title_text`, `description_text`, `link.url` |
| `icon-list` | `icon_list` (list of `{text, selected_icon:{value}, link:{url}}`) |
| `spacer` | `space.size` (px) |
| `divider` | `style`, `weight.size`, `width.size` |
| `video` | `video_type: youtube`, `youtube_url` |
| `html` | `html` |

Container settings worth knowing: `content_width` (`full`/`boxed`), `boxed_width.size`,
`flex_direction` (`row`/`column`), `flex_justify_content`, `flex_align_items`, `flex_gap`,
`padding`/`margin` (`{unit, top, right, bottom, left, isLinked}`), `background_background:
"classic"` + `background_color`, `min_height.size`.

Typography and colours use Elementor's control names (`title_color`, `typography_font_size`,
…); prefer setting them through a WPOS widget's CSS instead of per-element settings.

## Site-wide header and footer

`wp_get_site_header_footer` shows what is assigned. Build the header as its own Elementor page
(canvas template), then `wp_set_site_header(page_id, enabled:true, display_targets:"all")`.
Same for the footer. These render on every page that is not `elementor_canvas`.

For a designed 404, build a page (it can stay a draft) and `wp_set_404_page(page_id)`: every
missing URL renders it between the header and footer with status 404. `wp_clear_404_page` undoes it.

## Verify

After building: `elementor_get_page_elements` to confirm the tree, then fetch the page URL
(`wp_get_page` gives it) and check the HTML with `wp_rest_call GET` on `/wp/v2/pages/{id}`
(`content.rendered`) or ask the user to look. Elementor regenerates its CSS on first view;
no cache clearing is needed.

## Pitfalls

- Editing `content` of an Elementor page does nothing visible. Edit the tree.
- `elementor_add_element` always appends. Plan sections in order, top to bottom.
- Do not copy element ids between pages; ids must be unique within a page.
- A page created without `elementor:true` opens in Gutenberg. Use
  `wp_convert_page_to_elementor` to switch an existing page.
