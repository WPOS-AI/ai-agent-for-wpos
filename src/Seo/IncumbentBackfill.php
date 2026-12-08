<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\RobotsDirective;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\SubjectUrn;

/**
 * One-time, idempotent copy of the SEO values WPOS stored for a post into the
 * incumbent SEO plugin (Yoast / Rank Math / AIOSEO).
 *
 * Why: with an incumbent active WPOS yields the <head> to it (see
 * {@see Incumbent}), and before that change the agent's SEO edits only ever
 * reached the WPOS table (write-through to the incumbent was suppressed while
 * the engine was on, and legacy writes never reached it). Without this copy,
 * upgrading would make the incumbent render its own stale or empty values and
 * the agent's titles, descriptions and robots flags would vanish from the page.
 *
 * Rules (the safe option; "yield only once the incumbent holds the values" would
 * leave two heads or none, so we copy instead):
 *   - a value is written ONLY for a field the incumbent holds nothing for on that
 *     post; a value the user (or the incumbent) already set is never overwritten;
 *   - the source is the WPOS table, plus, when the engine is enabled, the values
 *     the engine itself authored (effective_source = agentseo), which win;
 *   - per post it is recorded in post meta (POST_MARKER = incumbent id), so a
 *     second run, a lazy run and a batch run never repeat work; a post that fails
 *     is left unmarked and retried;
 *   - per site it is recorded in STATE_OPTION (incumbent, cursor, counters,
 *     completed_at); switching to another incumbent starts a fresh pass;
 *   - it runs lazily for a post on its first front-end render, in cron batches
 *     (single self-rescheduling event, time-boxed), and from an admin button
 *     (admin-post, manage_options + nonce); no WP-CLI needed.
 * The WPOS table is never modified.
 */
final class IncumbentBackfill
{
    public const POST_MARKER = '_wpos_seo_backfilled';
    /** JSON list of the engine wire fields this backfill wrote into the incumbent for the post (empty list = only marked). */
    public const POST_FIELDS = '_wpos_seo_backfilled_fields';
    public const RUN_PREFIX = 'seo-backfill-';
    /** A post that keeps failing is retried by cron this many times, then left to the lazy path. */
    public const MAX_RETRIES = 5;
    public const STATE_OPTION = 'wpos_seo_incumbent_backfill';
    public const CRON = 'wpos_seo_incumbent_backfill';
    public const ADMIN_ACTION = 'wpos_seo_backfill';
    /** admin-post action + user meta: the notice is dismissed per user. */
    public const DISMISS_ACTION = 'wpos_seo_backfill_dismiss';
    public const DISMISS_META = '_wpos_seo_backfill_notice_dismissed';
    /** How long "this post has nothing of ours to copy" is remembered (seconds, filter wpos_seo_backfill_negative_ttl). */
    public const NEGATIVE_TTL = 600;
    private const NEGATIVE_GROUP = 'wpos_seo_backfill';
    public const BATCH = 50;
    public const TIME_BUDGET = 15;

    private const LOCK = 'wpos_seo_backfill_lock';

    public static function register(): void
    {
        // The cron listener is always attached (an event with no listener is a silent no-op
        // and the cron census requires one); cron() itself does nothing without an incumbent.
        \add_action(self::CRON, [self::class, 'cron']);
        if (Incumbent::detect() === null) {
            return;
        }
        \add_action('wp', [self::class, 'lazy']);
        \add_action('admin_post_' . self::ADMIN_ACTION, [self::class, 'handleAdmin']);
        \add_action('admin_post_' . self::DISMISS_ACTION, [self::class, 'handleDismiss']);
        \add_action('admin_notices', [self::class, 'notice']);
        self::scheduleIfPending();
    }

    // ── Pure core (no WordPress): decide what to copy ─────────────────────────

    /**
     * What to write into the incumbent for one post.
     *
     * @param array<string, mixed> $source   engine wire name => WPOS value (already engine-shaped, see sourceValues())
     * @param callable(string): bool $holds  does the incumbent already hold a value for this wire field?
     * @return array{items: list<array{field_id: string, intent: array<string, mixed>}>, kept: list<string>}
     */
    public static function plan(array $source, callable $holds): array
    {
        $items = [];
        $kept = [];
        foreach ($source as $wire => $value) {
            if (self::isBlank($value)) {
                continue;
            }
            if ($holds((string) $wire)) {
                $kept[] = (string) $wire;
                continue;
            }
            $items[] = ['field_id' => (string) $wire, 'intent' => ['op' => 'set', 'value' => $value]];
        }

        return ['items' => $items, 'kept' => $kept];
    }

