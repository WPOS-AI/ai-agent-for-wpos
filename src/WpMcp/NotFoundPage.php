<?php
/**
 * Site 404 page (PG-036)
 *
 * Lets the site assign a page (block editor or Elementor) as its "not found"
 * page. On a 404 the page is rendered inside the site header/footer, in the
 * full-width shell (views/page-404.php), while the main query stays the 404
 * query: the status stays 404, canonical and SEO tags stay off it, and no
 * public URL is needed (the page may be a draft or private).
 *
 * Core's WP::handle_404() sends nocache_headers() on every 404, so every bad
 * URL a bot probes used to cost a full uncached render. For logged-out
 * visitors this sends a short public max-age instead (default 300 s, 0 keeps
 * core's no-cache).
 *
 * The page is noindex (X-Robots-Tag and robots meta) on the 404 and on its own
 * URL when it has one, and it is left out of the core sitemap.
 *
 * Replaces the three wpos.ai snippets (main-query swap, slug lock, sitemap
 * exclusion).
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

class NotFoundPage
{
    /** Option: ['page_id' => int, 'cache_max_age' => int]. */
    public const OPTION_NAME = 'wpos_404_page';

    public const DEFAULT_MAX_AGE = 300;
    public const MAX_MAX_AGE = 86400;

    /** Statuses a 404 page may have: it is rendered by id, so it needs no public URL. */
    public const RENDERABLE_STATUSES = ['publish', 'private', 'draft', 'pending', 'future'];

    /** The page being rendered as the 404 for this request (0 = none). */
    private static int $activePageId = 0;

    public function init(): void
    {
        add_filter('template_include', [$this, 'templateInclude'], 1000);
        // After core's handle_404() (inside wp()) and after redirect_canonical (10).
        add_action('template_redirect', [$this, 'sendHeaders'], 999);
        add_filter('wp_robots', [$this, 'filterRobots'], 100);
        add_filter('body_class', [$this, 'bodyClass']);
        add_filter('wp_sitemaps_posts_query_args', [$this, 'excludeFromSitemap'], 20, 2);
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', [$this, 'excludeIds']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueElementorCss']);
    }

    // ------------------------------------------------------------------ settings

    /**
     * The stored setting, normalised.
     *
     * @return array{page_id:int, cache_max_age:int}
     */
    public static function settings(): array
    {
        $raw = get_option(self::OPTION_NAME, []);
        return self::normalise(is_array($raw) ? $raw : []);
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{page_id:int, cache_max_age:int}
     */
    public static function normalise(array $raw): array
    {
        $pageId = isset($raw['page_id']) && is_numeric($raw['page_id']) ? max(0, (int) $raw['page_id']) : 0;

        return [
            'page_id' => $pageId,
            'cache_max_age' => self::clampMaxAge($raw['cache_max_age'] ?? self::DEFAULT_MAX_AGE),
        ];
    }

    /** Seconds, 0..MAX_MAX_AGE; anything unreadable is the default. */
    public static function clampMaxAge($value): int
    {
        if (!is_numeric($value)) {
            return self::DEFAULT_MAX_AGE;
        }

        return max(0, min(self::MAX_MAX_AGE, (int) $value));
    }

    /**
     * Whether a post can serve as the 404 page.
     *
     * @param object|null $post
     */
    public static function isUsablePage($post): bool
    {
        return is_object($post)
            && ($post->post_type ?? '') === 'page'
            && in_array($post->post_status ?? '', self::RENDERABLE_STATUSES, true)
            && empty($post->post_password);
    }

    /** The assigned page id when it can be rendered now, else 0. */
    public static function usablePageId(): int
    {
        $pageId = self::settings()['page_id'];
        if ($pageId <= 0) {
            return 0;
        }

        return self::isUsablePage(get_post($pageId)) ? $pageId : 0;
    }

    /**
     * Assign the 404 page.
     *
     * @param array{cache_max_age?:mixed} $options
     */
    public function set(int $pageId, array $options = []): array
    {
        $page = $pageId > 0 ? get_post($pageId) : null;
        if (!$page) {
            return ['success' => false, 'error' => 'Page not found'];
        }
        if ($page->post_type !== 'page') {
            return ['success' => false, 'error' => 'Must be a WordPress page'];
        }
        if (!self::isUsablePage($page)) {
            return [
                'success' => false,
                'error' => 'The page must be published, private, draft, pending or scheduled, and not password protected (it is ' . $page->post_status . ').',
            ];
        }

        $current = self::settings();
        $settings = [
            'page_id' => $pageId,
            'cache_max_age' => array_key_exists('cache_max_age', $options) && $options['cache_max_age'] !== null
                ? self::clampMaxAge($options['cache_max_age'])
                : $current['cache_max_age'],
        ];
        update_option(self::OPTION_NAME, $settings);

        return ['success' => true, 'message' => "404 page set to '{$page->post_title}'"] + self::info();
    }

    /** Unassign the 404 page; the page itself is kept. */
    public function clear(): array
    {
        $previous = self::settings()['page_id'];
        delete_option(self::OPTION_NAME);

        return [
            'success' => true,
            'message' => 'Site 404 page cleared; the theme\'s 404 template is used again. The page itself was not deleted.',
            'removed_page_id' => $previous ?: null,
        ];
    }

    /** What is assigned, for the tools and site_get_header_footer. */
    public static function info(): array
    {
        $settings = self::settings();
        $pageId = $settings['page_id'];
        if ($pageId <= 0) {
            return ['page_id' => null, 'active' => false, 'cache_max_age' => $settings['cache_max_age']];
        }

        $page = get_post($pageId);
        $info = [
            'page_id' => $pageId,
            'page_title' => $page ? (string) $page->post_title : null,
            'page_status' => $page ? (string) $page->post_status : null,
            'active' => self::isUsablePage($page),
            'cache_max_age' => $settings['cache_max_age'],
        ];
        if ($page) {
            $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
            $info['edit_url'] = admin_url('post.php?post=' . $pageId . '&action=' . ($isElementor ? 'elementor' : 'edit'));
        }
        if (!$info['active']) {
            $info['warnings'] = ['The assigned page is missing, trashed or password protected, so the theme\'s 404 template is used.'];
        } elseif ($page->post_status === 'publish') {
            $info['notes'] = ['The page is published, so its own URL still answers 200 (noindex, left out of the sitemap). Make it a draft or private if it should have no public URL.'];
        }

        return $info;
    }

    // ------------------------------------------------------------------ front end

    public static function activePageId(): int
    {
        return self::$activePageId;
    }

    /**
     * On a 404 with a usable page assigned, render it in the full-width shell.
     * The main query is left alone, so the status stays 404.
     */
    public function templateInclude($template)
    {
        if (!is_404() || $this->isElementorPreview()) {
            return $template;
        }
        $pageId = self::usablePageId();
        if ($pageId <= 0) {
            return $template;
        }

        self::$activePageId = $pageId;

        return WPOS_PATH . 'views/page-404.php';
    }

    /**
     * Headers for a 404 served with the site 404 page: noindex, and for
     * logged-out visitors a short public max-age replacing core's no-cache.
     */
    public function sendHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        $pageId = self::usablePageId();
        if ($pageId <= 0) {
            return;
        }

        if (is_404()) {
            header('X-Robots-Tag: noindex', false);
            // Logged out is not anonymous: a cart, comment-author or other
            // session cookie can personalise the page (mini-cart), so keep no-cache.
            $maxAge = is_user_logged_in() || self::hasSessionCookie($_COOKIE) ? 0 : self::settings()['cache_max_age'];
            foreach (self::cacheHeaders($maxAge, time()) as $name => $value) {
                header($name . ': ' . $value, true);
            }
            if ($maxAge > 0 && function_exists('header_remove')) {
                header_remove('Pragma');
            }
            return;
        }

        if (is_page($pageId)) {
            header('X-Robots-Tag: noindex', false);
        }
    }

    /**
     * Does the request carry a cookie that can personalise a page? WordPress
     * (wordpress_*, wp-postpass_*, comment_author_*), WooCommerce
     * (woocommerce_*, wp_woocommerce_session_*) and anything added through the
     * `wpos_404_session_cookie_prefixes` filter.
     *
     * @param array<string,mixed> $cookies
     */
    public static function hasSessionCookie(array $cookies): bool
    {
        if (!$cookies) {
            return false;
        }
        $prefixes = ['wordpress_', 'wp-postpass_', 'comment_author_', 'woocommerce_', 'wp_woocommerce_session_', 'wp-settings-'];
        if (function_exists('apply_filters')) {
            $prefixes = (array) apply_filters('wpos_404_session_cookie_prefixes', $prefixes);
        }
        foreach (array_keys($cookies) as $name) {
            foreach ($prefixes as $prefix) {
                if (is_string($prefix) && $prefix !== '' && strncmp((string) $name, $prefix, strlen($prefix)) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The cache headers replacing core's nocache_headers() on a 404; none
     * (core's stay) when $maxAge is 0.
     *
     * @return array<string,string>
     */
    public static function cacheHeaders(int $maxAge, int $now): array
    {
        $maxAge = self::clampMaxAge($maxAge);
        if ($maxAge <= 0) {
            return [];
        }

        return [
            'Cache-Control' => 'public, max-age=' . $maxAge,
            'Expires' => gmdate('D, d M Y H:i:s', $now + $maxAge) . ' GMT',
        ];
    }

    /** noindex on the rendered 404 and on the 404 page's own URL. */
    public function filterRobots($robots)
    {
        $robots = is_array($robots) ? $robots : [];
        $pageId = self::usablePageId();
        if ($pageId > 0 && (is_404() || is_page($pageId))) {
            $robots['noindex'] = true;
            $robots['follow'] = true;
            unset($robots['index']);
        }

        return $robots;
    }

    public function bodyClass($classes)
    {
        $classes = is_array($classes) ? $classes : [];
        if (self::$activePageId > 0) {
            $classes[] = 'wpos-fullwidth';
            $classes[] = 'wpos-404';
            // Pre-rename classes, kept for site CSS that targets them.
            $classes[] = 'wpcursor-fullwidth';
            $classes[] = 'wpcursor-404';
        }

        return $classes;
    }

    /** Leaves the 404 page out of the core sitemap. */
    public function excludeFromSitemap($args, $postType = '')
    {
        $args = is_array($args) ? $args : [];
        $pageId = self::settings()['page_id'];
        if ($pageId > 0 && $postType === 'page') {
            $existing = isset($args['post__not_in']) && is_array($args['post__not_in']) ? $args['post__not_in'] : [];
            $args['post__not_in'] = array_values(array_unique(array_merge($existing, [$pageId])));
        }

        return $args;
    }

    /** Yoast's sitemap exclusion list. */
    public function excludeIds($ids)
    {
        $ids = is_array($ids) ? $ids : [];
        $pageId = self::settings()['page_id'];
        if ($pageId > 0 && !in_array($pageId, $ids, true)) {
            $ids[] = $pageId;
        }

        return $ids;
    }

    /** Elementor's post CSS in <head>, not printed late in the body. */
    public function enqueueElementorCss(): void
    {
        $pageId = self::$activePageId;
        if ($pageId <= 0 || get_post_meta($pageId, '_elementor_edit_mode', true) !== 'builder') {
            return;
        }
        if (class_exists('\Elementor\Core\Files\CSS\Post')) {
            \Elementor\Core\Files\CSS\Post::create($pageId)->enqueue();
        }
    }

    /**
     * The 404 page's content: Elementor's render for an Elementor page, else
     * the_content with the page as the global post (blocks that read the
     * current post see the 404 page). The main query is not touched.
     */
    public static function renderContent(int $pageId): string
    {
        $page = get_post($pageId);
        if (!self::isUsablePage($page)) {
            return '';
        }

        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
        if ($isElementor && class_exists('\Elementor\Plugin')) {
            // A 404 queries no Elementor document, so Elementor has enqueued nothing yet.
            \Elementor\Plugin::instance()->frontend->enqueue_styles();
            \Elementor\Plugin::instance()->frontend->enqueue_scripts();
            $content = (string) \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($pageId);
            if ($content !== '') {
                return $content;
            }
        }

        $previous = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $page;
        setup_postdata($page);
        try {
            return (string) apply_filters('the_content', $page->post_content);
        } finally {
            $GLOBALS['post'] = $previous;
            if ($previous) {
                setup_postdata($previous);
            }
        }
    }

    private function isElementorPreview(): bool
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::instance()->preview)) {
            return false;
        }

        return \Elementor\Plugin::instance()->preview->is_preview_mode();
    }
}
