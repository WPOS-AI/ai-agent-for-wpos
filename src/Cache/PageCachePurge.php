<?php
/**
 * Host page-cache and CDN purges (PG-059).
 *
 * WordPress caches nothing at the edge itself; the host or a cache plugin does,
 * and each one has its own public purge call. Before this class the plugin
 * purged one of them (WP Engine's page cache) for the pages that place a changed
 * widget, and nothing else: a header, footer, template, menu, theme or global CSS
 * change reaches every page, yet every page except the edited one kept serving
 * the old copy, and the CDN in front never changed at all.
 *
 * WHAT TRIGGERS A PURGE
 *  - Site parts (the page set as the WPOS site header/footer or a CPT template,
 *    block templates and template parts, global styles, navigation, Additional
 *    CSS, Elementor/Divi/Bricks theme-builder templates and the Elementor kit),
 *    the header/footer and CPT-template settings, menus, widget areas, a theme
 *    switch and a Customizer save: purge EVERYTHING, since they render on (or
 *    style) every page.
 *  - A widget change purges the pages that place it (WidgetDependents), or
 *    everything when one of them is a site part or the pages cannot be listed.
 *  - The agent can purge on demand: POST /wpcursor-ewb/v2/cache/purge (the
 *    wp_purge_page_cache tool).
 *
 * WHEN: queued purges run once, at shutdown. By then the request's writes are
 * committed and the CSS generation is bumped, so a visitor arriving straight
 * after the purge renders the new version instead of re-caching the old one,
 * and ten writes in one request cost one purge (a full purge supersedes any
 * per-page ones).
 *
 * HOW: through each host's or plugin's own public API, every call guarded by
 * function_exists / class_exists / method_exists and wrapped so a host that
 * refuses or throws never fails the write that triggered it. Hosts nothing here
 * knows can listen to `wpos_page_cache_purged`.
 *
 * @package WPOS\Cache
 */

namespace WPOS\Cache;

defined('ABSPATH') || exit;

final class PageCachePurge {

    /** Post types that render on, or style, every page. */
    private const SITEWIDE_POST_TYPES = [
        'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'custom_css',
        'elementor_library',
        'et_template', 'et_header_layout', 'et_footer_layout', 'et_body_layout', 'et_theme_builder',
        'bricks_template',
    ];

    /** Options whose change reaches every page. */
    private const SITEWIDE_OPTIONS = [
        'wpos_site_header_footer' => 'site header/footer settings changed',
        'wpos_cpt_templates'      => 'post type templates changed',
        'sidebars_widgets'            => 'widget areas changed',
    ];

    private static bool $all = false;
    /** @var array<int,true> */
    private static array $posts = [];
    /** @var array<string,true> */
    private static array $reasons = [];
    private static bool $scheduled = false;
    private static bool $hooked = false;

    /** @var callable|null Test seam: fn(string $kind, string $name): bool, replaces the *_exists probes. */
    private static $probe = null;

    /** Hook the site-wide triggers. Called once, from Plugin::initCacheInvalidation(). */
    public static function registerHooks(): void {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;

        add_action('wp_after_insert_post', [self::class, 'onPostWritten'], 20, 4);
        add_action('wp_trash_post', [self::class, 'onPostRemoved'], 10, 1);
        add_action('before_delete_post', [self::class, 'onPostRemoved'], 10, 1);
        // Elementor stores a document's elements as meta; this fires once they are saved.
        add_action('elementor/document/after_save', [self::class, 'onElementorSaved'], 20, 1);

        foreach (self::SITEWIDE_OPTIONS as $option => $reason) {
            $queue = static function () use ($reason): void {
                self::queueAll($reason);
            };
            add_action('add_option_' . $option, $queue, 10, 0);
            add_action('update_option_' . $option, $queue, 10, 0);
            add_action('delete_option_' . $option, $queue, 10, 0);
        }

        $menus = static function (): void {
            self::queueAll('menu changed');
        };
        add_action('wp_update_nav_menu', $menus, 10, 0);
        add_action('wp_update_nav_menu_item', $menus, 10, 0);
        add_action('wp_delete_nav_menu', $menus, 10, 0);

        add_action('switch_theme', static function (): void {
            self::queueAll('theme switched');
        }, 10, 0);
        add_action('customize_save_after', static function (): void {
            self::queueAll('Customizer saved');
        }, 10, 0);
    }

    // ------------------------------------------------------------------ triggers

