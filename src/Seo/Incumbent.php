<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * Detects an incumbent SEO plugin (Yoast / Rank Math / AIOSEO) so WPOS yields the
 * <head> to it instead of emitting a second title / canonical / meta / JSON-LD set.
 *
 * "Active" means the plugin is loaded in THIS request (its constant / class /
 * function exists) or is listed as active (single site or network). A plugin that is
 * deactivated but left its post meta behind does NOT make us yield: nobody else
 * would emit the head, so we keep rendering; {@see self::hasLeftoverMeta()} reports
 * that case so the caller can warn instead of silently dropping tags.
 */
final class Incumbent
{
    public const YOAST = 'yoast';
    public const RANKMATH = 'rankmath';
    public const AIOSEO = 'aioseo';

    /** Active-plugin basenames per incumbent. */
    private const PLUGINS = [
        self::YOAST => ['wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php'],
        self::RANKMATH => ['seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php'],
        self::AIOSEO => ['all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php'],
    ];

    /** A post-meta key each incumbent writes once a post has SEO data. */
    private const META_KEYS = [
        self::YOAST => ['_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_canonical'],
        self::RANKMATH => ['rank_math_title', 'rank_math_description', 'rank_math_canonical_url'],
        self::AIOSEO => ['_aioseo_title', '_aioseo_description'],
    ];

    /** @return 'yoast'|'rankmath'|'aioseo'|null the active incumbent, or null when standalone */
    public static function detect(): ?string
    {
        if (\defined('WPSEO_VERSION') || \class_exists('WPSEO_Options', false)) {
            return self::YOAST;
        }
        if (\class_exists('RankMath', false) || \defined('RANK_MATH_VERSION')) {
            return self::RANKMATH;
        }
        if (\function_exists('aioseo') || \defined('AIOSEO_VERSION')) {
            return self::AIOSEO;
        }

        return self::detectFromActiveList(self::activePlugins());
    }

    /**
     * Pure: first incumbent whose basename is in the active list.
     *
     * @param list<string> $active
     */
    public static function detectFromActiveList(array $active): ?string
    {
        foreach (self::PLUGINS as $id => $basenames) {
            if (array_intersect($basenames, $active) !== []) {
                return $id;
            }
        }

        return null;
    }

    /** The incumbent whose meta is on this post even though its plugin is not active. */
    public static function hasLeftoverMeta(int $postId): ?string
    {
        if ($postId <= 0 || !\function_exists('get_post_meta')) {
            return null;
        }
        foreach (self::META_KEYS as $id => $keys) {
            foreach ($keys as $key) {
                if ((string) \get_post_meta($postId, $key, true) !== '') {
                    return $id;
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function activePlugins(): array
    {
        if (!\function_exists('get_option')) {
            return [];
        }
        $active = (array) \get_option('active_plugins', []);
        if (\function_exists('is_multisite') && \is_multisite() && \function_exists('get_site_option')) {
            $active = array_merge($active, array_keys((array) \get_site_option('active_sitewide_plugins', [])));
        }

        return array_values(array_map('strval', $active));
    }
}
