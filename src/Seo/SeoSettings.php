<?php
/**
 * The site-wide SEO settings (`wpos_seo_settings`) merged over their defaults.
 *
 * The option is only written when someone saves SEO settings or robots rules, and
 * nothing seeds it on activation. Every reader must therefore merge the defaults:
 * a raw `get_option()` on a site that never saved settings sees `[]`, so an
 * `enable_*` flag that defaults to true reads as off (PG-089: redirects were
 * never served and AI-crawler rules never printed on such sites, while
 * GET /seo/settings reported them on).
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

final class SeoSettings
{
    public const OPTION = 'wpos_seo_settings';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'site_title_template' => '%site_name% - %tagline%',
            'post_title_template' => '%title% | %site_name%',
            'page_title_template' => '%title% | %site_name%',
            'separator' => '|',
            'organization_name' => \function_exists('get_bloginfo') ? \get_bloginfo('name') : '',
            'organization_logo' => '',
            'organization_type' => 'Organization',
            'default_og_image' => '',
            'twitter_card_type' => 'summary_large_image',
            'enable_schema' => true,
            'enable_og' => true,
            'enable_twitter' => true,
            'enable_sitemap' => true,
            'enable_robots_manager' => true,
            'enable_llms_txt' => true,
            'enable_redirects' => true,
            // PG-088: redirects forward the visitor's whole query only to same-site
            // targets; external targets get utm_*/gclid/fbclid/msclkid/ref_page/
            // ref_cta. True forwards the whole query everywhere (RedirectQuery).
            'redirect_forward_all_query' => false,
            'llms_important_pages' => [],
            // PG-031: robots and sitemap rules (all off = WordPress's behaviour).
            // A noindexed post type, taxonomy or author archive also leaves the
            // sitemap (ArchiveSeo for robots, SitemapProvider for the sitemap).
            'noindex_post_types' => [],
            'noindex_taxonomies' => [],
            'noindex_author_archives' => false,
            'noindex_date_archives' => false,
            'sitemap_exclude_post_types' => [],
            'sitemap_exclude_taxonomies' => [],
            'sitemap_exclude_users' => false,
            // PG-034: owner-written llms.txt parts; empty keeps the generated file
            // as it was (tagline summary, no intro, no extra sections).
            'llms_summary' => '',
            'llms_intro' => '',
            'llms_sections' => [],
            'llms_include_pages' => [],
            'llms_exclude_pages' => [],
            'ai_crawler_rules' => [
                'GPTBot' => 'allow',
                'Claude-Web' => 'allow',
                'PerplexityBot' => 'allow',
                'Applebot-Extended' => 'allow',
            ],
        ];
    }

    /**
     * The stored settings over the defaults (same merge as wp_parse_args for an
     * array: stored keys win, missing keys fall back).
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $stored = \get_option(self::OPTION, []);

        return \is_array($stored) ? \array_merge(self::defaults(), $stored) : self::defaults();
    }
}