    /**
     * @param int           $postId
     * @param \WP_Post|null $post
     * @param bool          $update
     * @param \WP_Post|null $postBefore
     */
    public static function onPostWritten($postId, $post = null, $update = false, $postBefore = null): void {
        $postId = (int) $postId;
        if ($postId <= 0 || self::isRevisionOrAutosave($postId, $post)) {
            return;
        }
        $status = is_object($post) ? (string) ($post->post_status ?? '') : '';
        $before = is_object($postBefore) ? (string) ($postBefore->post_status ?? '') : '';
        // A draft site part renders nowhere; one that is or was live renders everywhere.
        if ($status !== 'publish' && $before !== 'publish') {
            return;
        }
        if (self::isSitePart($postId, $post)) {
            self::queueAll(sprintf('site part #%d changed', $postId));
        }
    }

    /** @param int $postId */
    public static function onPostRemoved($postId): void {
        $postId = (int) $postId;
        if ($postId <= 0 || self::isRevisionOrAutosave($postId, null)) {
            return;
        }
        if (get_post_status($postId) !== 'publish') {
            return;
        }
        if (self::isSitePart($postId)) {
            self::queueAll(sprintf('site part #%d removed', $postId));
        }
    }

    /** @param object $document Elementor document. */
    public static function onElementorSaved($document): void {
        if (!is_object($document) || !method_exists($document, 'get_main_id')) {
            return;
        }
        // Autosaves and drafts (get_main_id() names the parent for those too)
        // change nothing visitors see: only a published save purges.
        if (method_exists($document, 'is_autosave') && $document->is_autosave()) {
            return;
        }
        $saved = method_exists($document, 'get_post') ? $document->get_post() : null;
        if (is_object($saved) && isset($saved->post_status) && $saved->post_status !== 'publish') {
            return;
        }
        $postId = (int) $document->get_main_id();
        if ($postId > 0 && get_post_status($postId) !== 'publish') {
            return;
        }
        if ($postId > 0 && self::isSitePart($postId)) {
            self::queueAll(sprintf('site part #%d changed', $postId));
        }
    }

    /**
     * Does this post render on (or style) more than its own URL?
     *
     * @param \WP_Post|null $post
     */
    public static function isSitePart(int $postId, $post = null): bool {
        if ($postId <= 0) {
            return false;
        }

        $sitePart = in_array($postId, self::sitePartPageIds(), true);

        if (!$sitePart) {
            $type = is_object($post) && isset($post->post_type) ? (string) $post->post_type : (string) get_post_type($postId);
            $sitePart = in_array($type, self::SITEWIDE_POST_TYPES, true);
        }

        if (!$sitePart) {
            $sitePart = (int) get_option('elementor_active_kit', 0) === $postId;
        }

        /**
         * Whether a change to this post must purge every page.
         *
         * @param bool $sitePart
         * @param int  $postId
         */
        return (bool) apply_filters('wpos_page_cache_is_site_part', $sitePart, $postId);
    }

