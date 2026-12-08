# Elementor engine (`el_*` tools)

Use the `el_*` tools for every Elementor page, post, template, theme part or popup on this site, classic
(V3) and atomic (V4) alike. One engine reads and writes Elementor's own element JSON, edits published pages
in a draft, saves through Elementor's own code and records every write for undo. Start with `el_status`.
The older `elementor_*` element tools and V4 wrappers (guides `elementor-pages`, `elementor-native`) are
deprecated aliases of these tools; their results carry an `el_deprecated` warning naming the
replacement.

## When the tools are there

`el_status` is always listed. The other seventeen `el_*` tools are listed only while Elementor is active;
without Elementor every write refuses with `el_elementor_inactive`, so build with the `gutenberg_*` tools
instead. `el_status` tells you, before you plan anything:

- `elementor.version` / `pro`, and `layout.containers`: containers when true, sections + columns when false.
- `v3.available`: classic widgets can be read and written.
- `v4.available`, `v4.atomic_editor`, `v4.blockers`: whether atomic elements can be written, and if not,
  sentences saying what is missing and where to switch it on. Elementor's "MCP" setting does not matter.
  **Never switch the Atomic Editor on yourself**: it changes the editor for every user. Ask the owner; only
  after they agree may it be changed with the options tools.
- `limits`: ops per call and request size.

## The model

- **Document**: any post Elementor edits, by `post_id`. A revision or autosave id resolves to its parent;
  results always name the parent.
- **Node**: Elementor's native JSON, `{id, elType, widgetType?, settings, elements}`. V4 nodes also carry
  `styles`, `editor_settings`, `interactions`, `version`. Unknown keys are kept as they are.
- **Version** of a node, decided by asking Elementor: `3` (sections, columns, containers, classic widgets),
  `4` (atomic `e-*` elements) or `unknown` (a type this site cannot load: a deactivated add-on, a deleted
  WPOS widget, V4 content with the Atomic Editor off). A document may mix 3 and 4.
- **Source**: `unpublished` (draft, pending, scheduled posts: writes edit the post itself), `live` (what
  visitors see) or `draft` (your Elementor autosave of a published or private document). Writes to a
  published or private document go to the draft; visitors see nothing until `el_publish`.
- **`base_hash`**: a 16-hex token of the source you read. Every read and write returns the current one;
  send it back on the next write and a change made in between is refused with `el_conflict` instead of
  being overwritten.
- **Whose draft**: the acting user's. Site-MCP tokens run as the lowest-id administrator, so the draft
  you stage is that administrator's own Elementor autosave: a person opening the editor sees what you
  staged, and that is the point. If they already had unsaved work there, the engine adds to it and says so
  with `el_draft_adopted`.

## The tools

| Read (`read` scope) | |
|---|---|
| `el_status` | Capabilities, blockers, limits. Call first |
| `el_documents` | List documents: `search`, `type`, `version` (3/4), `status`, `page`, `per_page` |
| `el_get` | Read one document; `view` `outline` (default), `tree`, `full`, `v4` |
| `el_widgets` / `el_schema` | Types this site can place (`version`, `search`); one type's settings schema |
| `el_diff` | Draft against live, element by element |
| `el_verify` | Render on the server; list saved elements that did not render |
| `el_kit_get` | Design system: V4 classes, variables, default styles; V3 global colours and fonts |

| Write (`write` scope unless noted) | |
|---|---|
| `el_create` | New page, post or library template, optionally with `elements` and `settings`; draft by default |
| `el_apply` | Up to 200 element ops in one call (below) |
| `el_build` | Insert content: `format` `xml` (V4 composition) or `json` (native nodes) |
| `el_push` | Replace the whole tree with an edited `el_get view=full`; needs `base_hash` |
| `el_settings` | Title, page template, page settings; only the keys sent change, `null` deletes a key. On a Pro popup, `popup: {triggers, timing}` sets when it opens (e.g. `{"triggers": {"page_load": {"delay": 3}, "exit_intent": true}}`; `false` turns one off); these are live at once, not drafted |
| `el_publish` / `el_discard` | Make the draft live / throw it away |
| `el_preview` | Short-lived anonymous URL of the draft, for your own check |
| `el_kit` | Site-wide design system changes (`admin` scope) |
| `el_ability` | Any Elementor ability with raw input (scope per ability; unknown ids need `admin`) |

Each call is one credit, however many ops it carries. Batch.

## Workflow

