# Any REST route: wp_rest_call

The named tools cover the common surface. For everything else the site exposes, use the three
route tools. Same scope rules apply: GET needs `read`, writes need `write`, and routes about
users, settings, plugins, themes, code or raw data need `admin`.

- `wp_rest_list_routes(namespace, search)` — what exists. Namespaces you will meet:
  `wp/v2` (core), `wpcursor-ewb/v2` (this plugin's full surface), `wc/v3` (WooCommerce),
  `wp-site-health/v1`, plugin-specific ones.
- `wp_rest_describe_route(route)` — methods and arguments (types, required, enums).
- `wp_rest_call(method, route, params)` — params are the query string for GET/DELETE and the
  JSON body otherwise. Route ids are concrete: `/wp/v2/posts/12`.

## Core cheat sheet

| Need | Route |
|------|-------|
| Site settings (title, tagline, timezone, front page) | `GET/POST /wp/v2/settings` |
| Menus | `/wp/v2/menus`, `/wp/v2/menu-items`, `/wp/v2/menu-locations` |
| Categories, tags, custom taxonomies | `/wp/v2/categories`, `/wp/v2/tags`, `/wp/v2/{taxonomy}` |
| Comments | `/wp/v2/comments?post={id}`; moderate with `POST /wp/v2/comments/{id} {status}` |
| Plugins, themes | not reachable over MCP (`/wp/v2/plugins`, `/wp/v2/themes`, `/wp/v2/block-directory` are refused): active plugins and the theme are in `wpos_site_info`; installing, activating or removing them is done by the site owner in wp-admin |
| Block patterns, templates, template parts | `/wp/v2/block-patterns/patterns`, `/wp/v2/templates`, `/wp/v2/template-parts` |
| Global styles (block themes) | `/wp/v2/global-styles/themes/{stylesheet}` |
| Search across types | `/wp/v2/search?search=…&type=post` |
| Site health | `/wp-site-health/v1/tests/...` |

WooCommerce (`wc/v3`, needs it installed): `/products`, `/products/categories`, `/orders`,
`/customers`, `/coupons`, `/settings/general`. Read orders and customers only when the task
needs them; they are personal data.

## This plugin's own routes worth knowing

`/wpcursor-ewb/v2/widgets/{id}/revisions` and `/rollback`; `/widgets/{id}/controls` (PUT);
`/widgets/{id}/duplicate`; `/templates` and `/components` (saved Elementor templates and
reusable components); `/themes` (WPOS design tokens); `/images/*` (optimisation);
`/widgets/{id}/test-render` (the old `/debug/widget/{id}/test-render` is admin-scope only); `/health/detailed`. `wp_rest_list_routes(namespace:
"wpcursor-ewb/v2")` lists all of them.

## Etiquette

Describe a route before the first call to it in a session. Page through lists with
`per_page` and `page` rather than asking for everything. Never call the same failing route
twice unchanged.
