# WPOS widgets: reusable, editable design

A WPOS widget is a custom Elementor widget stored in the plugin: a Twig template, scoped CSS,
optional JS, and a list of controls the site owner can edit in Elementor's panel. It renders as
`widget_type: "ewb_<name>"`. Build widgets when a design needs more than native blocks give,
and whenever the same section will be used more than once.

## Reuse before you create

`wpos_list_widgets` (then `wpos_get_widget(id)`) shows what exists. Prefer adjusting an existing
widget's defaults or controls over creating a near-duplicate. Keep names stable: pages
reference widgets by name.

## Create

`wpos_create_widget(name, title, html_template, css_template, controls, js_template, icon)`
(or `wp_rest_call POST /wpcursor-ewb/v2/widgets`). Names are snake_case (single underscores) and
unique; control and field names are plain identifiers.

**Controls** are a list of sections, each with controls:

```json
[{"type":"section","name":"content","label":"Content","tab":"content","controls":[
  {"type":"text","name":"title","label":"Title","default":"Hello"},
  {"type":"textarea","name":"text","label":"Text","default":"…"},
  {"type":"url","name":"link","label":"Link","default":"#"},
  {"type":"select","name":"tone","label":"Tone","options":{"a":"Teal","b":"Violet"},"default":"a"},
  {"type":"image","name":"photo","label":"Photo"},
  {"type":"repeater","name":"items","label":"Items","title_field":"{{{ title }}}",
   "fields":[{"type":"text","name":"title","label":"Title"},{"type":"textarea","name":"text","label":"Text"}],
   "default":[{"title":"One","text":"…"}]}
]}]
```

Control types: `text textarea wysiwyg number select switcher choose color url image media
gallery icon slider dimensions repeater heading divider code`. Put the **real content in
defaults**: the page then needs no per-element settings, and the owner edits copy in the panel.

**Template** (Twig, `html_template`):

- Values: `{{ settings.title }}`, `{{ settings.text|default('…') }}`; `url` and `image`
  controls (and `link`, `media`, and each image of a `gallery`) print as their URL (`{{ settings.link|esc_url }}`) and also expose their parts
  (`settings.link.url`, `settings.photo.id`, `settings.link.is_external`); an empty one is
  `is empty` and takes `|default('#')`.
- Repeaters: `{% for item in settings.items %}{{ item.title }}{% endfor %}`, `loop.index`. When
  the atomic path is on (see Place below), a repeater of more than one field is compiled to
  child elements, and its
  `loop.index` becomes a CSS counter, which still renders as a plain number and stays correct
  after a row is duplicated or reordered. For that, print it once, as the first or last content
  of an element with a class of its own: `<span class="num">{{ loop.index }}.</span>`. Anything
  a lone row cannot know — `loop.first`/`last`/`length`, a second `loop.index`,
  `{% if settings.items %}` around the list, a widget-level value like `settings.accent` read
  inside a row, a class set conditionally on the row's root — keeps the repeater a settings list instead;
  `atomic_warnings` says which and why, and it renders correctly either way.
- Allowed tags: `if for set`. Allowed filters include `default upper lower trim join split
  length replace slice first last nl2br striptags esc_html esc_attr esc_url date json_encode`.
  Anything outside that list (`truncate`, `wpautop`, `raw`, `map`, …) is refused by the
  classic renderer too. WPOS's helper functions and `esc_js` (`icon()`, `image()`,
  `get_permalink()`, …) work in the classic widget but keep it from getting a V4 element:
  Elementor's own Twig does not have them. `atomic_blocked_by` names the one used.
- A `{{ }}` value inside an iframe `srcdoc` attribute, or in the value of an attribute whose name
  is pieced together by Twig (`src{{ x }}="…"`, `src{% if %}doc{% endif %}="…"`), also keeps a
  widget from getting a V4 element; the classic widget renders it. Fixed `srcdoc` text is fine.
  So does a `{{ }}` value inside a `<script>` or `<style>` within `<svg>` or `<math>` (the browser
  decodes entities there); keep scripts and styles outside the svg element. SVG attributes and
  text are fine.
  A tag name from a setting (`<{{ settings.tag }}>`) renders only ordinary elements (headings,
  `div`, `p`, …; anything else becomes `div`); `<h{{ settings.level }}>` takes digits only.
