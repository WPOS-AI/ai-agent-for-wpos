# Gutenberg engine (`gb_*` tools)

Use the `gb_*` tools for every block document on this site: pages, posts, block templates, template parts,
synced patterns, navigation menus, and the global styles (the kit). One engine reads and writes WordPress's own
block markup, makes the markup the editor expects so blocks never need "recovery", edits published content in a
draft, and records every write for undo. Start with `gb_status`. While the engine is on, the older
`gutenberg_*` tools are deprecated aliases of these tools; their results carry a `gb_deprecated` warning naming
the replacement (guide `gutenberg-pages` describes them).

## When the tools are there

`gb_status` is always listed. The other 23 `gb_*` tools are listed only while the engine is on
(`engine.enabled`); otherwise every one answers `gb_disabled` and you use the `gutenberg_*` tools. `gb_status`
also tells you `wordpress.block_theme` (templates and parts need a block theme), `features.*` (responsive and
state styles, custom CSS, section styles, Abilities API, …), which core blocks have a `generators` proof on this
site, `runtime.mintable`, `limits` and `blockers`.

## The model

- **Document**: `doc` is `"<kind>:<id>"`: `post:12` (any block-editable post type), `pattern:40`,
  `navigation:7`, `template:twentytwentyfive//home`, `template_part:twentytwentyfive//header`. List them with
  `gb_documents`.
- **Node**: `{path, bid, name, attrs, inner, html?}`. `attrs` include the attributes stored in the markup
  (a paragraph's `content`, an image's `url`). Unknown keys and blocks are kept as they are.
- **Source**: `unpublished` (draft, pending, scheduled: writes edit the post itself), `live`, or `draft`
  (your autosave of a published or private document; for a theme-file template, an override draft). Writes
  to published content go to the draft; visitors see nothing until `gb_publish`.
- **`base_hash`**: 16 hex of the state you read. Every read and write returns the current one; send it with
  the next write and a change made in between is refused with `gb_conflict` instead of being overwritten.

## The tools

| Read (`read` scope) | |
|---|---|
| `gb_status` | Capabilities, features, limits, blockers. Call first |
| `gb_documents` | List documents of every `kind`: `search`, `status`, `has_draft` |
| `gb_get` | One document; `view` `outline` (default), `tree`, `full`, `markup`; `path`, `depth`, `fields` |
| `gb_blocks` / `gb_schema` | Block types this site can place; one type's attributes, supports, styles, example |
| `gb_patterns` | Registered patterns and synced patterns |
| `gb_kit_get` | Global styles: tokens (palette, sizes, fonts, spacing), block styles, section styles |
| `gb_diff` | Draft against live, block by block (or `doc: "kit"`: staged against live) |
| `gb_validate` / `gb_verify` | Check markup or a document without writing; render (`verify`) |

| Write (`write` scope unless noted) | |
|---|---|
| `gb_create` | New page (`kind: "post"`, `post_type: "page"`, `template?`), post, template, part, pattern or navigation, optionally with `content` |
| `gb_apply` | Up to 200 block ops in one call, atomic (below) |
| `gb_build` | Insert content as `tree`, `markup`, `gbx`, `html` or `markdown` |
| `gb_push` | Replace the whole tree with an edited `gb_get view=full` (or markup); needs `base_hash` |
| `gb_convert` | HTML, classic content, Markdown or an Elementor page → native blocks |
| `gb_settings` | Title, slug, excerpt, page template, featured image, meta, part area |
| `gb_media` | Sideload images by URL into the media library |
| `gb_kit` | Global styles changes, staged (`admin` scope) |
| `gb_site` | A whole site in one run: kit, patterns, parts, navigation, templates, pages |
| `gb_publish` / `gb_discard` | Make drafts and the staged kit live / throw them away |
| `gb_preview` | Short-lived anonymous URL of the draft, for your own check |
| `gb_theme` | Theme files: `status` (read), `create_child`, `save` (`admin` scope; see Theme files) |
| `gb_ability` | Any registered WordPress ability with raw input (scope per ability) |

Each call is one credit, however many ops it carries. Batch.

## Workflow: read → apply → preview → publish