1. `el_status`. Pick V3 or V4 from what the site can do, not from habit.
2. Find the document with `el_documents`, or make one with `el_create` (`template: "elementor_canvas"` for
   a blank landing page, `"elementor_header_footer"` for a site page with the theme's header and footer).
3. `el_get` with the default outline: one line per node, `{"d":depth,"id","v":version,"t":type,"l":label}`.
   Narrow with `element_id`, `depth` and `fields`; read `view: "tree"` only for the subtree you will change.
   A `tree` or `full` read over 2 MiB answers `el_too_large` with its node count: read it by subtree.
4. `el_widgets`, then `el_schema` for each type you will place. Settings come from the schema.
5. Write: `el_apply` for edits, `el_build` for new sections, `el_push` for a whole-tree rewrite. Send the
   `base_hash` you read. Use `dry_run: true` to check a large change first.
6. Read the result: `outcome`, every op's own `outcome`, `refs`, `warnings`, the new `base_hash`. Pass
   `verify: true` (or call `el_verify`) to catch elements that saved but render nothing (`el_not_rendered`).
7. `el_diff` shows what the draft changes. `el_preview` gives a URL to fetch or screenshot.
8. `el_publish` only when the person asked for it to go live. Report `edit_url` and ids.

## `el_apply` ops

```json
{ "post_id": 12, "base_hash": "…", "ops": [
  { "op": "add", "parent": null, "position": "last",
    "node": { "elType": "container", "ref": "hero", "elements": [
      { "elType": "widget", "widgetType": "heading", "ref": "h", "settings": { "title": "Hello", "header_size": "h1" } } ] } },
  { "op": "set", "id": "a1b2c3d", "settings": { "text": "Book a call" } },
  { "op": "move", "id": "b2c3d4e", "parent": "c3d4e5f", "position": 0 },
  { "op": "copy", "id": "d4e5f60", "after": "d4e5f60" },
  { "op": "remove", "id": "e5f6071" } ] }
```

- `add` takes `node` or `nodes`; `parent` is an element id or `null` for the page root; place with
  `position` (index, `"first"`, `"last"`, the default) or `before` / `after` a sibling id.
- Omit `id` on new nodes: the engine mints them. Name nodes with `ref` and read the minted ids from the
  result's `refs`; never guess ids, and never re-read the page to find what you just made.
- `set` patches `settings` (`mode: "replace"` replaces them, V3 only). On V4 nodes `set` also takes
  `style` (plain CSS), `style_mode`, `classes` (global class labels) and `interactions`, and is carried
  out by Elementor's own `manage-elements`. V4 `set` ops also clear the site-wide CSS cache
  (`el_site_css_cleared`), so batch them.
- `convert` (`{"op":"convert","from":"content"}`) turns a non-Elementor post into an Elementor document,
  carrying its content into one text widget. It must be the first op. Without it a classic post refuses
  with `el_not_elementor`.
- An Elementor Pro global widget instance (`"widgetType": "global"` with a `templateID`) shows its template's
  settings, so `set` on it is refused (`el_global_widget`). To change every instance, edit the template post
  (one widget at its root) and publish it; to change only this one, `{"op":"unlink","id":"…"}` first: it
  becomes a regular widget with the template's settings under a new id (the op row's `id`).
- An all-V3 batch is atomic: everything saves or nothing does. A batch with V4 `set` ops can end
  `partial`: earlier groups stay saved, each op reports its own outcome, and undo reverts the run.

## `el_build` and `el_push`

- `format: "xml"`: Elementor's composition XML (V4) with `extras` holding `element_config`, `style`,
  `classes`, `interactions` exactly as `elementor/build-composition` defines them. The traps of the
  `elementor-native` guide (CSS that converts, defaults to override, fonts) apply unchanged.
- `format: "json"`: an array of native nodes, V3, V4 or both, placed with `parent` / `position` / `before` /
  `after`.
- `mode: "replace_children"` empties `parent` first, or the whole page when `parent` is null, and every id
  under it is new. Use it on one section, not the page, unless you mean to rebuild the page.
- `el_push` is pull/push: `el_get view=full`, edit, send `elements` (and `settings`) back with that read's
  `base_hash`. Only new and changed nodes are checked. `force: true` without `base_hash` overwrites
  whatever changed in between: do not use it to get past a conflict.

## Drafts, publish, undo