    /** @return int[] Pages used as the site header/footer or as CPT templates. */
    public static function sitePartPageIds(): array {
        $ids = [];

        $hf = get_option('wpos_site_header_footer', []);
        if (is_array($hf)) {
            foreach (['header', 'footer'] as $part) {
                $id = (int) ($hf[$part . '_page_id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        $cpt = get_option('wpos_cpt_templates', []);
        if (is_array($cpt)) {
            foreach ($cpt as $templates) {
                foreach ((array) $templates as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    // ------------------------------------------------------------------ queue

    /** Purge every page at the end of this request. */
    public static function queueAll(string $reason): void {
        if (!self::autoPurgeEnabled()) {
            return;
        }
        self::$all = true;
        self::$reasons[$reason] = true;
        self::schedule();
    }

    /**
     * Purge these posts' pages at the end of this request.
     *
     * @param int[] $postIds
     */
    public static function queuePosts(array $postIds, string $reason): void {
        if (!self::autoPurgeEnabled()) {
            return;
        }
        $added = false;
        foreach ($postIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                self::$posts[$id] = true;
                $added = true;
            }
        }
        if ($added) {
            self::$reasons[$reason] = true;
            self::schedule();
        }
    }

    /**
     * Run what was queued. Hooked to shutdown; safe to call again (a no-op).
     *
     * @return array<string,mixed>|null The purge result, or null when nothing was queued.
     */
    public static function flush(): ?array {
        if (!self::$all && !self::$posts) {
            return null;
        }
        $scope = self::$all ? 'all' : 'posts';
        $posts = self::$all ? [] : array_keys(self::$posts);
        $reasons = array_keys(self::$reasons);

        self::$all = false;
        self::$posts = [];
        self::$reasons = [];

        try {
            return self::purge($scope, $posts, $reasons);
        } catch (\Throwable $e) {
            \error_log('[wpos] page cache purge failed: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array{all:bool, post_ids:int[], reasons:string[]} What is waiting for shutdown. */
    public static function pending(): array {
        return ['all' => self::$all, 'post_ids' => array_keys(self::$posts), 'reasons' => array_keys(self::$reasons)];
    }

    // ------------------------------------------------------------------ purge

    /**
     * Purge now, through every host cache detected.
     *
     * @param string   $scope   'all' or 'posts'.
     * @param int[]    $postIds For scope 'posts'.
     * @param string[] $reasons Why, for the action listeners and the caller.
     * @return array{scope:string, post_ids:int[], hosts:array<string,string>, detected:string[], reasons:string[]}
     */
    public static function purge(string $scope, array $postIds = [], array $reasons = []): array {
        $scope = $scope === 'posts' ? 'posts' : 'all';
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));

        $hosts = [];
        $detected = self::detect();
        if ($scope === 'all' || $postIds) {
            foreach ($detected as $id) {
                $adapter = self::adapters()[$id];
                try {
                    if ($scope === 'all') {
                        ($adapter['all'])();
                    } else {
                        ($adapter['posts'])($postIds);
                    }
                    $hosts[$id] = 'purged';
                } catch (\Throwable $e) {
                    // A cache that cannot be purged must never fail the write behind it.
                    $hosts[$id] = 'failed: ' . $e->getMessage();
                }
            }
        }

        $result = [
            'scope'    => $scope,
            'post_ids' => $scope === 'posts' ? $postIds : [],
            'hosts'    => $hosts,
            'detected' => $detected,
            'reasons'  => array_values($reasons),
        ];

        /**
         * Fires after a page-cache purge, for host caches this class does not know.
         *
         * @param string $scope   'all' or 'posts'.
         * @param int[]  $postIds The posts purged (empty for 'all').
         * @param array  $result  Per-host outcome and the reasons.
         */
        do_action('wpos_page_cache_purged', $scope, $result['post_ids'], $result);

        return $result;
    }

    /** @return string[] Ids of the host caches this site has (wpengine, cloudflare, litespeed, ...). */
    public static function detect(): array {
        $found = [];
        foreach (self::adapters() as $id => $adapter) {
            try {
                if (($adapter['detect'])()) {
                    $found[] = $id;
                }
            } catch (\Throwable $e) {
                // An adapter that cannot even be probed is treated as absent.
            }
        }
        return $found;
    }

    /** @return array<string,string> id => label of every host cache this class knows. */
    public static function known(): array {
        return array_map(static fn(array $a): string => $a['label'], self::adapters());
    }

    /** @return array<string, array{label:string, detect:callable, all:callable, posts:callable}> */
    private static function adapters(): array {
        return [
            'wpengine' => [
                'label'  => 'WP Engine page cache and CDN',
                'detect' => static fn(): bool => self::has('method', 'WpeCommon::purge_varnish_cache'),
                // The same three calls as WP Engine's own "Clear all caches" button.
                'all'    => static function (): void {
                    if (self::has('method', 'WpeCommon::purge_memcached')) {
                        \WpeCommon::purge_memcached();
                    }
                    if (self::has('method', 'WpeCommon::clear_maxcdn_cache')) {
                        \WpeCommon::clear_maxcdn_cache();
                    }
                    \WpeCommon::purge_varnish_cache();
                },
                'posts'  => static function (array $ids): void {
                    foreach ($ids as $id) {
                        \WpeCommon::purge_varnish_cache($id);
                    }
                },
            ],
            'cloudflare' => [
                'label'  => 'Cloudflare (official plugin)',
                'detect' => static fn(): bool => self::has('method', 'CF\\WordPress\\Hooks::purgeCacheEverything'),
                'all'    => static function (): void {
                    (new \CF\WordPress\Hooks())->purgeCacheEverything();
                },
                'posts'  => static function (array $ids): void {
                    $hooks = new \CF\WordPress\Hooks();
                    if (method_exists($hooks, 'purgeCacheByRelevantURLs')) {
                        $hooks->purgeCacheByRelevantURLs($ids);
                    } else {
                        $hooks->purgeCacheEverything();
                    }
                },
            ],
            'litespeed' => [
                'label'  => 'LiteSpeed Cache',
                'detect' => static fn(): bool => self::has('constant', 'LSCWP_V'),
                'all'    => static function (): void {
                    do_action('litespeed_purge_all');
                },
                'posts'  => static function (array $ids): void {
                    foreach ($ids as $id) {
                        do_action('litespeed_purge_post', $id);
                    }
                },
            ],
            'wp-rocket' => [
                'label'  => 'WP Rocket',
                'detect' => static fn(): bool => self::has('function', 'rocket_clean_domain'),
                'all'    => static function (): void {
                    rocket_clean_domain();
                },
                'posts'  => static function (array $ids): void {
                    if (!self::has('function', 'rocket_clean_post')) {
                        rocket_clean_domain();
                        return;
                    }
                    foreach ($ids as $id) {
                        rocket_clean_post($id);
                    }
                },
            ],
            'w3tc' => [
                'label'  => 'W3 Total Cache',
                'detect' => static fn(): bool => self::has('function', 'w3tc_flush_all'),
                'all'    => static function (): void {
                    w3tc_flush_all();
                },
                'posts'  => static function (array $ids): void {
                    if (!self::has('function', 'w3tc_flush_post')) {
                        w3tc_flush_all();
                        return;
                    }
                    foreach ($ids as $id) {
                        w3tc_flush_post($id);
                    }
                },
            ],
            'kinsta' => [
                'label'  => 'Kinsta cache',
                'detect' => static fn(): bool => self::kinstaPurger() !== null,
                'all'    => static function (): void {
                    self::kinstaPurger()->purge_complete_caches();
                },
                'posts'  => static function (array $ids): void {
                    $purger = self::kinstaPurger();
                    if (!method_exists($purger, 'initiate_purge')) {
                        $purger->purge_complete_caches();
                        return;
                    }
                    foreach ($ids as $id) {
                        $purger->initiate_purge($id);
                    }
                },
            ],
            'siteground' => [
                'label'  => 'SiteGround Speed Optimizer',
                'detect' => static fn(): bool => self::has('function', 'sg_cachepress_purge_cache'),
                'all'    => static function (): void {
                    if (self::has('function', 'sg_cachepress_purge_everything')) {
                        sg_cachepress_purge_everything();
                    } else {
                        sg_cachepress_purge_cache();
                    }
                },
                'posts'  => static function (array $ids): void {
                    foreach ($ids as $id) {
                        $url = get_permalink($id);
                        if (is_string($url) && $url !== '') {
                            sg_cachepress_purge_cache($url);
                        }
                    }
                },
            ],
        ];
    }

    /** Kinsta's mu-plugin keeps its purger on a global; null when the site is not on Kinsta. */
    private static function kinstaPurger(): ?object {
        $cache = $GLOBALS['kinsta_cache'] ?? null;
        $purger = is_object($cache) && isset($cache->kinsta_cache_purge) ? $cache->kinsta_cache_purge : null;
        return is_object($purger) && method_exists($purger, 'purge_complete_caches') ? $purger : null;
    }

    private static function has(string $kind, string $name): bool {
        if (self::$probe !== null) {
            return (bool) (self::$probe)($kind, $name);
        }
        switch ($kind) {
            case 'function':
                return function_exists($name);
            case 'constant':
                return defined($name);
            case 'method':
                [$class, $method] = explode('::', $name, 2);
                return class_exists($class) && method_exists($class, $method);
        }
        return false;
    }

    // ------------------------------------------------------------------ internals

    private static function autoPurgeEnabled(): bool {
        /**
         * Whether WPOS purges host page caches by itself after site-wide and widget changes.
         * The on-demand purge (REST route / tool) is not affected.
         *
         * @param bool $enabled
         */
        return (bool) apply_filters('wpos_page_cache_auto_purge', true);
    }

    private static function schedule(): void {
        if (!self::$scheduled) {
            self::$scheduled = true;
            add_action('shutdown', [self::class, 'flush'], 100, 0);
        }
    }

    /** @param \WP_Post|null $post */
    private static function isRevisionOrAutosave(int $postId, $post): bool {
        if (is_object($post) && ($post->post_type ?? '') === 'revision') {
            return true;
        }
        return wp_is_post_revision($postId) || wp_is_post_autosave($postId);
    }

    /**
     * Reset the per-request state (tests).
     *
     * @param callable|null $probe fn(string $kind, string $name): bool answering the
     *                             function/class/constant probes instead of PHP.
     */
    public static function resetForTests(?callable $probe = null): void {
        self::$all = false;
        self::$posts = [];
        self::$reasons = [];
        self::$scheduled = false;
        self::$hooked = false;
        self::$probe = $probe;
    }
}
