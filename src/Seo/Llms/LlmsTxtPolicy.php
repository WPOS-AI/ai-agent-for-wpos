<?php
/**
 * Pure inclusion rules for llms.txt (no WordPress calls, unit-testable).
 *
 * @package WPOS\Seo\Llms
 */

namespace WPOS\Seo\Llms;

defined('ABSPATH') || exit;

final class LlmsTxtPolicy
{
    /**
     * Path patterns never listed. For pages, a pattern without "*" matches the path itself,
     * anything below it, or a page whose first or last path segment equals it. For every other
     * post type it matches only the exact path or exact slug path (so a recipe post called
     * "cookies" or a post under a /legal/ category is not dropped; `_wpos_llms_exclude`
     * remains the per-post override).
     * Patterns with "*" use fnmatch on the whole path. Filterable by the caller
     * through `wpos_llms_exclude_paths`.
     *
     * @return list<string>
     */
    public static function defaultExcludePatterns(): array
    {
        return [
            '/login', '/log-in', '/signin', '/sign-in', '/signup', '/sign-up', '/register', '/lost-password',
            '/wp-login.php', '/wp-admin', '/account', '/my-account', '/cart', '/checkout', '/order-received',
            '/thank-you', '/privacy', '/privacy-policy', '/terms', '/terms-of-service', '/terms-and-conditions',
            '/terms-of-use', '/legal', '/cookie', '/cookies', '/cookie-policy', '/refund-policy', '/refunds',
            '/disclaimer', '/dpa', '/gdpr', '/acceptable-use', '/acceptable-use-policy',
        ];
    }

    /**
     * `slug_path` (optional) is the permalink-independent path built from the post_name chain
     * (page hierarchy). It is matched in addition to `path`, so exclusion works with plain
     * permalinks (`/?page_id=12`) where the URL path says nothing about the page.
     *
     * @param array{status:string,password:bool,post_type:string,path:string,noindex:bool,force_exclude:bool,force_include:bool,slug_path?:string} $facts
     * @param list<string> $patterns
     * @return string|null null = include; otherwise the reason code
     */
    public static function exclusionReason(array $facts, array $patterns): ?string
    {
        if (($facts['post_type'] ?? '') === 'attachment') {
            return 'type';
        }
        if (($facts['status'] ?? '') !== 'publish') {
            return 'status';
        }
        if (!empty($facts['password'])) {
            return 'password';
        }
        if (!empty($facts['noindex'])) {
            return 'noindex';
        }
        if (!empty($facts['force_exclude'])) {
            return 'override';
        }
        if (empty($facts['force_include'])) {
            $exactOnly = ($facts['post_type'] ?? '') !== 'page';
            foreach ([(string) ($facts['path'] ?? ''), (string) ($facts['slug_path'] ?? '')] as $candidate) {
                if ($candidate !== '' && self::isExcludedPath($candidate, $patterns, $exactOnly)) {
                    return 'path';
                }
            }
        }
        return null;
    }

    /**
     * @param list<string> $patterns
     * @param bool $exactOnly true for non-page types: exact path (or fnmatch pattern) only, no prefix or segment matching
     */
    public static function isExcludedPath(string $path, array $patterns, bool $exactOnly = false): bool
    {
        $path = '/' . trim(strtolower($path), '/');
        $segments = $path === '/' ? [] : explode('/', trim($path, '/'));
        // WordPress de-duplicates colliding slugs as "-2", "-3": treat those as the same page.
        $first = $segments ? '/' . preg_replace('/-\d+$/', '', $segments[0]) : '';
        $last = $segments ? '/' . preg_replace('/-\d+$/', '', $segments[count($segments) - 1]) : '';

        foreach ($patterns as $pattern) {
            $pattern = '/' . ltrim(strtolower(trim((string) $pattern)), '/');
            if ($pattern === '/') {
                continue;
            }
            if (strpos($pattern, '*') !== false) {
                if (fnmatch($pattern, $path) || fnmatch(rtrim($pattern, '*') . '*', $path)) {
                    return true;
                }
                continue;
            }
            $bare = rtrim($pattern, '/');
            if ($exactOnly) {
                if ($path === $bare) {
                    return true;
                }
                continue;
            }
            if ($path === $bare || strpos($path, $bare . '/') === 0 || $first === $bare || $last === $bare) {
                return true;
            }
        }
        return false;
    }

    public static function robotsHasNoindex(?string $directives): bool
    {
        if ($directives === null || $directives === '') {
            return false;
        }
        foreach (preg_split('/[\s,]+/', strtolower($directives)) ?: [] as $token) {
            if ($token === 'noindex' || $token === 'none') {
                return true;
            }
        }
        return false;
    }

    /** Yoast `_yoast_wpseo_meta-robots-noindex`: 1 = noindex, 2 = index, 0/'' = default. */
    public static function yoastNoindex($value): bool
    {
        return (string) $value === '1';
    }

    /** RankMath `rank_math_robots`: list (or serialized list) of directives. */
    public static function rankMathNoindex($value): bool
    {
        if (is_string($value) && $value !== '') {
            $un = @unserialize($value, ['allowed_classes' => false]);
            $value = $un === false ? [$value] : $un;
        }
        return is_array($value) && in_array('noindex', array_map('strval', $value), true);
    }
}
