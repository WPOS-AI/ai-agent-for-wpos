<?php
/**
 * The V3 writer (02 §3.5): the only code that saves element trees.
 *
 *  1. re-resolve the document and its draft state; el_draft_stale unless draft says what to do
 *  2. locks (Locks) and base_hash (el_conflict with the current hash and a bounded diff)
 *  3. per-document mutex (Mutex)
 *  4. apply the in-memory edit ($mutate) and validate: unknown types, nesting,
 *     duplicate ids, unknown nodes (drop_unknown), new/changed V4 nodes (AtomicValidator),
 *     settings warnings (SettingsCheck), node limit (Limits)
 *  5. save: Document_Mutator::save_as_draft( $document, $tree, true ) on 4.3+,
 *     get_autosave( 0, true )->save() on older Elementor, $document->save() for
 *     target live; settings merged and saved on the same target. Never update_post_meta.
 *  6. after a draft save: draft newer than main (same-second fix) and _wpos_el_draft
 *  7. Editor_Sync_State::set_mcp_mutation( $post_id ) when available
 *  8. CSS (Css)
 *  9. re-read, new base_hash, result
 *
 * Readings of points the spec leaves open (reported to the coordinator):
 * - Locks are checked before the mutex (04 §7 reads no state the mutex
 *   protects); the document is re-resolved under the mutex, so the draft
 *   state, base_hash and tree the edit sees are the ones that get saved.
 * - `force` skips the base_hash comparison (el_conflict hint, EL-PUSH "force
 *   overwrites") and locks; it never overrides el_draft_stale or el_draft_exists.
 * - `draft` only matters while the draft is stale (contract text). `adopt`
 *   makes the stale autosave a live draft again (its modified date moves past
 *   the main post's) and edits it; `reset` holds it aside (holdStaleDraft), so
 *   Elementor's get_autosave( 0, true ) creates a fresh copy of live, and
 *   deletes it only once that draft is saved: a refusal puts it back.
 * - The undo ledger records the draft before every change the writer makes
 *   without a WordPress hook (the direct post_modified updates of ensureNewer,
 *   the hold-aside of reset), so a restore gives a stale draft back stale.
 * - el_conflict data (01 §5, the same keys as el_publish and el_apply's V4
 *   groups): `base_hash` is the caller's (it fills the message),
 *   `current_base_hash` the current one (retry with it), `diff`
 *   is Diff::trees( current tree, the tree this write would save ), bounded;
 *   it is left out when the edit itself fails.
 * - Emptying the draft of a published/private page whose live tree is not
 *   empty is refused (el_invalid_input): Elementor reads an autosave without
 *   elements as the live tree (core/base/document.php get_elements_data,
 *   Elementor 4.3.5), so the empty draft could not be stored. Discard the
 *   draft and write with target live instead.
 * - A non-Elementor post (convert) is marked built with Elementor on the
 *   document that is saved (the autosave for publish/private, so the live
 *   page keeps rendering its post content until el_publish). Converting is a
 *   change even when the tree equals the stored one (a post with no content,
 *   or a resumed earlier layout), so it is saved with an undo entry.
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Concurrency\Locks;
use WPOS\ElementorEngine\Concurrency\Mutex;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Css;
use WPOS\ElementorEngine\Document\BaseHash;
use WPOS\ElementorEngine\Document\Diff;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Document\NodeVersions;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Limits;
use WPOS\ElementorEngine\Ops\WriteOptions;
use WPOS\ElementorEngine\Result;
use WPOS\ElementorEngine\Verify;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Writer
{
    /** Ids the engine accepts (01 §2); same rule as Tree and Push. */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** Elementor 4.3+ core/utils/document/document-mutator.php (Elementor 4.3.5). */
    private const MUTATOR_CLASS = '\\Elementor\\Core\\Utils\\Document\\Document_Mutator';

    /**
     * Elementor's page special settings that Page\Manager::ajax_before_save_settings
     * applies to the post being saved rather than storing them: post_status
     * (save_post_status, a publish outside el_publish), post_excerpt, menu_order,
     * comment_status (wp_update_post) and post_featured_image (set_post_thumbnail,
     * which on an autosave id goes through update_post_meta and so reaches the
     * live parent) (core/settings/page/manager.php:99-160, 333-360,
     * get_special_settings_names, Elementor 4.3.5). No writer saves them (04 §3,
     * 03 §4.4 rules 3 and 7). post_title and template are not here: el_settings
     * writes them to the draft on purpose; nor is `id`, which Elementor strips
     * unapplied and el_settings sends to save an emptied settings object (Settings::toSave).
     */
    public const POST_FIELD_KEYS = ['post_status', 'post_excerpt', 'post_featured_image', 'menu_order', 'comment_status'];

    /** Elementor 4.3+ modules/mcp/utils/editor-sync-state.php (Elementor 4.3.5). */
    private const SYNC_CLASS = '\\Elementor\\Modules\\Mcp\\Utils\\Editor_Sync_State';

    /** Elementor Pro's global widget template document (elementor-pro/modules/global-widget/documents/widget.php, Pro 4.3.2). */
    private const GLOBAL_WIDGET_DOCUMENT = 'ElementorPro\\Modules\\GlobalWidget\\Documents\\Widget';

    /** Module::WIDGET_TYPE_META_KEY (elementor-pro/modules/global-widget/module.php:25, Pro 4.3.2). */
    private const GLOBAL_WIDGET_TYPE_META = '_elementor_template_widget_type';

    /** WPOS undo ledger (src/Undo/UndoRecorder.php), read for the run id only. */
    private const UNDO_RECORDER = '\\WPOS\\Undo\\UndoRecorder';

    /** @var (\Closure(): ?string)|null */
    private ?\Closure $runId;

    /** @var \Closure(string): array<string,string> widget type => [control => dynamic default tag text] */
    private \Closure $dynamicDefaults;

    /** @var array<string,array<string,string>> dynamicDefaultsOf() per widget type, for this writer */
    private array $dynamicDefaultsCache = [];

    /**
     * @param (\Closure(): ?string)|null $runId the current undo run id; default UndoRecorder::currentRunId()
     * @param (\Closure(string): array<string,string>)|null $dynamicDefaults a widget type's dynamic defaults;
     *        default dynamicDefaultsOf() (Elementor's registered controls)
     */
    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly BaseHash $hash = new BaseHash(),
        private readonly Locks $locks = new Locks(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly Css $css = new Css(),
        private readonly Verify $verifier = new Verify(),
        private readonly Tree $tree = new Tree(),
        private readonly Nesting $nesting = new Nesting(),
        private readonly NodeVersions $versions = new NodeVersions(),
        private readonly AtomicValidator $atomic = new AtomicValidator(),
        private readonly SettingsCheck $settings = new SettingsCheck(),
        private readonly Limits $limits = new Limits(),
        private readonly Diff $diff = new Diff(),
        ?\Closure $runId = null,
        ?\Closure $dynamicDefaults = null,
    ) {
        $this->runId = $runId;
        $this->dynamicDefaults = $dynamicDefaults ?? fn (string $type): array => $this->dynamicDefaultsOf($type);
    }

    /**
     * Run one write: steps 1-9 around $mutate.
     *
     * $mutate receives the current tree and page settings of the write target,
     * and as third argument the DocumentRef they were read from (the stale
     * autosave for draft "adopt"),
     * and returns ['tree' => list, 'settings' => array|null (null = unchanged),
     * 'ops' => op rows, 'refs' => ref map, 'warnings' => rows, 'changed' => bool].
     * It may throw EngineError to refuse; nothing is saved then.
     *
     * - `settings` is the whole new page-settings object (the current one with
     *   the patch applied, mergeSettings()); a null value left in it deletes
     *   the key. null = settings unchanged.
     * - `ops` rows report outcome "saved"; the writer turns them into
     *   "dry_run" or "noop" when nothing is saved.
     * - `changed` false (or a tree and settings canonically equal to the
     *   current ones) is outcome noop: nothing is saved.
     *
     * While a publish/private document is written through its draft, nothing
     * may write the main post's `_wp_page_template` (liveTemplateGuarded()).
     *
     * The fourth argument of $mutate is `$beforeElementorSave`: a $mutate that
     * calls Elementor code which saves the document on its own (el_build
     * format=xml, build-composition) MUST call it right before that call. It
     * runs what has to happen before any save (02 §3.4 "Unknown nodes are
     * handled before any save", 01 §4.3): el_unknown_node for unknown nodes
     * of the current tree (unless drop_unknown), and for draft "adopt" the
     * stale autosave is made newer than the main post, so Elementor's
     * get_autosave( 0, true ) finds it instead of overwriting it with a copy of
     * live (core/base/document.php:611-644, includes/utils.php get_post_autosave,
     * Elementor 4.3.5). It returns a callable to run when the Elementor call
     * failed: it undoes the adopt step when Elementor saved nothing.
     *
     * The page settings $mutate returns may not hold Elementor's post-field
     * special settings (POST_FIELD_KEYS): Document::save() would apply them to
     * the post (post_status publishes outside el_publish, 04 §3).
     *
     * @param callable(list<array<string,mixed>>, array<string,mixed>, DocumentRef, callable(): callable(): void): array<string,mixed> $mutate
     * @return array<string,mixed> a Result::write() array
     * @throws EngineError
     *
     * @see spec/elementor-engine/02-drivers.md §3.5
     */
    public function write(DocumentRef $doc, WriteOptions $opts, callable $mutate, bool $replacesTree = false): array
    {
        self::assertElementor();
        $postId = $doc->postId;
        $allowNonElementor = !$doc->isElementor;

        try {
            // Step 2 (locks): another user's post lock or unsaved editor work (04 §7).
            $this->locks->check($postId, $opts->force);

            // Step 3: everything from reading the source to finishing the save (04 §8).
            $out = $this->mutex->withLock($postId, function () use ($postId, $opts, $mutate, $allowNonElementor, $replacesTree): array {
                return $this->locked($postId, $opts, $mutate, $allowNonElementor, $replacesTree);
            });
        } catch (EngineError $e) {
            throw self::withPostId($e, $postId);
        }

        // Verification never fails a write (04 §6); it runs after the mutex.
        if ($opts->verify && $out['outcome'] === 'saved' && $out['ref'] instanceof DocumentRef) {
            try {
                $verify = $this->verifier->verify($out['ref']);
                $out['verify'] = $verify;
                $out['warnings'] = array_merge($out['warnings'], $this->verifier->warnings($verify));
            } catch (EngineError $e) {
                if (!$e->isNotImplemented()) {
                    throw $e;
                }
            }
        }

        return Result::write(
            $out['outcome'],
            $postId,
            $out['source'],
            $out['base_hash'],
            $out['ops'],
            $out['refs'],
            $out['warnings'],
            $this->currentRunId(),
            $out['verify'] ?? null,
            $out['edit_url'],
        );
    }

    /**
     * Validate a candidate tree before saving (step 4): registered types,
     * elType consistency, nesting, duplicate ids, unknown nodes, new/changed
     * V4 nodes. Returns settings warnings.
     *
     * Only new and changed nodes (Tree::changedIds; nodes without an id count
     * as new) are checked for types, V4 validity and settings; nesting is
     * checked where a node is new, changed, moved to another parent, or its
     * parent's type changed. Unknown nodes (01 §3) anywhere in $after refuse
     * the write unless drop_unknown; `dropped` then lists every id Elementor
     * drops with them (their subtrees included).
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return array{warnings:list<array<string,mixed>>,dropped:list<string>}
     * @throws EngineError el_unknown_type, el_bad_node, el_bad_nesting, el_duplicate_id, el_unknown_node, el_v4_invalid, el_too_large
     */
    public function validate(array $before, array $after, WriteOptions $opts): array
    {
        return $this->check(array_values($before), array_values($after), $opts, [])['report'];
    }

    /**
     * Save $tree (and $settings when not null) on the target (step 5-8).
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed>|null $settings merged page settings, or null when unchanged
     * @return DocumentRef the document after the save (source may change from live to draft)
     */
    public function save(DocumentRef $doc, array $tree, ?array $settings, WriteOptions $opts): DocumentRef
    {
        self::assertElementor();
        $postId = $doc->postId;
        $tree = array_values($tree);
        if ($settings !== null) {
            $settings = self::withoutNulls($settings);
        }
        if ($opts->live() && $doc->hasDraft) {
            // 03 §4.2: refused with a live draft, force or not.
            throw new EngineError(ErrorCodes::EL_DRAFT_EXISTS, ['post_id' => $postId]);
        }
        $document = $this->elementorDocument($postId);
        $holdsV4 = $this->holdsV4($tree);
        // A settings-only change does not re-save the elements: Document::save() would
        // normalise every node (get_elements_raw_data, core/base/document.php:1074, Elementor 4.3.5).
        $elements = $settings === null || !$doc->isElementor
            || $this->documents->corruption($doc) !== null
            || $this->hash->canonicalJson($tree) !== $this->hash->canonicalJson($this->documents->elements($doc))
            ? $tree : null;

        if ($opts->live()) {
            if (!$doc->isElementor) {
                $this->markBuiltWithElementor($document, $postId);
            }
            $this->saveLive($document, $postId, $elements, $settings);
            $savedId = $postId;
        } else {
            $savedId = $this->saveAuto($document, $doc, $elements, $settings);
        }

        if ($savedId !== $postId) {
            // Step 6 (01 §4.3, §4.2): the draft is newer than the main post, and marked as ours.
            $this->ensureNewer($savedId, $postId);
            // update_metadata on the autosave id: update_post_meta would redirect to the parent (04 §5).
            update_metadata('post', $savedId, DocumentResolver::DRAFT_META, self::draftMarker($this->currentRunId(), time()));
        }

        // Step 7: an open Elementor editor learns the document changed
        // (Editor_Sync_State::set_mcp_mutation, modules/mcp/utils/editor-sync-state.php:109, Elementor 4.3.5).
        if (class_exists(self::SYNC_CLASS) && method_exists(self::SYNC_CLASS, 'set_mcp_mutation')) {
            call_user_func([self::SYNC_CLASS, 'set_mcp_mutation'], $postId);
        }

        // Step 8 (04 §5): per-document cache and atomic styles; never the site-wide cache.
        $this->css->afterSave($savedId, $holdsV4, true);

        return $this->documents->resolve($postId, DocumentResolver::INTENT_WRITE, 'auto', true);
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * Run $fn while nothing may write the main post's `_wp_page_template`.
     *
     * Saving an autosave runs wp_update_post() on it: DB::save_plain_text
     * (includes/db.php:233, from Document::save_elements, core/base/document.php:1401)
     * and Page\Manager::ajax_before_save_settings (core/settings/page/manager.php:130),
     * Elementor 4.3.5. wp_update_post reads the post with get_post( ARRAY_A ), whose
     * WP_Post::to_array() adds `page_template`; wp_insert_post checks it against the
     * templates of post type "revision" (none) and writes "default" with
     * update_post_meta(), which WordPress redirects from a revision to its parent
     * (wp-includes/post.php wp_insert_post / update_post_meta, WordPress 6.x). So every
     * draft save would reset the live page's template (seen on wpos-el-s3).
     * update_post_metadata / add_post_metadata short-circuit that write; the
     * autosave's own template (update_metadata on the revision id) is untouched.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function liveTemplateGuarded(int $postId, callable $fn)
    {
        if (!function_exists('add_filter') || !function_exists('remove_filter')) {
            return $fn();
        }
        $guard = static function ($check, $objectId = null, $metaKey = null) use ($postId) {
            return (int) $objectId === $postId && $metaKey === '_wp_page_template' ? true : $check;
        };
        add_filter('update_post_metadata', $guard, 10, 3);
        add_filter('add_post_metadata', $guard, 10, 3);
        try {
            return $fn();
        } finally {
            remove_filter('update_post_metadata', $guard, 10);
            remove_filter('add_post_metadata', $guard, 10);
        }
    }

    /**
     * Page settings with a patch applied: top-level keys set, null deletes
     * (02 §3.5). Values are never coerced.
     *
     * @param array<string,mixed> $current
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function mergeSettings(array $current, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } else {
                $current[$key] = $value;
            }
        }
        return $current;
    }

    /**
     * The value of _wpos_el_draft (01 §4.2): {run_id, at} (at in ISO 8601 UTC).
     *
     * @return array{run_id:?string,at:string}
     */
    public static function draftMarker(?string $runId, int $now): array
    {
        return ['run_id' => $runId !== null && $runId !== '' ? $runId : null, 'at' => gmdate('Y-m-d\TH:i:s\Z', $now)];
    }

    /**
     * The post_modified_gmt an autosave needs to be a live draft (01 §4.3:
     * Elementor's strict `>` at one-second resolution), or null when it
     * already is newer than the main post. Dates are 'Y-m-d H:i:s' UTC.
     */
    public static function newerThan(string $autosaveGmt, string $mainGmt): ?string
    {
        if (DocumentResolver::isLiveDraft($autosaveGmt, $mainGmt)) {
            return null;
        }
        $main = strtotime($mainGmt . ' UTC');
        if ($main === false) {
            return gmdate('Y-m-d H:i:s');
        }
        return gmdate('Y-m-d H:i:s', $main + 1);
    }

    /**
     * Op rows of a write that saved nothing: "saved" rows become $outcome
     * (dry_run or noop); other outcomes are kept.
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     */
    public static function opsAs(array $ops, string $outcome): array
    {
        $out = [];
        foreach ($ops as $row) {
            if (is_array($row) && ($row['outcome'] ?? null) === 'saved') {
                $row['outcome'] = $outcome;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * $e with the document's post_id added to its data when its message
     * needs one and the thrower could not know it (Tree is pure and sets only
     * the element id; WORKPLAN hand-off EL-WRITER / EL-APPLY).
     */
    public static function withPostId(EngineError $e, int $postId): EngineError
    {
        $data = $e->data();
        if (array_key_exists('post_id', $data)) {
            return $e;
        }
        $def = ErrorCodes::ALL[$e->errorCode()] ?? null;
        if ($def === null || strpos((string) $def['message'], '{post_id}') === false) {
            return $e;
        }
        return new EngineError($e->errorCode(), $data + ['post_id' => $postId], null, $e);
    }

    /**
     * Why a node's elType / widgetType cannot be saved as given, or null when
     * the shape is consistent (03 §4.1 el_bad_node, el_unknown_type).
     * $registered answers NodeVersions::isRegistered.
     *
     * @param array<string,mixed> $node
     * @param callable(string, ?string): bool $registered
     * @return array{code:string,data:array<string,mixed>}|null
     */
    public static function typeProblem(array $node, callable $registered): ?array
    {
        $elType = $node['elType'] ?? null;
        $widgetType = $node['widgetType'] ?? null;
        if (!is_string($elType) || $elType === '') {
            return self::badNode($node, 'elType is missing');
        }
        if (array_key_exists('id', $node) && (!is_string($node['id']) || preg_match(self::ID_PATTERN, $node['id']) !== 1)) {
            return self::badNode($node, 'the id must be 1 to 64 letters, digits, "_" or "-"');
        }
        if (array_key_exists('settings', $node) && !is_array($node['settings'])) {
            return self::badNode($node, 'settings must be an object');
        }
        if (array_key_exists('elements', $node) && (!is_array($node['elements']) || ($node['elements'] !== [] && !array_is_list($node['elements'])))) {
            return self::badNode($node, 'elements must be a list of nodes');
        }
        if ($elType === 'widget') {
            if (!is_string($widgetType) || $widgetType === '') {
                return self::badNode($node, 'elType "widget" needs a widgetType');
            }
            if ($registered('widget', $widgetType)) {
                return null;
            }
            if ($widgetType !== 'widget' && $registered($widgetType, null)) {
                return self::badNode($node, "\"{$widgetType}\" is an element type, not a widget: use elType \"{$widgetType}\" without widgetType");
            }
            return ['code' => ErrorCodes::EL_UNKNOWN_TYPE, 'data' => ['type' => $widgetType]];
        }
        if ($widgetType !== null) {
            return self::badNode($node, "widgetType is only used with elType \"widget\" (elType is \"{$elType}\")");
        }
        if ($registered($elType, null)) {
            return null;
        }
        if ($registered('widget', $elType)) {
            return self::badNode($node, "\"{$elType}\" is a widget: use elType \"widget\" with widgetType \"{$elType}\"");
        }
        return ['code' => ErrorCodes::EL_UNKNOWN_TYPE, 'data' => ['type' => $elType]];
    }

    /**
     * Throw the first type problem (typeProblem) among new nodes at any depth, as check() does; used
     * where an insert failed nesting, so an unregistered type is reported as el_unknown_type
     * (el_v4_unavailable for a V4 type while V4 is off) rather than the el_bad_nesting it causes
     * (types before nesting, 02 §3.2, 03 §4.1).
     *
     * @param array<mixed> $nodes
     * @param callable(string, ?string): bool $registered NodeVersions::isRegistered
     * @throws EngineError el_unknown_type, el_v4_unavailable, el_bad_node
     */
    public static function refuseTypeProblems(array $nodes, callable $registered): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $problem = self::typeProblem($node, $registered);
            if ($problem !== null) {
                if ($problem['code'] === ErrorCodes::EL_UNKNOWN_TYPE && self::looksAtomic($node)) {
                    (new AtomicValidator())->problems($node); // throws el_v4_unavailable while V4 is off
                }
                throw new EngineError($problem['code'], $problem['data']);
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::refuseTypeProblems($node['elements'], $registered);
            }
        }
    }

    /**
     * Whether a node names an atomic (V4) type by Elementor's naming (`e-`
     * prefix: e-flexbox, e-div-block, e-heading, ...; modules/atomic-widgets,
     * Elementor 4.3.5). Used only to tell el_v4_unavailable from
     * el_unknown_type for a type that is not registered.
     *
     * @param array<string,mixed> $node
     */
    public static function looksAtomic(array $node): bool
    {
        $type = ($node['elType'] ?? null) === 'widget' ? ($node['widgetType'] ?? null) : ($node['elType'] ?? null);
        return is_string($type) && strpos($type, 'e-') === 0;
    }

    /**
     * Ids that appear more than once, in document order of their second use.
     *
     * @param list<array<string,mixed>> $tree
     * @return list<string>
     */
    public static function duplicateIds(array $tree): array
    {
        $seen = [];
        $dupes = [];
        self::walk($tree, null, static function (array $node) use (&$seen, &$dupes): void {
            $id = $node['id'] ?? null;
            if (!is_string($id) || $id === '') {
                return;
            }
            if (isset($seen['i' . $id]) && !in_array($id, $dupes, true)) {
                $dupes[] = $id;
            }
            $seen['i' . $id] = true;
        });
        return $dupes;
    }

    /**
     * Unknown nodes of $tree (01 §3, 03 §4.1): without drop_unknown any of
     * them refuses the write with el_unknown_node; with it, $tree without
     * them and every id dropped with them (subtrees included), which is what
     * Elementor's Document::save() drops. Used by the writer's check and,
     * before any save, by the paths where Elementor itself saves the whole
     * tree (manage-elements, build-composition; 02 §3.4).
     *
     * @param list<array<string,mixed>> $tree
     * @return array{tree:list<array<string,mixed>>,dropped:list<string>}
     * @throws EngineError el_unknown_node
     */
    public static function unknownNodes(array $tree, bool $dropUnknown, NodeVersions $versions): array
    {
        $unknown = self::without($tree, static fn (array $node): bool => $versions->classify($node) === NodeVersions::UNKNOWN);
        if ($unknown['count'] === 0) {
            return ['tree' => array_values($tree), 'dropped' => []];
        }
        if (!$dropUnknown) {
            $all = $versions->unknownIds($tree);
            $ids = array_values(array_filter($all, static fn (string $id): bool => $id !== ''));
            $data = ['ids' => $ids !== [] ? $ids : ['(without id)']];
            if (count($all) > count($ids)) {
                $data['without_id'] = count($all) - count($ids);
            }
            throw new EngineError(ErrorCodes::EL_UNKNOWN_NODE, $data);
        }
        return ['tree' => $unknown['tree'], 'dropped' => $unknown['dropped']];
    }

    /**
     * Refuse page settings that set one of Elementor's post-field special
     * settings (POST_FIELD_KEYS) the current settings do not hold with the
     * same value. Elementor never stores them in _elementor_page_settings
     * (core/settings/base/manager.php save_settings strips the special
     * settings, Elementor 1.6-4.3.5), so in practice any of them is refused.
     *
     * @param array<string,mixed> $settings the page settings the write would save
     * @param array<string,mixed> $current the page settings now
     * @throws EngineError el_invalid_input
     */
    public static function refusePostFieldSettings(array $settings, array $current = []): void
    {
        foreach (self::POST_FIELD_KEYS as $key) {
            if (!array_key_exists($key, $settings) || $settings[$key] === null) {
                continue;
            }
            if (array_key_exists($key, $current) && $current[$key] === $settings[$key]) {
                continue;
            }
            $where = $key === 'post_status' ? 'publish with el_publish' : 'it is a post field, not a page setting';
            throw EngineError::invalidInput(
                "settings.{$key} is one of Elementor's special settings, which Document::save() applies to the post itself, bypassing the draft ({$where})",
                ['key' => $key, 'path' => 'settings.' . $key]
            );
        }
    }

    /**
     * $tree without the nodes $drop selects (with their subtrees), and the
     * ids removed at any depth.
     *
     * @param list<array<string,mixed>> $tree
     * @param callable(array<string,mixed>): bool $drop
     * @return array{tree:list<array<string,mixed>>,dropped:list<string>,count:int}
     */
    public static function without(array $tree, callable $drop): array
    {
        $dropped = [];
        $count = 0;
        $kept = self::prune(array_values($tree), $drop, $dropped, $count);
        return ['tree' => $kept, 'dropped' => $dropped, 'count' => $count];
    }

    // ------------------------------------------------------------------

    /**
     * Steps 1 and 2 (base_hash), 4-9 under the mutex.
     *
     * @return array<string,mixed>
     */
    private function locked(int $postId, WriteOptions $opts, callable $mutate, bool $allowNonElementor, bool $replacesTree = false): array
    {
        // Step 1: re-resolve under the mutex (01 §4).
        $fresh = $this->documents->resolve($postId, DocumentResolver::INTENT_WRITE, 'auto', $allowNonElementor);
        $run = fn (): array => $this->lockedOn($fresh, $postId, $opts, $mutate, $allowNonElementor, $replacesTree);

        // A draft save (V3 here, or Elementor's own inside $mutate, e.g. build-composition)
        // must leave the live template alone.
        return !$opts->live() && $fresh->editsInDraft() ? self::liveTemplateGuarded($postId, $run) : $run();
    }

    /** @return array<string,mixed> */
    private function lockedOn(DocumentRef $fresh, int $postId, WriteOptions $opts, callable $mutate, bool $allowNonElementor, bool $replacesTree = false): array
    {
        $live = $opts->live();

        if ($live && $fresh->hasDraft) {
            throw new EngineError(ErrorCodes::EL_DRAFT_EXISTS, ['post_id' => $postId]);
        }
        $stale = $fresh->staleDraft && $fresh->autosaveId !== null;
        if ($stale && $opts->draft === null) {
            throw new EngineError(ErrorCodes::EL_DRAFT_STALE, ['post_id' => $postId]);
        }

        $warnings = [];
        $base = $fresh;
        $adopt = !$live && $stale && $opts->draft === WriteOptions::DRAFT_ADOPT;
        $reset = !$live && $stale && $opts->draft === WriteOptions::DRAFT_RESET;
        if ($adopt) {
            // Keep editing the stale draft (01 §4.3): its elements and settings are the base.
            $base = self::asDraft($fresh, (int) $fresh->autosaveId);
        }
        if (!$live && $fresh->editsInDraft() && !$fresh->draftIsOurs && ($fresh->hasDraft || $adopt)) {
            $warnings[] = Result::warning(ErrorCodes::EL_DRAFT_ADOPTED);
        }

        // Corrupt stored element data refuses every write (el_corrupt_data, 01 §1) except a forced
        // whole-tree replace (el_push force: true, 03 §3), which reads it as empty and must save.
        $overCorrupt = $replacesTree && $opts->force && $this->documents->corruption($base) !== null;
        $currentTree = $this->documents->elements($base, $overCorrupt);
        $currentSettings = $this->documents->pageSettings($base);

        // Step 2 (base_hash, 01 §5): against the source the caller read (live while the draft is stale).
        $conflictWith = null;
        if ($opts->baseHash !== null && !$opts->force) {
            $current = $this->documents->baseHash($fresh);
            if (!hash_equals($current, $opts->baseHash)) {
                $conflictWith = $current;
            }
        }

        // draft "reset": the stale autosave held aside until the replacement is saved (holdStaleDraft).
        $held = null;

        // What a $mutate that saves through Elementor itself (build-composition) runs first.
        $beforeElementorSave = function () use ($currentTree, $opts, $adopt, $reset, $fresh, $postId, &$held): \Closure {
            self::unknownNodes($currentTree, $opts->dropUnknown, $this->versions);
            if ($opts->dryRun || (!$adopt && !$reset)) {
                return static function (): void {
                };
            }
            if ($reset) {
                $held ??= $this->holdStaleDraft($postId, (int) $fresh->autosaveId);
                return $held['restore'];
            }
            return $this->adoptBeforeElementor((int) $fresh->autosaveId, $postId);
        };

        // Steps 4-5. Under draft "reset" the stale autosave is held aside ($held) until the
        // replacement is saved; a refusal or a result that saves nothing puts it back (03 §4.1).
        try {
            // Step 4: the edit in memory.
            try {
                $plan = self::plan($mutate($currentTree, $currentSettings, $base, $beforeElementorSave));
                if ($plan['settings'] !== null) {
                    self::refusePostFieldSettings($plan['settings'], $currentSettings);
                }
            } catch (EngineError $e) {
                if ($conflictWith !== null) {
                    throw $this->conflict($postId, $opts->baseHash, $conflictWith, $currentTree, null);
                }
                throw $e;
            }
            if ($conflictWith !== null) {
                throw $this->conflict($postId, $opts->baseHash, $conflictWith, $currentTree, $plan['tree']);
            }

            $tree = self::seedDynamicDefaults($currentTree, $this->mintMissingIds($plan['tree']), $this->dynamicDefaults);
            $settings = $plan['settings'] !== null ? self::withoutNulls($plan['settings']) : null;
            if ($settings !== null && $this->hash->canonicalJson($settings) === $this->hash->canonicalJson($currentSettings)) {
                $settings = null;
            }

            $checked = $this->check($currentTree, $tree, $opts, self::opIndexById($plan['ops']), $this->globalWidgetType($fresh, $currentTree));
            $tree = $checked['tree'];
            $warnings = array_merge($warnings, $plan['warnings'], $checked['report']['warnings']);
            $dropped = $checked['report']['dropped'];

            $treeChanged = $this->hash->canonicalJson($tree) !== $this->hash->canonicalJson($currentTree);
            // Converting a non-Elementor document is a change even when the converted or resumed
            // tree equals the stored one (03 §2): marking the post built with Elementor is the
            // change, as Elementor's editor marks it on open (core/editor/editor.php:112, Elementor
            // 4.3.5) and convert_to_elementor saves an empty tree (Elementor 3.0-4.3.5).
            // A forced replace over corrupt data is a change even when the plan sees none (the
            // corrupt bytes read as [], so pushing [] looks equal): the bytes must be replaced.
            $changed = $overCorrupt
                || ($plan['changed'] && ($treeChanged || $settings !== null || $dropped !== [] || !$fresh->isElementor));

            if ($dropped !== []) {
                $warnings[] = Result::warning(ErrorCodes::EL_UNKNOWN_DROPPED, ['ids' => $dropped]);
            }

            // Corrupt live data counts as elements here: an empty draft would fall back to it (01 §1, §4.3).
            $editsDraft = !$live && $fresh->editsInDraft();
            if ($changed && $editsDraft && $tree === [] && ($this->documents->corruption(self::asLive($fresh)) !== null || $this->documents->elements(self::asLive($fresh)) !== [])) {
                throw EngineError::invalidInput(
                    'the draft of a published or private document cannot be emptied: Elementor shows the live elements for a draft without elements. Discard the draft (el_discard) and write with target "live", or keep at least one element',
                    ['post_id' => $postId],
                );
            }

            if ($live && $changed) {
                $warnings[] = Result::warning(ErrorCodes::EL_WROTE_LIVE);
            }

            if (!$changed || $opts->dryRun) {
                if ($held !== null) {
                    // Nothing is saved: the stale draft stays the user's draft (03 §4.1).
                    $held['restore']();
                    $held = null;
                }
                $outcome = $changed ? 'dry_run' : 'noop';
                return [
                    'outcome' => $outcome,
                    'source' => $fresh->source,
                    'base_hash' => $this->documents->baseHash($fresh),
                    'ops' => self::opsAs($plan['ops'], $outcome),
                    'refs' => $plan['refs'],
                    'warnings' => $warnings,
                    'edit_url' => $fresh->editUrl,
                    'ref' => $fresh,
                ];
            }

            // A stale draft is made live again (adopt) or replaced by a copy of live (reset) before
            // the save. reset holds the stale autosave aside and deletes it only after the save, so
            // an Elementor refusal leaves it as it was (the catch below restores it, 03 §4.1).
            if ($adopt) {
                $this->ensureNewer((int) $fresh->autosaveId, $postId);
            } elseif ($reset) {
                $held ??= $this->holdStaleDraft($postId, (int) $fresh->autosaveId);
            }
            $saveRef = $adopt || $reset ? $this->documents->resolve($postId, DocumentResolver::INTENT_WRITE, 'auto', $allowNonElementor) : $fresh;

            $after = $this->save($saveRef, $tree, $settings, $opts);
            if ($held !== null) {
                $held['commit']();
                $held = null;
            }

            return [
                'outcome' => 'saved',
                'source' => $after->source,
                'base_hash' => $this->documents->baseHash($after),
                'ops' => $plan['ops'],
                'refs' => $plan['refs'],
                'warnings' => $warnings,
                'edit_url' => $after->editUrl ?? $fresh->editUrl,
                'ref' => $after,
            ];
        } catch (\Throwable $e) {
            if ($held !== null) {
                $held['restore']();
            }
            throw $e;
        }
    }

    /**
     * The validation of step 4 over the whole candidate tree; returns the tree
     * to save (unknown nodes dropped, HTML filtered) and the report.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @param array<string,int> $opIds 'i'.element id => op index (warnings' `i`)
     * @param string|null $globalWidget the widget type of a Pro global widget template being written
     *        (globalWidgetType()), null for every other document
     * @return array{tree:list<array<string,mixed>>,report:array{warnings:list<array<string,mixed>>,dropped:list<string>}}
     */
    private function check(array $before, array $after, WriteOptions $opts, array $opIds, ?string $globalWidget = null): array
    {
        $this->limits->checkNodes($this->tree->count($after));

        $changed = [];
        foreach ($this->tree->changedIds($before, $after) as $id) {
            $changed['i' . $id] = true;
        }
        $isChanged = static function (array $node) use ($changed): bool {
            $id = $node['id'] ?? null;
            return !is_string($id) || $id === '' || isset($changed['i' . $id]);
        };

        // Types and shapes of new and changed nodes (03 §4.1 el_bad_node, el_unknown_type,
        // el_v4_unavailable), before the unknown-node and nesting checks (02 §3.2).
        $registered = fn (string $elType, ?string $widgetType): bool => $this->versions->isRegistered($elType, $widgetType);
        $classes = [];
        $firstError = null;
        self::walk($after, null, function (array $node) use ($isChanged, $registered, &$classes, &$firstError): void {
            if ($firstError !== null || !$isChanged($node)) {
                return;
            }
            $problem = self::typeProblem($node, $registered);
            if ($problem !== null) {
                if ($problem['code'] === ErrorCodes::EL_UNKNOWN_TYPE && self::looksAtomic($node)) {
                    // A V4 type on a site where V4 is off is el_v4_unavailable (03 §4.1);
                    // AtomicValidator::problems throws it then.
                    $this->atomic->problems($node);
                }
                $firstError = new EngineError($problem['code'], $problem['data']);
                return;
            }
            $class = $this->versions->classify($node);
            if ($class === NodeVersions::UNKNOWN) {
                $firstError = new EngineError(ErrorCodes::EL_BAD_NODE, self::badNode($node, 'Elementor could not load this element')['data']);
                return;
            }
            $classes[] = [$node, $class];
        });
        if ($firstError !== null) {
            throw $firstError;
        }

        // Unknown nodes already in the document (01 §3): refused, or dropped with drop_unknown.
        // (A new or changed node Elementor cannot load was refused above as el_bad_node.)
        $unknown = self::unknownNodes($after, $opts->dropUnknown, $this->versions);
        $after = $unknown['tree'];
        $dropped = $unknown['dropped'];

        $dupes = self::duplicateIds($after);
        if ($dupes !== []) {
            throw new EngineError(ErrorCodes::EL_DUPLICATE_ID, ['id' => $dupes[0], 'ids' => $dupes]);
        }

        if ($globalWidget !== null) {
            self::checkGlobalWidgetRoot($after, $globalWidget);
        }
        $this->checkNesting($before, $after, $isChanged, $globalWidget !== null);

        // New and changed V4 nodes through Elementor's parsers (02 §3.4).
        foreach ($classes as [$node, $class]) {
            if ($class === 4) {
                $this->atomic->validate($node);
            }
        }

        // Settings warnings for new and changed V3 nodes; values are kept as given (02 §3.3).
        $warnings = [];
        $filtered = [];
        foreach ($classes as [$node, $class]) {
            if ($class !== 3) {
                continue;
            }
            $id = is_string($node['id'] ?? null) ? $node['id'] : '';
            $i = $id !== '' && isset($opIds['i' . $id]) ? $opIds['i' . $id] : null;
            $warnings = array_merge($warnings, (array) $this->optional(fn () => $this->settings->check($node, $i), []));
            $html = $this->optional(fn () => $this->settings->filterHtml($node, $i), null);
            if (is_array($html) && isset($html['node']) && is_array($html['node'])) {
                $warnings = array_merge($warnings, (array) ($html['warnings'] ?? []));
                if ($id !== '' && $html['node'] !== $node) {
                    $filtered['i' . $id] = $html['node'];
                }
            }
        }
        if ($filtered !== []) {
            $after = self::replaceOwn($after, $filtered);
        }

        return ['tree' => $after, 'report' => ['warnings' => array_values($warnings), 'dropped' => $dropped]];
    }

    /**
     * Nesting (02 §3.2) where it can have changed: a node that is new,
     * changed, under another parent than before, or under a parent whose type
     * changed. Inner sections and columns are judged by position, as
     * Nesting::checkTree does.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @param callable(array<string,mixed>): bool $isChanged
     */
    private function checkNesting(array $before, array $after, callable $isChanged, bool $widgetRoot = false): void
    {
        $was = [];
        self::walk($before, null, static function (array $node, ?array $parent) use (&$was): void {
            $id = $node['id'] ?? null;
            if (is_string($id) && $id !== '' && !isset($was['i' . $id])) {
                $was['i' . $id] = ['parent' => is_array($parent) ? (string) ($parent['id'] ?? '') : null, 'type' => self::typeKey($node)];
            }
        });
        if (!$widgetRoot) {
            $this->nestLevel(null, $after, $was, $isChanged);
            return;
        }
        // A global widget template's root is its one widget (checkGlobalWidgetRoot): only what
        // sits below it is judged by the usual rules (a widget takes no children).
        foreach ($after as $root) {
            $kids = is_array($root) && is_array($root['elements'] ?? null) ? array_values($root['elements']) : [];
            if ($kids !== []) {
                $self = $root;
                unset($self['elements']);
                $this->nestLevel($self, $kids, $was, $isChanged);
            }
        }
    }

    /**
     * The root of an Elementor Pro global widget template (document type `widget`) is exactly one
     * widget of the template's type: Pro renders every instance from the template's first element
     * (Global_Widget::get_template_widget_type() / get_template_settings() read `content[0]`,
     * elementor-pro/modules/global-widget/widgets/global-widget.php:289-299, Pro 4.3.2), so a
     * container put first makes every page holding an instance fail to render, and a second root
     * element is never shown. Elementor's editor only edits a global widget in place, as that one
     * widget. Refused as el_bad_nesting (02 §3.2); an emptied template is el_invalid_input.
     *
     * @param list<array<string,mixed>> $after
     * @throws EngineError el_bad_nesting, el_invalid_input
     */
    public static function checkGlobalWidgetRoot(array $after, string $widgetType): void
    {
        if ($after === []) {
            throw EngineError::invalidInput('a global widget template cannot be emptied: every page that uses the global widget renders it from this template', ['global_widget' => $widgetType]);
        }
        foreach ($after as $i => $node) {
            $node = is_array($node) ? $node : [];
            $isWidget = ($node['elType'] ?? null) === 'widget';
            $type = $isWidget ? (string) ($node['widgetType'] ?? '') : (string) ($node['elType'] ?? '');
            if ($i === 0 && $isWidget && ($widgetType === '' || $type === $widgetType)) {
                continue;
            }
            $data = ['child' => $type !== '' ? $type : 'element', 'parent' => Nesting::ROOT_LABEL, 'global_widget' => $widgetType];
            if (is_string($node['id'] ?? null) && $node['id'] !== '') {
                $data['child_id'] = $node['id'];
            }
            $data['reason'] = $widgetType !== ''
                ? "a global widget template holds exactly one \"{$widgetType}\" widget"
                : 'a global widget template holds exactly one widget';
            throw new EngineError(ErrorCodes::EL_BAD_NESTING, $data);
        }
    }

    /**
     * The widget type of the Elementor Pro global widget template $doc is, or null when it is
     * another kind of document: Pro's `widget` document (Documents\Widget,
     * elementor-pro/modules/global-widget/documents/widget.php, registered by module.php:209,
     * Pro 4.3.2), typed by its `_elementor_template_widget_type` meta (Module::WIDGET_TYPE_META_KEY,
     * module.php:25), else by the stored root widget; "" when neither says.
     *
     * @param list<array<string,mixed>> $currentTree
     */
    private function globalWidgetType(DocumentRef $doc, array $currentTree): ?string
    {
        if ($doc->docType !== 'widget' || !class_exists(self::GLOBAL_WIDGET_DOCUMENT)) {
            return null;
        }
        $document = $this->elementorCall(static fn () => \Elementor\Plugin::$instance->documents->get($doc->postId, false));
        if (!is_a($document, self::GLOBAL_WIDGET_DOCUMENT)) {
            return null;
        }
        $type = get_post_meta($doc->postId, self::GLOBAL_WIDGET_TYPE_META, true);
        if (is_string($type) && $type !== '') {
            return $type;
        }
        $first = $currentTree[0] ?? null;

        return is_array($first) && ($first['elType'] ?? null) === 'widget' && is_string($first['widgetType'] ?? null) ? $first['widgetType'] : '';
    }

    /**
     * @param array<string,mixed>|null $parent
     * @param list<mixed> $children
     * @param array<string,array{parent:?string,type:string}> $was
     */
    private function nestLevel(?array $parent, array $children, array $was, callable $isChanged): void
    {
        $parentId = is_array($parent) ? (string) ($parent['id'] ?? '') : null;
        $parentRetyped = is_array($parent) && (!isset($was['i' . $parentId]) || $was['i' . $parentId]['type'] !== self::typeKey($parent));
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $id = is_string($child['id'] ?? null) ? $child['id'] : '';
            $prev = $id !== '' ? ($was['i' . $id] ?? null) : null;
            if ($prev === null || $isChanged($child) || $prev['parent'] !== $parentId || $parentRetyped) {
                $this->nesting->check($parent, $child);
            }
            $kids = $child['elements'] ?? [];
            if (!is_array($kids) || $kids === []) {
                continue;
            }
            $self = $child;
            $inner = Nesting::innerByPosition($parent, $child);
            if ($inner !== null) {
                $self['isInner'] = $inner;
            }
            unset($self['elements']);
            $this->nestLevel($self, array_values($kids), $was, $isChanged);
        }
    }

    /**
     * Step 5, target auto: the acting user's draft for publish/private, the
     * main post otherwise. Returns the id that was saved.
     *
     * @param list<array<string,mixed>>|null $tree null = elements unchanged (settings-only save)
     * @param array<string,mixed>|null $settings
     */
    private function saveAuto(object $document, DocumentRef $doc, ?array $tree, ?array $settings): int
    {
        $postId = $doc->postId;
        if (!$doc->isElementor && !$doc->editsInDraft()) {
            $this->markBuiltWithElementor($document, $postId);
        }

        if ($tree === null) {
            // Settings only: the same target Document_Mutator resolves, without an elements save
            // (core/utils/document/document-mutator.php:251 resolve_autosave_target uses
            // get_autosave( 0, true ), core/base/document.php:611, Elementor 3.0-4.3.5).
            $target = $document;
            if ($doc->editsInDraft()) {
                $target = $this->elementorCall(static fn () => $document->get_autosave(0, true));
                if (!is_object($target) || !method_exists($target, 'save')) {
                    throw self::abilityError('elementor_autosave_failed', 'Could not create autosave revision.');
                }
            }
        } elseif (class_exists(self::MUTATOR_CLASS) && method_exists(self::MUTATOR_CLASS, 'instance') && method_exists(self::MUTATOR_CLASS, 'save_as_draft')) {
            // Elementor 4.3+: the call the V4 abilities make, so both drivers write one draft
            // (core/utils/document/document-mutator.php:199 save_as_draft, preserve_live_status true;
            // modules/mcp/abilities/utils/document-mutation-save.php, Elementor 4.3.5). Returns the
            // document it saved (the autosave for publish/private) or a WP_Error.
            $target = $this->elementorCall(static fn () => self::saveAsDraft($document, $tree, $postId));
            if (!is_object($target) || !method_exists($target, 'save')) {
                throw self::abilityError('elementor_save_failed', 'Could not save document.');
            }
        } else {
            // Older Elementor: the same rule with Document::get_autosave( 0, true )
            // (core/base/document.php:611 get_autosave, Elementor 3.0-4.3.5).
            $target = $document;
            if ($doc->editsInDraft()) {
                $target = $this->elementorCall(static fn () => $document->get_autosave(0, true));
                if (!is_object($target) || !method_exists($target, 'save')) {
                    throw self::abilityError('elementor_autosave_failed', 'Could not create autosave revision.');
                }
            }
            $saved = $this->elementorCall(static fn () => $target->save(['elements' => $tree]));
            if ($saved === false) {
                throw self::abilityError('elementor_save_failed', 'Could not save document.');
            }
        }

        $savedId = self::documentId($target, $postId);
        if (!$doc->isElementor && $savedId !== $postId) {
            // The draft is an Elementor document; the live page keeps its post content until published.
            update_metadata('post', $savedId, DocumentResolver::EDIT_MODE_META, 'builder');
        }
        if ($settings !== null) {
            $this->saveSettings($target, $savedId, $settings);
        }

        return $savedId;
    }

    /**
     * Document_Mutator::save_as_draft( $document, $tree, true ), except that a save Elementor
     * completed is a save: the mutator reads a falsy Document::save() return as a failure
     * (core/utils/document/document-mutator.php:225-243, Elementor 4.3.5), and a document type
     * whose save() drops parent::save()'s return answers null after saving everything (Elementor
     * Pro's loop item, elementor-pro/modules/loop-builder/documents/loop.php:83-89, Pro 4.3.2).
     * Document::save() fires `elementor/document/after_save` only once the save is complete
     * (core/base/document.php:899, Elementor 4.3.5): when it fired for this document, the
     * document it fired for is the saved target and elementor_save_failed is not passed on.
     *
     * @param list<array<string,mixed>> $tree
     * @return mixed the saved Document, or Elementor's WP_Error
     */
    private static function saveAsDraft(object $document, array $tree, int $postId)
    {
        $saved = null;
        $listen = static function ($doc) use (&$saved, $postId): void {
            if (is_object($doc) && method_exists($doc, 'get_main_id') && (int) $doc->get_main_id() === $postId) {
                $saved = $doc;
            }
        };
        add_action('elementor/document/after_save', $listen, PHP_INT_MAX, 1);
        try {
            $result = call_user_func([self::MUTATOR_CLASS, 'instance'])->save_as_draft($document, $tree, true);
        } finally {
            remove_action('elementor/document/after_save', $listen, PHP_INT_MAX);
        }
        if ($result instanceof \WP_Error && $result->get_error_code() === 'elementor_save_failed' && $saved !== null) {
            return $saved;
        }

        return $result;
    }

    /**
     * Step 5, target live: one Document::save() on the main post. Saving a
     * published post's settings makes Elementor delete wp_get_post_autosave()
     * of any user (core/settings/page/manager.php:131-136, Elementor 4.3.5);
     * autosaves of this post are protected for the duration of the save.
     *
     * @param list<array<string,mixed>>|null $tree null = elements unchanged (settings-only save)
     * @param array<string,mixed>|null $settings
     */
    private function saveLive(object $document, int $postId, ?array $tree, ?array $settings): void
    {
        $data = $tree !== null ? ['elements' => $tree] : [];
        if ($settings !== null && $settings !== []) {
            $data['settings'] = $settings;
        }
        $guard = static function ($delete, $post) use ($postId) {
            if ($post instanceof \WP_Post && $post->post_type === 'revision' && (int) $post->post_parent === $postId
                && strpos((string) $post->post_name, $postId . '-autosave') === 0) {
                return false;
            }
            return $delete;
        };
        add_filter('pre_delete_post', $guard, 10, 2);
        try {
            if ($data !== []) {
                // Document::save( [ 'elements', 'settings' ] ) (core/base/document.php:812, Elementor 3.0-4.3.5).
                $saved = $this->elementorCall(static fn () => $document->save($data));
                if ($saved === false) {
                    throw self::abilityError('elementor_save_failed', 'Could not save document.');
                }
            }
            if ($settings === []) {
                $this->saveSettings($document, $postId, []);
            }
        } finally {
            remove_filter('pre_delete_post', $guard, 10);
        }
    }

    /**
     * Save the whole page-settings object on $target (02 §3.5). Exceptions
     * of Elementor's settings manager become el_ability_error.
     *
     * @param array<string,mixed> $settings
     */
    private function saveSettings(object $target, int $targetId, array $settings): void
    {
        if ($settings !== []) {
            // $target->save( [ 'settings' => $merged ] ) (core/base/document.php:860-870, Elementor 3.0-4.3.5).
            $this->elementorCall(static fn () => $target->save(['settings' => $settings]));
            return;
        }
        // Document::save skips empty settings (core/base/document.php:860); the page settings
        // manager deletes the meta for an empty object (core/settings/page/manager.php:204-211,
        // core/settings/manager.php get_settings_managers, Elementor 3.0-4.3.5).
        $this->elementorCall(static function () use ($targetId): void {
            $manager = class_exists('\\Elementor\\Core\\Settings\\Manager')
                ? \Elementor\Core\Settings\Manager::get_settings_managers('page')
                : null;
            if (is_object($manager) && method_exists($manager, 'save_settings')) {
                $manager->save_settings([], $targetId);
            } else {
                delete_metadata('post', $targetId, DocumentResolver::SETTINGS_META);
            }
        });
    }

    /**
     * Run Elementor code; a WP_Error or an exception becomes el_ability_error
     * with Elementor's code and message (03 §4.1).
     *
     * @param callable(): mixed $fn
     * @return mixed
     */
    private function elementorCall(callable $fn)
    {
        try {
            $result = $fn();
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw self::abilityError((string) ($e->getCode() ?: get_class($e)), $e->getMessage());
        }
        if ($result instanceof \WP_Error) {
            throw self::abilityError((string) $result->get_error_code(), (string) $result->get_error_message(), $result->get_error_data());
        }
        return $result;
    }

    /** @param mixed $data */
    private static function abilityError(string $code, string $message, $data = null): EngineError
    {
        $elementor = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $elementor['data'] = $data;
        }
        return new EngineError(ErrorCodes::EL_ABILITY_ERROR, ['elementor_message' => $message, 'elementor' => $elementor]);
    }

    /**
     * Make $autosaveId newer than $postId's main post when it is not (01 §4.3
     * same-second fix; also how a stale draft is adopted). Elementor's draft
     * test compares post_modified_gmt (includes/utils.php get_post_autosave,
     * Elementor 3.0-4.3.5); post_modified follows in site time.
     *
     * The date is written straight to the posts table (wp_update_post would
     * set it to now and run every save hook), which fires no WordPress hook:
     * the undo ledger records the draft first (captureDraft), so a restore
     * gives a draft that was stale before the run back stale. ApplyExecutor
     * runs the same step around a V4 save.
     */
    public function ensureNewer(int $autosaveId, int $postId): void
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN (%d, %d)",
            $autosaveId,
            $postId
        ));
        $dates = [];
        foreach ((array) $rows as $row) {
            $dates[(int) $row->ID] = (string) $row->post_modified_gmt;
        }
        if (!isset($dates[$autosaveId], $dates[$postId])) {
            return;
        }
        $want = self::newerThan($dates[$autosaveId], $dates[$postId]);
        if ($want === null) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (strcmp($now, $want) > 0) {
            $want = $now;
        }
        self::captureDraft($autosaveId);
        $wpdb->update(
            $wpdb->posts,
            ['post_modified_gmt' => $want, 'post_modified' => get_date_from_gmt($want)],
            ['ID' => $autosaveId]
        );
        clean_post_cache($autosaveId);
    }

    /**
     * Record the autosave in the WPOS undo ledger before a change that fires no
     * WordPress hook (src/Undo/UndoRecorder.php captureElementorDraft; a no-op
     * outside an undo run and where the ledger is not loaded).
     */
    private static function captureDraft(int $autosaveId): void
    {
        if ($autosaveId > 0 && class_exists(self::UNDO_RECORDER) && method_exists(self::UNDO_RECORDER, 'captureElementorDraft')) {
            call_user_func([self::UNDO_RECORDER, 'captureElementorDraft'], $autosaveId);
        }
    }

    /**
     * draft "adopt" before Elementor code that saves on its own: the stale
     * autosave is made newer than the main post (ensureNewer). Returns the
     * step's undo for a failed Elementor call: the autosave's old dates come
     * back when its _elementor_data is still what it was (Elementor saved
     * nothing), so a refusal leaves the draft as it found it.
     *
     * @return \Closure(): void
     */
    public function adoptBeforeElementor(int $autosaveId, int $postId): \Closure
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d",
            $autosaveId
        ));
        // Read by the autosave's own id: get_post_meta does not redirect revisions to the parent.
        $data = get_post_meta($autosaveId, DocumentResolver::DATA_META, true);
        $this->ensureNewer($autosaveId, $postId);
        return static function () use ($wpdb, $row, $data, $autosaveId): void {
            if (!is_object($row) || get_post($autosaveId) === null) {
                return;
            }
            wp_cache_delete($autosaveId, 'post_meta');
            if (get_post_meta($autosaveId, DocumentResolver::DATA_META, true) !== $data) {
                return;
            }
            $wpdb->update(
                $wpdb->posts,
                ['post_modified' => (string) $row->post_modified, 'post_modified_gmt' => (string) $row->post_modified_gmt],
                ['ID' => $autosaveId]
            );
            clean_post_cache($autosaveId);
        };
    }

    /**
     * The post_name a stale autosave is held under during draft "reset": not
     * `{post_id}-autosave%`, the name WordPress and Elementor find autosaves by
     * (wp_get_post_autosave; includes/utils.php get_post_autosave, Elementor
     * 3.0-4.3.5), so neither they nor DocumentResolver see it. Pure.
     */
    public static function heldName(int $postId, int $autosaveId): string
    {
        return $postId . '-wpos-held-' . $autosaveId;
    }

    /**
     * draft "reset" (01 §4.3): hold the stale autosave aside, so the next save
     * (Elementor's get_autosave( 0, true ), core/base/document.php:611-644,
     * Elementor 4.3.5) creates a fresh copy of live instead of overwriting the
     * stale row in place (wp_create_post_autosave updates an existing autosave
     * by name). The undo ledger records the stale draft first, while it is
     * still the user's autosave (captureDraft): the draft Elementor then
     * creates is a change of that draft, not a new one, and a restore puts the
     * stale content back.
     *
     * Returns `commit` (the replacement is saved: the held autosave is deleted
     * through WordPress) and `restore` (nothing saved: an autosave of this
     * post and user created meanwhile is deleted and the held one gets its
     * name back, so the draft is exactly as it was, 03 §4.1). Each runs at
     * most once, and only one of them.
     *
     * @return array{commit:\Closure(): void,restore:\Closure(): void}
     */
    public function holdStaleDraft(int $postId, int $autosaveId): array
    {
        $noop = static function (): void {
        };
        if ($autosaveId <= 0) {
            return ['commit' => $noop, 'restore' => $noop];
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT post_name, post_author FROM {$wpdb->posts} WHERE ID = %d", $autosaveId));
        if (!is_object($row)) {
            return ['commit' => $noop, 'restore' => $noop];
        }
        $name = (string) $row->post_name;
        $author = (int) $row->post_author;
        self::captureDraft($autosaveId);
        $wpdb->update($wpdb->posts, ['post_name' => self::heldName($postId, $autosaveId)], ['ID' => $autosaveId]);
        clean_post_cache($autosaveId);

        $done = false;
        $commit = static function () use (&$done, $autosaveId): void {
            if ($done) {
                return;
            }
            $done = true;
            wp_delete_post_revision($autosaveId);
        };
        $restore = static function () use (&$done, $wpdb, $postId, $autosaveId, $author, $name): void {
            if ($done) {
                return;
            }
            $done = true;
            // While held, the only autosave WordPress finds for this post and user is one made meanwhile.
            $created = wp_get_post_autosave($postId, $author);
            if ($created instanceof \WP_Post && (int) $created->ID !== $autosaveId) {
                wp_delete_post_revision((int) $created->ID);
            }
            $wpdb->update($wpdb->posts, ['post_name' => $name], ['ID' => $autosaveId]);
            clean_post_cache($autosaveId);
        };
        return ['commit' => $commit, 'restore' => $restore];
    }

    /** Document::set_is_built_with_elementor( true ) (core/base/document.php, Elementor 3.0-4.3.5). */
    private function markBuiltWithElementor(object $document, int $postId): void
    {
        if (method_exists($document, 'set_is_built_with_elementor')) {
            $document->set_is_built_with_elementor(true);
            return;
        }
        update_metadata('post', $postId, DocumentResolver::EDIT_MODE_META, 'builder');
    }

    /** Elementor's main document, not from its cache (core/documents-manager.php get, Elementor 3.0-4.3.5). */
    private function elementorDocument(int $postId): object
    {
        $document = $this->elementorCall(static fn () => \Elementor\Plugin::$instance->documents->get($postId, false));
        if (!is_object($document) || !method_exists($document, 'save')) {
            throw new EngineError(ErrorCodes::EL_NOT_ELEMENTOR, ['post_id' => $postId]);
        }
        return $document;
    }

    /** The post id of an Elementor document object (Document::get_post, core/base/document.php, Elementor 3.0-4.3.5). */
    private static function documentId(object $document, int $fallback): int
    {
        if (method_exists($document, 'get_post')) {
            $post = $document->get_post();
            if (is_object($post) && isset($post->ID)) {
                return (int) $post->ID;
            }
        }
        return $fallback;
    }

    /** @throws EngineError el_elementor_inactive */
    private static function assertElementor(): void
    {
        if (!class_exists('\\Elementor\\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            throw new EngineError(ErrorCodes::EL_ELEMENTOR_INACTIVE);
        }
    }

    /** @param list<array<string,mixed>> $tree */
    private function holdsV4(array $tree): bool
    {
        return in_array(4, $this->versions->versions($tree), true) || Css::treeHoldsAtomic($tree);
    }

    /**
     * el_conflict with the current hash and a bounded diff (01 §5).
     *
     * @param list<array<string,mixed>> $currentTree
     * @param list<array<string,mixed>>|null $proposed
     */
    private function conflict(int $postId, ?string $given, string $current, array $currentTree, ?array $proposed): EngineError
    {
        $data = ['post_id' => $postId, 'base_hash' => (string) $given, 'current_base_hash' => $current];
        if ($proposed !== null) {
            $diff = $this->optional(fn () => $this->diff->trees($currentTree, $proposed), null);
            if (is_array($diff)) {
                $data['diff'] = $diff;
            }
        }
        return new EngineError(ErrorCodes::EL_CONFLICT, $data);
    }

    /**
     * Run a collaborator that may still be a placeholder (P2 tasks build in
     * parallel): a not-implemented answer gives $default.
     *
     * @param callable(): mixed $fn
     * @param mixed $default
     * @return mixed
     */
    private function optional(callable $fn, $default)
    {
        try {
            return $fn();
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                return $default;
            }
            throw $e;
        }
    }

    private function currentRunId(): ?string
    {
        if ($this->runId !== null) {
            $id = ($this->runId)();
            return is_string($id) && $id !== '' ? $id : null;
        }
        if (class_exists(self::UNDO_RECORDER) && method_exists(self::UNDO_RECORDER, 'currentRunId')) {
            $id = call_user_func([self::UNDO_RECORDER, 'currentRunId']);
            return is_string($id) && $id !== '' ? $id : null;
        }
        return null;
    }

    /**
     * Ids minted for nodes the edit left without one (01 §2: 7 lowercase hex, unique in the document).
     *
     * @param list<array<string,mixed>> $tree
     * @return list<array<string,mixed>>
     */
    private function mintMissingIds(array $tree): array
    {
        $taken = $this->tree->ids($tree);
        $mint = function (array $nodes) use (&$mint, &$taken): array {
            foreach ($nodes as $k => $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (!array_key_exists('id', $node) || $node['id'] === '' || $node['id'] === null) {
                    $node['id'] = $this->tree->mintId($taken);
                    $taken[] = $node['id'];
                }
                if (isset($node['elements']) && is_array($node['elements']) && $node['elements'] !== []) {
                    $node['elements'] = $mint($node['elements']);
                }
                $nodes[$k] = $node;
            }
            return $nodes;
        };
        return array_values($mint($tree));
    }

    /**
     * The shape of a $mutate result, checked (a bad one is a bug in the caller: el_internal).
     *
     * @param mixed $plan
     * @return array{tree:list<array<string,mixed>>,settings:array<string,mixed>|null,ops:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>,changed:bool}
     */
    private static function plan($plan): array
    {
        if (!is_array($plan) || !isset($plan['tree']) || !is_array($plan['tree']) || ($plan['tree'] !== [] && !array_is_list($plan['tree']))) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['writer' => 'the edit returned no tree']);
        }
        $settings = $plan['settings'] ?? null;
        if ($settings !== null && !is_array($settings)) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['writer' => 'the edit returned bad settings']);
        }
        return [
            'tree' => $plan['tree'],
            'settings' => $settings,
            'ops' => array_values(array_filter((array) ($plan['ops'] ?? []), 'is_array')),
            'refs' => array_map('strval', (array) ($plan['refs'] ?? [])),
            'warnings' => array_values(array_filter((array) ($plan['warnings'] ?? []), 'is_array')),
            'changed' => (bool) ($plan['changed'] ?? true),
        ];
    }

    /**
     * @param list<array<string,mixed>> $ops
     * @return array<string,int> 'i'.id => first op index naming it
     */
    private static function opIndexById(array $ops): array
    {
        $map = [];
        foreach ($ops as $row) {
            if (isset($row['id'], $row['i']) && is_string($row['id']) && is_int($row['i']) && !isset($map['i' . $row['id']])) {
                $map['i' . $row['id']] = $row['i'];
            }
        }
        return $map;
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function withoutNulls(array $settings): array
    {
        return array_filter($settings, static fn ($v): bool => $v !== null);
    }

    /** The same document read from (and saved to) the given autosave (how draft "adopt" reads a stale draft). */
    public static function asDraft(DocumentRef $doc, int $autosaveId): DocumentRef
    {
        return new DocumentRef(
            $doc->postId,
            $doc->postType,
            $doc->status,
            $doc->title,
            $doc->docType,
            DocumentRef::SOURCE_DRAFT,
            $autosaveId,
            $autosaveId,
            $doc->hasDraft,
            $doc->staleDraft,
            $doc->draftIsOurs,
            $doc->isElementor,
            $doc->lockedBy,
            $doc->editUrl,
            $doc->viewUrl,
        );
    }

    /** The same document read from the main post. */
    private static function asLive(DocumentRef $doc): DocumentRef
    {
        return new DocumentRef(
            $doc->postId,
            $doc->postType,
            $doc->status,
            $doc->title,
            $doc->docType,
            DocumentRef::SOURCE_LIVE,
            $doc->postId,
            $doc->autosaveId,
            $doc->hasDraft,
            $doc->staleDraft,
            $doc->draftIsOurs,
            $doc->isElementor,
            $doc->lockedBy,
            $doc->editUrl,
            $doc->viewUrl,
        );
    }

    /**
     * @param array<string,mixed> $node
     * @return array{code:string,data:array<string,mixed>}
     */
    private static function badNode(array $node, string $reason): array
    {
        $id = $node['id'] ?? null;
        $label = is_string($id) && $id !== '' ? $id : (is_string($node['ref'] ?? null) ? '"' . $node['ref'] . '"' : 'without id');
        $data = ['ref_or_index' => $label, 'reason' => $reason];
        if (is_string($id) && $id !== '') {
            $data['id'] = $id;
        }
        return ['code' => ErrorCodes::EL_BAD_NODE, 'data' => $data];
    }

    /** widgetType for widgets, else elType (02 §3.2). @param array<string,mixed> $node */
    private static function typeKey(array $node): string
    {
        $elType = is_string($node['elType'] ?? null) ? $node['elType'] : '';
        return $elType === 'widget' ? 'widget:' . (is_string($node['widgetType'] ?? null) ? $node['widgetType'] : '') : $elType;
    }

    /**
     * Widgets new to the document get the dynamic tags their controls default to (02 §3.3), as Elementor's
     * editor gives a widget dropped from the panel, and as Elementor's own MCP layer seeds them for the same
     * reason (V3_Node_Bridge::seed_dynamic_defaults, modules/mcp/abilities/appliers/v3-node-bridge.php:46-76,
     * Elementor 4.3.5): without it Pro's theme widgets render their static placeholder ("Add Your Heading
     * Text Here" for a Post Title in every loop item). A control is seeded only when the caller set neither
     * the key nor its `__dynamic__` binding; widgets already in the document (same id in $before), Pro
     * global widget instances and V4 nodes are never touched.
     *
     * @param list<array<string,mixed>> $before the current tree
     * @param list<array<string,mixed>> $after the tree to save
     * @param callable(string): array<string,string> $defaultsOf widget type => [control => tag text]
     * @return list<array<string,mixed>>
     */
    public static function seedDynamicDefaults(array $before, array $after, callable $defaultsOf): array
    {
        $existing = [];
        self::walk($before, null, static function (array $node) use (&$existing): void {
            if (is_string($node['id'] ?? null) && $node['id'] !== '') {
                $existing['i' . $node['id']] = true;
            }
        });
        $seed = static function (array $nodes) use (&$seed, $existing, $defaultsOf): array {
            foreach ($nodes as $k => $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = is_string($node['id'] ?? null) ? $node['id'] : '';
                $type = $node['widgetType'] ?? null;
                if (($node['elType'] ?? null) === 'widget' && is_string($type) && $type !== '' && $type !== GlobalWidget::WIDGET_TYPE
                    && !isset($existing['i' . $id]) && !self::looksAtomic($node)) {
                    $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
                    $dynamic = is_array($settings['__dynamic__'] ?? null) ? $settings['__dynamic__'] : [];
                    $added = false;
                    foreach ($defaultsOf($type) as $key => $tag) {
                        if (array_key_exists($key, $settings) || array_key_exists($key, $dynamic)) {
                            continue;
                        }
                        $dynamic[$key] = $tag;
                        $added = true;
                    }
                    if ($added) {
                        $settings['__dynamic__'] = $dynamic;
                        $node['settings'] = $settings;
                    }
                }
                if (isset($node['elements']) && is_array($node['elements']) && $node['elements'] !== []) {
                    $node['elements'] = $seed($node['elements']);
                }
                $nodes[$k] = $node;
            }
            return $nodes;
        };
        return $seed($after);
    }

    /**
     * A registered widget's dynamic defaults: control name => `dynamic.default` tag text
     * (Controls_Stack::get_controls(), includes/base/controls-stack.php, Elementor 3.0-4.3.5; Pro's theme
     * widgets set it with update_control( 'title', [ 'dynamic' => [ 'default' => … ] ] ),
     * modules/theme-builder/widgets/title-widget-base.php:31-43, Pro 4.3.2). `dynamic` survives Elementor's
     * control trimming outside the editor (controls-stack.php:452-490). Nothing when the type is unknown.
     *
     * @return array<string,string>
     */
    private function dynamicDefaultsOf(string $type): array
    {
        if (isset($this->dynamicDefaultsCache[$type])) {
            return $this->dynamicDefaultsCache[$type];
        }
        $out = [];
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->widgets_manager)) {
            try {
                $widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types($type);
                $controls = $widget instanceof \Elementor\Widget_Base ? $widget->get_controls() : [];
                foreach (is_array($controls) ? $controls : [] as $name => $control) {
                    $default = is_array($control) ? ($control['dynamic']['default'] ?? null) : null;
                    if (is_string($default) && $default !== '') {
                        $out[(string) $name] = $default;
                    }
                }
            } catch (\Throwable $e) {
                $out = [];
            }
        }
        return $this->dynamicDefaultsCache[$type] = $out;
    }

    /**
     * Pre-order walk; $visit gets each node and its parent (null at the root).
     *
     * @param list<mixed> $nodes
     * @param array<string,mixed>|null $parent
     * @param callable(array<string,mixed>, ?array<string,mixed>): void $visit
     */
    private static function walk(array $nodes, ?array $parent, callable $visit): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $visit($node, $parent);
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::walk($node['elements'], $node, $visit);
            }
        }
    }

    /**
     * @param list<mixed> $nodes
     * @param callable(array<string,mixed>): bool $drop
     * @param list<string> $dropped
     * @return list<array<string,mixed>>
     */
    private static function prune(array $nodes, callable $drop, array &$dropped, int &$count): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if ($drop($node)) {
                self::walk([$node], null, static function (array $n) use (&$dropped, &$count): void {
                    $count++;
                    if (is_string($n['id'] ?? null) && $n['id'] !== '') {
                        $dropped[] = $n['id'];
                    }
                });
                continue;
            }
            if (isset($node['elements']) && is_array($node['elements']) && $node['elements'] !== []) {
                $node['elements'] = self::prune($node['elements'], $drop, $dropped, $count);
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * Replace the own data (every key but elements) of the nodes in $byId.
     *
     * @param list<mixed> $nodes
     * @param array<string,array<string,mixed>> $byId 'i'.id => node
     * @return list<array<string,mixed>>
     */
    private static function replaceOwn(array $nodes, array $byId): array
    {
        foreach ($nodes as $k => $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = is_string($node['id'] ?? null) ? $node['id'] : '';
            $kids = $node['elements'] ?? null;
            if ($id !== '' && isset($byId['i' . $id])) {
                $node = $byId['i' . $id];
                if ($kids !== null) {
                    $node['elements'] = $kids;
                }
            }
            if (isset($node['elements']) && is_array($node['elements']) && $node['elements'] !== []) {
                $node['elements'] = self::replaceOwn($node['elements'], $byId);
            }
            $nodes[$k] = $node;
        }
        return array_values($nodes);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