1. `gb_status`, then `gb_documents` (or `gb_create`) to get the `doc`.
2. `gb_get` with the default outline: one line per block, `{"d":depth,"p":path,"b":bid,"n":name,"l":label}`
   (`m` marks `html`, `freeform`, `unknown`, `unmaterialized`). Read `view: "tree"` only for the `path` you
   will change. A read over 2 MiB answers `gb_too_large`: read it by `path` and `depth`.
3. `gb_blocks`, then `gb_schema` for each type you will place. Attributes come from the schema.
4. Write with the `base_hash` you read: `gb_apply` for edits, `gb_build` for new sections, `gb_push` for a
   whole-tree rewrite. `dry_run: true` checks a large change first; `verify: true` renders after saving.
5. Read the result: `outcome`, each op's `outcome`, `refs`, `warnings`, the new `base_hash`, `has_draft`.
6. `gb_diff` shows what the draft changes; `gb_preview` gives a URL to fetch or screenshot.
7. `gb_publish {"items": ["post:12"]}` only when the person asked for it to go live. Publish keeps each
   document's status: a page that was never published (a `gb_create` / `gb_convert` draft) goes live only with
   `"status": "publish"`. Report `edit_url`.
8. A page meant to be the site's face also needs its header navigation and footer: without them visitors see the
   theme's fallback menu ("Sample Page") and default footer. Use `gb_site`, or `gb_create kind: "navigation"`
   and edit the `header` / `footer` parts.

## Addressing blocks

Every op addresses a block one of these ways:

- **path** `"0.2.1"`: position, root first. Within one `gb_apply` batch, op *i* sees the tree as ops before it
  left it.
- **bid** `"b9f2c-7"`: from your read; keeps naming the same block after earlier ops in the batch moved it. A
  `bid` from an older read is `gb_conflict`: re-read.
