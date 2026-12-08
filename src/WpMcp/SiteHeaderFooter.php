<?php
/**
 * Site-Wide Header/Footer Manager
 *
 * Implements header/footer override using WordPress hooks to completely replace
 * theme header/footer. Based on the technique used by Header Footer Elementor plugin.
 *
 * Technique:
 * 1. Hook into `get_header` action (fires BEFORE theme's header.php loads)
 * 2. Output our complete header (DOCTYPE, html, head with wp_head(), body, custom header)
 * 3. Remove all wp_head actions (already executed)
 * 4. Start output buffering to capture theme's header.php
 * 5. Theme's header.php loads into the buffer
 * 6. Discard the buffer - theme header never appears
 *
 * @package WPOS\WpMcp
 */

namespace WPOS\WpMcp;

defined('ABSPATH') || exit;

/**
 * Handles site-wide header and footer rendering with display conditions
 */
class SiteHeaderFooter
{
    /**
     * Element ids of the site header and footer wrappers. Pre-rename ids,
     * kept as they are: site CSS (often written by the agent) and #anchor
     * links target them, and an element can carry only one id (old-name
     * alias). The wpos-site-header / wpos-site-footer classes sit next to
     * the old classes on the same elements.
     */
    private const HEADER_ID = 'wpcursor-site-header';
    private const FOOTER_ID = 'wpcursor-site-footer';

    /**
     * Option name for site-wide header/footer settings
     */
    private const OPTION_NAME = 'wpos_site_header_footer';

    /** Meta createHeader()/createFooter() mark their pages with ('header' or 'footer'). */
    private const TEMPLATE_TYPE_META = '_wpos_site_template_type';

    /**
     * The display targets shouldDisplay() understands. Anything else matches
     * nothing, so a header saved with an unknown target silently never showed.
     */
    public const DISPLAY_TARGETS = [
        'entire_site', 'front_page', 'blog', 'all_pages', 'all_posts',
        'all_archives', 'search', '404', 'all_products', 'all_woo',
    ];

    /** Spellings callers use (the MCP tools documented "all", "pages", "posts") and what they mean. */
    private const TARGET_ALIASES = [
        'all' => 'entire_site', 'entire' => 'entire_site', 'site' => 'entire_site', 'everywhere' => 'entire_site',
        'pages' => 'all_pages', 'page' => 'all_pages',
        'posts' => 'all_posts', 'post' => 'all_posts', 'blog_posts' => 'all_posts',
        'archives' => 'all_archives', 'archive' => 'all_archives',
        'home' => 'front_page', 'homepage' => 'front_page', 'frontpage' => 'front_page',
        'blog_page' => 'blog', 'search_results' => 'search', 'not_found' => '404',
        'products' => 'all_products', 'product' => 'all_products',
        'woo' => 'all_woo', 'woocommerce' => 'all_woo',
    ];

    /**
     * Turn what a caller sent as display_targets into shouldDisplay() keys.
     *
     * Accepts an array or a comma/space separated string, canonical keys or the
     * aliases above. `unknown` lists what could not be understood, so the
     * caller can refuse it instead of saving a header that never shows.
     *
     * @param mixed $raw
     * @return array{targets:string[], unknown:string[]}
     */
    public static function normalizeDisplayTargets($raw): array
    {
        // An array of strings or one string; either may itself be "a, b".
        $list = [];
        foreach ((array) $raw as $item) {
            if (is_scalar($item)) {
                $list = array_merge($list, preg_split('/[\s,]+/', (string) $item, -1, PREG_SPLIT_NO_EMPTY));
            } else {
                $list[] = gettype($item);
            }
        }
        $targets = [];
        $unknown = [];

        foreach ($list as $target) {
            $key = str_replace('-', '_', strtolower(trim((string) $target)));
            if (in_array($key, self::DISPLAY_TARGETS, true)) {
                $targets[] = $key;
            } elseif (isset(self::TARGET_ALIASES[$key])) {
                $targets[] = self::TARGET_ALIASES[$key];
            } elseif ($key !== '') {
                $unknown[] = (string) $target;
            }
        }

        return ['targets' => array_values(array_unique($targets)), 'unknown' => $unknown];
    }

    /** The fields a set/update result gains when the theme cannot show it. */
    private static function themeNotice(string $part): array
    {
        $support = self::themeSupport($part);

        return $support['applies']
            ? []
            : ['applies_on_current_theme' => false, 'warnings' => [$support['warning']]];
    }

    /** The refusal for display targets that match nothing. */
    private static function unknownTargetsError(array $unknown): array
    {
        return [
            'success' => false,
            'error' => 'Unknown display target(s): ' . implode(', ', $unknown) . '. Valid targets: ' . implode(', ', self::DISPLAY_TARGETS) . '.',
            'valid_targets' => self::DISPLAY_TARGETS,
        ];
    }

    /**
     * Whether the active theme can show a site header/footer at all.
     *
     * The override hooks get_header / get_footer, which a block theme never
     * calls (it builds pages from block templates), so on one the header is
     * saved, reported as set, and simply never appears.
     *
     * @return array{block_theme:bool, applies:bool, theme:string, warning:?string}
     */
    public static function themeSupport(string $part = 'header', ?bool $blockTheme = null): array
    {
        $block = $blockTheme ?? (function_exists('wp_is_block_theme') && wp_is_block_theme());
        $theme = function_exists('wp_get_theme') ? (string) wp_get_theme()->get('Name') : '';

        return [
            'block_theme' => $block,
            'applies' => !$block,
            'theme' => $theme,
            'warning' => $block
                ? sprintf(
                    'The active theme "%1$s" is a block theme: it never calls get_%2$s(), so this %2$s will NOT appear on the front end by itself. In the Site Editor (Appearance > Editor), edit the theme\'s %2$s and replace its content with the "%3$s" template part (it is listed under Patterns > Template parts with this page\'s title; block markup: <!-- wp:template-part {"slug":"%3$s","tagName":"%2$s"} /-->), or switch to a classic theme. On a block theme the part shows wherever the theme\'s %2$s shows: display targets, sticky and animation do not apply.',
                    $theme,
                    $part,
                    \WPOS\Gutenberg\TemplatePartProvider::SLUGS[$part] ?? $part
                )
                : null,
        ];
    }

    /**
     * Track if we should override header/footer
     */
    private static bool $overrideHeader = false;
    private static bool $overrideFooter = false;
    private static ?int $headerTemplateId = null;
    private static ?int $footerTemplateId = null;

