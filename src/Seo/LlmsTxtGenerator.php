<?php
/**
 * LLMs.txt Generator: the single owner of /llms.txt.
 *
 * Precedence:
 *  1. A physical llms.txt in the web root is served by the web server before
 *     WordPress runs. If it carries our marker we wrote it and regenerate it
 *     on every content change. If it does not, it is FOREIGN: we never touch
 *     it, we report it (LlmsTxtHealth) and an administrator decides.
 *  2. Otherwise WordPress serves the rewrite route /llms.txt from the cached
 *     output of generate(), filterable through `wpos_llms_txt_content`.
 *
 * generate() lists published, indexable content of every public post type,
 * grouped by type with a one-line description, capped in size. The owner can
 * set the summary, an intro, extra sections and pages to feature, include or
 * exclude in the SEO settings (LlmsTxtSettings); all empty by default.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Seo\Llms\LlmsTxtBuilder;
use WPOS\Seo\Llms\LlmsTxtFile;
use WPOS\Seo\Llms\LlmsTxtHttp;
use WPOS\Seo\Llms\LlmsTxtPolicy;
use WPOS\Seo\Llms\LlmsTxtSettings;

class LlmsTxtGenerator
{
    public const CACHE_KEY = 'wpos_seo_llms_txt';
    public const CRON_HOOK = 'wpos_llms_regenerate';
    public const LOCK_KEY = 'wpos_seo_llms_lock';
    /** Set (to a timestamp) when content changed and the cached copy is stale but still served. */
    public const DIRTY_KEY = 'wpos_seo_llms_dirty';
    /** Longest a stale copy is served while waiting for cron, before a request rebuilds it itself. */
    public const STALE_MAX_SECONDS = 600;
    public const HASH_OPTION = 'wpos_seo_llms_hash';
    public const DEBOUNCE_SECONDS = 20;
    public const META_EXCLUDE = '_wpos_llms_exclude';
    public const META_INCLUDE = '_wpos_llms_include';
    /** Flags a page for the top "Important pages" section (hubs, comparison pages). */
    public const META_IMPORTANT = '_wpos_llms_important';
    /** {hash,time} of the content last served, for Last-Modified. */
    public const MODIFIED_OPTION = 'wpos_seo_llms_modified';
    public const IMPORTANT_LABEL = 'Important pages';

    /** Post meta keys whose change can flip a page's indexability. */
    private const ROBOTS_META_KEYS = [
        '_yoast_wpseo_meta-robots-noindex', 'rank_math_robots', self::META_EXCLUDE, self::META_INCLUDE, self::META_IMPORTANT,
    ];

    /** Generation switch (`enable_llms_txt`); on unless explicitly switched off. */
    public static function isEnabled(): bool
    {
        $settings = get_option('wpos_seo_settings', []);
        return !(is_array($settings) && isset($settings['enable_llms_txt']) && !$settings['enable_llms_txt']);
    }

    /**
     * Network context: whether this is a multisite install, whether the current site is the main
     * site, and whether the current user is a super admin. Filterable (`wpos_llms_network_state`)
     * so the rules can be exercised on a single-site test install.
     *
     * @return array{multisite:bool,main:bool,super:bool}
     */
    public static function networkState(): array
    {
        $multisite = function_exists('is_multisite') && is_multisite();
        $state = [
            'multisite' => $multisite,
            'main' => !$multisite || (function_exists('is_main_site') && is_main_site()),
            'super' => $multisite && function_exists('is_super_admin') && is_super_admin(),
        ];
        $filtered = apply_filters('wpos_llms_network_state', $state);
        return is_array($filtered) ? array_merge($state, $filtered) : $state;
    }

    /**
     * ABSPATH/llms.txt is one file for the whole install. On multisite only the main site may
     * write it; subsites serve /llms.txt dynamically and never touch the physical file.
     */
    public static function ownsPhysicalFile(): bool
    {
        $n = self::networkState();
        return !$n['multisite'] || $n['main'];
    }

    /** Refreshes the physical file when we own it and it is ours. Never writes from a subsite. */
    public function refreshPhysicalFile(string $content): bool
    {
        return self::ownsPhysicalFile() && $this->file()->regenerateIfOurs($content);
    }

    public function register(): void
    {
        if (!self::isEnabled()) {
            return;
        }

        add_action('template_redirect', [$this, 'handleRequest'], 5);
        $this->addRewriteRule();

        if (!get_option('wpos_seo_llms_rewrite_flushed')) {
            set_transient('wpos_flush_rewrite_rules', true, 60);
            update_option('wpos_seo_llms_rewrite_flushed', true);
        }

        // Content lifecycle: publish, update, unpublish, trash, delete.
        add_action('transition_post_status', [$this, 'onTransition'], 10, 3);
        add_action('save_post', [$this, 'clearCache'], 10, 2);
        add_action('deleted_post', [$this, 'scheduleRegenerate']);
        add_action('trashed_post', [$this, 'scheduleRegenerate']);
        // Indexability changes made through meta (SEO plugins, WPOS SEO, our override).
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [$this, 'onMetaChange'], 10, 4);
        }
        // Settings and site identity.
        foreach (['wpos_seo_settings', 'blogname', 'blogdescription', 'blog_public', 'permalink_structure'] as $opt) {
            add_action('update_option_' . $opt, [$this, 'scheduleRegenerate']);
        }
        // First save of the settings creates the option rather than updating it.
        add_action('add_option_wpos_seo_settings', [$this, 'scheduleRegenerate']);
        add_action(self::CRON_HOOK, [$this, 'regenerateNow']);
    }

    public function addRewriteRule(): void
    {
        add_rewrite_rule('^llms\.txt$', 'index.php?wpos_llms_txt=1', 'top');
        add_filter('query_vars', function (array $vars): array {
            $vars[] = 'wpos_llms_txt';
            return $vars;
        });
    }

    public function handleRequest(): void
    {
        if (!get_query_var('wpos_llms_txt')) {
            return;
        }
        $content = $this->getCachedContent();
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')); // phpcs:ignore
        $res = LlmsTxtHttp::response(
            $method,
            $content,
            $this->lastModified($content),
            (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), // phpcs:ignore
            (string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '') // phpcs:ignore
        );

        status_header($res['status']);
        foreach ($res['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text llms.txt body served with a text/plain Content-Type; not HTML.
        echo $res['body'];
        exit;
    }

    /**
     * When the served content last changed: the stored time of the current content hash.
     * Written only when the hash changes, so Last-Modified is stable between requests.
     */
    public function lastModified(string $content): int
    {
        $hash = hash('sha256', $content);
        $stored = get_option(self::MODIFIED_OPTION);
        if (is_array($stored) && ($stored['hash'] ?? '') === $hash && (int) ($stored['time'] ?? 0) > 0) {
            return (int) $stored['time'];
        }
        $now = time();
        update_option(self::MODIFIED_OPTION, ['hash' => $hash, 'time' => $now], false);
        return $now;
    }

    public function getCachedContent(): string
    {
        $cached = get_transient(self::CACHE_KEY);
        if ($cached !== false) {
            // Stale-while-revalidate: after a save the cron rebuild replaces this copy; serve it
            // meanwhile so no visitor pays for a synchronous rebuild. A copy that has been stale
            // longer than STALE_MAX_SECONDS (cron not running) is rebuilt by the request.
            $dirtyAt = get_transient(self::DIRTY_KEY);
            if ($dirtyAt === false || (time() - (int) $dirtyAt) < self::STALE_MAX_SECONDS) {
                return $cached;
            }
        }
        // Hard fallback: no cached copy at all, or a copy stale for too long.
        $content = $this->generate();
        set_transient(self::CACHE_KEY, $content, DAY_IN_SECONDS);
        delete_transient(self::DIRTY_KEY);
        return $content;
    }

    // ------------------------------------------------------------------
    // Generation
    // ------------------------------------------------------------------

    public function generate(): string
    {
        $siteUrl = home_url('/');
        $groups = [];
        $llms = $this->llmsSettings();

        // A site told to discourage search engines lists nothing.
        if ((string) get_option('blog_public', '1') !== '0') {
            $groups = $this->collectGroups();
        }

        $content = LlmsTxtBuilder::render(
            (string) get_bloginfo('name'),
            (string) get_bloginfo('description'),
            $siteUrl,
            (string) get_bloginfo('language'),
            $groups,
            [
                '- RSS: ' . get_bloginfo('rss2_url'),
                '- Sitemap: ' . home_url('/wp-sitemap.xml'),
            ],
            [
                'summary' => $llms['llms_summary'],
                'intro' => $llms['llms_intro'],
                'sections' => $this->resolveSectionUrls($llms['llms_sections']),
            ]
        );

        /**
         * Replace or amend the generated llms.txt body. Lets a site retire its
         * own override snippet: hook this instead of intercepting the request.
         */
        $filtered = apply_filters('wpos_llms_txt_content', $content);
        return is_string($filtered) && $filtered !== '' ? $filtered : $content;
    }

    /**
     * The llms_* settings, normalised again on read (an option written directly,
     * not through the REST route, is held to the same rules).
     *
     * @return array<string, mixed>
     */
    public function llmsSettings(): array
    {
        $stored = get_option('wpos_seo_settings', []);
        $out = LlmsTxtSettings::defaults();
        foreach (LlmsTxtSettings::KEYS as $key) {
            if (is_array($stored) && array_key_exists($key, $stored)) {
                $value = LlmsTxtSettings::normalise($key, $stored[$key]);
                if ($value !== null) {
                    $out[$key] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * Site paths in custom sections ("/docs/") become absolute URLs.
     *
     * @param list<array{title:string,position:string,items:list<array{title:string,url:string,description:string}>}> $sections
     * @return list<array{title:string,position:string,items:list<array{title:string,url:string,description:string}>}>
     */
    private function resolveSectionUrls(array $sections): array
    {
        foreach ($sections as $i => $section) {
            foreach ($section['items'] as $j => $item) {
                if ($item['url'] !== '' && $item['url'][0] === '/') {
                    $sections[$i]['items'][$j]['url'] = home_url($item['url']);
                }
            }
        }
        return $sections;
    }

    /** @return list<string> */
    public function excludePatterns(): array
    {
        $patterns = apply_filters('wpos_llms_exclude_paths', LlmsTxtPolicy::defaultExcludePatterns());
        $patterns = is_array($patterns) ? array_values(array_map('strval', $patterns)) : LlmsTxtPolicy::defaultExcludePatterns();
        // The site's real login URL (custom login plugins relocate it).
        $login = function_exists('wp_login_url') ? (string) wp_parse_url(wp_login_url(), PHP_URL_PATH) : '';
        if ($login !== '' && $login !== '/' && !in_array($login, $patterns, true)) {
            $patterns[] = $login;
        }
        return $patterns;
    }

    /**
     * Permalink-structure-independent path: the post_name chain (page hierarchy), e.g. /legal/dpa.
     * Used so slug-based exclusion works with plain permalinks where the URL is /?page_id=N.
     */
    private function slugPath(\WP_Post $post): string
    {
        $path = '';
        if ($post->post_type === 'page' && function_exists('get_page_uri')) {
            $path = (string) get_page_uri($post);
        }
        if ($path === '') {
            $path = (string) $post->post_name;
        }
        return $path === '' ? '' : '/' . trim($path, '/');
    }

    /**
     * Pages that are never useful to a model: the WP privacy policy page and the WooCommerce
     * cart, checkout, account and terms pages (ids, so renamed slugs and plain permalinks work),
     * and the pages that hold the site header and footer (PG-025).
     *
     * @return list<int>
     */
    private function systemPageIds(): array
    {
        $ids = [(int) get_option('wp_page_for_privacy_policy')];
        foreach (\WPOS\WpMcp\SiteHeaderFooter::privatePageIds() as $id) {
            $ids[] = $id;
        }
        if (function_exists('wc_get_page_id')) {
            foreach (['cart', 'checkout', 'myaccount', 'terms'] as $name) {
                $ids[] = (int) wc_get_page_id($name);
            }
        }
        return array_values(array_filter($ids, static fn($i) => $i > 0));
    }

    /** @return list<string> */
    public function postTypes(): array
    {
        $types = array_values(array_diff(array_keys(get_post_types(['public' => true])), ['attachment']));
        $types = apply_filters('wpos_llms_post_types', $types);
        // pages first so hubs and comparison pages lead the file
        $types = is_array($types) ? array_values(array_map('strval', $types)) : ['page', 'post'];
        usort($types, static fn($a, $b) => ($b === 'page') <=> ($a === 'page'));
        return $types;
    }

    /** @return list<array{label:string,entries:list<array<string,string>>}> */
    private function collectGroups(): array
    {
        $cap = max(1, (int) apply_filters('wpos_llms_max_entries', 500));
        $patterns = $this->excludePatterns();
        $systemPages = array_flip($this->systemPageIds());
        $sitemap = new SitemapProvider();
        $groups = [];
        $total = 0;
        $explicit = $this->explicitImportantIds();
        $llms = $this->llmsSettings();
        $ownerInclude = array_flip($this->resolvePageRefs($llms['llms_include_pages']));
        $ownerExclude = array_flip($this->resolvePageRefs($llms['llms_exclude_pages']));
        $auto = array_flip(array_merge($this->frontPageIds(), $this->topLinkedIds()));
        $important = [];

        foreach ($this->postTypes() as $type) {
            if ($total >= $cap) {
                break;
            }
            $typeObj = get_post_type_object($type);
            if (!$typeObj) {
                continue;
            }
            $engineNoindex = array_flip($sitemap->noindexObjectIds($type));
            $entries = [];
            $paged = 1;
            do {
                $q = new \WP_Query([
                    'post_type' => $type,
                    'post_status' => 'publish',
                    'has_password' => false,
                    'posts_per_page' => 100,
                    'paged' => $paged,
                    'orderby' => $type === 'page' ? ['menu_order' => 'ASC', 'title' => 'ASC'] : ['date' => 'DESC'],
                    'no_found_rows' => false,
                    'ignore_sticky_posts' => true,
                    'suppress_filters' => false,
                    'update_post_term_cache' => false,
                ]);
                $descriptions = $this->metaDescriptions(wp_list_pluck($q->posts, 'ID'));
                foreach ($q->posts as $post) {
                    if ($total >= $cap) {
                        break 2;
                    }
                    $url = get_permalink($post);
                    if (!$url) {
                        continue;
                    }
                    $facts = [
                        'status' => $post->post_status,
                        'password' => $post->post_password !== '',
                        'post_type' => $post->post_type,
                        'path' => (string) wp_parse_url($url, PHP_URL_PATH),
                        'slug_path' => $this->slugPath($post),
                        'noindex' => isset($engineNoindex[$post->ID]) || $this->postNoindex($post),
                        'force_exclude' => (bool) get_post_meta($post->ID, self::META_EXCLUDE, true)
                            || isset($systemPages[(int) $post->ID])
                            || isset($ownerExclude[(int) $post->ID]),
                        'force_include' => (bool) get_post_meta($post->ID, self::META_INCLUDE, true),
                    ];
                    $flagged = $facts['force_include'] || (bool) get_post_meta($post->ID, self::META_IMPORTANT, true);
                    $chosen = in_array((int) $post->ID, $explicit, true);
                    if (isset($ownerInclude[(int) $post->ID])) {
                        // llms_include_pages: listed under its own type even if a path rule would drop it.
                        $facts['force_include'] = true;
                    }
                    if ($flagged || $chosen) {
                        // The owner picked it: a path rule does not veto it (noindex, draft, password still do).
                        $facts['force_include'] = true;
                    }
                    if (LlmsTxtPolicy::exclusionReason($facts, $patterns) !== null) {
                        continue;
                    }
                    $entry = [
                        'title' => html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES, 'UTF-8'),
                        'url' => $url,
                        'description' => $descriptions[$post->ID] ?? $this->fallbackDescription($post),
                    ];
                    if ($flagged || $chosen || isset($auto[(int) $post->ID])) {
                        $important[(int) $post->ID] = ['entry' => $entry, 'group' => count($groups)];
                    } else {
                        $entries[] = $entry;
                    }
                    $total++;
                }
                $paged++;
            } while ($paged <= (int) $q->max_num_pages && $paged <= 20);

            $groups[] = ['label' => (string) ($typeObj->labels->name ?? $type), 'entries' => $entries];
        }

        if ($important) {
            // Owner-chosen pages first, in the order they were listed; the rest in discovery order.
            $ordered = [];
            foreach ($explicit as $id) {
                if (isset($important[$id])) {
                    $ordered[$id] = $important[$id];
                }
            }
            $ordered += $important;
            $max = max(1, (int) apply_filters('wpos_llms_important_max', 25));
            $top = [];
            foreach ($ordered as $row) {
                if (count($top) < $max) {
                    $top[] = $row['entry'];
                } else {
                    // Past the cap: listed under its own type instead of being dropped.
                    $groups[$row['group']]['entries'][] = $row['entry'];
                }
            }
            array_unshift($groups, ['label' => self::IMPORTANT_LABEL, 'entries' => $top]);
        }
        return $groups;
    }

    /**
     * Ids from the owner's `llms_important_pages` setting (ids or paths) and the
     * `wpos_llms_important_pages` filter, in order.
     *
     * @return list<int>
     */
    public function explicitImportantIds(): array
    {
        $settings = get_option('wpos_seo_settings', []);
        $list = is_array($settings) && is_array($settings['llms_important_pages'] ?? null) ? $settings['llms_important_pages'] : [];
        $list = apply_filters('wpos_llms_important_pages', $list);
        return $this->resolvePageRefs(is_array($list) ? $list : []);
    }

    /**
     * Page ids or site paths (as in llms_important_pages) to post ids, in order.
     *
     * @param array<mixed> $list
     * @return list<int>
     */
    public function resolvePageRefs(array $list): array
    {
        $ids = [];
        foreach ($list as $ref) {
            $id = 0;
            if (is_int($ref) || (is_string($ref) && ctype_digit($ref))) {
                $id = (int) $ref;
            } elseif (is_string($ref) && trim($ref) !== '') {
                $path = trim(trim($ref), '/');
                $page = get_page_by_path($path, OBJECT, $this->postTypes());
                $id = $page instanceof \WP_Post ? (int) $page->ID : (int) url_to_postid(home_url('/' . $path . '/'));
            }
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @return list<int> */
    private function frontPageIds(): array
    {
        return get_option('show_on_front') === 'page' && (int) get_option('page_on_front') > 0
            ? [(int) get_option('page_on_front')]
            : [];
    }

    /**
     * The most linked-to pages, when the internal link table is filled (filter
     * `wpos_llms_important_top_linked` sets how many; 0 turns it off).
     *
     * @return list<int>
     */
    private function topLinkedIds(): array
    {
        global $wpdb;
        $n = (int) apply_filters('wpos_llms_important_top_linked', 5);
        if ($n < 1 || !isset($wpdb) || !is_object($wpdb) || !class_exists('\\WPOS\\Database\\Schema')) {
            return [];
        }
        $table = \WPOS\Database\Schema::seoLinksTable();
        $suppress = $wpdb->suppress_errors(true);
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT target_post_id FROM {$table} WHERE link_type = 'internal' AND target_post_id IS NOT NULL AND target_post_id > 0 GROUP BY target_post_id HAVING COUNT(*) >= 3 ORDER BY COUNT(*) DESC, target_post_id ASC LIMIT %d", // phpcs:ignore
            $n
        ));
        $wpdb->suppress_errors($suppress);
        return array_values(array_map('intval', (array) $rows));
    }

    /**
     * Noindex via SEO plugin meta, the WPOS robots directive, or a `wpos_llms_post_noindex` filter.
     * Site-wide noindex (blog_public=0) is handled once in generate(). The request-dependent
     * `wp_robots` filter is deliberately not consulted: it reflects the current request, not the post.
     */
    private function postNoindex(\WP_Post $post): bool
    {
        $noindex = LlmsTxtPolicy::yoastNoindex(get_post_meta($post->ID, '_yoast_wpseo_meta-robots-noindex', true))
            || LlmsTxtPolicy::rankMathNoindex(get_post_meta($post->ID, 'rank_math_robots', true))
            || LlmsTxtPolicy::robotsHasNoindex((string) get_post_meta($post->ID, 'robots', true));

        return (bool) apply_filters('wpos_llms_post_noindex', $noindex, $post);
    }

    /** @param list<int> $ids  @return array<int,string> WPOS SEO meta descriptions, then SEO plugins */
    private function metaDescriptions(array $ids): array
    {
        global $wpdb;
        $out = [];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return $out;
        }
        if (isset($wpdb) && is_object($wpdb)) {
            $table = $wpdb->prefix . 'wpos_seo_metadata';
            $in = implode(',', $ids);
            $rows = $wpdb->get_results("SELECT object_id, meta_description FROM {$table} WHERE object_id IN ({$in}) AND meta_description <> ''", ARRAY_A); // phpcs:ignore
            foreach ((array) $rows as $r) {
                $out[(int) $r['object_id']] = (string) $r['meta_description'];
            }
        }
        foreach ($ids as $id) {
            if (!isset($out[$id])) {
                foreach (['_yoast_wpseo_metadesc', 'rank_math_description'] as $key) {
                    $v = (string) get_post_meta($id, $key, true);
                    if ($v !== '') {
                        $out[$id] = $v;
                        break;
                    }
                }
            }
        }
        return $out;
    }

    private function fallbackDescription(\WP_Post $post): string
    {
        $text = $post->post_excerpt !== ''
            ? html_entity_decode($post->post_excerpt, ENT_QUOTES, 'UTF-8')
            : ContentFacts::plainText((string) $post->post_content);
        return LlmsTxtBuilder::oneLine($text, 160);
    }

    // ------------------------------------------------------------------
    // Invalidation and regeneration
    // ------------------------------------------------------------------

    public function onTransition(string $new, string $old, $post): void
    {
        if ($new === $old || ($new !== 'publish' && $old !== 'publish')) {
            return;
        }
        $this->scheduleRegenerate();
    }

    /** @param mixed $metaId @param mixed $postId */
    public function onMetaChange($metaId, $postId = 0, $key = '', $value = null): void
    {
        if (in_array($key, self::ROBOTS_META_KEYS, true)) {
            $this->scheduleRegenerate();
        }
    }

    /**
     * Mark the cache stale (still served) and debounce a background rebuild that
     * also refreshes a physical file we own.
     */
    public function scheduleRegenerate(): void
    {
        // Keep serving the cached copy until the cron rebuild replaces it (see getCachedContent()).
        if (get_transient(self::DIRTY_KEY) === false) {
            set_transient(self::DIRTY_KEY, time(), DAY_IN_SECONDS);
        }
        if (get_transient(self::LOCK_KEY)) {
            return;
        }
        set_transient(self::LOCK_KEY, 1, self::DEBOUNCE_SECONDS);
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + self::DEBOUNCE_SECONDS, self::CRON_HOOK);
        }
    }

    public function regenerateNow(): void
    {
        delete_transient(self::LOCK_KEY);
        $content = $this->generate();
        set_transient(self::CACHE_KEY, $content, DAY_IN_SECONDS);
        delete_transient(self::DIRTY_KEY);

        $hash = hash('sha256', $content);
        if (get_option(self::HASH_OPTION) !== $hash) {
            update_option(self::HASH_OPTION, $hash, false);
            $this->refreshPhysicalFile($content);
        }
    }

    public function clearCache(int $postId, ?\WP_Post $post = null): void
    {
        if (wp_is_post_revision($postId)) {
            return;
        }
        if ($post && $post->post_status !== 'publish') {
            return;
        }
        $this->scheduleRegenerate();
    }

    public function file(): LlmsTxtFile
    {
        $path = (string) apply_filters('wpos_llms_file_path', rtrim(ABSPATH, '/') . '/llms.txt');
        $uploads = wp_upload_dir();
        return new LlmsTxtFile($path, rtrim((string) ($uploads['basedir'] ?? sys_get_temp_dir()), '/') . '/wpos-llms-backup');
    }
}