- Autoescape is **on**: every value is escaped for the place it is printed (text, attribute,
  URL, `<style>`, `<script>`); the `raw` filter is **not allowed** and not needed. A `wysiwyg`
  control, or a `text`/`textarea` whose **default** carries HTML, prints as sanitised markup
  (`wp_kses_post`, so `<script>` and `on…` attributes are dropped); the value of any other
  control shows its tags as text. Do not build markup inside Twig strings (`{% set x = '<b>' ~ … %}`):
  it is escaped like any other value.
- Never write `{#` anywhere (Twig comment opener). Inside CSS, `@media (…){` must be followed
  by a newline before `#{{ uc_id }}`.

**CSS** (`css_template`): every selector must start with `#{{ uc_id }}` (the widget instance
id), including selectors inside `@media`. `:root` and keyframe steps are exempt. Load fonts
with a `<link>` in the template of the first widget on the page, not with `@import`.

**JS** (`js_template`): optional; scope queries to `document.getElementById('{{ uc_id }}')`.

## Update

- `wpos_update_widget_code(id, html, css, js)` replaces templates (each validated).
- `wp_rest_call PUT /wpcursor-ewb/v2/widgets/{id}/controls` with `{controls: [...]}` replaces controls.
- `wpos_toggle_widget(id, active)` hides a widget from the editor without deleting it.
- Every save keeps a revision: `GET /wpcursor-ewb/v2/widgets/{id}/revisions`,
  `POST …/rollback`.

## Test before placing

`wpos_test_render_widget` (or `wp_rest_call POST /wpcursor-ewb/v2/widgets/{id}/test-render`; the
old `/debug/widget/{id}/test-render` needs admin scope) renders the widget with its
defaults and returns the HTML or the error (`Filter "raw" is not allowed`, `CSS Template
Error`, a missing setting). A widget that errors renders **empty** on the page, with no
visible message, so test every new or edited widget.

## Place

Every widget has a classic Elementor type, `ewb_<name>`, placed with
`el_apply` with one `add` of `{elType: "widget", widgetType: "ewb_<name>"}` inside a container (the
older `elementor_add_element(page_id, "ewb_<name>")` is a deprecated alias that appends it in its own container at
the end of the page); pass `settings` only to override defaults on that instance. It works on
every Elementor this plugin supports and keeps every control editable in the classic panel.

**The V4 element is opt-in.** When the site owner has turned the atomic path on (`wp
wpos-atomic enable`; it is **off by default**), each widget is also compiled to a native V4
atomic element named `ewb-<name-with-dashes>`. Placed through `elementor_build_composition` it
nests inside V4 containers, takes CSS from the `style` map, answers `elementor_manage_elements`,
and `elementor_list_widget_schemas` / `elementor_get_widget_schema` list it like any native
widget. That needs Elementor 4.3+ on WordPress 6.9+ with the Atomic Editor on
(`elementor_capabilities` reports `available` and `atomic_editor_active`).

**Read the response, not the version.** `wpos_create_widget` and `wpos_update_widget_code` both
end with `next`, which already says which type to place and how. The keys behind it:

- `atomic_ready: true` — placing `atomic_type` through `elementor_build_composition` works and
  gives you the widget as just saved. Put it in the XML skeleton like any other V4 widget,
  nested wherever it belongs; its controls are in `element_config` under the same names as the
  WPOS controls.

  ```xml
  <e-flexbox configuration-id="hero">
    <e-heading configuration-id="title"/>
    <ewb-pricing-table configuration-id="pricing"/>
  </e-flexbox>
  ```