    /**
     * Set while the plugin's own templates fire get_header/get_footer
     * themselves (renderHeaderDirect / renderFooterDirect) instead of calling
     * core's get_header()/get_footer(). Nothing will try to load the theme's
     * header.php/footer.php afterwards, so there is nothing to consume.
     */
    private static bool $directRender = false;
    private static bool $headerRendered = false;
    private static bool $footerRendered = false;

    /** Content wrapper id the skip link targets; '' when unknown (PG-023). */
    private static string $skipLinkTarget = '';

    /** @var list<int>|null cached privatePageIds() */
    private static ?array $privateIds = null;
    private static bool $privacyHooked = false;

    /**
     * Check if header will be overridden by SiteHeaderFooter
     */
    public static function willOverrideHeader(): bool
    {
        return self::$overrideHeader;
    }

    /**
     * Check if footer will be overridden by SiteHeaderFooter
     */
    public static function willOverrideFooter(): bool
    {
        return self::$overrideFooter;
    }

    /**
     * Render the site header for one of the plugin's own templates without
     * loading any theme header file.
     *
     * Block themes have no header.php, so core's get_header() (and the
     * locate_template() consume step) fall back to the deprecated
     * wp-includes/theme-compat/header.php. This fires the get_header action
     * directly, so the override and any third-party listeners still run.
     *
     * @return bool true when the custom header (DOCTYPE, head, body) was printed
     */
    public static function renderHeaderDirect(): bool
    {
        self::$directRender = true;
        try {
            do_action('get_header', null, []);
        } finally {
            self::$directRender = false;
        }
        return self::$headerRendered;
    }

    /**
     * Footer counterpart of renderHeaderDirect().
     *
     * @return bool true when the custom footer, wp_footer() and the closing
     *              body/html tags were printed
     */
    public static function renderFooterDirect(): bool
    {
        self::$directRender = true;
        try {
            do_action('get_footer', null, []);
        } finally {
            self::$directRender = false;
        }
        return self::$footerRendered;
    }

    /**
     * The tag for the plugin templates' content wrapper: `main`, unless the
     * markup printed before it left a <main> open (a classic theme header.php
     * such as Twenty Twenty-One's opens one) or the content carries its own,
     * so a page never ends up with nested or duplicate main landmarks.
     *
     * @param string $before  markup already printed before the wrapper (theme header)
     * @param string $content the markup the wrapper will hold
     * @return string 'main' or 'div'
     */
    public static function contentWrapperTag(string $before, string $content): string
    {
        $openMain = '#<main[\s>/]#i';
        $stillOpen = preg_match_all($openMain, $before) - preg_match_all('#</main\s*>#i', $before);

        return ($stillOpen > 0 || preg_match($openMain, $content)) ? 'div' : 'main';
    }

    /**
     * The tag for the site/CPT header or footer wrapper: `header`/`footer`,
     * so the page keeps its banner/contentinfo landmark (the header page is
     * usually a plain Group block or Elementor container, i.e. divs), unless
     * the content already carries its own <header>/<footer>; then a `div`,
     * so the landmark is not nested (PG-023).
     *
     * @param string $landmark 'header' or 'footer'
     * @param string $content  the markup the wrapper will hold
     * @return string $landmark or 'div'
     */
    public static function landmarkWrapperTag(string $landmark, string $content): string
    {
        $landmark = $landmark === 'footer' ? 'footer' : 'header';

        return preg_match('#<' . $landmark . '[\s>/]#i', $content) ? 'div' : $landmark;
    }

    /**
     * Set by the plugin's own templates before the site header renders: the
     * id of the content wrapper the skip link jumps to (PG-023).
     */
    public static function setSkipLinkTarget(string $id): void
    {
        self::$skipLinkTarget = $id;
    }

    /**
     * The "Skip to content" link printed first inside <body> by every shell
     * the plugin prints itself (PG-023): visually hidden until it has
     * keyboard focus, translatable.
     *
     * With a target id it links straight to it. Without one (the site header
     * rendered over a theme template, whose content wrapper the plugin does
     * not know) it links to #main, and a small script retargets it to the
     * page's <main> (or role=main, #content, #primary), or removes it when
     * the page has none of those.
     */
    public static function skipLink(string $targetId = ''): string
    {
        $target = $targetId !== '' ? $targetId : 'main';
        $label = function_exists('esc_html__') ? esc_html__('Skip to content', 'ai-agent-for-wpos') : 'Skip to content';

        $html = '<style id="wpos-skip-link-css">'
            . '.wpos-skip-link{position:absolute;top:8px;left:8px;z-index:100000;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap;border:0}'
            . '.wpos-skip-link:focus{width:auto;height:auto;margin:0;padding:12px 16px;overflow:visible;clip-path:none;background:#fff;color:#1e1e1e;font:600 14px/1.2 sans-serif;text-decoration:none;border-radius:3px;box-shadow:0 0 0 2px #1e1e1e}'
            . 'body.admin-bar .wpos-skip-link:focus{top:40px}'
            . '</style>'
            // wpcursor-skip-link: pre-rename class, kept for site CSS (old-name alias).
            . '<a id="wpos-skip-link" class="wpos-skip-link wpcursor-skip-link screen-reader-text" href="#' . esc_attr($target) . '">' . $label . '</a>';

        if ($targetId === '') {
            $html .= '<script id="wpos-skip-link-js">(function(){var a=document.getElementById("wpos-skip-link");if(!a){return;}'
                . 'function f(){if(document.getElementById("main")){return;}var m=document.querySelector("main,[role=main],#content,#primary");'
                . 'if(!m){a.parentNode.removeChild(a);return;}if(!m.id){m.id="wpos-main";}a.setAttribute("href","#"+m.id);}'
                . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",f);}else{f();}})();</script>';
        }

        return $html;
    }