    /**
     * The WPOS legacy row reduced to engine-shaped values for the fields an
     * incumbent can hold (non-empty only).
     *
     * @param array<string, mixed> $legacyRow
     * @return array<string, mixed> wire => value
     */
    public static function sourceValues(array $legacyRow): array
    {
        $cols = [];
        foreach (array_keys(LegacySeoMapper::fieldMap()) as $col) {
            $v = $legacyRow[$col] ?? null;
            if (is_string($v) ? trim($v) !== '' : !self::isBlank($v)) {
                $cols[$col] = $v;
            }
        }
        $out = [];
        foreach (LegacySeoMapper::toChanges($cols)['items'] as $item) {
            if (($item['intent']['op'] ?? '') === 'set' && !self::isBlank($item['intent']['value'] ?? null)) {
                $out[$item['field_id']] = $item['intent']['value'];
            }
        }

        return $out;
    }

    /** @param mixed $v */
    private static function isBlank($v): bool
    {
        return $v === null || $v === '' || $v === [] || (is_string($v) && trim($v) === '');
    }

    /** Stable ledger run id for everything this backfill copies into one incumbent: shows in wpos/undo-list, revertable as a unit. */
    public static function runId(string $incumbent): string
    {
        return self::RUN_PREFIX . (string) preg_replace('/[^A-Za-z0-9_.:-]/', '', $incumbent);
    }

    /** @param list<string> $written */
    public static function encodeFields(array $written): string
    {
        return (string) json_encode(array_values($written));
    }

    // ── One post, against an adapter (no global state) ────────────────────────

    /**
     * Copy missing values for one post into the incumbent through its adapter.
     *
     * @param array<string, mixed> $source wire => value
     * @param callable():void|null $beforeWrite called once, right before the incumbent is written (capture hook)
     * @return array{ok: bool, written: list<string>, kept: list<string>, error: ?string}
     */
    public static function apply(int $postId, array $source, SeoProviderAdapter $adapter, ?callable $beforeWrite = null): array
    {
        $subject = SubjectUrn::forPost($postId);
        $state = $adapter->read($subject);
        $plan = self::plan($source, static fn (string $wire): bool => self::incumbentHolds($state, $wire));
        if ($plan['items'] === []) {
            return ['ok' => true, 'written' => [], 'kept' => $plan['kept'], 'error' => null];
        }
        $items = [];
        foreach ($plan['items'] as $it) {
            $field = FieldId::tryFromWire($it['field_id']);
            if ($field === null) {
                continue;
            }
            $items[] = new ChangeSetItem($field, FieldIntent::fromArray($it['intent']));
        }
        if ($items === []) {
            return ['ok' => true, 'written' => [], 'kept' => $plan['kept'], 'error' => null];
        }
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        $result = $adapter->write($subject, new ChangeSet($items));
        if (!$result->ok) {
            return ['ok' => false, 'written' => [], 'kept' => $plan['kept'], 'error' => $result->error?->message ?? 'incumbent write failed'];
        }

        return [
            'ok' => true,
            'written' => array_map(static fn (FieldId $f): string => $f->value, $result->writtenFields),
            'kept' => $plan['kept'],
            'error' => null,
        ];
    }

    private static function incumbentHolds(CanonicalSeoState $state, string $wire): bool
    {
        $field = FieldId::tryFromWire($wire);
        if ($field === null || !$state->has($field)) {
            return false;
        }
        $v = $state->get($field);

        return $v instanceof RobotsDirective ? true : !self::isBlank($v);
    }

    // ── WordPress glue ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $s = \get_option(self::STATE_OPTION, []);
        $s = is_array($s) ? $s : [];

