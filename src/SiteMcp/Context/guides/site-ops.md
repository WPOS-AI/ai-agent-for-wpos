# Site operations: users, options, code

Everything here needs the `admin` scope. These are the actions that change how the site
works rather than what it says. Be conservative: read, change one thing, verify.

## Users

`wp_list_users`, `wp_get_user`, `wp_list_roles`, `wp_create_user(username, email, role,
password)`, `wp_update_user`, `wp_delete_user(id, reassign)`, `wp_set_user_meta`.
Creating an administrator is refused unless the site allows it. Never email credentials
through content; when you create a user, report the username and say the password was set,
without repeating it.

## Options

`wp_list_options(search)`, `wp_get_option(name)`, `wp_set_option(name, value)`,
`wp_delete_option`. Arrays and objects are stored serialised. Options that hold secrets are
redacted on read and some WPOS-internal ones are protected from writes. Common safe options:
`blogname`, `blogdescription`, `timezone_string`, `date_format`, `posts_per_page`,
`show_on_front` (`page`/`posts`), `page_on_front`, `page_for_posts`, `permalink_structure`
(then `wp_rest_call POST /wpcursor-ewb/v2/permalink-structure`). Read before write; note the
old value in your report.

SVG uploads: WPOS cleans every SVG uploaded through WordPress (scripts, event handlers and
external references removed; unsafe files refused for users without `unfiltered_html`). To let
people upload SVGs in the Media Library, the site owner turns on Settings → Preferences →
Allow SVG uploads in WPOS; you cannot change that switch, so ask them. Do not add a snippet
that enables SVG through `upload_mimes`.

## Privacy

`wp_privacy_settings()` reads the switches; `wp_privacy_settings(hide_user_list: true)` keeps
the user list from visitors: `/wp-json/wp/v2/users` answers 401 signed out, `?author=N` scans
get 404, the users sitemap goes and oEmbed stops linking author archives. It is off by default
(some themes read authors signed out) but recommended: the site profile shows it under
`privacy`. Suggest it when it is off, turn it on when the owner agrees, then check a page that
shows authors still renders. Author links a theme prints still carry the user's slug; if the
slug is the login name, tell the owner.

## Snippets (persistent code)

A snippet is PHP, JS or CSS the plugin runs for you. `wp_create_snippet(name, title, code,
language, execution_type, hook_name, hook_priority, is_active)`.

- `execution_type`: `global` (runs on a hook on every load), `shortcode` (renders where
  `[wpos_snippet name="…"]` is placed), `manual` (stored, run on demand).
- A `global` snippet **needs a hook**: `wp_head` for CSS, `wp_footer` for JS, `init` or a
  specific hook for PHP. Without one it never runs.
- Snippets are attached at `init` priority 5, so a snippet can never run on `plugins_loaded`,
  `setup_theme`, `after_setup_theme`, `widgets_init` or `init` at priority 5 or lower, and
  `add_action()` inside a snippet on those hooks never fires either (the save response
  warns). Use `init` at 6 or later, or `wp_loaded`. Code that must run that
  early (registering a post type another plugin reads at `init:0`, filtering plugin loading)
  does not belong in a snippet; say so and propose a small mu-plugin instead.
- CSS snippets are the right place for page- or site-level styles that do not belong to a
  widget (hiding the theme header on a landing page, a global font). Scope them:
  `body.page-id-12 …`, `body.home …`.
- PHP snippets are validated (syntax, dangerous functions) before saving. Keep them small and
  idempotent; give them a `description` saying why they exist.
- `wp_list_snippets`, `wp_get_snippet`, `wp_update_snippet(id, code)`, `wp_toggle_snippet`,
  `wp_delete_snippet`. Deactivate before deleting anything you did not create.

## One-off PHP

`wp_run_php(code, description)` runs code once inside WordPress and logs the run. Use it for
the long tail: bulk fixes, plugin APIs without REST, data migrations, saving an Elementor tree.
Rules: no `<?php` tag; return or echo a short result; never `exit`; never modify files under
`wp-admin` or `wp-includes`; never touch `wp-config.php`. Dry-run first when changing many
rows: count and print what would change, then run the change.

## Plugins and themes

`wpos_site_info` lists the active plugins and the theme. Plugin and theme install, activation
and removal are not reachable over MCP (`/wp/v2/plugins`, `/wp/v2/themes` and
`/wp/v2/block-directory` are refused by the bridge): ask the site owner to do it in wp-admin.
Themes: switch with `wp_set_option` on `template` and `stylesheet`, or `wp_run_php` with
`switch_theme()` (admin scope). Tell the user before changing anything that is not required by
the request.

## Page cache and CDN

Hosts and cache plugins keep a copy of each page, so a change can look stale on the plain
URL. Header, footer, template, menu, theme and global CSS changes purge every page when they
are saved, and a widget change purges the pages that show it. After anything else (an option,
a snippet, an SEO change), or when a page still serves the old version, call
`wp_purge_page_cache(post_ids)` for those pages (needs edit rights on each). Purge every page with
`wp_purge_page_cache()` only when a site-wide change needs it: it also purges the CDN, which can
cost the owner money, so it is for administrators only. The
result lists the caches it found (WP Engine, Cloudflare plugin, LiteSpeed, WP Rocket, W3TC,
Kinsta, SiteGround); an empty list means the host's cache must be purged from the host.

## Reversibility

Content has revisions; widgets and snippets keep revisions in the plugin; options do not.
Before changing an option or running PHP that writes broadly, capture the current state in
your message so it can be restored.