- `target: "auto"` (default) writes the draft of a published or private document. `target: "live"` saves
  the live page directly and says so with `el_wrote_live`; it refuses with `el_draft_exists` while you have
  a draft, `force` or not. Publish or discard the draft first. V4 `set` ops cannot target live.
- `el_publish` makes the draft live (V3 and V4 edits together) and keeps the status: private stays private,
  scheduled stays scheduled. `status: "publish"` also publishes a document that was not published yet.
  `promoted: true` means a draft was made live. No other tool publishes.
- `el_discard` deletes your draft; `discarded: false` means there was none.
- `el_draft_stale`: your draft is older than the live page (something saved the page afterwards), so
  Elementor no longer shows it. Look with `el_diff`, then send `draft: "adopt"` (keep the draft) or
  `draft: "reset"` (start again from live), or discard it. Do not pick for the person when the draft holds
  their work.
- Every write is undoable: `wpos_undo_list`, then `wpos_undo_restore` for the run (drafts included).

## Design system (`el_kit`, `el_kit_get`)

Read `el_kit_get` before styling and reuse what is there. `el_kit` (admin scope, up to 100 ops, `dry_run`
supported) runs `class.create` / `class.update` / `class.delete` / `class.reorder`, `variable.create` /
`variable.update` / `variable.delete` and `default_style.set` (V4, needs `v4.available`), and `color.set` /
`color.delete` / `font.set` / `font.delete` (V3 global colours and fonts, one kit save per batch). These
change every page on the site: do them when asked, not as a side effect. Elementor clears the site-wide
CSS cache for V4 class and variable ops and V3 kit saves (not for `default_style.set`); results say so with `el_site_css_cleared`.

## `el_ability`

`{ability, input}` runs any registered Elementor ability (`elementor/*`, Pro's `elementor/manage-site-parts`
for headers, footers and popups) with the input passed through and Elementor's result returned untouched.
Use it for what the typed tools do not cover. `publish-document`, `update-page-settings` and `create-page`
save or publish live outside the draft (`el_bypassed_draft`): prefer `el_publish`, `el_settings` and
`el_create`.

## Refusals and what to do

| Code | Do |
|---|---|
| `el_conflict` | The page changed since your read. Re-read, re-apply your change on the new state |
| `el_locked` | Someone has the page open with unsaved work. Ask them to save or close the editor; `force` only if they agree. `force` does not override the lock for V4 `set` ops (Elementor's own guard) |
| `el_busy` | Another write to the page is running. Retry shortly |
| `el_corrupt_data` | The stored element data is unreadable. Recover with `wpos el undo`, `el_discard` (a corrupt draft), `el_get source: "live"` to inspect live, or rebuild the whole tree with `el_push force: true` |
| `el_unknown_node` | The page holds elements this site cannot load; a save would delete them. Tell the person (reactivating the add-on is the lossless fix); `drop_unknown: true` only with their consent |
| `el_unknown_type`, `el_bad_node`, `el_bad_nesting` | Check `el_widgets`; widgets use `elType: "widget"` + `widgetType`; columns live in sections; widgets hold no children, except nested widgets (tabs, accordion), which hold containers |
| `el_element_not_found` | Read the current ids with `el_get` |
| `el_v4_unavailable` | See `el_status` `v4.blockers`; use V3 widgets or ask the owner |
| `el_v4_invalid`, `el_ability_error` | Elementor's own validation; its code and message are in `error.data`. Fix the input |
| `el_too_large` | Split the batch or read a subtree |

Every refusal saved nothing. Read `error.hint`; do not retry unchanged.

## Warnings worth acting on

`el_setting_unknown` / `el_setting_type` (saved as given, but probably not what renders: check `el_schema`),
`el_global_missing` (a `__globals__` reference to nothing), `el_html_filtered`, `el_not_rendered`,
`el_dry_run_shallow` (a V4 op was only schema-checked), `el_unknown_dropped` (undo gets them back),
`el_site_css_cleared` (every page's CSS is rebuilt on its next visit: batch such changes).

## Preview links are not for people

`el_preview` mints a single-use, anonymous link that lives 30 to 600 seconds (`ttl`) and shows the draft to
whoever holds it, without a login. Open it yourself (fetch or browser screenshot, no login cookie) to see
what a visitor would see; mint a new one after every edit. **Never hand a preview link to a person, paste
it into content or put it in a report**: give them `edit_url` (or `view_url` once published). Private posts
need `allow_private: true` because the link exposes their content; password-protected posts cannot be
previewed. If you could not look at the render, say you verified structure only.
