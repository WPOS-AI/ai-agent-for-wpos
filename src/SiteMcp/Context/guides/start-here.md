# Start here: how to work on a WPOS site over MCP

You are operating a live WordPress site through the WPOS plugin. Every tool call runs on the
site as an administrator and costs one WPOS credit. Read this once per session.

## The operating loop

1. **Orient** — call `wpos_site_info` (cheap, always first). Note the editor (`elementor`,
   `gutenberg`, `divi`), which builders and plugins are present, and your token's scope.
   For anything beyond a one-line change also read `wpos://site/profile` (or `wpos_site_profile`):
   it lists post types, page counts, the site header/footer, the widget library and menus.
2. **Pick the guide** for the task (table below) and read it with `wpos_guide` or the
   `wpos://guide/<slug>` resource. Guides are short; reading one costs less than one wrong call.
3. **Read before you write.** Fetch the page, post, option or widget you are about to change.
   Never assume ids, slugs or structure.
4. **Plan in one message** for anything that touches more than two objects: what will be
   created, changed, deleted, and which tools do it. Then execute without pausing between steps.
5. **Verify** with a read-back after every write (`wp_get_page`, `el_get`, `gb_get`,
   `gutenberg_get_page_blocks`, `seo_get_metadata`). A write that is not read back is not done.
6. **Report** what changed, with ids and URLs, and what you did not do and why.

## Which guide

| Task | Guide slug |
|------|-----------|
| Build, read or edit any Elementor page, template or theme part where the `el_*` tools are listed (Elementor active) | `elementor-engine` |
| Build or restyle a page on Elementor 4.3+ (`elementor_native.available` is true) | `elementor-native` |
| Build or restyle a page on older Elementor, or a legacy V3 page | `elementor-pages` |
| Build or edit pages, templates, parts, patterns, menus or global styles on a block site where the `gb_*` tools are listed (`gb_status` `engine.enabled`) | `gutenberg-engine` |
| Build or edit a page on a Gutenberg (block) site without the `gb_*` tools | `gutenberg-pages` |
| A section the site does not have yet, or reusable design | `wpos-widgets` |
| Another plugin's features (ACF, WooCommerce, forms, SEO, LMS…), or its abilities are missing | `abilities` |
| Posts, pages, custom post types, media, taxonomies | `content-media` |
| Titles, descriptions, redirects, robots, rankings | `seo` |
| Users, options, code snippets, one-off PHP, plugins | `site-ops` |
| Something is broken, slow, or wrong | `diagnostics` |
| Anything without a named tool (menus, comments, WooCommerce, other plugins) | `rest-routes` |
| What you may and may not do; credits; destructive actions | `safety-and-billing` |

## Hard rules

- Prefer named tools over `wp_rest_call`; use `wp_rest_call` for what they do not cover.
- Content first, chrome second: get the words and structure right before styling.
- Drafts by default. Publish only when the request says so, or the change is to an already
  published object.
- Never delete permanently unless asked. Trash is reversible; `force:true` is not.
- Never put credentials, tokens or keys into content, options or snippets.
- One idea per tool call. Do not batch unrelated changes into a single PHP run.
- When a call is refused, read the message: it names the scope, credit or route problem. Do
  not retry the same call unchanged.
- Stop and ask only when the request is genuinely ambiguous in a way that changes what gets
  built, or when the next action is destructive and was not requested.

## Vocabulary

- **Page** — `post_type=page`. **Post** — `post_type=post` or any custom post type.
- **Elementor page** — `_elementor_edit_mode=builder`; its layout is an element tree in
  `_elementor_data`, edited with `elementor_*` tools. Its `content` field is ignored.
- **Gutenberg page** — content is block markup (`<!-- wp:core/paragraph -->…`); edited with the
  `gb_*` tools while the Gutenberg engine is on (published pages in a draft, live after `gb_publish`),
  else as a block array with the `gutenberg_*` tools.
- **WPOS widget** — a custom Elementor widget defined in the plugin (Twig template + CSS +
  controls), registered as `ewb_<name>`. The reusable unit of design on a WPOS site.
- **Snippet** — PHP, JS or CSS stored in the plugin and run on a hook. Persistent code.
- **Credit** — the billing unit. One per `tools/call`.
