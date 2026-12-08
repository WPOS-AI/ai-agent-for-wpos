# Content and media

## Pages and posts

- List: `wp_list_pages`, `wp_list_posts(post_type, status, search)`. `wp_list_post_types`
  shows every type on the site (WooCommerce adds `product`; ACF and plugins add their own).
- Read: `wp_get_page(id)`, `wp_get_post(id, include_acf)`. Read before editing; the response
  carries the current status, slug, parent, featured image and, for pages, whether Elementor
  owns the layout.
- Create: `wp_create_page(title, content, status, parent, template)`,
  `wp_create_post(title, post_type, content, excerpt, status, featured_image, taxonomies)`.
  Taxonomies map slug to term names or ids: `{"category":["News"],"post_tag":["ai","mcp"]}`.
  Unknown term names are created.
- Update: `wp_update_page`, `wp_update_post`. Only the fields you pass change; `content`
  replaces the whole body. To change one paragraph, read, edit the string, write back.
- Delete: `wp_delete_page` / `wp_delete_post` trash by default; `force:true` is permanent.
- Duplicate: `wp_duplicate_page`, `wp_duplicate_post` (copies builder data and meta).

Statuses: `draft` (default for new), `pending`, `publish`, `private`, `future` (needs a date
via `wp_rest_call POST /wp/v2/posts/{id}` with `date`). Slugs come from the title; set a
specific one through `/wp/v2/pages/{id}` `{slug}`.

## Custom fields

`wp_get_post_meta`, `wp_set_post_meta(id, {key: value})`, `wp_delete_post_meta`,
`wp_find_posts_by_meta(meta_key, meta_value)`. Protected keys (leading underscore) need
`allow_protected` through the raw route; avoid writing them unless you know the plugin that
owns them. ACF fields go through `acf_fields` on create/update when ACF is installed.

## Media

- `wp_upload_media(url)` sideloads from a public URL; `wp_upload_media(data, filename)` takes
  base64. Always pass `alt` for images. Attach to a post with `post_id`.
- `wp_list_media(search, type)` and `wp_get_media(id)` return URLs and sizes; use the `id` for
  `featured_image` and Elementor `image.id`, the `url` for `image.url`.
- `wp_update_media` for title, caption, description, alt. `wp_delete_media` is permanent.
- Prefer existing library images over re-uploading. Search first.

## Writing standards

- Headings form an outline: one H1 (the page title or hero), H2 per section, H3 inside.
- Paragraphs under 60 words. Links have descriptive text. Every image has alt text that
  describes the image, not the keyword.
- Match the site's voice: read two existing published pages before writing new copy.
- Do not invent facts about the business (prices, addresses, claims). Use what the site
  already says or leave a clearly marked placeholder and tell the user.

## Menus

Named tools do not cover menus. Use `wp_rest_call`:
`GET /wp/v2/menus`, `GET /wp/v2/menu-items?menus={id}`, `POST /wp/v2/menu-items`
`{title, url|object_id+object:"page", menus:{id}, parent, menu_order}`. Menu locations:
`GET /wp/v2/menu-locations`, assign with `POST /wp/v2/menus/{id}` `{locations:["primary"]}`.
