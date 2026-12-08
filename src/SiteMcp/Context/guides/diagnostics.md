# Diagnosing problems

Read-only tools first, in this order. Most problems are visible by step 3.

1. `wp_diagnostics` — versions, memory, limits, active plugins and theme, cron, debug
   settings, disk. Compare against what the user describes (a "slow site" with 64MB memory
   limit; an "update failed" with a full disk).
2. `wp_log_tail(source:"debug", lines:200, grep:"Fatal|Warning|Deprecated")` — the WordPress
   debug log. Then `source:"php"` for the PHP error log and `source:"wpos"` for the plugin's.
3. Reproduce: fetch the page (`wp_rest_call GET /wp/v2/pages/{id}`) and look at
   `content.rendered`; an empty Elementor section usually means a widget error (see
   `wpos-widgets`, test-render).
4. `wp_db_schema` and `wp_db_query(sql)` — read-only SELECTs, secrets redacted. Typical:
   `SELECT option_name, LENGTH(option_value) FROM wp_options WHERE autoload='yes' ORDER BY 2
   DESC LIMIT 20` (bloat), `SELECT COUNT(*) FROM wp_posts WHERE post_type='revision'`,
   `SELECT * FROM wp_options WHERE option_name LIKE '%transient%' LIMIT 50`.
5. `wp_fs_list(path)` / `wp_fs_read(path)` — theme and plugin files, `.htaccess`, `robots.txt`.
   `wp-config.php` and backups are refused by design.

## Common patterns

| Symptom | Look at |
|---------|---------|
| White screen / 500 | debug log fatal; last plugin activated (`wp_diagnostics`); tell the owner which plugin to deactivate in wp-admin (plugin routes are not reachable over MCP) |
| Page saves but looks unchanged | caching plugin or CDN; Elementor CSS regenerate (`wp_run_php`: `\Elementor\Plugin::$instance->files_manager->clear_cache();`) |
| Section missing on Elementor page | widget test-render; `wp_log_tail grep:"EWB Widget Error"` |
| Slow admin | autoload bloat query; `wp_list_options(exclude_transients:false)`; cron backlog in diagnostics |
| 404 on new page | permalinks: `wp_rest_call POST /wpcursor-ewb/v2/permalink-structure` with the current structure to flush |
| Emails not sent | no tool for SMTP; check `wpos_site_info` (active plugins) for a mailer and report |
| Login issues | never reset passwords unasked; check user role and `wp_log_tail grep:"login"` |

## Fixing

Fix the smallest thing that explains the symptom, verify by reproducing again, then explain
the cause in one sentence. Do not "clean up" unrelated warnings while you are there.
