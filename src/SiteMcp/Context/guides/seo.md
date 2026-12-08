# SEO on a WPOS site

WPOS ships its own SEO engine (metadata, sitemaps, robots, redirects, schema, llms.txt).
The `seo_*` tools read and write it. If another SEO plugin is active (Yoast, Rank Math,
AIOSEO), WPOS mirrors into it where it can; still write through `seo_*`.

## Per page or post

- `seo_get_metadata(id)` shows title, description, canonical, robots, Open Graph, Twitter,
  schema type and the current scores.
- `seo_update_metadata(id, fields)` with any of `meta_title`, `meta_description`,
  `canonical_url`, `robots_directives` (e.g. `noindex,follow`), `og_title`, `og_description`,
  `og_image` (URL), `og_image_id` (media-library ID: adds image size, type and alt), `twitter_*`, `schema_type` (`WebPage`, `Article`, `Product`,
  `LocalBusiness`, `FAQPage`, …), `focus_entities` (list of the page's main topics).
- `seo_analyze_post(id)` scores the content and returns concrete recommendations. Run it after
  writing, fix what it flags, run again.
- `seo_suggest_links(id)` proposes internal links from the site's own content.

Standards: titles 50–60 characters with the brand at the end; descriptions 140–160 characters
that say what the page offers and to whom; one canonical per page; `og_image` at least
1200×630. Never noindex a page unless asked.

## Archive pages

The same two tools cover archives: `object_type: "term"` with the term ID (category, tag,
custom taxonomy), `"user"` with the user ID (author archive), or `"archive"` with `id: 0` and
`archive_post_type` (post-type archive). Unset fields fall back to the archive's name and
description and the site's default image.

## Site-wide

- `seo_dashboard` — scores across the site, what is missing metadata, recent audits.
- `seo_list_metadata(missing_meta:true)` — the backlog. Work through it in batches of ten,
  reading each page before writing its metadata.
- `seo_list_redirects` / `seo_create_redirect(source_url, target_url, status_code)` /
  `seo_delete_redirect(id, source_url)`. Use 301 for moved content, 410 for gone. Create a redirect every time
  a slug changes or a page is deleted. Delete with both the id and the source_url the list
  returned; a mismatch, or a bare id, is refused (409) rather than removing another redirect. Rows listed as
  `legacy_only` are not served: re-create them to make them live.
  Redirects match on the path only and carry the visitor's query string to the target (the
  target's own parameters win). A target on this site gets the whole query; an external target
  gets only campaign keys (`utm_*`, `gclid`, `fbclid`, `msclkid`, `ref_page`, `ref_cta`), so
  visitor parameters such as `email=` or `token=` never reach another domain. The SEO setting
  `redirect_forward_all_query` forwards the whole query everywhere; only turn it on when the
  user asks. End the target with a bare `?` (`https://example.com/page?`) to forward nothing.
- `seo_get_robots` / `seo_update_robots(custom_rules, ai_crawler_rules)` — keep crawlers on
  public content; `ai_crawler_rules` allows or blocks named AI crawlers.
- Sitemaps and llms.txt regenerate automatically.
- `seo_get_llms_txt` / `seo_update_llms_txt(summary, intro, sections, important_pages,
  include_pages, exclude_pages)` — curate /llms.txt from settings instead of a snippet: a
  one-line summary, an intro, extra sections of links or notes, and pages to feature, always
  list or never list (ids or paths). Each list replaces the stored one; read it first.
- `seo_regenerate_generated_schema` — rebuilds JSON-LD that an older WPOS generator stored
  (wordCount 0, a "| Site" headline). Run it as a dry run first and review `candidate_posts`
  with the user. Graphs with a property the generator never writes, or a different node list,
  are never touched. An unstamped graph with the generator's node list and only property names
  it writes is rebuilt even if values were edited or properties removed
  (`reason: unstamped_generator_shape`): ask before applying those. The replaced graph is kept
  as a backup and in the undo log.

## An SEO pass, in order

1. `seo_dashboard`, then `seo_list_metadata(missing_meta:true)`.
2. For each page: read it (`wp_get_page`), write title/description/schema, `seo_analyze_post`,
   act on the top recommendation only if it changes content the user would accept.
3. Check redirects for every slug you changed.
4. Report: pages touched, before/after scores, anything you deliberately left alone.
