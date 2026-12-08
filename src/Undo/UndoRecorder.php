<?php
/**
 * Capture the prior value of everything an agent run writes.
 *
 * A "session" brackets one agent request (the nested REST calls of an MCP tool
 * call, or one backend-to-plugin REST call). While it is open, WordPress's own
 * data hooks fire BEFORE each write, so the old value is still readable:
 *
 *   pre_post_update / wp_insert_post / before_delete_post   post fields, create, delete
 *   update|add|delete_post_metadata (pre filters)           post meta: _elementor_data,
 *                                                           Gutenberg-adjacent meta, SEO plugin fields
 *   update_option / add_option / delete_option              non-sensitive options
 *   set_object_terms, edit_terms                            term assignments and term rows
 *   the same post hooks on an Elementor autosave            the staged draft, keyed to its parent
 *                                                           (UndoState::ELEMENTOR_AUTOSAVE)
 *   the same post hooks on any other autosave               the block draft, keyed to its parent
 *                                                           (UndoState::BLOCK_AUTOSAVE, Gutenberg engine)
 *
 * That covers every writer without a call at each of them (the raw Elementor
 * writers add_element / remove_element / clear_page_elements included). Plugin
 * tables are captured explicitly through captureRow() (SeoRepository does).
 *
 * The first capture of an object in a run wins, so a restore goes back to the
 * state before the run, however many times the run rewrote it. At the end of
 * each request the objects it touched are hashed ("after hash"); a restore
 * refuses when the live object no longer matches, i.e. someone changed it since.
 *
 * Capture is best-effort and exception-free: it must never block the write.
 * Kill switch: option wpos_undo_capture = '0', constant WPOS_UNDO_CAPTURE
 * false, or the wpos_undo_capture_enabled filter.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class UndoRecorder
{
    public const OPTION_ENABLED = 'wpos_undo_capture';
    public const MAX_ENTRIES_PER_RUN = 500;
    public const MAX_ENTRY_BYTES = 4194304;
    /**
     * Option holding the runs that could not record everything they changed:
     * run id => ['skipped' => objects not recorded, 'since' => unix time of the first miss].
     * undo-list and restore read it, so a partial revert is never silent.
     */
    public const TRUNCATED_OPTION = 'wpos_undo_truncated';
    private const TRUNCATED_MAX_RUNS = 200;
    /**
     * Run-id prefixes that are one LOGICAL run spread over many sessions (the SEO incumbent
     * backfill copies one post per session under a single run id so the user reverts it as
     * a unit). They get their own, much higher entry ceiling (MAX_LOGICAL_RUN_ENTRIES,
     * filter wpos_undo_backfill_max_rows) instead of the 500-entry per-turn cap, and the
     * retention in UndoApi::cleanup() counts them separately from agent runs. Past the
     * ceiling the run is marked truncated (see truncatedRuns()), never silently cut.
     *
     * The prefix is RESERVED: resolveRun() rewrites a caller-supplied id that starts with it,
     * and the higher ceiling also needs the backfill's own actor.
     */
    public const LOGICAL_RUN_PREFIXES = ['seo-backfill-'];
    public const MAX_LOGICAL_RUN_ENTRIES = 50000;
    private const LOGICAL_ACTOR = 'wpos-seo-backfill';

    /** @var array<string,int> run id => objects this request could not record */
    private static array $skipped = [];

    private static ?UndoStore $store = null;
    private static int $depth = 0;
    private static ?string $runId = null;
    private static string $chatId = '';
    private static string $actor = '';
    private static string $route = '';
    /** @var array<string,array{kind:string,id:int,key:string}> ukey => object, touched by this request */
    private static array $touched = [];
    /** @var array<string,true> ukeys already decided this request (captured or skipped) */
    private static array $seen = [];
    /** @var array<int,true> posts being converted this request (expectElementorDraft) */
    private static array $converting = [];
    private static bool $hooked = false;
    private static bool $shutdownRegistered = false;
    /** @var list<array<string,mixed>> frames suspended by an isolated session (a restore inside an agent request) */
    private static array $frames = [];

    public static function setStore(?UndoStore $store): void
    {
        self::$store = $store;
    }

    public static function store(): UndoStore
    {
        return self::$store ??= new WpdbUndoStore();
    }

    public static function enabled(): bool
    {
        if (defined('WPOS_UNDO_CAPTURE') && !WPOS_UNDO_CAPTURE) {
            return false;
        }
        $on = get_option(self::OPTION_ENABLED, '1') !== '0';
        return (bool) apply_filters('wpos_undo_capture_enabled', $on);
    }

    public static function active(): bool
    {
        return self::$runId !== null;
    }

    public static function currentRunId(): ?string
    {
        return self::$runId;
    }

    // ------------------------------------------------------------ run id

    /** Keep a run id to characters that are safe in a URL path and a column. */
    public static function sanitizeRunId(string $id): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_.:-]/', '', $id), 0, 64);
    }

    /**
     * Pick the run id for a request.
     *
     * X-WPOS-Run-Id (one chat turn) wins. Without it the MCP session id groups a
     * connected agent's calls; without that, calls from the same actor inside the
     * same five minutes share a run, so "undo what it just did" still works.
     *
     * @param callable(string):string $header returns a request header value or ''
     * @return array{0:string,1:string} run id, chat id
     */
    public static function resolveRun(callable $header, string $actor, ?int $now = null): array
    {
        $chat = self::sanitizeRunId($header('X-WPOS-Chat-Id'));
        $run = self::sanitizeRunId($header('X-WPOS-Run-Id'));
        if (self::isLogicalRun($run)) {
            // Reserved for the backfill's own ledger run: a caller must not write into it
            // (a revert of the backfill would undo their changes) or ride on its ceiling.
            $run = substr('caller-' . $run, 0, 64);
        }
        if ($run === '') {
            $session = self::sanitizeRunId($header('Mcp-Session-Id'));
            if ($session !== '') {
                $run = 'mcp-' . substr($session, 0, 40);
            }
        }
        if ($run === '') {
            $bucket = (int) floor(($now ?? time()) / 300) * 300;
            $run = 'auto-' . substr(sha1($actor), 0, 8) . '-' . gmdate('YmdHi', $bucket);
        }
        return [$run, $chat];
    }

    /** Does this REST request come from an agent (backend key, signed token, or the site MCP)? */
    public static function isAgentRequest(string $method, string $route, callable $header): bool
    {
        if (!in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return false;
        }
        if (stripos($route, '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/mcp') === 0) {
            return true;
        }
        return $header('X-MCP-API-Key') !== '' || $header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN) !== '' || $header('X-WPOS-Site-MCP') !== '';
    }

    // ----------------------------------------------------------- sessions

    /** @param array{chat_id?:string,actor?:string,route?:string} $ctx */
    public static function begin(string $runId, array $ctx = [], bool $isolated = false): void
    {
        if (!self::enabled()) {
            return;
        }
        if ($isolated && self::$runId !== null) {
            self::$frames[] = [
                'run' => self::$runId, 'chat' => self::$chatId, 'actor' => self::$actor, 'route' => self::$route,
                'touched' => self::$touched, 'seen' => self::$seen, 'converting' => self::$converting, 'depth' => self::$depth,
            ];
            self::$runId = null;
            self::$depth = 0;
        }
        if (self::$depth === 0) {
            self::$runId = $runId;
            self::$chatId = (string) ($ctx['chat_id'] ?? '');
            self::$actor = substr((string) ($ctx['actor'] ?? ''), 0, 64);
            self::$route = substr((string) ($ctx['route'] ?? ''), 0, 120);
            self::$touched = [];
            self::$seen = [];
            self::$converting = [];
            self::hook();
            if (!self::$shutdownRegistered) {
                self::$shutdownRegistered = true;
                register_shutdown_function([self::class, 'finishAll']);
            }
        }
        self::$depth++;
    }

    public static function end(): void
    {
        if (self::$depth === 0) {
            return;
        }
        self::$depth--;
        if (self::$depth === 0) {
            self::finish();
        }
    }

    /** Shutdown path: close every open frame (a fatal can leave several). */
    public static function finishAll(): void
    {
        $guard = 20;
        while (self::$runId !== null && $guard-- > 0) {
            self::finish();
        }
    }

    /** Hash what this request touched and close the current frame, resuming the suspended one if any. */
    public static function finish(): void
    {
        if (self::$runId === null) {
            return;
        }
        try {
            foreach (self::$touched as $ukey => $o) {
                self::store()->setAfterHash(self::$runId, $ukey, UndoState::hash(UndoState::read($o['kind'], $o['id'], $o['key'])));
            }
        } catch (\Throwable $e) {
            \error_log('[wpos] undo finish failed: ' . $e->getMessage());
        }
        self::flushSkipped();
        if (self::$frames) {
            $f = array_pop(self::$frames);
            self::$runId = $f['run'];
            self::$chatId = $f['chat'];
            self::$actor = $f['actor'];
            self::$route = $f['route'];
            self::$touched = $f['touched'];
            self::$seen = $f['seen'];
            self::$converting = $f['converting'] ?? [];
            self::$depth = $f['depth'];
            return;
        }
        self::unhook();
        self::$runId = null;
        self::$depth = 0;
        self::$touched = [];
        self::$seen = [];
        self::$converting = [];
    }

    // ------------------------------------------------- partial-run marker

    /**
     * Runs that could not record every change, with how many objects were left out.
     * The count is exact for a run that touches each object once (the backfill); a
     * per-turn run that rewrites the same object across several requests may count it
     * more than once.
     *
     * @return array<string,array{skipped:int,since:int}>
     */
    public static function truncatedRuns(): array
    {
        $all = get_option(self::TRUNCATED_OPTION, []);

        return is_array($all) ? $all : [];
    }

    /** @return array{skipped:int,since:int}|null */
    public static function truncation(string $runId): ?array
    {
        return self::truncatedRuns()[$runId] ?? null;
    }

    /** Persist what this session could not record (one option write per session, not per object). */
    private static function flushSkipped(): void
    {
        if (self::$skipped === []) {
            return;
        }
        try {
            $all = self::truncatedRuns();
            foreach (self::$skipped as $run => $n) {
                $all[$run] = ['skipped' => (int) ($all[$run]['skipped'] ?? 0) + $n, 'since' => (int) ($all[$run]['since'] ?? time())];
            }
            if (count($all) > self::TRUNCATED_MAX_RUNS) {
                uasort($all, static fn ($a, $b) => $a['since'] <=> $b['since']);
                $all = array_slice($all, -self::TRUNCATED_MAX_RUNS, null, true);
            }
            update_option(self::TRUNCATED_OPTION, $all, false);
        } catch (\Throwable $e) {
            \error_log('[wpos] undo truncation marker failed: ' . $e->getMessage());
        }
        self::$skipped = [];
    }

    /** Forget the markers of runs that no longer exist in the ledger (called after retention). */
    public static function pruneTruncated(): void
    {
        $all = self::truncatedRuns();
        foreach (array_keys($all) as $run) {
            if (self::store()->countRun((string) $run) === 0) {
                unset($all[$run]);
            }
        }
        if ($all === []) {
            delete_option(self::TRUNCATED_OPTION);
        } else {
            update_option(self::TRUNCATED_OPTION, $all, false);
        }
    }

    // -------------------------------------------------------------- hooks

    private static function hook(): void
    {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        add_action('pre_post_update', [self::class, 'onPrePostUpdate'], 1, 2);
        add_action('wp_insert_post', [self::class, 'onInsertPost'], 1, 3);
        add_action('before_delete_post', [self::class, 'onBeforeDeletePost'], 1, 1);
        add_filter('update_post_metadata', [self::class, 'onMeta'], 1, 5);
        add_filter('add_post_metadata', [self::class, 'onMeta'], 1, 5);
        add_filter('delete_post_metadata', [self::class, 'onMeta'], 1, 5);
        add_action('update_option', [self::class, 'onUpdateOption'], 1, 3);
        add_action('add_option', [self::class, 'onAddOption'], 1, 2);
        add_action('delete_option', [self::class, 'onDeleteOption'], 1, 1);
        add_action('set_object_terms', [self::class, 'onSetObjectTerms'], 1, 6);
        add_action('edit_terms', [self::class, 'onEditTerms'], 1, 2);
    }

    private static function unhook(): void
    {
        if (!self::$hooked) {
            return;
        }
        self::$hooked = false;
        remove_action('pre_post_update', [self::class, 'onPrePostUpdate'], 1);
        remove_action('wp_insert_post', [self::class, 'onInsertPost'], 1);
        remove_action('before_delete_post', [self::class, 'onBeforeDeletePost'], 1);
        remove_filter('update_post_metadata', [self::class, 'onMeta'], 1);
        remove_filter('add_post_metadata', [self::class, 'onMeta'], 1);
        remove_filter('delete_post_metadata', [self::class, 'onMeta'], 1);
        remove_action('update_option', [self::class, 'onUpdateOption'], 1);
        remove_action('add_option', [self::class, 'onAddOption'], 1);
        remove_action('delete_option', [self::class, 'onDeleteOption'], 1);
        remove_action('set_object_terms', [self::class, 'onSetObjectTerms'], 1);
        remove_action('edit_terms', [self::class, 'onEditTerms'], 1);
    }

    /** @param mixed $postId @param mixed $data */
    public static function onPrePostUpdate($postId, $data = null): void
    {
        $id = (int) $postId;
        $type = (string) get_post_type($id);
        if (!UndoState::shouldCapturePostType($type)) {
            self::captureElementorAutosave($id, false);
            return;
        }
        self::capture('post', $id, '', UndoState::read('post', $id), self::postLabel($id));
        if (self::$runId !== null) {
            // A post this run created (its post_created entry, from an earlier request of the run) and now
            // updates: refresh that entry's after-hash too, or the run's own later write reads as a change made
            // since and restore refuses to delete the post. No row for that key: setAfterHash updates nothing.
            self::$touched[self::ukey('post_created', $id, '')] = ['kind' => 'post_created', 'id' => $id, 'key' => ''];
        }
    }

    /** @param mixed $postId @param mixed $post @param mixed $update */
    public static function onInsertPost($postId, $post = null, $update = false): void
    {
        if ($update) {
            return;
        }
        $id = (int) $postId;
        $type = is_object($post) ? (string) $post->post_type : (string) get_post_type($id);
        $status = is_object($post) ? (string) $post->post_status : '';
        if ($type === 'revision') {
            // A new Elementor draft (Document::get_autosave(0, true) -> wp_create_post_autosave,
            // core/base/document.php:611-643, 4.3.5): restore deletes it.
            self::captureElementorAutosave($id, true);
            return;
        }
        if (!UndoState::shouldCapturePostType($type) || $status === 'auto-draft') {
            return;
        }
        self::capture('post_created', $id, '', null, self::postLabel($id));
    }

    /** @param mixed $postId */
    public static function onBeforeDeletePost($postId): void
    {
        $id = (int) $postId;
        $type = (string) get_post_type($id);
        if (!UndoState::shouldCapturePostType($type)) {
            self::captureElementorAutosave($id, false);
            return;
        }
        // The delete may follow edits in this very run: whichever came first stays.
        self::capture('post_deleted', $id, '', UndoState::readFullPost($id), self::postLabel($id));
    }

    /**
     * Pre-filter for post meta writes. Returns $check untouched so the write goes ahead.
     *
     * @param mixed $check
     * @return mixed
     */
    public static function onMeta($check, $objectId = 0, $metaKey = '', $metaValue = null, $extra = null)
    {
        try {
            $key = (string) $metaKey;
            $id = (int) $objectId;
            if ($id > 0 && UndoState::shouldCaptureMeta($key)) {
                if (UndoState::shouldCapturePostType((string) get_post_type($id))) {
                    self::capture('meta', $id, $key, UndoState::read('meta', $id, $key), 'meta ' . $key . ' on ' . self::postLabel($id));
                } else {
                    // _elementor_data / _elementor_page_settings written to a staged draft.
                    self::captureElementorAutosave($id, false);
                }
            }
        } catch (\Throwable $e) {
            \error_log('[wpos] undo meta capture failed: ' . $e->getMessage());
        }
        return $check;
    }

    /**
     * Record an Elementor draft (the acting user's autosave of a post built with
     * Elementor) before a write to it, keyed to the PARENT document and the draft's
     * author. Any other autosave is recorded the same way as a block draft
     * (UndoState::BLOCK_AUTOSAVE); ordinary revisions stay skipped. Elementor drafts
     * are recognised by their meta, and the autosaves of a post being converted in this request
     * (expectElementorDraft). $created: the draft was just inserted, so before the run it
     * did not exist.
     * $withDates: record its dates as well (UndoState::DRAFT_DATES), so a restore
     * gives a stale draft back stale. Only the engine's own calls ask for them, made while
     * the draft is still as it was: a hook may fire after the parent moved in this run (a
     * publish updates the main post before deleting the draft), when the draft only looks stale.
     * A post being converted in its draft is the exception: its main post does not move
     * (01 §4.3, the live page keeps its content until el_publish), so its dates are taken.
     */
    private static function captureElementorAutosave(int $revisionId, bool $created, bool $withDates = false): void
    {
        if (self::$runId === null) {
            return;
        }
        try {
            // An Elementor draft, or (since GB-UNDO) any other autosave of a captured post type: a block
            // draft (UndoState::BLOCK_AUTOSAVE). Ordinary revisions stay skipped.
            [$kind, $parent] = UndoState::autosaveOwner($revisionId, self::$converting);
            if ($parent < 1) {
                return;
            }
            $withDates = $withDates || isset(self::$converting[$parent]);
            $author = (string) (int) get_post_field('post_author', $revisionId);
            $prior = $created ? null : UndoState::read($kind, $parent, $author);
            if ($withDates && $prior !== null && !isset(self::$seen[self::ukey($kind, $parent, $author)])) {
                // Its dates too, so a draft that was stale before the run is restored stale.
                $prior[UndoState::DRAFT_DATES] = UndoState::draftDates($parent, (int) $author);
            }
            $what = $kind === UndoState::ELEMENTOR_AUTOSAVE ? 'Elementor draft' : 'Draft';
            self::capture($kind, $parent, $author, $prior, $what . ' of ' . self::postLabel($parent) . ' by user #' . $author);
        } catch (\Throwable $e) {
            \error_log('[wpos] undo draft capture failed: ' . $e->getMessage());
        }
    }

    /**
     * Record a block draft (the Gutenberg engine's autosave of a document, UndoState::BLOCK_AUTOSAVE) before
     * a change that fires no WordPress hook: the writer's freshness fix and draft "adopt" move the
     * autosave's post_modified straight in the posts table (Writer::ensureNewer). Recorded with its dates,
     * so a draft that was stale before the run comes back stale. A no-op outside a run, for anything that
     * is not an autosave, and once the draft is recorded in this run.
     */
    public static function captureBlockDraft(int $revisionId): void
    {
        self::captureElementorAutosave($revisionId, false, true);
    }

    /**
     * Record an Elementor draft before a change that fires no WordPress hook: the
     * Elementor engine's direct post_modified updates on an autosave (Writer::ensureNewer:
     * the same-second fix, draft "adopt") and its hold-aside of a stale draft under draft
     * "reset" (Writer::holdStaleDraft), which renames the row so the draft Elementor then
     * creates is not mistaken for a draft that did not exist. el_discard calls it too
     * before deleting a draft (Publish::discard): the deletion hook alone records no
     * dates, and a stale draft would come back live. Call it before the change;
     * a no-op outside a run, for anything that is not an Elementor draft, and once the
     * draft is recorded in this run.
     */
    public static function captureElementorDraft(int $revisionId): void
    {
        self::captureElementorAutosave($revisionId, false, true);
    }

    /**
     * Treat the autosaves of $postId as Elementor drafts for the rest of this request:
     * the engine is converting it (el_apply convert, 03 §2). A published or private post
     * is converted in the acting user's draft and is not built with Elementor until
     * el_publish, so the draft WordPress inserts (Document::get_autosave( 0, true ) ->
     * wp_create_post_autosave, core/base/document.php:611-643, Elementor 4.3.5) would
     * otherwise not be recognised: it carries _elementor_edit_mode only after the save.
     * Call it before the convert's save; a no-op outside a run.
     */
    public static function expectElementorDraft(int $postId): void
    {
        if (self::$runId === null || $postId < 1) {
            return;
        }
        self::$converting[$postId] = true;
    }

    /** @param mixed $option @param mixed $old @param mixed $new */
    public static function onUpdateOption($option, $old = null, $new = null): void
    {
        self::captureOption((string) $option);
    }

    /** @param mixed $option */
    public static function onAddOption($option, $value = null): void
    {
        self::captureOption((string) $option);
    }

    /** @param mixed $option */
    public static function onDeleteOption($option): void
    {
        self::captureOption((string) $option);
    }

    private static function captureOption(string $name): void
    {
        if (!UndoState::shouldCaptureOption($name)) {
            return;
        }
        // On update_option the new value is not stored yet; get_option still returns the old one.
        self::capture('option', 0, $name, UndoState::read('option', 0, $name), 'option ' . $name);
    }

    /**
     * @param mixed $objectId @param mixed $terms @param mixed $ttIds @param mixed $taxonomy
     * @param mixed $append @param mixed $oldTtIds
     */
    public static function onSetObjectTerms($objectId, $terms = null, $ttIds = null, $taxonomy = '', $append = false, $oldTtIds = []): void
    {
        $id = (int) $objectId;
        $tax = (string) $taxonomy;
        if ($id < 1 || $tax === '' || !UndoState::shouldCapturePostType((string) get_post_type($id))) {
            return;
        }
        $old = array_map('intval', (array) $oldTtIds);
        $termIds = [];
        if ($old) {
            global $wpdb;
            $in = implode(',', $old);
            $termIds = array_map('intval', (array) $wpdb->get_col("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$in})"));
        }
        sort($termIds);
        self::capture('terms', $id, $tax, ['ids' => $termIds], $tax . ' terms on ' . self::postLabel($id));
    }

    /** @param mixed $termId @param mixed $taxonomy */
    public static function onEditTerms($termId, $taxonomy = ''): void
    {
        $id = (int) $termId;
        $tax = (string) $taxonomy;
        self::capture('term', $id, $tax, UndoState::read('term', $id, $tax), $tax . ' term #' . $id);
    }

    /**
     * Capture one row of a plugin table before it is written. Called by the
     * writer (SeoRepository::saveMetadata) because $wpdb offers no pre-write hook.
     *
     * @param array<string,scalar> $where
     */
    public static function captureRow(string $table, array $where): void
    {
        if (!self::active() || !UndoState::rowTableAllowed($table)) {
            return;
        }
        $key = UndoState::encodeRowKey($table, $where);
        self::capture('row', 0, $key, UndoState::read('row', 0, $key), 'row ' . $table . ' ' . wp_json_encode($where));
    }

    /**
     * Capture the WPOS SEO engine's field values for a post before an engine
     * write. Call before the write; a no-op outside an agent run or when the
     * engine does not journal.
     */
    public static function captureSeoEngine(int $postId): void
    {
        if (!self::active() || $postId < 1) {
            return;
        }
        try {
            if (!UndoState::seoDriver()->journals()) {
                return;
            }
            self::capture('seo_engine', $postId, '', UndoState::read('seo_engine', $postId), 'SEO engine fields on ' . self::postLabel($postId));
        } catch (\Throwable $e) {
            \error_log('[wpos] undo seo capture failed: ' . $e->getMessage());
        }
    }

    /** Record that engine run $engineRunId wrote this post in the current run (the link a restore rolls back). */
    public static function linkSeoRun(int $postId, string $engineRunId): void
    {
        if (!self::active() || $engineRunId === '') {
            return;
        }
        try {
            $ukey = self::ukey('seo_engine', $postId, '');
            if (isset(self::$seen[$ukey])) {
                self::store()->addLink((string) self::$runId, $ukey, $engineRunId);
            }
        } catch (\Throwable $e) {
            \error_log('[wpos] undo seo link failed: ' . $e->getMessage());
        }
    }

    /** Like captureRow() for a row that was just created by this run (prior = absent; restore deletes it). @param array<string,scalar> $where */
    public static function captureAbsentRow(string $table, array $where): void
    {
        if (!self::active() || !UndoState::rowTableAllowed($table)) {
            return;
        }
        $key = UndoState::encodeRowKey($table, $where);
        self::capture('row', 0, $key, null, 'row ' . $table . ' ' . wp_json_encode($where));
    }

    // -------------------------------------------------------------- core

    /**
     * @param array<string,mixed>|null $prior null = the object did not exist
     */
    public static function capture(string $kind, int $id, string $key, ?array $prior, string $label): void
    {
        if (self::$runId === null) {
            return;
        }
        try {
            $ukey = self::ukey($kind, $id, $key);
            self::$touched[$ukey] = ['kind' => $kind, 'id' => $id, 'key' => $key];
            if (isset(self::$seen[$ukey])) {
                return;
            }
            self::$seen[$ukey] = true;

            $store = self::store();
            $logical = self::$actor === self::LOGICAL_ACTOR && self::isLogicalRun((string) self::$runId);
            $cap = $logical
                ? max(1, (int) apply_filters('wpos_undo_backfill_max_rows', self::MAX_LOGICAL_RUN_ENTRIES))
                : (int) apply_filters('wpos_undo_max_entries_per_run', self::MAX_ENTRIES_PER_RUN);
            if ($store->countRun(self::$runId) >= $cap) {
                // Not recorded, and the run says so: undo-list and restore report it as partial.
                self::$skipped[self::$runId] = (self::$skipped[self::$runId] ?? 0) + 1;
                return;
            }
            $blob = $prior === null ? '' : serialize($prior);
            $restorable = 1;
            $note = '';
            if (strlen($blob) > (int) apply_filters('wpos_undo_max_entry_bytes', self::MAX_ENTRY_BYTES)) {
                $blob = '';
                $restorable = 0;
                $note = 'too_large';
            }
            $store->insertIfAbsent([
                'run_id'     => self::$runId,
                'chat_id'    => self::$chatId,
                'ukey'       => $ukey,
                'kind'       => $kind,
                'object_id'  => $id,
                'okey'       => substr($key, 0, 191),
                'label'      => substr($label, 0, 255),
                'had_prior'  => $prior === null ? 0 : 1,
                'restorable' => $restorable,
                'note'       => $note,
                'prior'      => $blob,
                'bytes'      => strlen($blob),
                'actor'      => self::$actor,
                'route'      => self::$route,
            ]);
        } catch (\Throwable $e) {
            \error_log('[wpos] undo capture failed (' . $kind . ' ' . $id . '): ' . $e->getMessage());
        }
    }

    public static function isLogicalRun(string $runId): bool
    {
        // Case-insensitive on the sanitised id: the ledger column compares case-insensitively
        // (utf8mb4_*_ci), so SEO-BACKFILL-YOAST would otherwise reach the reserved run.
        $runId = self::sanitizeRunId($runId);
        foreach (self::LOGICAL_RUN_PREFIXES as $prefix) {
            if (strncasecmp($runId, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }

        return false;
    }

    public static function ukey(string $kind, int $id, string $key): string
    {
        return sha1($kind . '|' . $id . '|' . $key);
    }

    private static function postLabel(int $id): string
    {
        $p = function_exists('get_post') ? get_post($id) : null;
        if (!$p) {
            return 'post #' . $id;
        }
        $title = (string) $p->post_title;
        return $p->post_type . ' #' . $id . ($title !== '' ? " '" . mb_substr($title, 0, 60) . "'" : '');
    }

    /** Test hook: forget everything. */
    public static function reset(): void
    {
        self::unhook();
        self::$runId = null;
        self::$depth = 0;
        self::$touched = [];
        self::$seen = [];
        self::$frames = [];
        self::$converting = [];
        self::$skipped = [];
        self::$store = null;
    }
}
