<?php
/**
 * Sitemap Provider
 *
 * Extends WordPress native sitemaps with SEO score-based priority
 * and proper lastmod timestamps.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;
use WPOS\Database\Schema;
use WPOS\Security\DomainLock;

class SitemapProvider
{
    /** Option holding this site's IndexNow key (minted on first ping). */
    public const INDEXNOW_KEY_OPTION = 'wpos_seo_indexnow_key';

    /**
     * Admin opt-in for IndexNow (bool). Off when unset, in every edition: no
     * URL is sent to api.indexnow.org and no /{key}.txt is served until an
     * administrator switches it on (Settings → Preferences). Same name as the
     * `wpos_seo_indexnow_enabled` filter, which applies only once opted in.
     */
    public const INDEXNOW_ENABLED_OPTION = 'wpos_seo_indexnow_enabled';

    /**
     * Our own disposable trial hosts. Never announce their URLs: the content is
     * a throwaway copy and the host is not the customer's.
     */
    private const TRIAL_HOST_SUFFIXES = [
        '.trywpos.com',       // since 2026-11-11: prod, and beta/dev under .beta. / .dev.
        '.try.wpos.ai',
        '.beta-try.wpos.ai',
        '.dev-try.wpos.ai',
        \WPOS\Core\LegacyProtocol::TRIAL_HOST_SUFFIX,  // pre-rename trial hosts; still live, so still excluded
    ];

    /**
     * Staging/clone hosts DomainLock::isStagingDomain() does not know. Kept
     * IndexNow-only on purpose: widening DomainLock would also change licence
     * behaviour on these hosts.
     */
    private const INDEXNOW_STAGING_SUFFIXES = [
        '.wpenginepowered.com',   // WP Engine environment domains (prod/stg/dev installs)
        '.wpcomstaging.com',      // WordPress.com staging sites
        '.instawp.xyz',           // InstaWP sandboxes
        '.instawp.co',
        '.mystagingwebsite.com',  // SiteGround / generic staging
    ];

    /**
     * First-label shapes DomainLock's exact-match list misses: numbered
     * variants (staging2., dev3.) and short forms (stg., uat., qa.), plus
     * hyphenated labels common on cPanel/Cloudways (staging-site., stg-site.,
     * dev-site., mysite-staging., mysite-stg., mysite-dev.). Applied only to
     * hosts with 3+ labels, so an apex such as qa.com is not mistaken for one.
     */
    private const INDEXNOW_STAGING_LABEL = '/^(?:(?:staging|stage|stg|dev|development|test|testing|uat|qa|preview|sandbox)[0-9]*|(?:staging|stg|dev)[0-9]*-[a-z0-9-]+|[a-z0-9-]+-(?:staging|stg|dev)[0-9]*)$/';

    /**
     * Register sitemap hooks.
     */
    public function register(): void
    {
        $settings = get_option('wpos_seo_settings', []);
        if (isset($settings['enable_sitemap']) && !$settings['enable_sitemap']) {
            return;
        }

        // Extend WordPress native sitemap with custom query args
        add_filter('wp_sitemaps_posts_query_args', [$this, 'modifyPostsQueryArgs'], 10, 2);

        // Add lastmod to sitemap entries
        add_filter('wp_sitemaps_posts_entry', [$this, 'addLastmod'], 10, 3);

        // PG-031: sitemap rules by post type, taxonomy and author, plus terms and
        // authors whose own SEO row is noindex.
        add_filter('wp_sitemaps_post_types', [$this, 'filterPostTypes']);
        add_filter('wp_sitemaps_taxonomies', [$this, 'filterTaxonomies']);
        add_filter('wp_sitemaps_add_provider', [$this, 'filterAddProvider'], 10, 2);
        add_filter('wp_sitemaps_taxonomies_query_args', [$this, 'modifyTaxonomiesQueryArgs'], 10, 2);
        add_filter('wp_sitemaps_users_query_args', [$this, 'modifyUsersQueryArgs']);

        // Ping search engines on publish/update
        add_action('transition_post_status', [$this, 'onPostStatusChange'], 10, 3);

        // IndexNow ping handler (sendIndexNowPing re-checks the opt-in).
        add_action('wpos_seo_indexnow_ping', [$this, 'sendIndexNowPing']);

        // Serve /{key}.txt so IndexNow can verify the key we submit. Without
        // it every submission is rejected as unverified. Only while opted in.
        if (self::indexNowOptedIn()) {
            add_action('parse_request', [$this, 'maybeServeIndexNowKey'], 0);
        }
    }

    /**
     * Modify posts query for sitemap — exclude noindex posts.
     */
    public function modifyPostsQueryArgs(array $args, string $postType): array
    {
        global $wpdb;
        $metaTable = Schema::seoMetadataTable();

        // Only include published posts (WordPress default, but be explicit)
        $args['post_status'] = 'publish';

        // Order by modified date for freshness
        $args['orderby'] = 'modified';
        $args['order'] = 'DESC';

        // Exclude posts marked as noindex in SEO metadata (journal-backed when
        // WPOS SEO is authoritative — C2.3 — so the sitemap doesn't depend on the
        // legacy table).
        $noindexIds = $this->noindexObjectIds($postType);

        if (!empty($noindexIds)) {
            $args['post__not_in'] = isset($args['post__not_in'])
                ? array_merge($args['post__not_in'], $noindexIds)
                : $noindexIds;
        }

        return $args;
    }

    /**
     * Object IDs marked noindex for a post type. Reads the journal
     * (wp_wpos_seo_state robots with index=false) when WPOS SEO is authoritative,
     * else the legacy metadata table.
     *
     * @return list<int>
     */
    public function noindexObjectIds(string $postType): array
    {
        global $wpdb;

        if ((new SeoEngineProvider())->isEnabled()) {
            $stateTable = $wpdb->prefix . 'wpos_seo_state';
            $urns = $wpdb->get_col($wpdb->prepare(
                "SELECT subject_urn FROM {$stateTable} WHERE field_id = 'robots' AND value_json LIKE %s",
                '%"index":false%'
            ));
            $ids = [];
            foreach ((array) $urns as $urn) {
                if (preg_match('#post/(\d+)$#', (string) $urn, $m)) {
                    $id = (int) $m[1];
                    if (\get_post_type($id) === $postType) {
                        $ids[] = $id;
                    }
                }
            }
            return $ids;
        }

        $metaTable = $wpdb->prefix . 'wpos_seo_metadata';
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT object_id FROM {$metaTable} WHERE object_type = %s AND robots_directives LIKE %s",
            $postType,
            '%noindex%'
        )));
    }

    /**
     * Post types left out of the sitemap: excluded or noindexed in SEO settings.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function excludedPostTypes(array $settings): array
    {
        return array_values(array_unique(array_merge(
            ArchiveSeo::stringList($settings['sitemap_exclude_post_types'] ?? []),
            ArchiveSeo::stringList($settings['noindex_post_types'] ?? [])
        )));
    }

    /**
     * Taxonomies left out of the sitemap: excluded or noindexed in SEO settings.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function excludedTaxonomies(array $settings): array
    {
        return array_values(array_unique(array_merge(
            ArchiveSeo::stringList($settings['sitemap_exclude_taxonomies'] ?? []),
            ArchiveSeo::stringList($settings['noindex_taxonomies'] ?? [])
        )));
    }

    /** @param array<string, mixed> $settings */
    public static function usersExcluded(array $settings): bool
    {
        return !empty($settings['sitemap_exclude_users']) || !empty($settings['noindex_author_archives']);
    }

    /**
     * wp_sitemaps_post_types: drop excluded post types.
     *
     * @param array<string, mixed> $postTypes name => WP_Post_Type
     * @return array<string, mixed>
     */
    public function filterPostTypes($postTypes)
    {
        if (!is_array($postTypes)) {
            return $postTypes;
        }
        foreach (self::excludedPostTypes(SeoSettings::get()) as $name) {
            unset($postTypes[$name]);
        }

        return $postTypes;
    }

    /**
     * wp_sitemaps_taxonomies: drop excluded taxonomies.
     *
     * @param array<string, mixed> $taxonomies name => WP_Taxonomy
     * @return array<string, mixed>
     */
    public function filterTaxonomies($taxonomies)
    {
        if (!is_array($taxonomies)) {
            return $taxonomies;
        }
        foreach (self::excludedTaxonomies(SeoSettings::get()) as $name) {
            unset($taxonomies[$name]);
        }

        return $taxonomies;
    }

    /**
     * wp_sitemaps_add_provider: drop the users (author) sitemap when excluded.
     *
     * @param mixed $provider WP_Sitemaps_Provider
     * @return mixed false removes the provider
     */
    public function filterAddProvider($provider, $name)
    {
        if ($name === 'users' && self::usersExcluded(SeoSettings::get())) {
            return false;
        }

        return $provider;
    }

    /** wp_sitemaps_taxonomies_query_args: leave out terms whose SEO row is noindex. */
    public function modifyTaxonomiesQueryArgs(array $args, $taxonomy = ''): array
    {
        $ids = $this->noindexRowIds('term');
        if ($ids !== []) {
            $args['exclude'] = array_values(array_unique(array_merge(array_map('intval', (array) ($args['exclude'] ?? [])), $ids)));
        }

        return $args;
    }

    /** wp_sitemaps_users_query_args: leave out authors whose SEO row is noindex. */
    public function modifyUsersQueryArgs(array $args): array
    {
        $ids = $this->noindexRowIds('user');
        if ($ids !== []) {
            $args['exclude'] = array_values(array_unique(array_merge(array_map('intval', (array) ($args['exclude'] ?? [])), $ids)));
        }

        return $args;
    }

    /**
     * IDs of term or user rows marked noindex: the legacy table until it is
     * retired, plus the SeoSideStore on engine sites (PG-030 archive rows).
     *
     * @return list<int>
     */
    private function noindexRowIds(string $objectType): array
    {
        global $wpdb;
        $ids = [];
        try {
            $engine = new SeoEngineProvider();
            if (!$engine->isLegacyRetired()) {
                $metaTable = Schema::seoMetadataTable();
                $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT object_id FROM {$metaTable} WHERE object_type = %s AND robots_directives LIKE %s",
                    $objectType,
                    '%noindex%'
                )));
            }
            if ($engine->isEnabled()) {
                $ids = array_merge($ids, (new SeoSideStore())->noindexIds($objectType));
            }
        } catch (\Throwable $e) {
            return $ids;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Add lastmod timestamp to sitemap entries.
     */
    public function addLastmod(array $entry, \WP_Post $post, string $postType): array
    {
        $entry['lastmod'] = get_the_modified_date('Y-m-d\TH:i:sP', $post);
        return $entry;
    }

    /**
     * Ping search engines when a post is published or updated.
     */
    public function onPostStatusChange(string $newStatus, string $oldStatus, \WP_Post $post): void
    {
        if ($newStatus !== 'publish') {
            return;
        }

        // Only ping for public post types
        $postType = get_post_type_object($post->post_type);
        if (!$postType || !$postType->public) {
            return;
        }

        if (!$this->indexNowAllowed()) {
            return;
        }

        // Schedule IndexNow ping (non-blocking)
        if (!wp_next_scheduled('wpos_seo_indexnow_ping', [$post->ID])) {
            wp_schedule_single_event(time() + 5, 'wpos_seo_indexnow_ping', [$post->ID]);
        }
    }

    /**
     * Send IndexNow ping for a post.
     */
    public function sendIndexNowPing(int $postId): void
    {
        $post = get_post($postId);
        if (!$post || $post->post_status !== 'publish') {
            return;
        }

        $url = get_permalink($post);
        if (!$url) {
            return;
        }

        // Re-checked at send time: a ping queued on production can run on a
        // staging clone that copied the cron table.
        if (!$this->indexNowAllowed()) {
            return;
        }

        $apiKey = (string) get_option(self::INDEXNOW_KEY_OPTION, '');
        if (!self::isValidIndexNowKey($apiKey)) {
            // Generate and store a key on first use (or replace a malformed one)
            $apiKey = wp_generate_uuid4();
            update_option(self::INDEXNOW_KEY_OPTION, $apiKey);
        }

        $host = wp_parse_url(home_url(), PHP_URL_HOST);

        wp_remote_post('https://api.indexnow.org/indexnow', [
            'timeout' => 10,
            'blocking' => false,
            'body' => wp_json_encode([
                'host' => $host,
                'key' => $apiKey,
                'keyLocation' => self::indexNowKeyLocation($apiKey),
                'urlList' => [$url],
            ]),
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * parse_request handler: answer GET /{key}.txt with the key as text/plain.
     * Only the stored key is served; any other .txt falls through untouched.
     */
    public function maybeServeIndexNowKey($wp): void
    {
        $key = (string) get_option(self::INDEXNOW_KEY_OPTION, '');
        $request = is_object($wp) && isset($wp->request) ? (string) $wp->request : '';
        if ($request === '') {
            // Plain permalinks: WP never fills $wp->request, so derive the
            // path from the raw request URI, relative to the home path.
            $request = self::requestPathRelativeToHome(
                isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '',
                (string) wp_parse_url(home_url('/'), PHP_URL_PATH)
            );
        }
        if (!self::isIndexNowKeyRequest($request, $key)) {
            return;
        }

        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo esc_html($key);
        exit;
    }

    /**
     * Whether this install should announce URLs to IndexNow. Off on anything
     * that is not a public production site. Filterable via
     * `wpos_seo_indexnow_enabled` (bool) for hosts we misclassify.
     */
    public function indexNowAllowed(): bool
    {
        if (!self::indexNowOptedIn()) {
            return false;
        }
        $env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $trialId = getenv('TRIAL_ID');

        $allowed = self::shouldPingIndexNow(
            (string) $env,
            (string) get_option('blog_public', '1'),
            $host,
            $trialId !== false && $trialId !== ''
        ) && self::keyFileLikelyServed((string) get_option('permalink_structure', ''));

        return (bool) apply_filters('wpos_seo_indexnow_enabled', $allowed, $host, $env);
    }

    /** Whether an administrator has switched IndexNow on. Unset = off. */
    public static function indexNowOptedIn(): bool
    {
        return (bool) get_option(self::INDEXNOW_ENABLED_OPTION, false);
    }

    /**
     * Pure gate behind indexNowAllowed(). Skips non-production environments,
     * sites that discourage search engines, our trial sandboxes (TRIAL_ID env
     * *.try.wpos.ai or *.trywpos.com) and known staging/dev hosts (DomainLock's list:
     * WP Engine/Kinsta/Flywheel staging domains, .local/.test, tunnels,
     * staging./dev. prefixes, private IPs).
     */
    public static function shouldPingIndexNow(string $envType, string $blogPublic, string $host, bool $isTrialSandbox): bool
    {
        if ($envType !== 'production') {
            return false;
        }
        if ($blogPublic === '0') {
            return false;
        }
        if ($isTrialSandbox) {
            return false;
        }

        $host = strtolower(trim($host));
        if ($host === '') {
            return false;
        }
        foreach (self::TRIAL_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        foreach (self::INDEXNOW_STAGING_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        $labels = explode('.', $host);
        if (count($labels) >= 3 && preg_match(self::INDEXNOW_STAGING_LABEL, $labels[0])) {
            return false;
        }

        return !DomainLock::isStagingDomain($host);
    }

    /**
     * Whether /{key}.txt is likely to reach WordPress, so IndexNow can verify
     * the keyLocation we send. With plain permalinks Apache usually has no WP
     * rewrite rules in .htaccess, so the key file 404s before WP runs and every
     * ping would carry a key IndexNow cannot verify; PATHINFO permalinks
     * (/index.php/...) are the same case. Those sites are skipped
     * (cheaper and more predictable than a loopback self-check, which many
     * hosts block). A site whose server does route it can opt back in with the
     * `wpos_seo_indexnow_enabled` filter.
     */
    public static function keyFileLikelyServed(string $permalinkStructure): bool
    {
        $structure = trim($permalinkStructure);
        // PATHINFO permalinks (/index.php/%postname%/) mean there are no
        // rewrites either: only /index.php/... reaches WP, not /{key}.txt.
        return $structure !== '' && !str_starts_with(ltrim($structure, '/'), 'index.php');
    }

    /**
     * The request path relative to the WP home path, without query string or
     * surrounding slashes. '' when the request is outside the home path.
     */
    public static function requestPathRelativeToHome(string $requestUri, string $homePath): string
    {
        $path = (string) wp_parse_url($requestUri, PHP_URL_PATH);
        $path = rawurldecode($path);
        $home = '/' . trim($homePath, '/');
        if ($home !== '/') {
            if ($path !== $home && !str_starts_with($path, $home . '/')) {
                return '';
            }
            $path = substr($path, strlen($home));
        }

        return trim($path, '/');
    }

    /** IndexNow keys: 8-128 chars of a-z, A-Z, 0-9 and dashes. */
    public static function isValidIndexNowKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9-]{8,128}$/', $key);
    }

    /** Whether a WP request path (relative to home, no slashes) is the key file. */
    public static function isIndexNowKeyRequest(string $request, string $key): bool
    {
        return self::isValidIndexNowKey($key) && trim($request, '/') === $key . '.txt';
    }

    /** Public URL of the key file, sent as keyLocation with every submission. */
    public static function indexNowKeyLocation(string $key): string
    {
        return home_url('/' . $key . '.txt');
    }
}