- `atomic_ready: false` — do **not** call `elementor_build_composition` for it; place the
  classic type with `elementor_add_element` unless `next` says otherwise. `atomic_blocked_by`
  lists every reason, in the order to act on them:
  - the atomic path is off for the site (no `atomic_type` at all — nothing to enable from
    here; the owner runs `wp wpos-atomic enable`), or Elementor's Atomic Editor is off;
  - the widget is **inactive**: nothing of it is registered in Elementor, so no type can be
    placed — `wpos_toggle_widget(id, true)` first;
  - the compile is blocked by something the compiler cannot express: a data source, a control
    type with no V4 prop that the template uses (`media`, `gallery`, `icon`, `dimensions`,
    `choose`, `code`), a WPOS helper function or `esc_js` in the template, a widget name that is
    not plain snake_case, or an Elementor older than the classes it needs;
  - **Elementor's abilities are not available** (Elementor 4.0–4.2 with the Atomic Editor on,
    or 4.3 on WordPress before 6.9): the element compiled and appears under V4 Elements in the
    editor, but `elementor_build_composition` and `elementor_manage_elements` fail on this
    site, so through these tools only the classic type can be placed.
- `atomic_serving_previous_version: true` (with `atomic_ready: false`) — the latest edit did
  not compile for V4 (`atomic_blocked_by` says why) and the V4 type is still serving the compile
  from before it. Elements already placed keep rendering that older version until an edit that
  compiles is saved — unless it was built before URL checking: then they show a safe placeholder
  instead, and their saved content is kept (`next` says which). Either fix the template so it compiles, or place the classic type, which
  renders the edit now; never place the V4 type expecting the edit.
- `atomic_panel_uneditable` (with `atomic_ready: true`) — controls the V4 panel has no control
  for: a multi-field repeater that stayed a settings list, a `slider`, a one-field repeater of
  a non-text type, and a compound repeater's rows (those are edited, duplicated or removed as
  child elements, not from a list). You can still set them through `element_config` and
  `elementor_manage_elements`, but the site owner cannot change them from the editor panel.
  `atomic_panel_note` explains; `next` puts the choice to you: if the owner will edit those
  in the panel, place the classic type; otherwise the V4 element.
- `atomic_child_type` — the widget compounded (below): nest that child type for rows.
- `atomic_warnings` — informational: a repeater that stayed a settings list and why, or the
  previous-version notice above. Nothing to fix before placing.

**A repeater of more than one field is a child element, not a setting.** Elementor's V4 panel
has no control for a multi-field repeater, so the compiler turns one into a real child element
type instead — the response names it in `atomic_child_type` when this happened. Nest it
directly in the XML, one child tag per row, each row's fields in `element_config` under its own
`configuration-id`:

```xml
<ewb-mcp-steps configuration-id="steps">
  <ewb-mcp-steps--items-item configuration-id="s1"/>
  <ewb-mcp-steps--items-item configuration-id="s2"/>
</ewb-mcp-steps>
```

```json
{"steps": {"kicker": "How it works"}, "s1": {"title": "Mint a token", "text": "…"}, "s2": {...}}
```

Each row is then its own element: `elementor_manage_elements` updates, deletes, moves or
duplicates one without touching the others, and `elementor_get_page_structure` shows the parent
with its rows as children. A repeater of exactly one field keeps the ordinary settings-list
shape instead (`element_config: {"widget": {"items": [{"label": "..."}]}}`) — only multi-field
repeaters compound. There is no "+ Add item" panel button yet for the compound kind; add a row
by nesting another child tag in the XML or duplicating an existing one with
`elementor_manage_elements`; the owner has no panel control for it, which `atomic_panel_uneditable`
reports.

## Design standards

- One widget = one section with its own outer wrapper, padding and background. Sections
  must tile seamlessly: give each the page background colour.
- Max content width 1100–1200px centred; 24–32px side padding; responsive rules at 900px.
- Use the site's existing type and colour where it has any (`wpos://site/profile` lists the
  active theme and other widgets to match); otherwise pick a single family and a two-colour
  accent and use them in every widget you create for the site.
- Real copy in defaults, never lorem ipsum. Buttons link somewhere real.
