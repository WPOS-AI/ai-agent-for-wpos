<?php
/**
 * The HTML a post renders to, for SEO analysis and schema.
 *
 * post_content alone is blind to WPOS widget blocks (their content lives in block
 * attributes) and to Elementor (content lives in _elementor_data, V3 and V4). This
 * renders Gutenberg blocks through WordPress' own block renderer (so the plugin's
 * GutenbergRegistry::renderBlock / Twig path runs exactly as on the front end,
 * with its escaping and security policy), and reads Elementor widget settings as
 * data. It never runs shortcodes, the_content filters, or any stored PHP.
 *
 * WHERE IT MAY RUN. {@see self::html()} and {@see self::analyse()} perform the heavy
 * render and are for the admin / REST / analyse / cron paths ONLY. The public front
 * end (wp_head JSON-LD) must never call them: it reads the compact facts stored in
 * post meta by {@see self::storedFacts()}.
 *
 * SAFETY OF THE RENDER. It runs as an anonymous visitor (user 0), so data-source
 * blocks that show private or draft posts to editors cannot leak that content into
 * public JSON-LD or stored graphs; output buffers opened by a block are discarded;
 * the block / time budget counts every block, nested ones included.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

final class RenderedContent
{
    public const MAX_BYTES = 400000;
    public const MAX_BLOCKS = 400;
    public const BUDGET_SECONDS = 2.0;
    /** Bump when the shape or meaning of the stored facts changes. */
    public const FACTS_VERSION = 2;
    public const META_FACTS = '_wpos_seo_facts';
    public const REFRESH_HOOK = 'wpos_seo_refresh_facts';

    /** @var bool re-entrancy guard (a widget calling back into SEO while rendering) */
    private static bool $busy = false;

    /** @var array<string,array<string,mixed>> last analysis, per cache key (request-local) */
    private static array $memo = [];

    /** Queue of post ids whose stored facts need (re)computing (autoload off, capped). */
    public const QUEUE_OPTION = 'wpos_seo_facts_queue';
    public const QUEUE_CAP = 200;
    /** Posts rendered per cron run / per opportunistic drain. */
    public const BATCH_SIZE = 10;
    public const DRAIN_BATCH_SIZE = 3;
    public const BATCH_DELAY = 60;
    /**
     * Wall-clock budget (seconds) per cron run / per opportunistic drain. A batch
     * stops early once it is spent and puts the unrendered ids back at the head of
     * the queue, so heavy page-builder posts can't stretch a run to BATCH_SIZE x
     * BUDGET_SECONDS. The first post of a batch always renders (progress).
     */
    public const BATCH_TIME_BUDGET = 10.0;
    public const DRAIN_TIME_BUDGET = 3.0;
    private const DRAIN_LOCK = 'wpos_seo_drain_lock';

    /** @var array<int,true> ids already handled by enqueue() in this request */
    private static array $seen = [];

    /**
     * One pass over every published post so the link table (and the stored facts)
     * cover posts saved before links were written on refresh. State (autoloaded,
     * small): {v, cursor, done, queued, started_at, completed_at}. Bump the version
     * to run a pass again on every site.
     */
    public const BACKFILL_OPTION = 'wpos_seo_links_backfill';
    public const BACKFILL_VERSION = 1;
    /**
     * Kill switch for the backfill (not for save-time refreshes). Off when the
     * option below is truthy (`wp option update wpos_seo_links_backfill_disabled 1`)
     * or when the filter returns false. While off nothing starts, no more posts
     * are fed in and the event stops re-arming; at most the one batch already
     * queued still renders.
     */
    public const BACKFILL_ENABLED_FILTER = 'wpos_seo_rendered_backfill_enabled';
    public const BACKFILL_DISABLED_OPTION = 'wpos_seo_links_backfill_disabled';

    /**
     * Keep the stored facts fresh without ever rendering on a visitor request: saves
     * and first views of a post without facts add it to ONE queue, and ONE argument-less
     * event drains it in bounded batches (cron runs as no user).
     */
    public static function register(): void
    {
        if (!function_exists('add_action')) {
            return;
        }
        add_action('save_post', [self::class, 'scheduleRefresh'], 20, 2);
        add_action(self::REFRESH_HOOK, [self::class, 'refreshBatch'], 10, 1);
        // DISABLE_WP_CRON sites never run the event: drain a few on admin / REST requests.
        add_action('shutdown', [self::class, 'drainOpportunistically']);
        // Existing posts: start the one-time link backfill on the first admin request.
        add_action('admin_init', [self::class, 'maybeStartBackfill']);
    }

    public static function backfillEnabled(): bool
    {
        $enabled = !(function_exists('get_option') && get_option(self::BACKFILL_DISABLED_OPTION, false));

        return function_exists('apply_filters') ? (bool) apply_filters(self::BACKFILL_ENABLED_FILTER, $enabled) : $enabled;
    }

    /**
     * Start the backfill once per BACKFILL_VERSION (one autoloaded option read
     * otherwise). A pass that is under way but has no event scheduled (the backfill
     * was disabled while its last batch ran, so it stopped re-arming, and has been
     * enabled again) is resumed from its cursor by re-arming the event.
     */
    public static function maybeStartBackfill(): void
    {
        if (!self::backfillEnabled()) {
            return;
        }
        $state = get_option(self::BACKFILL_OPTION, null);
        if (is_array($state) && (int) ($state['v'] ?? 0) >= self::BACKFILL_VERSION) {
            if (empty($state['done'])) {
                self::armEvent(30); // no-op while an event is already scheduled
            }
            return;
        }
        self::startBackfill();
    }

    /**
     * (Re)start the backfill from the first post id. Idempotent: re-analysing a post
     * replaces its extracted link rows and facts, nothing accumulates.
     *
     * @return array<string,mixed> the new state
     */
    public static function startBackfill(): array
    {
        $state = ['v' => self::BACKFILL_VERSION, 'cursor' => 0, 'done' => false, 'queued' => 0, 'started_at' => time(), 'completed_at' => null];
        update_option(self::BACKFILL_OPTION, $state, true);
        self::armEvent(30);

        return $state;
    }

    /** @return array<string,mixed>|null */
    public static function backfillState(): ?array
    {
        $state = function_exists('get_option') ? get_option(self::BACKFILL_OPTION, null) : null;

        return is_array($state) ? $state : null;
    }

    private static function backfillPending(): bool
    {
        $state = self::backfillState();

        return $state !== null && empty($state['done']) && self::backfillEnabled();
    }

    /**
     * Feed the next published posts (by id, after the cursor) into the refresh queue,
     * at most $limit and never past QUEUE_CAP. Marks the pass done once the posts
     * run out (the last ones are still in the queue and render on later runs).
     *
     * @return int posts added to the queue
     */
    public static function backfillStep(int $limit): int
    {
        $state = self::backfillState();
        if ($state === null || !empty($state['done']) || !self::backfillEnabled()) {
            return 0;
        }
        $queue = self::queue();
        $room = min(max(0, $limit), self::QUEUE_CAP - count($queue));
        if ($room <= 0) {
            return 0;
        }
        $ids = self::publishedIdsAfter((int) ($state['cursor'] ?? 0), $room);
        $added = 0;
        foreach ($ids as $id) {
            if (!in_array($id, $queue, true)) {
                $queue[] = $id;
                $added++;
            }
        }
        if ($added > 0) {
            update_option(self::QUEUE_OPTION, $queue, false);
        }
        if ($ids !== []) {
            $state['cursor'] = (int) end($ids);
        }
        $state['queued'] = (int) ($state['queued'] ?? 0) + $added;
        if (count($ids) < $room) {
            $state['done'] = true;
            $state['completed_at'] = time();
        }
        update_option(self::BACKFILL_OPTION, $state, true);

        return $added;
    }

    /** @return list<int> published ids of public post types (not attachments), ascending */
    private static function publishedIdsAfter(int $afterId, int $limit): array
    {
        global $wpdb;
        if (!isset($wpdb) || !function_exists('get_post_types')) {
            return [];
        }
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        if ($types === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($types), '%s'));

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND ID > %d AND post_type IN ({$in}) ORDER BY ID ASC LIMIT %d",
            array_merge([$afterId], $types, [$limit])
        )));
    }

    public static function scheduleRefresh(int $postId, $post = null): void
    {
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish'
            || (function_exists('wp_is_post_revision') && wp_is_post_revision($postId))
            || (function_exists('wp_is_post_autosave') && wp_is_post_autosave($postId))) {
            return;
        }
        self::enqueue($postId);
    }

    /**
     * Add a post to the refresh queue (deduped, capped) and make sure the single
     * batch event is armed. Cheap on a visitor request: after the first call for a
     * post nothing is written, and an already-queued post costs one option read.
     */
    public static function enqueue(int $postId): void
    {
        if ($postId <= 0 || isset(self::$seen[$postId]) || !function_exists('get_option')) {
            return;
        }
        self::$seen[$postId] = true;
        $queue = self::queue();
        if (in_array($postId, $queue, true)) {
            return;
        }
        if (count($queue) >= self::QUEUE_CAP) {
            return; // a later view / save re-adds it once the queue has drained
        }
        $queue[] = $postId;
        update_option(self::QUEUE_OPTION, $queue, false);
        self::armEvent(30);
    }

    /** @return list<int> */
    private static function queue(): array
    {
        $q = get_option(self::QUEUE_OPTION, []);

        return is_array($q) ? array_values(array_unique(array_map('intval', $q))) : [];
    }

    private static function armEvent(int $delay): void
    {
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::REFRESH_HOOK)) {
            wp_schedule_single_event(time() + $delay, self::REFRESH_HOOK);
        }
    }

    /**
     * Cron callback. Renders a bounded batch from the queue and reschedules itself
     * while posts remain. A leftover argument (events scheduled per post by an
     * earlier build) is folded into the queue.
     *
     * @param mixed $legacyPostId
     */
    public static function refreshBatch($legacyPostId = null): void
    {
        if (is_numeric($legacyPostId) && (int) $legacyPostId > 0) {
            $queue = self::queue();
            if (!in_array((int) $legacyPostId, $queue, true) && count($queue) < self::QUEUE_CAP) {
                $queue[] = (int) $legacyPostId;
                update_option(self::QUEUE_OPTION, $queue, false);
            }
        }
        // Started from cron too, so a site nobody opens wp-admin on still gets its pass.
        self::maybeStartBackfill();
        self::backfillStep(self::BATCH_SIZE);
        $remaining = self::processBatch(self::BATCH_SIZE, self::BATCH_TIME_BUDGET);
        if ($remaining > 0 || self::backfillPending()) {
            self::armEvent(self::BATCH_DELAY);
        }
    }

    /**
     * Admin / REST requests only, and only where WP-Cron is disabled (nothing else
     * would ever drain the queue). A short lock keeps concurrent requests from
     * rendering the same posts.
     */
    public static function drainOpportunistically(): void
    {
        if (!function_exists('get_option') || !apply_filters('wpos_seo_wp_cron_disabled', defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)) {
            return;
        }
        $isRest = defined('REST_REQUEST') && REST_REQUEST;
        if ((!function_exists('is_admin') || !is_admin()) && !$isRest) {
            return;
        }
        if (!function_exists('current_user_can') || !current_user_can('edit_posts') || (self::queue() === [] && !self::backfillPending())) {
            return;
        }
        if (get_transient(self::DRAIN_LOCK)) {
            return;
        }
        set_transient(self::DRAIN_LOCK, 1, 30);
        try {
            self::backfillStep(self::DRAIN_BATCH_SIZE);
            self::processBatch(self::DRAIN_BATCH_SIZE, self::DRAIN_TIME_BUDGET);
        } finally {
            delete_transient(self::DRAIN_LOCK);
        }
    }

    /**
     * Render up to $limit queued posts (oldest first) and drop them from the queue.
     *
     * @return int posts still queued afterwards
     */
    public static function processBatch(int $limit, float $budget = self::BATCH_TIME_BUDGET): int
    {
        $queue = self::queue();
        $batch = array_slice($queue, 0, max(1, $limit));
        // Dequeue first: a post that fatals mid-render must not wedge the queue.
        $rest = array_slice($queue, count($batch));
        update_option(self::QUEUE_OPTION, $rest, false);
        $start = microtime(true);
        foreach (array_values($batch) as $i => $postId) {
            if ($i > 0 && microtime(true) - $start >= $budget) {
                // Out of time: the unrendered ids go back to the head of the queue.
                $left = array_map('intval', array_slice($batch, $i));
                $now = self::queue();
                $requeued = array_values(array_unique(array_merge($left, $now)));
                update_option(self::QUEUE_OPTION, array_slice($requeued, 0, self::QUEUE_CAP), false);

                return count($requeued);
            }
            self::refreshById((int) $postId);
        }

        return count(self::queue());
    }

    public static function refreshById(int $postId): void
    {
        $post = get_post($postId);
        if ($post instanceof \WP_Post && $post->post_status === 'publish') {
            self::analyse($post);
        }
    }

    /**
     * Stored compact facts, or null when none were ever computed (or they predate
     * FACTS_VERSION). Never renders. Facts for an older revision of the post are
     * still returned: slightly stale beats a render in <head>.
     *
     * @return array<string,mixed>|null
     */
    public static function storedFacts(\WP_Post $post): ?array
    {
        if (!function_exists('get_post_meta')) {
            return null;
        }
        $raw = get_post_meta((int) $post->ID, self::META_FACTS, true);
        $facts = is_string($raw) && $raw !== '' ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        if (!is_array($facts) || (int) ($facts['v'] ?? 0) !== self::FACTS_VERSION) {
            return null;
        }

        return $facts;
    }

    /**
     * Render the post, derive every fact from the HTML and persist the compact ones.
     * Admin / REST / cron only.
     *
     * @return array{html:string,text:string,words:int,links:list<array<string,string>>,facts:array<string,mixed>}
     */
    public static function analyse(\WP_Post $post): array
    {
        // Keyed per post too: two posts with identical content must each get their own link rows.
        $key = self::contentKey($post);
        $memoKey = (int) $post->ID . '|' . $key;
        if (isset(self::$memo[$memoKey])) {
            return self::$memo[$memoKey];
        }
        // A re-entrant call gets the raw post_content back: analyse it, but never
        // store it over good facts.
        $degraded = self::$busy;
        $html = self::html($post);
        $text = ContentFacts::text($html);
        $pageUrl = function_exists('get_permalink') ? (string) get_permalink($post) : '';
        $home = function_exists('home_url') ? home_url('/') : '/';
        $links = ContentFacts::links($html, $home, $pageUrl !== '' ? $pageUrl : null);
        $explicit = ContentFacts::faqItems($html);
        $gated = ContentFacts::faqItems($html, true);
        $gatedExtra = array_values(array_merge($gated, ContentFacts::headingFaqItems($html)));

        $facts = [
            'v' => self::FACTS_VERSION,
            'k' => $key,
            'words' => ContentFacts::wordCount($text),
            'headings' => ContentFacts::headingCount($html),
            'links_internal' => count(array_filter($links, static fn($l) => $l['link_type'] === 'internal')),
            'links_external' => count(array_filter($links, static fn($l) => $l['link_type'] === 'external')),
            'faq' => $explicit,
            // Only consulted when schema_type is explicitly FAQPage.
            'faq_gated' => $gatedExtra === $explicit ? null : self::uniqueFaq($gatedExtra),
            'at' => time(),
        ];
        if ($degraded) {
            return ['html' => $html, 'text' => $text, 'words' => $facts['words'], 'links' => $links, 'facts' => $facts];
        }
        self::store($post, $facts);
        // The link graph (llms.txt top-linked pages, dashboard link stats) is written
        // here, on the shared render step, so a save refreshes it like a REST analyse.
        (new \WPOS\Database\SeoRepository())->syncExtractedLinks((int) $post->ID, $links);

        self::$memo = [$memoKey => ['html' => $html, 'text' => $text, 'words' => $facts['words'], 'links' => $links, 'facts' => $facts]];

        return self::$memo[$memoKey];
    }

    /**
     * @param list<array{question:string,answer:string}> $items
     * @return list<array{question:string,answer:string}>
     */
    private static function uniqueFaq(array $items): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $i) {
            if (isset($seen[$i['question']]) || count($out) >= ContentFacts::MAX_FAQ_ITEMS) {
                continue;
            }
            $seen[$i['question']] = true;
            $out[] = $i;
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $facts
     */
    private static function store(\WP_Post $post, array $facts): void
    {
        if (function_exists('update_post_meta')) {
            update_post_meta((int) $post->ID, self::META_FACTS, wp_slash((string) wp_json_encode($facts)));
        }
    }

    private static function contentKey(\WP_Post $post): string
    {
        $content = (string) $post->post_content;

        return md5(self::FACTS_VERSION . '|' . ($post->post_modified_gmt ?? '') . '|' . strlen($content) . '|' . md5($content) . '|' . md5(self::elementorData((int) $post->ID)));
    }

    /**
     * The rendered HTML (uncached; heavy). Admin / REST / cron only.
     */
    public static function html(\WP_Post $post): string
    {
        $elementor = self::elementorData((int) $post->ID);
        if (self::$busy) {
            return (string) $post->post_content;
        }
        self::$busy = true;
        $level = ob_get_level();
        $prevUser = function_exists('get_current_user_id') ? get_current_user_id() : 0;
        try {
            // Anonymous visitor: nothing an editor may see (private/draft data
            // sources) can reach public JSON-LD or the stored facts.
            if (function_exists('wp_set_current_user')) {
                wp_set_current_user(0);
            }
            ob_start();
            $html = self::build($post, $elementor);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] rendered-content build failed: ' . $e->getMessage());
            $html = (string) $post->post_content;
        } finally {
            // Discard anything a callback echoed and restore the caller's buffers.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (function_exists('wp_set_current_user')) {
                wp_set_current_user($prevUser);
            }
            self::$busy = false;
        }

        return $html;
    }

    private static function build(\WP_Post $post, string $elementor): string
    {
        $content = (string) $post->post_content;
        if (strlen($content) > self::MAX_BYTES) {
            $content = substr($content, 0, self::MAX_BYTES);
        }

        // Elementor (V3 and V4) stores the page as data and also mirrors rendered
        // HTML into post_content: read the data (it is complete) and do not count
        // both. Only for posts currently in builder mode.
        if ($elementor !== '') {
            $data = json_decode($elementor, true);
            if (is_array($data)) {
                $html = SettingsContent::fromElementorData($data);
                if (ContentFacts::text($html) !== '') {
                    return $html;
                }
            }
        }

        if (str_contains($content, '<!-- wp:')) {
            return self::renderBlocks($content, $post);
        }

        return $content;
    }

    private static function renderBlocks(string $content, \WP_Post $post): string
    {
        if (!function_exists('parse_blocks') || !function_exists('render_block')) {
            return $content;
        }
        $start = microtime(true);
        $count = 0;

        // Every block, nested ones included, passes through pre_render_block: that is
        // where the block / time budget is enforced. (The global post is re-asserted
        // per TOP-LEVEL block in the loop below, never for nested ones: those may be
        // inside a core/post-template loop and must see the loop's post.)
        $pre = static function ($pre, array $block) use (&$count, $start) {
            if ($pre !== null || ($block['blockName'] ?? '') === '') {
                return $pre;
            }
            if (++$count > self::MAX_BLOCKS || (microtime(true) - $start) > self::BUDGET_SECONDS) {
                return (string) ($block['innerHTML'] ?? '');
            }

            return null;
        };
        // A WPOS widget block that renders nothing visible (inactive widget,
        // unregistered block): fall back to the content held in its attributes.
        $fallback = static function ($rendered, array $block) {
            $name = (string) ($block['blockName'] ?? '');
            if (\WPOS\Gutenberg\BlockNames::isOurs($name) && ContentFacts::text((string) $rendered) === '' && is_array($block['attrs'] ?? null)) {
                return $rendered . "\n" . SettingsContent::fromSettings($block['attrs'], $name);
            }

            return $rendered;
        };
        add_filter('pre_render_block', $pre, 99999, 2);
        add_filter('render_block', $fallback, 99999, 2);

        $out = '';
        $prev = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        try {
            foreach (parse_blocks($content) as $block) {
                // core/query's wp_reset_postdata() clears the global post mid-render.
                $GLOBALS['post'] = $post;
                $out .= self::renderOne($block) . "\n";
            }
        } finally {
            remove_filter('pre_render_block', $pre, 99999);
            remove_filter('render_block', $fallback, 99999);
            $GLOBALS['post'] = $prev;
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $block
     */
    private static function renderOne(array $block): string
    {
        $name = (string) ($block['blockName'] ?? '');
        if ($name === '') {
            return (string) ($block['innerHTML'] ?? '');
        }
        try {
            return (string) render_block($block);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function elementorData(int $postId): string
    {
        if (!function_exists('get_post_meta')) {
            return '';
        }
        // A post switched back to the classic editor keeps its stale _elementor_data.
        if (get_post_meta($postId, '_elementor_edit_mode', true) !== 'builder') {
            return '';
        }
        $raw = get_post_meta($postId, '_elementor_data', true);
        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_BYTES * 4) {
            return '';
        }

        return $raw;
    }
}