        return $s + [
            'incumbent' => '', 'cursor' => 0, 'complete' => false, 'posts_scanned' => 0,
            'posts_filled' => 0, 'fields_filled' => 0, 'failed' => 0, 'started_at' => 0, 'completed_at' => 0,
            'retry' => [],
        ];
    }

    /** Status for the CURRENT incumbent; a different incumbent starts a fresh pass. @return array<string, mixed> */
    private static function currentStatus(string $incumbent): array
    {
        $s = self::status();
        if ($s['incumbent'] !== $incumbent) {
            $s = ['incumbent' => $incumbent, 'started_at' => time()] + self::status();
            $s['cursor'] = 0;
            $s['complete'] = false;
            $s['posts_scanned'] = $s['posts_filled'] = $s['fields_filled'] = $s['failed'] = 0;
            $s['completed_at'] = 0;
            $s['retry'] = [];
        }

        return $s;
    }

    /** Front-end hook: make sure the post being rendered holds its WPOS values before the head is printed. */
    public static function lazy(): void
    {
        if (!\function_exists('is_singular') || !\is_singular()) {
            return;
        }
        $id = (int) \get_queried_object_id();
        if ($id > 0) {
            self::backfillPostId($id);
        }
    }

    /**
     * Backfill one post (idempotent). Returns the written wire fields, or null when
     * the post was already done, there is nothing to do, or it failed (left unmarked).
     *
     * @return list<string>|null
     */
    public static function backfillPostId(int $postId, ?SeoProviderAdapter $adapter = null): ?array
    {
        $incumbent = Incumbent::detect();
        if ($incumbent === null || $postId <= 0) {
            return null;
        }
        if ((string) \get_post_meta($postId, self::POST_MARKER, true) === $incumbent) {
            return null;
        }
        if (self::nothingToCopyIsCached($postId, $incumbent)) {
            return [];
        }
        try {
            $provider = new SeoEngineProvider();
            $adapter ??= $provider->container()->adapter();
            if ($adapter->id() === 'null') {
                return null; // incumbent not usable through an adapter: do not mark, try later
            }
            $source = self::sourceValues(self::legacyRow($postId));
            if ($provider->isEnabled()) {
                // Values the engine itself authored (shadow / wpos_seo) win over the legacy row.
                $source = self::engineAuthored($provider, $postId) + $source;
            }
            if ($source === []) {
                // Nothing of ours to copy: no marker (a value saved later must still be copied),
                // no write, not a failure. Remember it for a few minutes only, so a page that has
                // nothing to copy is not re-examined (table read, engine dispatch) on every view.
                self::rememberNothingToCopy($postId, $incumbent);

                return [];
            }
            $res = self::withLedger($incumbent, static fn (): array => self::apply(
                $postId,
                $source,
                $adapter,
                static fn () => self::captureIncumbentStore($incumbent, $postId)
            ));
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] incumbent backfill failed for post ' . $postId . ': ' . $e->getMessage());

            return null;
        }
        if (!$res['ok']) {
            \error_log('[wpos-seo] incumbent backfill write failed for post ' . $postId . ': ' . (string) $res['error']);

            return null;
        }
        // Markers go in after the ledger session closes, so they are not part of what a revert restores.
        \update_post_meta($postId, self::POST_FIELDS, self::encodeFields($res['written']));
        \update_post_meta($postId, self::POST_MARKER, $incumbent);

        return $res['written'];
    }

    private static function negativeKey(int $postId): string
    {
        return 'wpos_seo_bfneg_' . $postId;
    }

    /** What the cached "nothing to copy" answer is valid for: this incumbent, this version of the post. */
    private static function negativeStamp(int $postId, string $incumbent): string
    {
        return $incumbent . '|' . (string) \get_post_field('post_modified_gmt', $postId);
    }

    private static function nothingToCopyIsCached(int $postId, string $incumbent): bool
    {
        if (!\function_exists('wp_cache_get')) {
            return false;
        }
        $stamp = self::negativeStamp($postId, $incumbent);
        $found = false;
        $hit = \wp_cache_get(self::negativeKey($postId), self::NEGATIVE_GROUP, false, $found);
        if (!$found && !\wp_using_ext_object_cache()) {
            // No persistent object cache: the transient carries it to the next request.
            $hit = \get_transient(self::negativeKey($postId));
            if ($hit !== false) {
                \wp_cache_set(self::negativeKey($postId), $hit, self::NEGATIVE_GROUP, self::NEGATIVE_TTL);
            }
        }

        return $hit === $stamp;
    }

    private static function rememberNothingToCopy(int $postId, string $incumbent): void
    {
        if (!\function_exists('wp_cache_set')) {
            return;
        }
        $ttl = max(60, (int) \apply_filters('wpos_seo_backfill_negative_ttl', self::NEGATIVE_TTL));
        $stamp = self::negativeStamp($postId, $incumbent);
        \wp_cache_set(self::negativeKey($postId), $stamp, self::NEGATIVE_GROUP, $ttl);
        if (!\wp_using_ext_object_cache()) {
            \set_transient(self::negativeKey($postId), $stamp, $ttl);
        }
    }

    /** Called when the WPOS SEO values of an object are saved: the post may have something to copy now. */
    public static function forgetNothingToCopy(int $objectId, string $objectType = 'post'): void
    {
        if ($objectType !== 'post' || $objectId <= 0 || !\function_exists('wp_cache_delete')) {
            return;
        }
        \wp_cache_delete(self::negativeKey($objectId), self::NEGATIVE_GROUP);
        \delete_transient(self::negativeKey($objectId));
    }

    /**
     * Record the incumbent's own storage before the copy when it is not post meta (post meta
     * is captured by the ledger's meta hooks). AIOSEO keeps a row per post in
     * {prefix}aioseo_posts and writes it through its model, so the row is captured here
     * (absent row = a revert deletes the one the copy created).
     */
    private static function captureIncumbentStore(string $incumbent, int $postId): void
    {
        if ($incumbent !== Incumbent::AIOSEO || !class_exists(\WPOS\Undo\UndoRecorder::class)) {
            return;
        }
        global $wpdb;
        \WPOS\Undo\UndoRecorder::captureRow($wpdb->prefix . 'aioseo_posts', ['post_id' => $postId]);
    }

    /**
     * Run $fn inside an undo-ledger session (run id runId($incumbent)) so the copied
     * fields can be reverted and told apart from the owner's own values. The session is
     * isolated: it never joins an agent request that happens to be open.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private static function withLedger(string $incumbent, callable $fn)
    {
        if (!class_exists(\WPOS\Undo\UndoRecorder::class) || !\WPOS\Undo\UndoRecorder::enabled()) {
            return $fn();
        }
        \WPOS\Undo\UndoRecorder::begin(self::runId($incumbent), ['actor' => 'wpos-seo-backfill', 'route' => 'seo-incumbent-backfill'], true);
        try {
            return $fn();
        } finally {
            \WPOS\Undo\UndoRecorder::end();
        }
    }

    /** @return array<string, mixed> */
    private static function legacyRow(int $postId): array
    {
        try {
            return (new \WPOS\Database\SeoRepository())->getMetadata($postId, 'post') ?? [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return array<string, mixed> wire => value for fields whose effective source is the engine */
    private static function engineAuthored(SeoEngineProvider $provider, int $postId): array
    {
        $env = $provider->dispatch('agentseo-v1/seo-get', ['subject_urn' => SubjectUrn::forPost($postId)->toString()]);
        if (!$env->ok || !is_array($env->data)) {
            return [];
        }
        $fields = is_array($env->data['fields'] ?? null) ? $env->data['fields'] : [];
        $src = is_array($env->data['effective_source'] ?? null) ? $env->data['effective_source'] : [];
        $managed = array_values(LegacySeoMapper::fieldMap());
        $out = [];
        foreach ($fields as $wire => $value) {
            if (in_array($wire, $managed, true) && ($src[$wire] ?? '') === 'agentseo' && !self::isBlank($value)) {
                $out[$wire] = $value;
            }
        }

        return $out;
    }

    /**
     * Process the next batch of posts that have a WPOS row.
     *
     * @return array<string, mixed> the updated status
     */
    public static function runBatch(int $limit = self::BATCH, int $budgetSeconds = self::TIME_BUDGET, ?SeoProviderAdapter $adapter = null): array
    {
        global $wpdb;
        $incumbent = Incumbent::detect();
        if ($incumbent === null) {
            return self::status();
        }
        $s = self::currentStatus($incumbent);
        if ($s['complete']) {
            return $s;
        }
        $table = \WPOS\Database\Schema::seoMetadataTable();
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            // Legacy store is gone (retired): nothing of ours to copy.
            $s['complete'] = true;
            $s['completed_at'] = time();
            \update_option(self::STATE_OPTION, $s, true);

            return $s;
        }
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT object_id FROM {$table} WHERE object_type = 'post' AND object_id > %d ORDER BY object_id ASC LIMIT %d",
            (int) $s['cursor'],
            max(1, $limit)
        ));
        $deadline = microtime(true) + max(1, $budgetSeconds);
        $done = true;

        // Posts that failed in an earlier batch are retried here (cron path), not only on their next render.
        $retry = is_array($s['retry'] ?? null) ? $s['retry'] : [];
        foreach ($retry as $rid => $attempts) {
            if (microtime(true) > $deadline) {
                $done = false;
                break;
            }
            $rid = (int) $rid;
            $written = self::backfillPostId($rid, $adapter);
            if ($written !== null || (string) \get_post_meta($rid, self::POST_MARKER, true) === $incumbent) {
                unset($retry[$rid]);
                if ($written) {
                    $s['posts_filled']++;
                    $s['fields_filled'] += count($written);
                }
            } elseif ((int) $attempts + 1 >= self::MAX_RETRIES) {
                unset($retry[$rid]); // give up on cron; the lazy path still tries on render
            } else {
                $retry[$rid] = (int) $attempts + 1;
            }
        }

        foreach ($done ? (array) $ids : [] as $id) {
            if (microtime(true) > $deadline) {
                $done = false;
                break;
            }
            $id = (int) $id;
            $written = self::backfillPostId($id, $adapter);
            $s['cursor'] = $id;
            $s['posts_scanned']++;
            if ($written === null && (string) \get_post_meta($id, self::POST_MARKER, true) !== $incumbent) {
                $s['failed']++;
                $retry[$id] = 1;
            } elseif ($written) {
                $s['posts_filled']++;
                $s['fields_filled'] += count($written);
            }
        }
        $s['retry'] = $retry;
        if ($done && count((array) $ids) < max(1, $limit) && $retry === []) {
            $s['complete'] = true;
            $s['completed_at'] = time();
        }
        \update_option(self::STATE_OPTION, $s, true);

        return $s;
    }

    public static function scheduleIfPending(): void
    {
        if (!\function_exists('wp_next_scheduled')) {
            return;
        }
        $s = self::currentStatus((string) Incumbent::detect());
        if (!$s['complete'] && !\wp_next_scheduled(self::CRON)) {
            \wp_schedule_single_event(time() + 30, self::CRON);
        }
    }

    /** WP-Cron batch: time-boxed, single-flight, reschedules itself until done. */
    public static function cron(): void
    {
        if (Incumbent::detect() === null) {
            return;
        }
        if (\get_transient(self::LOCK)) {
            return;
        }
        \set_transient(self::LOCK, 1, 120);
        try {
            $s = self::runBatch();
        } finally {
            \delete_transient(self::LOCK);
        }
        if (empty($s['complete']) && !\wp_next_scheduled(self::CRON)) {
            \wp_schedule_single_event(time() + 60, self::CRON);
        }
    }

    /** admin-post: run one larger batch now. manage_options + nonce. */
    public static function handleAdmin(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die('Forbidden', '', ['response' => 403]);
        }
        \check_admin_referer(self::ADMIN_ACTION);
        self::runBatch(self::BATCH * 4, 25);
        \wp_safe_redirect(\wp_get_referer() ?: \admin_url());
        exit;
    }

    /** admin-post: hide the notice for the current user. Nonce-checked. */
    public static function handleDismiss(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die('Forbidden', '', ['response' => 403]);
        }
        \check_admin_referer(self::DISMISS_ACTION);
        \update_user_meta(\get_current_user_id(), self::DISMISS_META, 1);
        \wp_safe_redirect(\wp_get_referer() ?: \admin_url());
        exit;
    }

    /** Admin notice while the pass is incomplete: the "run now" button. Dismissible per user. */
    public static function notice(): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        if (\get_user_meta(\get_current_user_id(), self::DISMISS_META, true)) {
            return;
        }
        $s = self::currentStatus((string) Incumbent::detect());
        if ($s['complete']) {
            return;
        }
        echo '<div class="notice notice-info"><p>'
            . \esc_html__('WPOS is copying the SEO titles and descriptions it stored into your SEO plugin so they keep showing. It finishes on its own; you can also run it now.', 'ai-agent-for-wpos')
            . '</p><form method="post" action="' . \esc_url(\admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . \esc_attr(self::ADMIN_ACTION) . '" />';
        \wp_nonce_field(self::ADMIN_ACTION);
        $dismissUrl = \wp_nonce_url(
            \admin_url('admin-post.php?action=' . self::DISMISS_ACTION),
            self::DISMISS_ACTION
        );
        echo '<p><button class="button button-primary" type="submit">' . \esc_html__('Copy now', 'ai-agent-for-wpos') . '</button> '
            . '<a class="button button-link" href="' . \esc_url($dismissUrl) . '">' . \esc_html__('Dismiss', 'ai-agent-for-wpos') . '</a></p></form></div>';
    }
}
