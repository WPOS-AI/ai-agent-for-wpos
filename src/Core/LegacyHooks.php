<?php
/**
 * Pre-rename public hooks, kept working for third-party code.
 *
 * Every filter and action the plugin fires moved from a `wpcursor_*` /
 * `wpcursor_ewb/*` name to `wpos_*` / `wpos/*`. Site code and other plugins
 * may still hook the old names, so each old name is fired too, as a
 * deprecated hook, right after the plugin's own callbacks at priority 10:
 * apply_filters_deprecated() / do_action_deprecated() tell a developer which
 * name to move to, and nothing runs when nobody hooked the old name.
 *
 * @package WPOS\Core
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class LegacyHooks
{
    /** Version reported in the deprecation notice. */
    private const SINCE = '2.8.0';

    /** Old filter => new filter (old-name aliases). */
    public const FILTERS = [
        'wpcursor_404_session_cookie_prefixes' => 'wpos_404_session_cookie_prefixes',
        'wpcursor_abilities_run_user_id' => 'wpos_abilities_run_user_id',
        'wpcursor_ability_providers' => 'wpos_ability_providers',
        'wpcursor_api_read_max_bytes' => 'wpos_api_read_max_bytes',
        'wpcursor_cache_memcached_read_timeout' => 'wpos_cache_memcached_read_timeout',
        'wpcursor_cache_memcached_timeout' => 'wpos_cache_memcached_timeout',
        'wpcursor_cache_redis_read_timeout' => 'wpos_cache_redis_read_timeout',
        'wpcursor_cache_redis_timeout' => 'wpos_cache_redis_timeout',
        'wpcursor_cache_reprobe_seconds' => 'wpos_cache_reprobe_seconds',
        'wpcursor_ewb/allowed_url_protocols' => 'wpos/allowed_url_protocols',
        'wpcursor_ewb/assets/frontend_mode' => 'wpos/assets/frontend_mode',
        'wpcursor_ewb/assets/page_uses' => 'wpos/assets/page_uses',
        'wpcursor_ewb/data_source/expose_protected_meta' => 'wpos/data_source/expose_protected_meta',
        'wpcursor_ewb/data_source/items' => 'wpos/data_source/items',
        'wpcursor_ewb/data_source/posts_fields' => 'wpos/data_source/posts_fields',
        'wpcursor_ewb/gutenberg/dynamic_post_types' => 'wpos/gutenberg/dynamic_post_types',
        'wpcursor_ewb/gutenberg/render_capability' => 'wpos/gutenberg/render_capability',
        'wpcursor_ewb/render/dedupe_widget_assets' => 'wpos/render/dedupe_widget_assets',
        'wpcursor_ewb/render/output' => 'wpos/render/output',
        'wpcursor_ewb/render/params' => 'wpos/render/params',
        'wpcursor_ewb/rest_api/validate_url' => 'wpos/rest_api/validate_url',
        'wpcursor_ewb/template/css' => 'wpos/template/css',
        'wpcursor_ewb/template/html' => 'wpos/template/html',
        'wpcursor_ewb/template/js' => 'wpos/template/js',
        'wpcursor_ewb/widget/definition' => 'wpos/widget/definition',
        'wpcursor_ewb_chat_capability' => 'wpos_chat_capability',
        'wpcursor_ewb_cpt_template_denied_types' => 'wpos_cpt_template_denied_types',
        'wpcursor_ewb_rate_limit' => 'wpos_rate_limit',
        'wpcursor_ewb_seo_wp_cron_disabled' => 'wpos_seo_wp_cron_disabled',
        'wpcursor_ewb_theme_css_file' => 'wpos_theme_css_file',
        'wpcursor_gutenberg_block_post_types' => 'wpos_gutenberg_block_post_types',
        'wpcursor_hide_user_list' => 'wpos_hide_user_list',
        'wpcursor_introspect_allowed_path_override' => 'wpos_introspect_allowed_path_override',
        'wpcursor_introspect_denied_paths' => 'wpos_introspect_denied_paths',
        'wpcursor_introspect_redacted_columns' => 'wpos_introspect_redacted_columns',
        'wpcursor_llms_exclude_paths' => 'wpos_llms_exclude_paths',
        'wpcursor_llms_file_path' => 'wpos_llms_file_path',
        'wpcursor_llms_important_max' => 'wpos_llms_important_max',
        'wpcursor_llms_important_pages' => 'wpos_llms_important_pages',
        'wpcursor_llms_important_top_linked' => 'wpos_llms_important_top_linked',
        'wpcursor_llms_known_writers' => 'wpos_llms_known_writers',
        'wpcursor_llms_max_entries' => 'wpos_llms_max_entries',
        'wpcursor_llms_network_state' => 'wpos_llms_network_state',
        'wpcursor_llms_post_noindex' => 'wpos_llms_post_noindex',
        'wpcursor_llms_post_types' => 'wpos_llms_post_types',
        'wpcursor_llms_txt_content' => 'wpos_llms_txt_content',
        'wpcursor_migration_path_carried' => 'wpos_migration_path_carried',
        'wpcursor_page_cache_auto_purge' => 'wpos_page_cache_auto_purge',
        'wpcursor_page_cache_is_site_part' => 'wpos_page_cache_is_site_part',
        'wpcursor_preview_allowed_origins' => 'wpos_preview_allowed_origins',
        'wpcursor_preview_frame_sitewide' => 'wpos_preview_frame_sitewide',
        'wpcursor_preview_revision_held_meta_prefixes' => 'wpos_preview_revision_held_meta_prefixes',
        'wpcursor_preview_revision_meta_keys' => 'wpos_preview_revision_meta_keys',
        'wpcursor_seo_backfill_negative_ttl' => 'wpos_seo_backfill_negative_ttl',
        'wpcursor_site_agents_link_domains' => 'wpos_site_agents_link_domains',
        'wpcursor_site_agents_post_types' => 'wpos_site_agents_post_types',
        'wpcursor_site_mcp_credits_per_call' => 'wpos_site_mcp_credits_per_call',
        'wpcursor_site_mcp_run_user_id' => 'wpos_site_mcp_run_user_id',
        'wpcursor_site_mcp_tool_surface' => 'wpos_site_mcp_tool_surface',
        'wpcursor_template_divi_active' => 'wpos_template_divi_active',
        'wpcursor_template_divi_version' => 'wpos_template_divi_version',
        'wpcursor_template_multi_builder' => 'wpos_template_multi_builder',
        'wpcursor_transfer_option_excluded' => 'wpos_transfer_option_excluded',
        'wpcursor_transfer_post_types' => 'wpos_transfer_post_types',
        'wpcursor_transfer_retry_delays' => 'wpos_transfer_retry_delays',
        'wpcursor_transfer_taxonomies' => 'wpos_transfer_taxonomies',
        'wpcursor_transfer_theme_slugs' => 'wpos_transfer_theme_slugs',
    ];

    /** Old action => new action (old-name aliases). */
    public const ACTIONS = [
        'wpcursor_ewb/data_sources/register' => 'wpos/data_sources/register',
        'wpcursor_ewb/divi/module_slots_exhausted' => 'wpos/divi/module_slots_exhausted',
        'wpcursor_ewb/twig/extensions' => 'wpos/twig/extensions',
        'wpcursor_ewb/widgets/register' => 'wpos/widgets/register',
        'wpcursor_ewb_themes_changed' => 'wpos_themes_changed',
        'wpcursor_page_cache_purged' => 'wpos_page_cache_purged',
        'wpcursor_site_agents_lead_created' => 'wpos_site_agents_lead_created',
        'wpcursor_widget_updated' => 'wpos_widget_updated',
    ];

    /** Bridge every old name. Runs once, before the plugin fires any hook. */
    public static function register(): void
    {
        foreach (self::FILTERS as $old => $new) {
            add_filter($new, static function (...$args) use ($old, $new) {
                if (!has_filter($old)) {
                    return $args[0] ?? null;
                }

                return apply_filters_deprecated($old, $args, self::SINCE, $new);
            }, 10, 99);
        }
        foreach (self::ACTIONS as $old => $new) {
            add_action($new, static function (...$args) use ($old, $new): void {
                if (has_action($old)) {
                    do_action_deprecated($old, $args, self::SINCE, $new);
                }
            }, 10, 99);
        }
    }
}