- **selectors**: `{"anchor": "pricing"}`, `{"name": "Hero"}` (the editor's Rename, `metadata.name`),
  `{"block": "core/heading", "nth": 1}`. More than one match is `gb_ambiguous_selector`.

Name new blocks with `ref` and read their paths from the result's `refs`; never re-read to find them.

## `gb_apply` ops

```json
{ "doc": "post:12", "base_hash": "…", "ops": [
  { "op": "insert", "parent": null, "position": "last", "node": { "name": "core/group", "ref": "cta",
    "attrs": { "layout": { "type": "constrained" }, "backgroundColor": "accent-1" },
    "inner": [ { "name": "core/heading", "attrs": { "level": 2, "content": "Book a call" } } ] } },
  { "op": "set", "target": { "name": "Hero" }, "attrs": { "content": "New headline" } },
  { "op": "set_style", "target": "0.1", "style": { "spacing": { "padding": { "top": "var:preset|spacing|50" } } } },
  { "op": "move", "target": "b9f2c-7", "after": "0.3" },
  { "op": "remove", "target": { "block": "core/spacer", "nth": 0 } } ] }
```

Also `replace`, `copy`, `wrap`, `unwrap`, `transform`, `insert_pattern`, `bind`, `lock`, `rename`. Place with
`parent` + `position` (index, `"first"`, `"last"`) or `before` / `after` a sibling. The batch saves once or not
at all.

## Styling: tokens first, custom CSS last

1. **Tokens** (`gb_kit_get`, then `gb_kit`): palette, font sizes, font families, spacing, shadows, layout
   widths. Blocks reference them as presets: `backgroundColor: "accent-1"`, `fontSize: "x-large"`,
   `var:preset|spacing|50`. Define a missing token with `gb_kit token.set` instead of a raw value.
2. **Block styles** in the kit (`gb_kit style.set` with `block` or `element`) style every instance of a block;
   `section_style.set` makes a reusable section style a block opts into with
   `{"op": "set_style", "style": {"variation": "card"}}` (inside `style`, not a top-level `variation`).
3. **Per-block supports** (`set_style`): colours, typography, spacing, border, shadow, min-height; `@tablet` /
   `@mobile` and `:hover` only where `gb_status` lists `responsive_styles` / `block_states`.
4. **Per-block custom CSS** (`set_style` `css`) last, when nothing above expresses it (`gb_custom_css`).

**Text alignment** on WordPress 7.0+ is `style.typography.textAlign` (`"center"`): heading `textAlign` is not an
attribute there (`gb_attr_unknown`) and paragraph `align` is the block's width (`wide`/`full`), so both leave
text left-aligned. `gb_schema` shows which one the block has; GBX `text-align="center"` picks it for you.

`gb_kit_get` answers a summary by default (variations by name); `part: "variations"` or `detail: "full"` gives
the full data. `gb_kit` changes every page: do it when asked or as the planned first step of a build. It is staged until
`gb_publish {"items": ["kit"]}`, and `gb_preview` shows it. Its ops (also `gb_site` `plan.kit.ops`; `?` = optional):

| `op` | Fields |
|---|---|
| `token.set` / `token.delete` | `type` (`color`, `gradient`, `duotone`, `font_size`, `font_family`, `spacing`, `shadow`), `slug`; set: `value`, `name?` |
| `style.set` / `style.delete` | target `block?` / `element?` (none: the site), `variation?` (with `block`); set: `style`, `mode?` (`patch`); delete: `keys?` |
| `section_style.set` / `section_style.delete` | `name` (a-z0-9-); set: `label`, `block_types` (list), `style` |
| `layout.set` / `viewport.set` | `content_size?`, `wide_size?` / `mobile?`, `tablet?` (null removes) |
| `variation.apply` | `title` or `slug` of a theme style variation |
| `font.install` / `font.uninstall` | `slug`, `name`, `font_family`, `faces: [{src, weight?, style?}]` (or `collection` + `collection_family`) / `slug` |
| `css.set`, `settings.set` | `css`, `block?` / `path` (`settings.…` or `styles.…`), `value`: last resorts |

## No `core/html` unless the person asks

Build with native blocks: group, columns, cover, media-text, buttons, heading, paragraph, list, image,
gallery, details, query loops and the theme blocks. `core/html` and `core/freeform` are refused
(`gb_html_not_allowed`) unless you pass `allow_html: true`, and you pass it only when the person explicitly asked
for raw HTML (an embed snippet they gave you). A design that seems to need HTML needs tokens, block styles or a
section style. Existing HTML blocks are kept; reads warn `gb_html_block`.

## GBX: compact authoring

`gb_build` (and `gb_create` / `gb_site` `content`) with `format: "gbx"`: one XML element per block, `core/`
dropped, attributes as XML attributes, text as the block's text. Shorthands: `bg`, `color`, `size`, `font`,
`pad`, `margin`, `gap`, `radius`, `layout`, `justify`, `variation`, `name`; a slug is a preset, anything else a
raw value.

```xml
<gbx version="1">
  <group layout="constrained" bg="primary" pad="60" name="Hero" align="full">
    <heading level="1" size="x-large">Build <em>faster</em></heading>
    <paragraph>Plans from <strong>$9</strong> a month.</paragraph>
    <buttons layout="flex" justify="center"><button url="/start" variation="outline">Start</button></buttons>
  </group>
</gbx>
```

- `as="cta"` names the node for the result's `refs`. `ref` is the block's own attribute where it has one:
  `<block ref="{cta}"/>` (a synced pattern), `<navigation ref="{nav}"/>`; `gb_site` fills the `{…}` in.
  `attrs='{…}'` always sets block attributes.
- `<code>`, `<preformatted>`, `<verse>` keep newlines and indentation; `<![CDATA[…]]>` is literal text.
- A quote: `<quote citation="Jane Doe, CEO"><paragraph>Great work.</paragraph></quote>`.
- `style='{…}'` merges with `pad`, `bg`, … (its keys win). `layout="row"` wraps; `wrap="nowrap"` keeps one line.
- A top-level `align="full"` group or cover gets top/bottom margin 0, so stacked coloured sections meet without a
  white band. Elsewhere (tree format, or sections inside another group) set
  `style.spacing.margin.top: "0"` yourself, or `gap="0"` on the parent.

**Sections with wide content.** A `constrained` group puts children in the content column (often 640-720px)
and `align="wide"` children in the wide one. Give the heading and intro above wide columns or cards
`align="wide"` too, or they sit narrower than what follows:

```xml
<group align="full" layout="constrained" pad="60">
  <heading align="wide" level="2">Plans</heading>
  <columns align="wide"><column>…</column><column>…</column></columns>
</group>
```

Errors give the line and column. Use `format: "tree"` when you need exact attributes.

## Whole sites and conversion

- **`gb_site`** takes a `plan` with `kit` ops, `patterns`, `parts`, `navigation`, `templates` and `pages`, each
  with `content` (`{format, content}`) and a `ref` other items can name as `"{ref}"` (a part slug, a menu, a
  page link). Everything is created as a draft or staged; `dry_run: true` checks the plan; `gb_publish
  {"site": "<plan_id>"}` makes all of it live, `gb_discard {"site": …}` drops it. Templates and parts need a
  block theme (`gb_block_theme_required`). A page item whose `slug` an existing page has edits that page (row
  `matched: "existing"`, warning `gb_site_existing`): give another slug to create one. Use each row's
  `base_hash` for the next write.
- **The title.** Themes print the page title above the content. When the content has its own H1 (a hero),
  give the page `template: "page-no-title"` (or a front-page template for the home page) where `gb_settings`
  lists it, or the title shows twice.
- **`gb_convert`** `from`: `html` (with `css`, mapped to supports, snapped to tokens), `classic` (a post's
  classic content), `markdown`, or `elementor` (an Elementor page; `into: "same"` converts it in place, live at
  `gb_publish`; until then you can keep editing the converted draft with `gb_apply`). `into: "new"` (default)
  makes a new draft. Regions it cannot map are listed in `unmapped` (`gb_convert_unmapped`), not turned into
  HTML; `fidelity` is the share that reached native blocks.
- **After an Elementor conversion** read the warnings. `gb_convert_page_template`: the Elementor page template
  (its header/footer or canvas) becomes the theme's at `gb_publish` (`page-no-title` when the page has its own
  H1). `gb_convert_empty_column`: a column held only a form or map; rebuild it (a form or map block, or
  `allow_html: true` if the person asked). A nav-menu becomes `core/navigation` with the WordPress menu's links.
  `gb_preview` shows the converted page as it will be. `gb_convert_theme_builder` lists Elementor Pro
  theme-builder parts (header, footer, …) that still apply and keep loading Elementor's scripts: once the block
  theme's header and footer replace them, **ask the person first**, then retire each with `el_ability
  {"ability": "elementor/manage-site-parts", "input": {"operations": [{"action": "update", "post_id": <id>,
  "conditions": []}]}}` (admin scope; or `"action": "delete"`).

## Images

Put external images in the media library with `gb_media` (`{"items": [{"url": …, "alt": …, "ref": …}]}`) or
`sideload: true` on a node, then use each item's returned `attachment_id` (the block's `id`) and `src` (its
`url`). `gb_media_error` "User has blocked requests
through HTTP" means this site blocks outbound requests (`WP_HTTP_BLOCK_EXTERNAL`): retrying will not help; use
images already in the library or ask the person to upload them.

## Drafts, staging and publish

- `target: "auto"` (default) writes the draft of published or private content and the override draft of a
  theme-file template. `target: "live"` saves live and says so with `gb_wrote_live`; it refuses with
  `gb_draft_exists` while you have a draft. Prefer the draft.
- `gb_settings` on published content stages slug, template, featured image and meta in the draft too.
- `gb_publish` makes drafts (and `"kit"`) live; nothing else publishes. `gb_discard` drops drafts;
  `what: "customization"` resets a template or part to its theme file (theme files are never deleted).
- `gb_draft_stale`: the live page changed after your draft. Look with `gb_diff`, then send `draft: "adopt"` or
  `draft: "reset"`, or discard. Do not choose for the person when the draft holds their work.

## Theme files (`gb_theme`)

Templates, parts and global styles you edit live in the database as overrides of the theme. That is normal and
works. Only when the person asks for their design **in theme files** (a theme they can ship, version or hand
to a developer), use `gb_theme`:

1. `gb_theme {"action": "status"}`: the active theme, `wpos_child`, `filesystem.can_write` (and `reason`), the
   database `customizations` not yet in files, and `pending` drafts.
2. On a parent theme (`wpos_child: false`): `{"action": "create_child", "activate": true}` makes a WPOS child
   theme (`<parent>-child`, or `name` / `slug`) that carries today's customisations as files, switches to it
   and returns `verify` (the look before and after). Ask the person before activating on a live site; a
   `dry_run: true` first lists the files.
3. On the WPOS child: edit as usual (drafts, `gb_publish`), then `{"action": "save"}` writes the published
   customisations into the child's files and removes the database copies.

It never writes into the parent, a vendor theme or a child theme WPOS did not create (`gb_theme_not_owned`), and
writes no PHP. Refusals: `gb_theme_classic` (classic theme), `gb_theme_file_edit_disabled` /
`gb_theme_fs_unavailable` (the site cannot take file writes: leave the customisations in the database, they keep
working), `gb_theme_pending` (publish or discard the drafts first, or `skip_pending: true` to leave them in the
database), `gb_theme_exists` (pick another `slug`). Synced patterns, navigation menus and Font Library fonts stay
in the database (`kept_in_db`); `gb_theme_look_changed` lists the checks that differ. Everything, the switch
included, is undone with "Revert this turn".

## Unmaterialized blocks and runtime jobs

The engine writes core blocks with proven generators, dynamic blocks and caller markup itself. A block it cannot
make markup for yet (a third-party static block, or a core block not proven on this WordPress) is saved
`unmaterialized`: its attributes are kept, the outline marks it `m: "unmaterialized"`, every write warns
`gb_unmaterialized`, and the result carries a `runtime` job. The job runs the site's own editor scripts (the
`wpos gb` CLI and the chat browser run it for you) and sends the markup back with `gb_apply` `set {html, job}`.
`gb_publish` refuses a document that still has them (`gb_unmaterialized`) unless `force`. `gb_validate
mode: "editor"` (or `gb_verify mode: "editor"`) asks the editor itself whether every block is valid; without a
browser driver it answers `gb_runtime_unavailable`.

## Warnings worth acting on

| Warning | Means | Do |
|---|---|---|
| `gb_raw_value` | A raw colour, size or spacing equals a token | Use the preset it names |
| `gb_preset_unknown` | A preset slug the kit does not define | Define it with `gb_kit`, or pick one `gb_kit_get` lists |
| `gb_support_missing` | The block does not support that style | Use a wrapper group, or a block style |
| `gb_attr_unknown` | An attribute the block type does not define | Check `gb_schema` |
| `gb_custom_css` | Custom CSS was written | Fine when nothing else expresses it |
| `gb_html_block` | The document holds HTML or classic blocks | Leave them unless asked; `gb_convert` can turn them into blocks |
| `gb_unmaterialized` | Blocks wait for a runtime job | See above |
| `gb_not_rendered` | A block saved but rendered nothing (`verify: true`) | Check its attributes and parent |
| `gb_html_filtered` | WordPress filtered HTML for this user | The page does not hold what you sent |
| `gb_draft_adopted` | You wrote into an existing autosave | Tell the person their unsaved work is in it |
| `gb_wrote_live` | The change is live | Expected only with `target: "live"` |
| `gb_deprecated` | A `gutenberg_*` alias was used | Switch to the named `gb_*` tool |

## Refusals

Every refusal saved nothing. Read `error.hint`; do not retry unchanged. Most common: `gb_conflict` (re-read,
re-apply), `gb_block_not_found` (read current paths), `gb_bad_nesting` (check `parent` / `allowedBlocks` in
`gb_schema`), `gb_attr_invalid`, `gb_markup_mismatch` (your `html` does not match the attributes: drop `html`
and let the engine make it), `gb_unknown_block` (the page has blocks of a deactivated plugin; removing them needs
`drop_unknown: true` and the person's consent), `gb_locked` (someone is editing; ask them), `gb_busy` (retry).

## Undo

Every write is undoable, drafts, overrides, kit and fonts included: `wpos_undo_list`, then `wpos_undo_restore`
for the run. Raw writes to `/wp/v2/templates`, `template-parts`, `global-styles`, `navigation` and `blocks`
through `wp_rest_call` or `wp_api_write` need the owner's approval while the engine is on: use the `gb_*` tools.

## Preview links are not for people

`gb_preview` mints a **single-use** anonymous link (30 to 600 seconds) that shows the draft and the staged kit
without a login. Open it yourself to check the render; mint a new one after every edit. **Never hand a
preview link to a person**: give them `edit_url`, or the page URL once published. Private posts need
`allow_private: true`.