    /**
     * Pages that hold a site header or footer (PG-025): the ones the
     * settings point at, plus any page createHeader()/createFooter() made
     * (marked with _wpos_site_template_type) even after it was unset.
     *
     * They stay ordinary pages, so the renderers, the editors (block editor,
     * Elementor), the agent tools and existing settings keep working, but
     * they are kept out of everything public: front-end queries and search,
     * sitemaps, llms.txt, the REST listing, oEmbed, and direct visits, which
     * 404 for anyone who cannot edit them. The front page and the posts page
     * are never hidden, whatever the settings say.
     *
     * @return list<int>
     */
    public static function privatePageIds(): array
    {
        if (self::$privateIds !== null) {
            return self::$privateIds;
        }

        $settings = get_option(self::OPTION_NAME, []);
        $ids = [];
        if (is_array($settings)) {
            foreach (['header_page_id', 'footer_page_id'] as $key) {
                $ids[] = (int) ($settings[$key] ?? 0);
            }
        }

        // Direct SQL, not WP_Query: this runs inside pre_get_posts.
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_col')) {
            $marked = $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID"
                . " WHERE m.meta_key = %s AND p.post_type = 'page' AND p.post_status NOT IN ('trash', 'auto-draft') LIMIT 100",
                self::TEMPLATE_TYPE_META
            ));
            foreach ((array) $marked as $id) {
                $ids[] = (int) $id;
            }
        }

        $keep = [(int) get_option('page_on_front'), (int) get_option('page_for_posts')];
        $ids = array_filter(array_unique($ids), static fn (int $id): bool => $id > 0 && !in_array($id, $keep, true));

        return self::$privateIds = array_values($ids);
    }

    /** Forget the cached privatePageIds() (the settings changed). */
    public static function flushPrivatePageIds(): void
    {
        self::$privateIds = null;
    }

    /**
     * Hooks that keep the header/footer pages out of public view (PG-025).
     * Registered on every request (admin and REST included): each hook
     * decides for itself who may still see the pages.
     */
    public static function registerPrivacyHooks(): void
    {
        if (self::$privacyHooked) {
            return;
        }
        self::$privacyHooked = true;

        add_action('pre_get_posts', [self::class, 'excludeFromFrontEndQuery']);
        add_action('template_redirect', [self::class, 'blockDirectVisit'], 1);
        add_filter('wp_robots', [self::class, 'robotsNoindex']);
        add_filter('redirect_canonical', [self::class, 'noRedirectToPrivatePage']);
        add_filter('wp_sitemaps_posts_query_args', [self::class, 'excludeFromSitemapQuery'], 20, 2);
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', [self::class, 'withPrivatePageIds']);
        add_filter('wp_list_pages_excludes', [self::class, 'withPrivatePageIds']);
        add_filter('rest_page_query', [self::class, 'excludeFromRestQuery'], 10, 2);
        add_filter('rest_post_search_query', [self::class, 'excludeFromRestQuery'], 10, 2);
        add_filter('rest_request_before_callbacks', [self::class, 'blockRestSingle'], 10, 3);
        add_filter('oembed_request_post_id', [self::class, 'oembedPostId']);
        add_action('add_option_' . self::OPTION_NAME, [self::class, 'flushPrivatePageIds']);
        add_action('update_option_' . self::OPTION_NAME, [self::class, 'flushPrivatePageIds']);
    }

    /** $existing plus $ids, as unique positive ints. */
    public static function mergeIds($existing, array $ids): array
    {
        $merged = array_map('intval', array_merge((array) $existing, $ids));

        return array_values(array_unique(array_filter($merged, static fn (int $id): bool => $id > 0)));
    }

    /** Whether this request is a visitor-facing page load (not admin, REST, cron or WP-CLI). */
    private static function isFrontEndRequest(): bool
    {
        return !is_admin()
            && !(defined('REST_REQUEST') && REST_REQUEST)
            && !(function_exists('wp_doing_cron') && wp_doing_cron())
            && !(defined('WP_CLI') && WP_CLI);
    }

    /**
     * Whether a front-end query must leave the header/footer pages out.
     * Everything does (search, archives, page lists, widgets), except the
     * main query of a single page opened by someone who can edit pages, so
     * editors can still view and preview them (and Elementor's preview frame
     * loads). A query may opt out with `wpos_include_site_templates`.
     */
    public static function shouldFilterQuery(bool $frontEnd, bool $optOut, bool $mainSingular, bool $canEdit): bool
    {
        return $frontEnd && !$optOut && !($mainSingular && $canEdit);
    }

    /** pre_get_posts: keep the pages out of front-end queries. */
    public static function excludeFromFrontEndQuery($query): void
    {
        if (!($query instanceof \WP_Query)) {
            return;
        }
        $mainSingular = $query->is_main_query() && $query->is_singular();
        if (!self::shouldFilterQuery(
            self::isFrontEndRequest(),
            (bool) $query->get('wpos_include_site_templates'),
            $mainSingular,
            $mainSingular && current_user_can('edit_pages')
        )) {
            return;
        }
        $ids = self::privatePageIds();
        if ($ids) {
            $query->set('post__not_in', self::mergeIds($query->get('post__not_in'), $ids));
        }
    }

    /** Whether the current singular request is for one of the pages. */
    private static function queriedPrivatePageId(): int
    {
        if (!is_singular()) {
            return 0;
        }
        $id = (int) get_queried_object_id();

        return $id > 0 && in_array($id, self::privatePageIds(), true) ? $id : 0;
    }

    /**
     * template_redirect: a direct visit (/site-header/, ?page_id=N) by
     * anyone who cannot edit the page is a 404, in case a query got past
     * excludeFromFrontEndQuery().
     */
    public static function blockDirectVisit(): void
    {
        $id = self::queriedPrivatePageId();
        if (!$id || current_user_can('edit_post', $id)) {
            return;
        }
        global $wp_query;
        if (isset($wp_query) && is_object($wp_query)) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();
    }

    /** wp_robots: noindex, nofollow when an editor views one of the pages. */
    public static function robotsNoindex($robots)
    {
        if (is_array($robots) && self::queriedPrivatePageId()) {
            $robots['noindex'] = true;
            $robots['nofollow'] = true;
        }

        return $robots;
    }

    /** redirect_canonical: no guessed redirect from a mistyped URL to one of the pages. */
    public static function noRedirectToPrivatePage($redirectUrl)
    {
        if (!is_string($redirectUrl) || $redirectUrl === '' || current_user_can('edit_pages')) {
            return $redirectUrl;
        }
        $target = rtrim((string) strtok($redirectUrl, '#'), '/');
        foreach (self::privatePageIds() as $id) {
            $link = get_permalink($id);
            if (is_string($link) && $link !== '' && rtrim($link, '/') === $target) {
                return false;
            }
        }

        return $redirectUrl;
    }

    /** wp_sitemaps_posts_query_args: core (and the plugin's) page sitemap leaves them out. */
    public static function excludeFromSitemapQuery($args, $postType = 'page')
    {
        if (!is_array($args) || $postType !== 'page') {
            return $args;
        }
        $ids = self::privatePageIds();
        if ($ids) {
            $args['post__not_in'] = self::mergeIds($args['post__not_in'] ?? [], $ids);
        }

        return $args;
    }

    /** Yoast's sitemap exclusion list and wp_list_pages' excludes, plus the pages. */
    public static function withPrivatePageIds($ids)
    {
        return self::mergeIds(is_array($ids) ? $ids : [], self::privatePageIds());
    }

    /** rest_page_query / rest_post_search_query: listed only for users who can edit pages. */
    public static function excludeFromRestQuery($args, $request = null)
    {
        if (!is_array($args) || current_user_can('edit_pages')) {
            return $args;
        }
        $ids = self::privatePageIds();
        if ($ids) {
            $args['post__not_in'] = self::mergeIds($args['post__not_in'] ?? [], $ids);
        }

        return $args;
    }

    /** rest_request_before_callbacks: /wp/v2/pages/<id> is a 404 for users who cannot edit it. */
    public static function blockRestSingle($response, $handler = null, $request = null)
    {
        if (is_wp_error($response) || !is_object($request) || !method_exists($request, 'get_route')) {
            return $response;
        }
        if (!preg_match('#^/wp/v2/pages/(\d+)/?$#i', (string) $request->get_route(), $m)) {
            return $response;
        }
        $id = (int) $m[1];
        if (!in_array($id, self::privatePageIds(), true) || current_user_can('edit_post', $id)) {
            return $response;
        }

        return new \WP_Error('rest_post_invalid_id', 'Invalid post ID.', ['status' => 404]);
    }

    /** oembed_request_post_id: no embed card for the pages. */
    public static function oembedPostId($postId)
    {
        $id = (int) $postId;

        return ($id > 0 && in_array($id, self::privatePageIds(), true) && !current_user_can('edit_post', $id)) ? 0 : $postId;
    }

    /**
     * The active block theme's header or footer template part, rendered as the
     * theme's own templates render it (inside a <header>/<footer> tag).
     *
     * Resolved by template-part area, not by slug: themes name their parts
     * freely ("site-header", "footer-default", ...). A part whose slug equals
     * the area wins when there are several.
     *
     * @param string $area 'header' or 'footer'
     * @return string rendered block markup, '' when the theme has no such part
     */
    public static function blockThemePart(string $area): string
    {
        // Only called on block themes (WP 5.9+), where both core functions exist.
        $area = $area === 'footer' ? 'footer' : 'header';
        $part = null;
        foreach ((array) get_block_templates(['area' => $area], 'wp_template_part') as $candidate) {
            if (!is_object($candidate) || empty($candidate->slug)) {
                continue;
            }
            if ($part === null || $candidate->slug === $area) {
                $part = $candidate;
            }
            if ($candidate->slug === $area) {
                break;
            }
        }
        if ($part === null) {
            return '';
        }

        $attrs = ['slug' => (string) $part->slug, 'tagName' => $area];
        if (!empty($part->theme)) {
            $attrs['theme'] = (string) $part->theme;
        }
        $json = (string) json_encode($attrs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

        return (string) do_blocks('<!-- wp:template-part ' . $json . ' /-->');
    }

    /**
     * Initialize the site header/footer system
     */
    public function init(): void
    {
        // The header/footer pages stay out of public view on every request,
        // admin and REST included (PG-025).
        self::registerPrivacyHooks();

        // Skip if in admin, doing AJAX, or REST request
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        // Early detection at template_redirect (before any output)
        add_action('template_redirect', [$this, 'detectTemplates'], 5);

        // Hook into get_header to replace theme header
        add_action('get_header', [$this, 'overrideHeader'], 999);

        // Hook into get_footer to replace theme footer
        add_action('get_footer', [$this, 'overrideFooter'], 999);
    }

    /**
     * Detect which templates will render (called early in template_redirect)
     */
    public function detectTemplates(): void
    {
        if ($this->isElementorEditor()) {
            return;
        }

        $settings = $this->getSettings();

        // Check header
        if (!empty($settings['header_enabled']) && !empty($settings['header_page_id'])) {
            $headerId = (int) $settings['header_page_id'];
            if ($this->shouldDisplay('header', $headerId, $settings)) {
                self::$overrideHeader = true;
                self::$headerTemplateId = $headerId;
            }
        }

        // Check footer
        if (!empty($settings['footer_enabled']) && !empty($settings['footer_page_id'])) {
            $footerId = (int) $settings['footer_page_id'];
            if ($this->shouldDisplay('footer', $footerId, $settings)) {
                self::$overrideFooter = true;
                self::$footerTemplateId = $footerId;
            }
        }
    }

    /**
     * Override the theme header completely
     * This hook fires BEFORE WordPress loads header.php
     *
     * Technique: Load header.php inside this handler with require_once,
     * so when WordPress tries to load it after, it won't load again.
     */
    public function overrideHeader($name): void
    {
        if (!self::$overrideHeader || !self::$headerTemplateId) {
            return;
        }

        // Get our custom header content (supports Elementor and Gutenberg)
        $headerContent = $this->getPageContent(self::$headerTemplateId);
        if (empty($headerContent)) {
            return;
        }

        // Output our complete header first
        $this->renderCustomHeader($headerContent);
        self::$headerRendered = true;

        // Remove all wp_head actions since we already called wp_head()
        remove_all_actions('wp_head');

        // Called from renderHeaderDirect(): no get_header() will follow, so
        // there is no theme header.php to consume (and on a block theme the
        // only candidate is core's deprecated theme-compat file).
        if (self::$directRender) {
            return;
        }

        // Start output buffering to capture theme's header.php
        \ob_start();

        // Load theme's header.php into the buffer NOW
        // The third parameter (require_once=true) prevents it from loading again
        $templates = [];
        if (!empty($name)) {
            $templates[] = "header-{$name}.php";
        }
        $templates[] = 'header.php';
        locate_template($templates, true, true);

        // Discard the buffered theme header content
        \ob_get_clean();
    }

    /**
     * Render our custom header with proper HTML structure
     */
    private function renderCustomHeader(string $content): void
    {
        $settings = $this->getSettings();
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<?php echo self::skipLink(self::$skipLinkTarget); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts ?>
<?php $tag = self::landmarkWrapperTag('header', $content); // <header> unless the content has one (PG-023) ?>
<<?php echo tag_escape($tag); ?> id="<?php echo esc_attr(self::HEADER_ID); ?>" class="wpos-site-header wpcursor-site-header<?php echo !empty($settings['header_sticky']) ? ' wpos-sticky-header wpcursor-sticky-header' : ''; ?><?php echo !empty($settings['header_animation']) ? ' wpos-header-animation wpcursor-header-animation' : ''; /* wpcursor-*: pre-rename classes, kept for site CSS (old-name alias) */ ?>">
    <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</<?php echo tag_escape($tag); ?>>
<?php echo self::headerBehaviourAssets(!empty($settings['header_sticky']), !empty($settings['header_animation'])); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
<?php
    }

    /**
     * The CSS (and, for animation, JS) behind the header's sticky and
     * animation options. The classes alone were defined by no stylesheet, so
     * both options did nothing. Emitted inline after the header, and only for
     * the options that are on, so a plain header ships nothing extra.
     *
     * - sticky: the header stays pinned to the top while the page scrolls
     *   (below the admin bar when it is showing).
     * - animation: hide on scroll down, show again on scroll up. A header
     *   that scrolls away can't reappear, so animation pins it as well.
     *
     * Either way a small script sets html scroll-padding-top to the pinned
     * header's height (plus the admin-bar offset), so in-page anchor links
     * land below the header instead of under it.
     *
     * Caveat: position:sticky does nothing when a theme sets overflow-x:hidden
     * on both html and body (body becomes the scroll container). The tool
     * descriptions say so.
     */
    public static function headerBehaviourAssets(bool $sticky, bool $animation): string
    {
        if (!$sticky && !$animation) {
            return '';
        }

        $sel = '#' . self::HEADER_ID;
        $css = $sel . '{position:sticky;top:var(--wpos-header-top,0px);z-index:999}'
            . '.admin-bar ' . $sel . '{--wpos-header-top:32px}'
            . '@media screen and (max-width:782px){.admin-bar ' . $sel . '{--wpos-header-top:46px}}'
            // Below 600px core stops fixing the admin bar; it scrolls away.
            . '@media screen and (max-width:600px){.admin-bar ' . $sel . '{--wpos-header-top:0px}}'
            // Anchor targets land below the pinned header; the script below sets the offset.
            . 'html{scroll-padding-top:var(--wpos-header-offset,0px)}';

        if ($animation) {
            $css .= $sel . '.wpos-header-animation{transition:transform .3s ease}'
                . $sel . '.wpos-header-hidden{transform:translateY(calc(-100% - var(--wpos-header-top,0px)))}'
                . '@media (prefers-reduced-motion:reduce){' . $sel . '.wpos-header-animation{transition:none}}';
        }

        $out = '<style id="wpos-site-header-behaviour">' . $css . '</style>';

        // Offset for in-page anchors: header height plus its sticky top (admin bar),
        // re-measured on load and resize since the header's height can change.
        $js = 'var h=document.getElementById("' . self::HEADER_ID . '");if(!h)return;'
            . 'var r=document.documentElement;'
            . 'function pad(){r.style.setProperty("--wpos-header-offset",(h.offsetHeight+(parseFloat(window.getComputedStyle(h).top)||0))+"px");}'
            . 'pad();window.addEventListener("load",pad);window.addEventListener("resize",pad,{passive:true});';

        if ($animation) {
            // Hide once scrolled past the header going down, show on any scroll up.
            $js .= 'var last=window.pageYOffset||0,ticking=false;'
                . 'function update(){ticking=false;var y=window.pageYOffset||0;'
                . 'if(y>last&&y>h.offsetHeight){h.classList.add("wpos-header-hidden");}'
                . 'else if(y<last){h.classList.remove("wpos-header-hidden");}'
                . 'last=y;}'
                . 'window.addEventListener("scroll",function(){if(!ticking){ticking=true;window.requestAnimationFrame(update);}},{passive:true});'
                // Keyboard users tabbing into a hidden header must see it.
                . 'h.addEventListener("focusin",function(){h.classList.remove("wpos-header-hidden");});';
        }

        $out .= '<script id="wpos-site-header-behaviour-js">(function(){' . $js . '})();</script>';

        return $out;
    }

    /**
     * Override the theme footer completely
     */
    public function overrideFooter($name): void
    {
        if (!self::$overrideFooter || !self::$footerTemplateId) {
            return;
        }

        // Get our custom footer content (supports Elementor and Gutenberg)
        $footerContent = $this->getPageContent(self::$footerTemplateId);
        if (empty($footerContent)) {
            return;
        }

        // Render inline like overrideHeader(): a single wp_footer() pass, so
        // footer scripts/snippets are emitted rather than buffered and dropped.
        $this->renderCustomFooter($footerContent);
        self::$footerRendered = true;

        // Our wp_footer() already ran; stop the theme's template calling it again.
        remove_all_actions('wp_footer');

        // Called from renderFooterDirect(): no get_footer() follows, nothing to consume.
        if (self::$directRender) {
            return;
        }

        // Load the theme's footer template into a buffer and discard it.
        \ob_start();
        $templates = [];
        if (!empty($name)) {
            $templates[] = "footer-{$name}.php";
        }
        $templates[] = 'footer.php';
        locate_template($templates, true, true);
        \ob_get_clean();
    }

    /**
     * Render our custom footer with proper HTML structure
     */
    private function renderCustomFooter(string $content): void
    {
        ?>
<?php $tag = self::landmarkWrapperTag('footer', $content); // <footer> unless the content has one (PG-023) ?>
<<?php echo tag_escape($tag); ?> id="<?php echo esc_attr(self::FOOTER_ID); ?>" class="wpos-site-footer wpcursor-site-footer<?php /* pre-rename class, kept for site CSS (old-name alias) */ ?>">
    <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</<?php echo tag_escape($tag); ?>>
<?php wp_footer(); ?>
</body>
</html>
<?php
    }

    /**
     * Get rendered content for a page (supports both Elementor and Gutenberg)
     */
    private function getPageContent(int $pageId): string
    {
        $page = get_post($pageId);
        if (!$page || $page->post_status !== 'publish') {
            return '';
        }

        // If page is built with Elementor and Elementor is active, use Elementor renderer
        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
        if ($isElementor && class_exists('\Elementor\Plugin') && did_action('elementor/loaded')) {
            \Elementor\Plugin::instance()->frontend->enqueue_styles();
            \Elementor\Plugin::instance()->frontend->enqueue_scripts();
            return \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($pageId);
        }

        // Otherwise use standard WordPress content rendering (works for Gutenberg blocks)
        return apply_filters('the_content', $page->post_content);
    }

    /**
     * The content a block theme's template part gets for a header/footer page.
     *
     * core/template-part runs its content through shortcodes, blocks,
     * texturize and the rest itself, so a page built in the block editor is
     * handed over as its blocks - processed once, by core, and still blocks
     * if the part is edited in the Site Editor. (It used to be the_content's
     * output, processed a second time: an escaped [[shortcode]] ran.) A page
     * built with Elementor is rendered by Elementor, as getPageContent() does
     * for classic themes; classic-editor content gets its paragraphs.
     */
    public static function templatePartContent(int $pageId): string
    {
        $page = get_post($pageId);
        if (!$page || $page->post_status !== 'publish') {
            return '';
        }

        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
        if ($isElementor && class_exists('\Elementor\Plugin') && did_action('elementor/loaded')) {
            \Elementor\Plugin::instance()->frontend->enqueue_styles();
            \Elementor\Plugin::instance()->frontend->enqueue_scripts();
            return (string) \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($pageId);
        }

        $content = (string) $page->post_content;

        return has_blocks($content) ? $content : wpautop($content);
    }

    /**
     * @deprecated Use getPageContent() instead
     */
    private function getElementorContent(int $pageId): string
    {
        return $this->getPageContent($pageId);
    }

    /**
     * Check if template should display based on conditions
     */
    private function shouldDisplay(string $type, int $templateId, array $settings): bool
    {
        $currentPageId = get_queried_object_id();

        // Get conditions. Stored targets are normalised here as well as on
        // save: a site that saved the previously documented ["all"] or
        // ["pages,posts"] before saves were normalised showed its header
        // nowhere (#412 review). Targets that mean nothing still match nothing.
        $storedTargets = $settings[$type . '_display_targets'] ?? ['entire_site'];
        $normalized = self::normalizeDisplayTargets(is_array($storedTargets) || is_string($storedTargets) ? $storedTargets : ['entire_site']);
        $displayTargets = $normalized['targets'];
        $onlyUnknownTargets = $displayTargets === [] && $normalized['unknown'] !== [];
        $includePages = $settings[$type . '_include_pages'] ?? [];
        $excludePages = $settings[$type . '_exclude_pages'] ?? [];

        // Ensure arrays
        $includePages = is_array($includePages) ? array_map('intval', $includePages) : [];
        $excludePages = is_array($excludePages) ? array_map('intval', $excludePages) : [];

        // Check exclusions first
        if ($currentPageId && in_array($currentPageId, $excludePages, true)) {
            return false;
        }

        // Check WooCommerce conditions
        if (in_array('all_products', $displayTargets, true) && class_exists('WooCommerce') && is_singular('product')) {
            return true;
        }

        if (in_array('all_woo', $displayTargets, true) && class_exists('WooCommerce')) {
            if (
                (function_exists('is_shop') && is_shop()) ||
                (function_exists('is_cart') && is_cart()) ||
                (function_exists('is_checkout') && is_checkout()) ||
                (function_exists('is_account_page') && is_account_page()) ||
                is_singular('product') ||
                (function_exists('is_product_taxonomy') && is_product_taxonomy())
            ) {
                return true;
            }
        }

        // Check other targets
        if (in_array('all_posts', $displayTargets, true) && is_singular('post')) {
            return true;
        }

        if (in_array('all_archives', $displayTargets, true) && is_archive()) {
            return true;
        }

        if (in_array('all_pages', $displayTargets, true) && is_page()) {
            return true;
        }

        if (in_array('front_page', $displayTargets, true) && is_front_page()) {
            return true;
        }

        if (in_array('blog', $displayTargets, true) && is_home()) {
            return true;
        }

        if (in_array('search', $displayTargets, true) && is_search()) {
            return true;
        }

        if (in_array('404', $displayTargets, true) && is_404()) {
            return true;
        }

        // Check specific include pages
        if (!empty($includePages) && $currentPageId > 0) {
            if (in_array($currentPageId, $includePages, true)) {
                return true;
            }
            if (!in_array('entire_site', $displayTargets, true)) {
                return false;
            }
        }

        // Entire site as fallback
        if (in_array('entire_site', $displayTargets, true)) {
            return true;
        }

        return !$onlyUnknownTargets && empty($displayTargets) && empty($includePages);
    }

    /**
     * Check if Elementor editor is active
     */
    private function isElementorEditor(): bool
    {
        if (!class_exists('\Elementor\Plugin')) {
            return false;
        }

        return \Elementor\Plugin::instance()->editor->is_edit_mode()
            || \Elementor\Plugin::instance()->preview->is_preview_mode();
    }

    /**
     * Get site header/footer settings
     */
    public function getSettings(): array
    {
        return get_option(self::OPTION_NAME, [
            'header_page_id' => null,
            'header_enabled' => false,
            'header_display_targets' => ['entire_site'],
            'header_include_pages' => [],
            'header_exclude_pages' => [],
            'header_sticky' => false,
            'header_animation' => false,
            'footer_page_id' => null,
            'footer_enabled' => false,
            'footer_display_targets' => ['entire_site'],
            'footer_include_pages' => [],
            'footer_exclude_pages' => [],
        ]);
    }

    /**
     * Update site header/footer settings
     */
    public function updateSettings(array $settings): bool
    {
        $current = $this->getSettings();
        $updated = array_merge($current, $settings);
        self::flushPrivatePageIds();
        return update_option(self::OPTION_NAME, $updated);
    }

    /**
     * Set the site header
     */
    public function setHeader(int $pageId, array $options = []): array
    {
        $page = get_post($pageId);

        if (!$page) {
            return ['success' => false, 'error' => 'Page not found'];
        }

        if ($page->post_type !== 'page') {
            return ['success' => false, 'error' => 'Must be a WordPress page'];
        }

        $updateData = [
            'header_page_id' => $pageId,
            'header_enabled' => $options['enabled'] ?? true,
        ];

        if (isset($options['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($options['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
            $updateData['header_display_targets'] = $normalized['targets'];
        }
        if (isset($options['include_pages'])) {
            $updateData['header_include_pages'] = array_map('intval', (array) $options['include_pages']);
        }
        if (isset($options['exclude_pages'])) {
            $updateData['header_exclude_pages'] = array_map('intval', (array) $options['exclude_pages']);
        }
        if (isset($options['sticky'])) {
            $updateData['header_sticky'] = (bool) $options['sticky'];
        }
        if (isset($options['animation'])) {
            $updateData['header_animation'] = (bool) $options['animation'];
        }

        $this->updateSettings($updateData);

        // Use Elementor edit URL if page is built with Elementor, otherwise standard editor
        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
        $editAction = $isElementor ? 'elementor' : 'edit';

        return [
            'success' => true,
            'message' => "Site header set to '{$page->post_title}'",
            'page_id' => $pageId,
            'page_title' => $page->post_title,
            'enabled' => $updateData['header_enabled'],
            'display_targets' => $updateData['header_display_targets'] ?? ['entire_site'],
            'sticky' => $updateData['header_sticky'] ?? false,
            'edit_url' => admin_url("post.php?post={$pageId}&action={$editAction}"),
        ] + self::themeNotice('header');
    }

    /**
     * Set the site footer
     */
    public function setFooter(int $pageId, array $options = []): array
    {
        $page = get_post($pageId);

        if (!$page) {
            return ['success' => false, 'error' => 'Page not found'];
        }

        if ($page->post_type !== 'page') {
            return ['success' => false, 'error' => 'Must be a WordPress page'];
        }

        $updateData = [
            'footer_page_id' => $pageId,
            'footer_enabled' => $options['enabled'] ?? true,
        ];

        if (isset($options['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($options['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
            $updateData['footer_display_targets'] = $normalized['targets'];
        }
        if (isset($options['include_pages'])) {
            $updateData['footer_include_pages'] = array_map('intval', (array) $options['include_pages']);
        }
        if (isset($options['exclude_pages'])) {
            $updateData['footer_exclude_pages'] = array_map('intval', (array) $options['exclude_pages']);
        }

        $this->updateSettings($updateData);

        // Use Elementor edit URL if page is built with Elementor, otherwise standard editor
        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';
        $editAction = $isElementor ? 'elementor' : 'edit';

        return [
            'success' => true,
            'message' => "Site footer set to '{$page->post_title}'",
            'page_id' => $pageId,
            'page_title' => $page->post_title,
            'enabled' => $updateData['footer_enabled'],
            'display_targets' => $updateData['footer_display_targets'] ?? ['entire_site'],
            'edit_url' => admin_url("post.php?post={$pageId}&action={$editAction}"),
        ] + self::themeNotice('footer');
    }

    /**
     * Create a new header page
     */
    public function createHeader(?string $title = null, array $options = []): array
    {
        // Refuse bad targets before publishing anything: a refusal used to leave
        // a new published page behind on every retry (#412 review).
        if (isset($options['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($options['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
        }

        $title = $title ?: 'Site Header';
        $preferredEditor = \WPOS\Chat\Settings::getPreferredEditor();

        $postContent = '';
        if ($preferredEditor === 'gutenberg') {
            // Gutenberg starter content
            $postContent = '<!-- wp:group {"align":"full","layout":{"type":"constrained"}} -->'
                . '<div class="wp-block-group alignfull">'
                . '<!-- wp:paragraph {"placeholder":"Add your header content here"} -->'
                . '<p></p>'
                . '<!-- /wp:paragraph -->'
                . '</div>'
                . '<!-- /wp:group -->';
        }

        $pageId = wp_insert_post([
            'post_title' => $title,
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_content' => $postContent,
        ]);

        if (is_wp_error($pageId)) {
            return ['success' => false, 'error' => $pageId->get_error_message()];
        }

        // Set up Elementor only if Elementor is preferred and available
        if ($preferredEditor === 'elementor' && class_exists('\Elementor\Plugin')) {
            // An empty Elementor document through Elementor's document API (spec 03 §4.4 rule 1). Its
            // template type is the document type (wp-page): elementor_canvas is a page template, not a type.
            CptTemplateTools::initEmptyElementorPage((int) $pageId);
            // The Elementor Canvas page template (modules/page-templates/module.php TEMPLATE_CANVAS, Elementor 2.0-4.3.5).
            update_post_meta($pageId, '_wp_page_template', 'elementor_canvas');
        }

        update_post_meta($pageId, '_wpos_site_template_type', 'header');

        $editorLabel = $preferredEditor === 'elementor' ? 'Elementor' : 'the block editor';
        $options['enabled'] = true;
        $result = $this->setHeader($pageId, $options);
        if (empty($result['success'])) {
            wp_delete_post($pageId, true); // nothing was set: the page this call made goes too
            return $result;
        }

        return $result + [
            'note' => "Add your header widgets to this page in {$editorLabel}.",
        ];
    }

    /**
     * Create a new footer page
     */
    public function createFooter(?string $title = null, array $options = []): array
    {
        // Refuse bad targets before publishing anything: a refusal used to leave
        // a new published page behind on every retry (#412 review).
        if (isset($options['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($options['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
        }

        $title = $title ?: 'Site Footer';
        $preferredEditor = \WPOS\Chat\Settings::getPreferredEditor();

        $postContent = '';
        if ($preferredEditor === 'gutenberg') {
            // Gutenberg starter content
            $postContent = '<!-- wp:group {"align":"full","layout":{"type":"constrained"}} -->'
                . '<div class="wp-block-group alignfull">'
                . '<!-- wp:paragraph {"placeholder":"Add your footer content here"} -->'
                . '<p></p>'
                . '<!-- /wp:paragraph -->'
                . '</div>'
                . '<!-- /wp:group -->';
        }

        $pageId = wp_insert_post([
            'post_title' => $title,
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_content' => $postContent,
        ]);

        if (is_wp_error($pageId)) {
            return ['success' => false, 'error' => $pageId->get_error_message()];
        }

        // Set up Elementor only if Elementor is preferred and available
        if ($preferredEditor === 'elementor' && class_exists('\Elementor\Plugin')) {
            // An empty Elementor document through Elementor's document API (spec 03 §4.4 rule 1). Its
            // template type is the document type (wp-page): elementor_canvas is a page template, not a type.
            CptTemplateTools::initEmptyElementorPage((int) $pageId);
            // The Elementor Canvas page template (modules/page-templates/module.php TEMPLATE_CANVAS, Elementor 2.0-4.3.5).
            update_post_meta($pageId, '_wp_page_template', 'elementor_canvas');
        }

        update_post_meta($pageId, '_wpos_site_template_type', 'footer');

        $editorLabel = $preferredEditor === 'elementor' ? 'Elementor' : 'the block editor';
        $options['enabled'] = true;
        $result = $this->setFooter($pageId, $options);
        if (empty($result['success'])) {
            wp_delete_post($pageId, true); // nothing was set: the page this call made goes too
            return $result;
        }

        return $result + [
            'note' => "Add your footer widgets to this page in {$editorLabel}.",
        ];
    }

    /**
     * Update header display conditions
     */
    public function updateHeaderConditions(array $conditions): array
    {
        $updateData = [];

        if (isset($conditions['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($conditions['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
            $updateData['header_display_targets'] = $normalized['targets'];
        }
        if (isset($conditions['include_pages'])) {
            $updateData['header_include_pages'] = array_map('intval', (array) $conditions['include_pages']);
        }
        if (isset($conditions['exclude_pages'])) {
            $updateData['header_exclude_pages'] = array_map('intval', (array) $conditions['exclude_pages']);
        }
        if (isset($conditions['sticky'])) {
            $updateData['header_sticky'] = (bool) $conditions['sticky'];
        }
        if (isset($conditions['animation'])) {
            $updateData['header_animation'] = (bool) $conditions['animation'];
        }
        if (isset($conditions['enabled'])) {
            $updateData['header_enabled'] = (bool) $conditions['enabled'];
        }

        $this->updateSettings($updateData);

        return [
            'success' => true,
            'message' => 'Header conditions updated',
            'conditions' => $updateData,
        ] + self::themeNotice('header');
    }

    /**
     * Update footer display conditions
     */
    public function updateFooterConditions(array $conditions): array
    {
        $updateData = [];

        if (isset($conditions['display_targets'])) {
            $normalized = self::normalizeDisplayTargets($conditions['display_targets']);
            if ($normalized['unknown']) {
                return self::unknownTargetsError($normalized['unknown']);
            }
            $updateData['footer_display_targets'] = $normalized['targets'];
        }
        if (isset($conditions['include_pages'])) {
            $updateData['footer_include_pages'] = array_map('intval', (array) $conditions['include_pages']);
        }
        if (isset($conditions['exclude_pages'])) {
            $updateData['footer_exclude_pages'] = array_map('intval', (array) $conditions['exclude_pages']);
        }
        if (isset($conditions['enabled'])) {
            $updateData['footer_enabled'] = (bool) $conditions['enabled'];
        }

        $this->updateSettings($updateData);

        return [
            'success' => true,
            'message' => 'Footer conditions updated',
            'conditions' => $updateData,
        ] + self::themeNotice('footer');
    }

    /**
     * Remove site header
     */
    public function removeHeader(): array
    {
        $settings = $this->getSettings();
        $pageId = $settings['header_page_id'] ?? null;

        $this->updateSettings([
            'header_page_id' => null,
            'header_enabled' => false,
            'header_display_targets' => ['entire_site'],
            'header_include_pages' => [],
            'header_exclude_pages' => [],
            'header_sticky' => false,
            'header_animation' => false,
        ]);

        return [
            'success' => true,
            'message' => 'Site header removed',
            'removed_page_id' => $pageId,
        ];
    }

    /**
     * Remove site footer
     */
    public function removeFooter(): array
    {
        $settings = $this->getSettings();
        $pageId = $settings['footer_page_id'] ?? null;

        $this->updateSettings([
            'footer_page_id' => null,
            'footer_enabled' => false,
            'footer_display_targets' => ['entire_site'],
            'footer_include_pages' => [],
            'footer_exclude_pages' => [],
        ]);

        return [
            'success' => true,
            'message' => 'Site footer removed',
            'removed_page_id' => $pageId,
        ];
    }

    /**
     * Get current site header/footer info
     */
    public function getInfo(): array
    {
        $settings = $this->getSettings();
        $info = [
            'header' => null,
            'footer' => null,
            'theme' => self::themeSupport(),
            'display_target_options' => [
                'entire_site' => 'Entire Site',
                'front_page' => 'Front Page',
                'blog' => 'Blog Page',
                'all_pages' => 'All Pages',
                'all_posts' => 'All Blog Posts',
                'all_archives' => 'All Archive Pages',
                'search' => 'Search Results',
                '404' => '404 Page',
                'all_products' => 'All WooCommerce Products',
                'all_woo' => 'All WooCommerce Pages',
            ],
        ];

        if (!empty($settings['header_page_id'])) {
            $page = get_post($settings['header_page_id']);
            if ($page) {
                $headerIsElementor = get_post_meta($settings['header_page_id'], '_elementor_edit_mode', true) === 'builder';
                $headerEditAction = $headerIsElementor ? 'elementor' : 'edit';
                $info['header'] = [
                    'page_id' => $settings['header_page_id'],
                    'page_title' => $page->post_title,
                    'enabled' => !empty($settings['header_enabled']),
                    'display_targets' => self::normalizeDisplayTargets($settings['header_display_targets'] ?? ['entire_site'])['targets'],
                    'include_pages' => $settings['header_include_pages'] ?? [],
                    'exclude_pages' => $settings['header_exclude_pages'] ?? [],
                    'sticky' => !empty($settings['header_sticky']),
                    'animation' => !empty($settings['header_animation']),
                    'edit_url' => admin_url("post.php?post={$settings['header_page_id']}&action={$headerEditAction}"),
                ];
            }
        }

        if (!empty($settings['footer_page_id'])) {
            $page = get_post($settings['footer_page_id']);
            if ($page) {
                $footerIsElementor = get_post_meta($settings['footer_page_id'], '_elementor_edit_mode', true) === 'builder';
                $footerEditAction = $footerIsElementor ? 'elementor' : 'edit';
                $info['footer'] = [
                    'page_id' => $settings['footer_page_id'],
                    'page_title' => $page->post_title,
                    'enabled' => !empty($settings['footer_enabled']),
                    'display_targets' => self::normalizeDisplayTargets($settings['footer_display_targets'] ?? ['entire_site'])['targets'],
                    'include_pages' => $settings['footer_include_pages'] ?? [],
                    'exclude_pages' => $settings['footer_exclude_pages'] ?? [],
                    'edit_url' => admin_url("post.php?post={$settings['footer_page_id']}&action={$footerEditAction}"),
                ];
            }
        }

        return $info;
    }
}
