<?php
/**
 * List what an agent run changed and put it back, conflict-aware.
 *
 * Restore rules:
 *  - an object is restored only if it still matches the state the run left it
 *    in (the "after hash"). If someone (a person, another run) changed it since,
 *    that is a conflict: nothing is touched unless the caller says force, and
 *    the answer carries a bounded diff of what would be lost;
 *  - by default one conflict refuses the whole restore (a half-reverted page is
 *    worse than an untouched one); skip_conflicts restores the clean objects
 *    only; force overwrites;
 *  - a restore is itself recorded as a run ("undo-..."), so it can be undone;
 *  - every restore is written to the audit log and fires wpos_undo_restore.
 *
 * Permission is the caller's job (REST permission callback, MCP scope, the
 * ability's permission callback); see UndoApi::canRestore().
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class UndoService
{
    /** @return list<array<string,mixed>> */
    public static function runs(int $limit = 20): array
    {
        $out = [];
        $truncated = UndoRecorder::truncatedRuns();
        foreach (UndoRecorder::store()->runs(max(1, min(100, $limit))) as $r) {
            $miss = (int) ($truncated[(string) $r['run_id']]['skipped'] ?? 0);
            $out[] = [
                'partial'   => $miss > 0,
                'skipped_unrecorded' => $miss,
                'run_id'    => (string) $r['run_id'],
                'chat_id'   => (string) ($r['chat_id'] ?? ''),
                'changes'   => (int) $r['entries'],
                'first_at'  => (string) $r['first_at'],
                'last_at'   => (string) $r['last_at'],
                'restored'  => (int) ($r['restored'] ?? 0),
                'is_undo'   => strpos((string) $r['run_id'], 'undo-') === 0,
            ];
        }
        return $out;
    }

    /**
     * What run X changed, with whether each object still matches (restorable now).
     *
     * @return array<string,mixed>
     */
    public static function describeRun(string $runId): array
    {
        $entries = array_map([self::class, 'currentNames'], UndoRecorder::store()->forRun($runId));
        $items = [];
        foreach ($entries as $e) {
            $items[] = self::publicEntry($e, self::conflictOf($e) === null);
        }
        $out = ['run_id' => $runId, 'count' => count($items), 'changes' => $items];

        return $out + self::partialInfo($runId);
    }

    /**
     * Is this run known to be incomplete (changes it made that the ledger could not record)?
     *
     * @return array<string,mixed> empty when complete
     */
    private static function partialInfo(string $runId): array
    {
        $t = UndoRecorder::truncation($runId);
        if ($t === null || (int) $t['skipped'] < 1) {
            return [];
        }
        $n = (int) $t['skipped'];

        return [
            'partial' => true,
            'skipped_unrecorded' => $n,
            'warning' => 'This run changed more than the ledger could record: ' . $n . ' change' . ($n === 1 ? ' was' : 's were')
                . ' NOT recorded and cannot be reverted by this restore. Only the recorded changes are put back.',
        ];
    }

    /**
     * @param array{object?:array{kind?:string,id?:int,key?:string},force?:bool,skip_conflicts?:bool,dry_run?:bool,allow_kinds?:list<string>|null} $opts
     * @return array<string,mixed>
     */
    public static function restore(string $runId, array $opts = []): array
    {
        $force = !empty($opts['force']);
        $skip = !empty($opts['skip_conflicts']);
        $dry = !empty($opts['dry_run']);
        $allow = $opts['allow_kinds'] ?? null;
        $only = $opts['object'] ?? null;

        // Rows recorded before the WPOS rename name the old option/meta key or table: use the live name for the
        // object filter, the conflict check and the write (UndoState::currentKey).
        $entries = array_map([self::class, 'currentNames'], array_reverse(UndoRecorder::store()->forRun($runId)));
        if ($only) {
            $kind = (string) ($only['kind'] ?? '');
            $id = (int) ($only['id'] ?? 0);
            $key = (string) ($only['key'] ?? '');
            $entries = array_values(array_filter($entries, static function ($e) use ($kind, $id, $key) {
                return ($kind === '' || $e['kind'] === $kind)
                    && ($id === 0 || (int) $e['object_id'] === $id)
                    && ($key === '' || $e['okey'] === $key);
            }));
        }
        if ($entries === []) {
            return ['run_id' => $runId, 'status' => 'nothing', 'message' => 'No recorded changes match (the run is unknown, expired or already cleaned up).'];
        }

        $todo = [];
        $conflicts = [];
        $skipped = [];
        foreach ($entries as $e) {
            if (!empty($e['restored_at'])) {
                $skipped[] = self::publicEntry($e, false) + ['reason' => 'already_restored'];
                continue;
            }
            if ((int) $e['restorable'] !== 1) {
                $skipped[] = self::publicEntry($e, false) + ['reason' => (string) ($e['note'] ?: 'not_restorable')];
                continue;
            }
            if (is_array($allow) && !in_array($e['kind'], $allow, true)) {
                $skipped[] = self::publicEntry($e, false) + ['reason' => 'needs_wider_scope'];
                continue;
            }
            $c = self::conflictOf($e);
            if ($c !== null && !$force) {
                $conflicts[] = self::publicEntry($e, false) + ['conflict' => $c];
                continue;
            }
            $todo[] = [$e, $c];
        }

        if ($conflicts && !$skip) {
            return [
                'run_id'    => $runId,
                'status'    => 'conflict',
                'message'   => 'Some objects changed after this run wrote them. Nothing was restored. Review the diffs, then retry with skip_conflicts (restore the clean ones), restore a single object, or force.',
                'conflicts' => $conflicts,
                'clean'     => count($todo),
                'skipped'   => $skipped,
            ] + self::partialInfo($runId);
        }
        if ($dry) {
            return [
                'run_id' => $runId, 'status' => 'dry_run', 'would_restore' => count($todo),
                'conflicts' => $conflicts, 'skipped' => $skipped,
                'objects' => array_map(static fn ($t) => self::publicEntry($t[0], $t[1] === null) + ($t[1] ? ['overwrites_newer_changes' => $t[1]] : []), $todo),
            ] + self::partialInfo($runId);
        }

        $undoRun = 'undo-' . substr(sha1($runId . microtime(true) . wp_rand()), 0, 12);
        // Drafts that exist now: a restore may delete them (the run created them), and
        // their CSS must still be cleared afterwards, when they can no longer be found.
        $draftsBefore = [];
        foreach ($todo as [$e]) {
            if (in_array((string) $e['kind'], UndoState::AUTOSAVE_KINDS, true)) {
                $d = UndoState::findAutosave((int) $e['object_id'], (int) $e['okey']);
                if ($d !== null) {
                    $draftsBefore[] = (int) $d->ID;
                }
            }
        }
        $restored = [];
        $failed = [];
        /** @var array<string,true> $staleDrafts "parent|author" of drafts restored stale (UndoState::wasStaleDraft) */
        $staleDrafts = [];
        UndoRecorder::begin($undoRun, ['actor' => 'undo:' . $runId, 'route' => 'undo-restore'], true);
        try {
            foreach ($todo as [$e, $c]) {
                $prior = ((int) $e['had_prior'] === 1) ? self::decode((string) $e['prior']) : null;
                if ((int) $e['had_prior'] === 1 && $prior === null) {
                    $failed[] = self::publicEntry($e, false) + ['reason' => 'prior_unreadable'];
                    continue;
                }
                try {
                    $res = UndoState::apply((string) $e['kind'], (int) $e['object_id'], (string) $e['okey'], $prior, [
                        'links' => self::links($e),
                        'undo_run' => $undoRun,
                    ]);
                } catch (\Throwable $t) {
                    $res = 'exception: ' . substr($t->getMessage(), 0, 120);
                }
                if ($res === true) {
                    if (in_array((string) $e['kind'], UndoState::AUTOSAVE_KINDS, true) && UndoState::wasStaleDraft($prior)) {
                        $staleDrafts[(int) $e['object_id'] . '|' . (string) $e['okey']] = true;
                    }
                    UndoRecorder::store()->markRestored((int) $e['id'], $undoRun);
                    // The entry was read before markRestored(): it is restored now (EVAL-F1).
                    $restored[] = array_merge(self::publicEntry($e, true), ['restored' => true]) + ($c ? ['overwrote_newer_changes' => true] : []);
                } else {
                    $failed[] = self::publicEntry($e, false) + ['reason' => (string) $res];
                }
            }
        } finally {
            UndoRecorder::end();
        }

        self::refreshRenderedOutput($restored, $draftsBefore, $staleDrafts);

        $status = $failed ? ($restored ? 'partial' : 'failed') : ($conflicts ? 'partial' : 'restored');
        $user = function_exists('get_current_user_id') ? get_current_user_id() : 0;
        \WPOS\Chat\Security::logEventAlways('undo_restore', [
            'run_id' => $runId, 'undo_run_id' => $undoRun, 'status' => $status,
            'restored' => count($restored), 'conflicts' => count($conflicts), 'failed' => count($failed),
            'forced' => $force, 'acting_user' => $user,
        ]);
        do_action('wpos_undo_restore', $runId, $undoRun, $status, $restored);

        return [
            'run_id' => $runId, 'undo_run_id' => $undoRun, 'status' => $status,
            'restored' => $restored, 'conflicts' => $conflicts, 'failed' => $failed, 'skipped' => $skipped,
            'note' => 'This restore is itself recorded as run ' . $undoRun . ' and can be restored the same way.',
        ] + self::partialInfo($runId);
    }

    /**
     * Restored data is not enough: Elementor serves generated per-post CSS and
     * element caches that the undo ledger deliberately skips, so without this the
     * preview keeps showing the pre-revert look. Drop them for every restored
     * document, and for a restored Elementor draft (the autosave) as well, but only
     * for those: other pages keep their CSS (no site-wide files_manager->clear_cache()).
     *
     * @param array<int,array<string,mixed>> $restored
     * @param list<int> $draftsBefore autosave ids that existed before the restore (some may be gone now)
     * @param array<string,true> $staleDrafts "parent|author" of drafts that were stale before the run:
     *   they stay stale (Elementor does not offer them), so they are not re-dated
     */
    private static function refreshRenderedOutput(array $restored, array $draftsBefore = [], array $staleDrafts = []): void
    {
        if ($restored === []) {
            return;
        }
        $ids = [];
        foreach ($draftsBefore as $d) {
            $ids[$d] = true;
        }
        $kit = false;
        foreach ($restored as $e) {
            $kind = (string) $e['kind'];
            $pid = (int) $e['object_id'];
            if ($kind === 'option' && in_array((string) $e['key'], self::KIT_OPTIONS, true)) {
                $kit = true;
            }
            if ($pid < 1) {
                continue;
            }
            if (in_array($kind, ['post', 'meta', 'terms'], true)) {
                $ids[$pid] = true;
            } elseif (in_array($kind, UndoState::AUTOSAVE_KINDS, true)) {
                $ids[$pid] = true;
                $draft = UndoState::findAutosave($pid, (int) $e['key']);
                if ($draft !== null) {
                    $ids[(int) $draft->ID] = true;
                    // A later restore in this loop may have re-dated the parent.
                    if (!isset($staleDrafts[$pid . '|' . (string) $e['key']])) {
                        UndoState::keepAutosaveCurrent($pid, (int) $e['key']);
                    }
                }
            }
        }
        foreach (array_keys($ids) as $pid) {
            self::clearDocumentCss($pid);
        }
        if ($kit) {
            self::clearKitCaches();
        }
        try {
            do_action('wpos_undo_rendered_output_refresh', array_keys($ids));
        } catch (\Throwable $t) {
            \error_log('[wpos] undo render refresh failed: ' . $t->getMessage());
        }
    }

    /**
     * The Gutenberg engine's staged kit and section-style registrations (spec/gutenberg-engine 01 §6,
     * 02 §6.6). They are ordinary options the ledger records; restoring one clears the kit's caches.
     */
    public const KIT_OPTIONS = ['wpos_gb_kit_staged', 'wpos_gb_block_styles'];

    /**
     * The kit's caches only (spec/gutenberg-engine 04 §10): WordPress's per-request theme.json data
     * (WP_Theme_JSON_Resolver statics and the non-persistent theme_json group, wp_clean_theme_json_cache,
     * wp-includes/global-styles-and-settings.php), never a page cache, so section styles restored in this
     * request resolve as they are now.
     */
    private static function clearKitCaches(): void
    {
        try {
            if (function_exists('wp_clean_theme_json_cache')) {
                wp_clean_theme_json_cache();
            } elseif (class_exists('\\WP_Theme_JSON_Resolver') && method_exists('\\WP_Theme_JSON_Resolver', 'clean_cached_data')) {
                \WP_Theme_JSON_Resolver::clean_cached_data();
            }
        } catch (\Throwable $t) {
            \error_log('[wpos] undo kit cache clear failed: ' . $t->getMessage());
        }
    }

    /**
     * Elementor's generated output for one document: its Post CSS file and meta, the
     * element and page-asset caches, and the atomic styles cache. *_metadata() so a
     * revision's own meta goes (delete_post_meta() would redirect it to the parent).
     */
    private static function clearDocumentCss(int $pid): void
    {
        try {
            if (class_exists('\Elementor\Core\Files\CSS\Post')) {
                // Post CSS file + _elementor_css meta (core/files/css/base.php:175, core/files/base.php:256, 4.3.5).
                \Elementor\Core\Files\CSS\Post::create($pid)->delete();
            }
            if (function_exists('delete_metadata')) {
                delete_metadata('post', $pid, '_elementor_css');
                // Document::CACHE_META_KEY (core/base/document.php:48) and
                // Assets::ASSETS_META_KEY (core/base/elements-iteration-actions/assets.php:13), 4.3.5.
                delete_metadata('post', $pid, '_elementor_element_cache');
                delete_metadata('post', $pid, '_elementor_page_assets');
            }
            if (did_action('elementor/loaded')) {
                // Atomic_Widget_Styles::STYLES_KEY 'local' for one post, every context
                // (modules/atomic-widgets/styles/atomic-widget-styles.php:12,102-118, 4.3.5).
                do_action('elementor/atomic-widgets/styles/clear', ['local', $pid]);
            }
            if (function_exists('clean_post_cache')) {
                clean_post_cache($pid);
            }
        } catch (\Throwable $t) {
            \error_log('[wpos] undo CSS clear failed for #' . $pid . ': ' . $t->getMessage());
        }
    }

    /** The newest run that still has restorable, unrestored changes (the "revert last turn" target). */
    public static function latestRunId(): string
    {
        foreach (UndoRecorder::store()->runs(50) as $r) {
            if (strpos((string) $r['run_id'], 'undo-') === 0) {
                continue;
            }
            if ((int) $r['restored'] < (int) $r['entries']) {
                return (string) $r['run_id'];
            }
        }
        return '';
    }

    // ----------------------------------------------------------- internals

    /**
     * Null when the object still matches what the run left; otherwise a diff of
     * "now" against what a restore would put back.
     *
     * @param array<string,mixed> $e
     * @return array<string,mixed>|null
     */
    private static function conflictOf(array $e): ?array
    {
        $kind = (string) $e['kind'];
        $now = UndoState::read($kind, (int) $e['object_id'], (string) $e['okey']);
        $after = $e['after_hash'] ?? null;
        if ($after === null || $after === '') {
            return ['reason' => 'unverified', 'detail' => 'The run did not finish recording this object, so a later change cannot be ruled out.']
                + UndoDiff::describe($now, self::priorOrNull($e));
        }
        if (UndoState::hash($now) === $after) {
            return null;
        }
        return ['reason' => 'changed_since'] + UndoDiff::describe($now, self::priorOrNull($e));
    }

    /**
     * A ledger row with its key under the name the object has today (pre-rename rows: UndoState::currentKey).
     *
     * @param array<string,mixed> $e
     * @return array<string,mixed>
     */
    public static function currentNames(array $e): array
    {
        $e['okey'] = UndoState::currentKey((string) ($e['kind'] ?? ''), (string) ($e['okey'] ?? ''));
        return $e;
    }

    /** @param array<string,mixed> $e @return list<string> */
    private static function links(array $e): array
    {
        return array_values(array_filter(explode(',', (string) ($e['links'] ?? '')), 'strlen'));
    }

    /**
     * The prior state shaped as read() returns it, for diffs against "now" (UndoState::comparable).
     *
     * @param array<string,mixed> $e @return array<string,mixed>|null
     */
    private static function priorOrNull(array $e): ?array
    {
        $prior = ((int) $e['had_prior'] === 1) ? self::decode((string) $e['prior']) : null;
        return UndoState::comparable((string) $e['kind'], $prior);
    }

    /** @return array<string,mixed>|null */
    private static function decode(string $blob): ?array
    {
        if ($blob === '') {
            return null;
        }
        $v = @unserialize($blob, ['allowed_classes' => false]);
        return is_array($v) ? $v : null;
    }

    /**
     * @param array<string,mixed> $e
     * @return array<string,mixed>
     */
    private static function publicEntry(array $e, bool $matches): array
    {
        $extra = [];
        if ((string) $e['kind'] === 'seo_engine') {
            // What the SEO engine run(s) changed on this post, as field names, plus the link a restore rolls back.
            $extra['engine_runs'] = self::links($e);
            $diff = UndoDiff::describe(UndoState::read('seo_engine', (int) $e['object_id'], ''), self::priorOrNull($e));
            $extra['seo_fields_changed'] = array_keys((array) ($diff['fields'] ?? []));
        }
        return $extra + [
            'id'          => (int) $e['id'],
            'kind'        => (string) $e['kind'],
            'object_id'   => (int) $e['object_id'],
            'key'         => (string) $e['okey'],
            'label'       => (string) $e['label'],
            'existed'     => (int) $e['had_prior'] === 1,
            'restorable'  => (int) $e['restorable'] === 1,
            'unchanged_since_run' => $matches,
            'restored'    => !empty($e['restored_at']),
            'route'       => (string) ($e['route'] ?? ''),
            'at'          => (string) $e['created_at'],
        ];
    }
}
