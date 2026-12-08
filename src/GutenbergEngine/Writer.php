<?php
/**
 * The per-kind save pipeline every document write uses (04 §2): resolve → locks/hash → mutex → mutate
 * → markup → re-parse check → save → caches → re-read. Inside the undo ledger.
 *
 *  0. An Elementor document is gb_not_editable before any lock (04 §11.4, decision 16; the resolver
 *     refuses it already for a write intent, this is the writer's own floor).
 *  1. Locks (Concurrency\Locks, gb_locked) on the post of 04 §11.1.
 *  2. The per-document mutex (Concurrency\Mutex, gb_busy), keyed by that post id, or by the reserved
 *     key 0 for a template that exists only as a theme file (04 §11.2). Under it the document is
 *     re-resolved, so the draft state, base_hash and tree the edit sees are what gets saved; a theme-file
 *     template that meanwhile got a stored post continues under that post's mutex as well.
 *  3. Draft state (01 §5.4): target live with a live draft is gb_draft_exists; a stale draft is
 *     gb_draft_stale unless `draft` is adopt (edit the stale autosave; its dates move past the main
 *     post's) or reset (overwrite it with live plus the edit). A stale draft also refuses target live.
 *     `force` overrides neither.
 *  4. base_hash (01 §7) against the source the caller read: gb_conflict {doc, base_hash,
 *     current_base_hash, diff} with BlockDiff::conflict( current, proposed ) (left out when the edit
 *     itself failed); `force` skips the comparison.
 *  5. $mutate, then L0 (Validate\Structural) over the new and changed blocks, unknown blocks kept byte for
 *     byte (decision C: one the new tree leaves out needs drop_unknown, gb_unknown_dropped; one it
 *     changes is gb_unknown_block), the node limit.
 *  6. Markup for every block marked KEY_MAKE (02 §1), first path that applies:
 *       dynamic      Markup\CoreSave::isDynamic( name, fingerprint ): void delimiter, or only the inner
 *                    blocks for inner_only;
 *       generator    a Markup\Core\* generator for the block whose fingerprint is proven
 *                    (BlockRegistry generator_proven, filter wpos_gb_generator_proven);
 *       caller       the node's own `html`, checked by Structural::markupProblem (gb_markup_mismatch);
 *       unmaterialized  the delimiter with every attribute and the block's previous markup (or none),
 *                    listed in `_wpos_gb_draft.unmaterialized` (02 §5.5), warning gb_unmaterialized, and
 *                    gb_runtime_unavailable while Markup\Materializer cannot issue a job.
 *     Sourced attributes go into the markup, the rest into the delimiter without block.json defaults
 *     (01 §2.2). core/html keeps its `content` verbatim (02 §3 "on request").
 *  7. serialize_blocks() (Tree::serialize), then the re-parse check (safety floor rule 2):
 *     the re-parse must give back exactly the intended tree (names, attributes, nesting, order and every
 *     innerContent byte), then the predicted save filters (sanitize_post_field( 'post_content', …, 'db' ),
 *     which runs pre_post_content / content_save_pre: kses for users without unfiltered_html, the custom-CSS
 *     strip, …) must keep names, attributes, nesting and order (gb_reparse_mismatch); markup they change is
 *     gb_html_filtered, a stripped style.css gb_custom_css_stripped. `dry_run` stops here.
 *  8. Save (never a raw $wpdb write of post_content):
 *       autosave   `_wp_put_post_revision( $data, true )` to create the acting user's autosave,
 *                  `wp_update_post()` on its id to change it, with the `_wp_page_template` guard
 *                  (liveTemplateGuarded) and the `pre_delete_post` guard for other users' autosaves;
 *                  then the freshness fix (ensureNewer: strictly newer than the main post, same-second tie
 *                  moved one second on) and `_wpos_gb_draft` written with update_metadata( 'post', … );
 *                  a draft that became equal to live and holds no pending settings is deleted
 *                  (gb_draft_matches_live), as wp_create_post_autosave does;
 *       override   the first write to a theme-file template inserts a wp_template[_part] post (status
 *                  draft, post_name = slug, the theme's wp_theme term, the part's wp_template_part_area
 *                  term, meta origin = the file's source) as WP_REST_Templates_Controller::
 *                  prepare_item_for_database builds it; later writes wp_update_post() it; target live
 *                  inserts it as publish (gb_wrote_live);
 *       main       wp_update_post() on the main post (unpublished documents, target live).
 *     Settings that an autosave cannot hold (slug, template, featured image, meta, area, sync) are staged
 *     in `_wpos_gb_draft.pending` for a document drafted in its autosave (decision E) and applied directly
 *     everywhere else.
 *  9. The stored content is re-read: a structural difference restores the previous state (deletes a draft
 *     or override this call created) and refuses gb_reparse_mismatch; a byte-only one is
 *     gb_content_filtered.
 * 10. clean_post_cache() for the saved post (and the main post), nothing site-wide (04 §10).
 * 11. Re-resolve, new base_hash, write_result; `verify: true` runs Validate\RenderCheck after the mutex
 *     (never fails the write).
 *
 * Every write runs inside the WPOS undo ledger when the request opened a run (UndoApi, RestBridge): the
 * recorder's hooks capture prior values during step 8, and the writer records the draft itself before
 * the changes that fire no hook (the freshness fix, UndoRecorder::captureBlockDraft).
 *
 * $mutate contract (O1/O2 rely on this):
 *   $mutate( Tree $current, DocumentRef $base, array $settings ): Tree|array
 *   - $current is the parsed source (the stale autosave for draft "adopt", live for "reset");
 *     $settings is Sources::settings( $base ).
 *   - It returns the new Tree, or a plan array:
 *       ['tree' => Tree, 'settings' => ?array patch (null = none; a null value deletes a key),
 *        'ops' => op rows (Result::blockOp, outcome "saved"), 'refs' => ref => path,
 *        'warnings' => rows (Result::blockWarning), 'changed' => bool (default true)].
 *   - Blocks it creates or changes carry KEY_MAKE (use newBlock() / markChanged()); every other block keeps
 *     its stored bytes. It may throw EngineError to refuse: nothing is saved.
 *
 * Owner: GB-WRITER. Spec: 04 §2.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BlockRegistry;
use WPOS\GutenbergEngine\Concurrency\Locks;
use WPOS\GutenbergEngine\Concurrency\Mutex;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\Document\BlockDiff;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\Markup\Core\Generator;
use WPOS\GutenbergEngine\Markup\Core\Layout;
use WPOS\GutenbergEngine\Markup\Core\Media as MediaGenerator;
use WPOS\GutenbergEngine\Markup\Core\Text;
use WPOS\GutenbergEngine\Markup\CommentAttributes;
use WPOS\GutenbergEngine\Markup\CoreSave;
use WPOS\GutenbergEngine\Markup\Materializer;
use WPOS\GutenbergEngine\Ops\WriteOptions;
use WPOS\GutenbergEngine\Tree\Rules;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\RenderCheck;
use WPOS\GutenbergEngine\Validate\Structural;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Writer
{
    /**
     * Block key: the writer makes this block's markup (02 §1). Value
     * `{attrs: every attribute (sourced included), html?: caller markup with INNER markers, i?: op index}`.
     * Never stored (serialize_block() reads only blockName, attrs, innerBlocks, innerContent).
     */
    public const KEY_MAKE = 'wpos:make';

    /** KEY_MAKE flag: the editor runtime's save() is null (`save: "none"`), so the block takes the dynamic path. */
    public const MAKE_DYNAMIC = 'dynamic';

    /** Settings a write may patch (Sources::settings keys, plus REST meta). */
    public const SETTINGS = ['title', 'excerpt', 'slug', 'template', 'featured_image', 'area', 'description', 'sync', 'meta'];

    /** Settings an autosave keeps (`_wp_post_revision_fields`); the rest are pending for a drafted document (01 §5.5). */
    public const DRAFT_SETTINGS = ['title', 'excerpt', 'description'];

    /** Storage modes of a write (which post the save lands on). */
    public const MODE_AUTOSAVE = 'autosave';
    public const MODE_OVERRIDE = 'override';
    public const MODE_THEME_FILE = 'theme_file';
    public const MODE_MAIN = 'main';

    /** WPOS undo ledger (src/Undo/UndoRecorder.php), optional. */
    private const UNDO_RECORDER = '\\WPOS\\Undo\\UndoRecorder';

    private DocumentResolver $documents;
    private Sources $sources;
    private Locks $locks;
    private Mutex $mutex;
    private Rules $rules;
    private BlockDiff $diff;
    private Limits $limits;
    private BlockRegistry $registry;
    private Materializer $materializer;
    private BaseHash $hash;

    /** @var array<string,Generator> */
    private array $generators = [];

    /** @var (\Closure(): ?string)|null */
    private ?\Closure $runId;

    /**
     * @param list<Generator>|null $generators default Text, Layout, Media
     * @param (\Closure(): ?string)|null $runId the current undo run id; default UndoRecorder::currentRunId()
     */
    public function __construct(
        ?DocumentResolver $documents = null,
        ?Sources $sources = null,
        ?Locks $locks = null,
        ?Mutex $mutex = null,
        ?Rules $rules = null,
        ?BlockDiff $diff = null,
        ?Limits $limits = null,
        ?BlockRegistry $registry = null,
        ?Materializer $materializer = null,
        ?array $generators = null,
        ?\Closure $runId = null,
    ) {
        $this->documents = $documents ?? new DocumentResolver();
        $this->sources = $sources ?? new Sources();
        $this->locks = $locks ?? new Locks();
        $this->mutex = $mutex ?? new Mutex();
        $this->rules = $rules ?? new Rules();
        $this->diff = $diff ?? new BlockDiff();
        $this->limits = $limits ?? new Limits();
        $this->registry = $registry ?? new BlockRegistry();
        $this->materializer = $materializer ?? new Materializer();
        $this->hash = new BaseHash();
        foreach ($generators ?? [new Text(), new Layout(), new MediaGenerator()] as $g) {
            foreach ($g->blocks() as $name) {
                $this->generators[$name] ??= $g;
            }
        }
        $this->runId = $runId;
    }

    /**
     * Run $mutate(Tree $current): Tree on $doc's source and save; returns write_result
     * (Result::documentWrite). $ops are the op rows so far.
     *
     * @param list<array<string,mixed>> $ops op rows the caller built before the write (put before the plan's)
     */
    public function write(DocumentRef $doc, callable $mutate, WriteOptions $opts, array $ops = []): array
    {
        if ($doc->isElementor) {
            // 04 §11.4: before any lock.
            throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => $doc->doc, 'reason' => 'elementor_document']);
        }
        $this->locks->check($doc, $opts->force);

        $out = $this->mutex->withLock($doc->lockKey(), function () use ($doc, $mutate, $opts, $ops): array {
            $fresh = $this->documents->resolve($doc->doc, DocumentResolver::INTENT_WRITE);
            if ($doc->lockKey() === Mutex::NO_POST && $fresh->lockKey() !== Mutex::NO_POST) {
                // 04 §11.2 step 2: another writer created the override meanwhile; continue as a stored template.
                $this->locks->check($fresh, $opts->force);
                return $this->mutex->withLock($fresh->lockKey(), fn (): array => $this->locked($fresh, $mutate, $opts, $ops));
            }
            return $this->locked($fresh, $mutate, $opts, $ops);
        });

        $warnings = $out['warnings'];
        $verify = null;
        if ($opts->verify && $out['outcome'] === 'saved' && $out['ref'] instanceof DocumentRef) {
            // 04 §8: verification never fails a write; it runs after the mutex.
            $verify = $this->optional(fn () => (new RenderCheck())->check($out['ref'], $out['tree']), null);
            if (is_array($verify)) {
                // Hidden blocks (block visibility) are not failures (04 §8): RenderCheck decides.
                foreach (RenderCheck::warnings($verify, $out['ref']->doc) as $w) {
                    $warnings[] = $w;
                }
            }
        }

        return Result::documentWrite(
            $out['outcome'],
            $out['doc'],
            $out['source'],
            $out['base_hash'],
            $out['has_draft'],
            $out['ops'],
            $out['refs'],
            $out['counts'],
            $warnings,
            $this->currentRunId(),
            $verify,
            $out['runtime'],
            $out['edit_url'],
        );
    }

    // ------------------------------------------------------------------
    // Helpers for $mutate (public, pure)
    // ------------------------------------------------------------------

    /**
     * A new block the writer will make markup for: parse_blocks() shape, its delimiter empty until the
     * markup step, $attrs (sourced ones included) and the caller's $html (INNER markers) in KEY_MAKE.
     *
     * @param array<string,mixed> $attrs
     * @param list<array<string,mixed>> $inner parse_blocks()-shaped children (newBlock() results or kept blocks)
     * @param int|null $i the op index, for the op row's markup counts
     * @return array<string,mixed>
     */
    public static function newBlock(string $name, array $attrs = [], array $inner = [], ?string $html = null, ?int $i = null, ?string $ref = null): array
    {
        $block = Tree::withContent(['blockName' => $name, 'attrs' => [], 'innerBlocks' => array_values($inner)], self::slotContent(count($inner)));
        $block[self::KEY_MAKE] = array_filter(['attrs' => $attrs, 'html' => $html, 'i' => $i], static fn ($v) => $v !== null);
        if ($ref !== null) {
            $block[Tree::KEY_REF] = $ref;
        }
        return $block;
    }

    /**
     * $block marked for new markup with $attrs as its whole attribute set (op `set`, 02 §1 "set re-makes
     * its markup"). Its stored markup stays until the markup step replaces it.
     *
     * @param array<string,mixed> $block
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    public static function markChanged(array $block, array $attrs, ?string $html = null, ?int $i = null): array
    {
        $block[self::KEY_MAKE] = array_filter(['attrs' => $attrs, 'html' => $html, 'i' => $i], static fn ($v) => $v !== null);
        return $block;
    }

    /**
     * The attributes a block has now inside one batch: those an earlier op of the batch set on it (KEY_MAKE,
     * every attribute) when it is marked, else its stored delimiter attributes (EVAL-F1: op i sees the tree as
     * ops < i left it).
     *
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    public static function pendingAttrs(array $block): ?array
    {
        $make = $block[self::KEY_MAKE] ?? null;
        return is_array($make) && is_array($make['attrs'] ?? null) ? $make['attrs'] : null;
    }

    /**
     * $block with $change applied to its delimiter attributes and, when an earlier op of the batch marked it,
     * to its pending attributes too (a delimiter-only change such as metadata or lock must not be lost when
     * the markup step writes the pending ones).
     *
     * @param array<string,mixed> $block
     * @param callable(array<string,mixed>):array<string,mixed> $change
     * @return array<string,mixed>
     */
    public static function changeAttrs(array $block, callable $change): array
    {
        $block['attrs'] = $change(Tree::attrsOf($block));
        $pending = self::pendingAttrs($block);
        if ($pending !== null) {
            $block[self::KEY_MAKE]['attrs'] = $change($pending);
        }
        return $block;
    }

    /**
     * innerContent of a container with no markup of its own and $n inner blocks, as the editor's
     * serializer writes inner-only content (children joined by "\n\n", framed by "\n";
     * @wordpress/blocks serializeBlock / getCommentDelimitedContent, **unverified** against the JS here).
     *
     * @return list<string|null>
     */
    public static function slotContent(int $n): array
    {
        if ($n <= 0) {
            return [];
        }
        $out = ["\n"];
        for ($k = 0; $k < $n; $k++) {
            if ($k > 0) {
                $out[] = "\n\n";
            }
            $out[] = null;
        }
        $out[] = "\n";
        return $out;
    }

    /**
     * Generated or caller html as a block's stored content: framed by "\n" as the editor's serializer
     * frames non-empty saved markup (getCommentDelimitedContent), adjacent inner slots separated by "\n\n".
     */
    public static function framed(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $html = str_replace(Tree::INNER_MARKER . Tree::INNER_MARKER, Tree::INNER_MARKER . "\n\n" . Tree::INNER_MARKER, $html);
        $html = str_replace(Tree::INNER_MARKER . Tree::INNER_MARKER, Tree::INNER_MARKER . "\n\n" . Tree::INNER_MARKER, $html);
        if ($html[0] !== "\n") {
            $html = "\n" . $html;
        }
        if (substr($html, -1) !== "\n") {
            $html .= "\n";
        }
        return $html;
    }

    /**
     * The delimiter attributes of a block: $attrs without sourced attributes (they live in the markup)
     * and without values equal to their block.json default (01 §2.2).
     *
     * @param array<string,mixed> $attrs
     * @param array<string,array<string,mixed>> $schemas
     * @return array<string,mixed>
     */
    public static function delimiterAttrs(array $attrs, array $schemas): array
    {
        $out = [];
        foreach ($attrs as $key => $value) {
            $schema = $schemas[$key] ?? null;
            if (is_array($schema) && isset($schema['source'])) {
                continue;
            }
            if (is_array($schema) && array_key_exists('default', $schema) && $schema['default'] === $value) {
                continue;
            }
            if ($value === null) {
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * Delimiter attributes as the editor writes them (P3-M 67): in the JS block type's attribute order,
     * without the core attributes its JS type does not register (Markup\CommentAttributes). Applied only to
     * blocks the writer makes; a block without a record for this fingerprint keeps the given order.
     *
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    private static function commentAttrs(string $name, array $attrs, $fingerprint): array
    {
        return CommentAttributes::order($name, $attrs, is_string($fingerprint) ? $fingerprint : null);
    }

    /**
     * The unmaterialized key of a block (02 §5.5): sha256( name | canonical_json(attrs) | inner count ),
     * which survives moves.
     *
     * @param array<string,mixed> $block
     */
    public static function unmaterializedKey(array $block): string
    {
        $hash = new BaseHash();
        return hash('sha256', Tree::nameOf($block) . '|' . $hash->canonicalJson(Tree::attrsOf($block)) . '|' . count(Tree::innerOf($block)));
    }

    /**
     * The storage of a write to a resolved document.
     */
    public static function mode(DocumentRef $doc): string
    {
        if ($doc->isTemplateKind() && $doc->postId === null) {
            return self::MODE_THEME_FILE;
        }
        if ($doc->draftStorage === DocumentRef::STORAGE_OVERRIDE) {
            return self::MODE_OVERRIDE;
        }
        if (in_array($doc->status, DocumentResolver::DRAFT_STATUSES, true)) {
            return self::MODE_AUTOSAVE;
        }
        return self::MODE_MAIN;
    }

    /**
     * The post_modified_gmt an autosave needs to be a live draft (strictly newer than the main post, one
     * second resolution, 01 §5.4), or null when it already is. Dates are 'Y-m-d H:i:s' UTC.
     */
    public static function newerThan(string $autosaveGmt, string $mainGmt): ?string
    {
        if (DocumentResolver::isLiveDraft($autosaveGmt, $mainGmt)) {
            return null;
        }
        $main = strtotime($mainGmt . ' UTC');
        return gmdate('Y-m-d H:i:s', $main === false ? time() : $main + 1);
    }

    /**
     * Pending settings after a patch (01 §5.5): null deletes, a value equal to live drops the key.
     *
     * @param array<string,mixed> $pending
     * @param array<string,mixed> $patch keys outside DRAFT_SETTINGS
     * @param array<string,mixed> $live the live settings
     * @return array<string,mixed>
     */
    public static function mergePending(array $pending, array $patch, array $live): array
    {
        foreach ($patch as $key => $value) {
            if ($value === null || (array_key_exists($key, $live) && $live[$key] === $value) || (!array_key_exists($key, $live) && $value === [])) {
                unset($pending[$key]);
                continue;
            }
            $pending[$key] = $value;
        }
        ksort($pending);
        return $pending;
    }

    /**
     * Op rows of a write that saved nothing: "saved" rows become $outcome (dry_run or noop).
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     */
    public static function opsAs(array $ops, string $outcome): array
    {
        foreach ($ops as $k => $row) {
            if (is_array($row) && ($row['outcome'] ?? null) === 'saved') {
                $ops[$k]['outcome'] = $outcome;
            }
        }
        return array_values($ops);
    }

    /**
     * $postarr for a wp_update_post() of a main post that leaves its page template alone: an empty
     * `page_template` keeps wp_insert_post() from re-validating the stored one (it checks only a non-empty
     * `page_template`, which wp_update_post() otherwise merges in from get_post( ARRAY_A )). Without it, a page
     * using a draft custom template (offered by Settings::templateOffered, not by get_page_templates(), which
     * lists published ones only) fails every later write with invalid_page_template (WORKPLAN P5-S 8).
     *
     * @param array<string,mixed> $postarr
     * @return array<string,mixed>
     */
    public static function keepPageTemplate(array $postarr): array
    {
        return $postarr + ['page_template' => ''];
    }

    /**
     * Run $fn while nothing may write the main post's `_wp_page_template` (the Elementor engine's gotcha,
     * 01 §5.1): wp_update_post() on an autosave reads it with get_post( ARRAY_A ), whose `page_template`
     * wp_insert_post() checks against the templates of post type "revision" and writes "default" with
     * update_post_meta(), which WordPress redirects from a revision to its parent (wp-includes/post.php).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function liveTemplateGuarded(int $postId, callable $fn)
    {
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
     * Run $fn while no other user's autosave of $postId can be deleted (pre_delete_post, wp-includes/post.php
     * wp_delete_post; the Elementor engine's guard, spec/elementor-engine/04-lifecycle.md §3).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function otherAutosavesGuarded(int $postId, callable $fn)
    {
        $user = get_current_user_id();
        $guard = static function ($delete, $post) use ($postId, $user) {
            if ($post instanceof \WP_Post && $post->post_type === 'revision' && (int) $post->post_parent === $postId
                && str_starts_with((string) $post->post_name, $postId . '-autosave') && (int) $post->post_author !== $user) {
                return false;
            }
            return $delete;
        };
        add_filter('pre_delete_post', $guard, 10, 2);
        try {
            return $fn();
        } finally {
            remove_filter('pre_delete_post', $guard, 10);
        }
    }

    // ------------------------------------------------------------------
    // The pipeline
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function locked(DocumentRef $fresh, callable $mutate, WriteOptions $opts, array $ops): array
    {
        if ($fresh->isElementor) {
            throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => $fresh->doc, 'reason' => 'elementor_document']);
        }
        $live = $opts->live();
        $mode = self::mode($fresh);
        $stale = $fresh->staleDraft && $fresh->draftId !== null;
        if ($live && $fresh->hasDraft) {
            throw new EngineError(ErrorCodes::GB_DRAFT_EXISTS, ['doc' => $fresh->doc]);
        }
        if ($stale && ($opts->draft === null || $live)) {
            throw new EngineError(ErrorCodes::GB_DRAFT_STALE, ['doc' => $fresh->doc, 'draft_id' => $fresh->draftId]);
        }
        $adopt = $stale && $opts->draft === WriteOptions::DRAFT_ADOPT;
        $reset = $stale && $opts->draft === WriteOptions::DRAFT_RESET;

        $warnings = [];
        $base = $adopt ? self::asDraft($fresh, (int) $fresh->draftId) : $fresh;
        $currentContent = $this->sources->content($base);
        $currentTree = Tree::parse($currentContent);
        $currentSettings = $this->sources->settings($base);

        $conflictWith = null;
        if ($opts->baseHash !== null && !$opts->force) {
            $current = $this->sources->baseHash($fresh);
            if (!hash_equals($current, $opts->baseHash)) {
                $conflictWith = $current;
            }
        }

        // Step 5: the edit in memory.
        try {
            $plan = self::plan($mutate($currentTree, $base, $currentSettings));
        } catch (EngineError $e) {
            if ($conflictWith !== null) {
                throw $this->conflict($fresh, (string) $opts->baseHash, $conflictWith, $currentTree, null);
            }
            throw $e;
        }
        if ($conflictWith !== null) {
            throw $this->conflict($fresh, (string) $opts->baseHash, $conflictWith, $currentTree, $plan['tree']);
        }
        $warnings = array_merge($warnings, $plan['warnings']);
        $allOps = array_merge(array_values($ops), $plan['ops']);

        $tree = $plan['tree'];
        $blocks = Tree::normalizeTop($tree->blocks());
        $tree = Tree::derive($tree, $blocks);
        $this->limits->checkNodes(count(Tree::preorder($blocks)));

        $structural = new Structural($this->rules, $fresh);
        $changed = self::madePaths($blocks);
        $warnings = array_merge($warnings, $structural->check($tree, $changed, $opts->allowHtml));
        $warnings = array_merge($warnings, $this->unknownBlocks($currentTree, $tree, $opts, $fresh));

        // Step 6: markup.
        $marker = $this->marker($base);
        $made = $this->makeMarkup($blocks, $structural, $fresh, $marker);
        $blocks = $made['blocks'];
        $intended = Tree::derive($tree, $blocks);

        // Step 7: serialize and the re-parse check (safety floor rule 2).
        $content = $intended->serialize();
        $problem = Structural::reparseProblem($blocks, Tree::parse($content)->blocks(), true);
        if ($problem !== null) {
            throw self::reparse($fresh, $problem);
        }
        $warnings = array_merge($warnings, $this->predictFilters($fresh, $blocks, $content));

        $settingsPatch = self::cleanPatch($plan['settings'], $currentSettings);
        $unmaterializedPaths = $made['unmaterialized'];
        if ($unmaterializedPaths !== []) {
            $warnings[] = Result::blockWarning(ErrorCodes::GB_UNMATERIALIZED, ['count' => count($unmaterializedPaths), 'paths' => $unmaterializedPaths], null, null, null, $fresh->doc);
        }

        $contentChanged = $content !== $currentContent;
        $changedAny = $plan['changed'] && ($contentChanged || $settingsPatch !== [] || $reset || $adopt || (($made['marker']['unmaterialized'] ?? []) !== ($marker['unmaterialized'] ?? []) && $mode !== self::MODE_THEME_FILE));
        $counts = $this->counts($intended, count($unmaterializedPaths));

        if (!$changedAny || $opts->dryRun) {
            $outcome = $changedAny ? 'dry_run' : 'noop';
            return [
                'outcome' => $outcome,
                'doc' => $fresh->doc,
                'source' => $fresh->source,
                'base_hash' => $this->sources->baseHash($fresh),
                'has_draft' => $fresh->hasDraft,
                'ops' => self::opsAs(self::withMarkupCounts($allOps, $made['by_op']), $outcome),
                'refs' => $plan['refs'] ?: self::refsOf($blocks),
                'counts' => $counts,
                'warnings' => $warnings,
                'runtime' => null,
                'edit_url' => $fresh->editUrl,
                'ref' => $fresh,
                'tree' => $intended,
            ];
        }
        if ($live) {
            $warnings[] = Result::blockWarning(ErrorCodes::GB_WROTE_LIVE, [], null, null, null, $fresh->doc);
        }
        if (!$live && $mode !== self::MODE_MAIN && $mode !== self::MODE_THEME_FILE && !$fresh->draftIsOurs && ($fresh->hasDraft || $adopt)) {
            $warnings[] = Result::blockWarning(ErrorCodes::GB_DRAFT_ADOPTED, [], null, null, null, $fresh->doc);
        }

        // Step 8-10.
        $saved = $this->save($fresh, $base, $mode, $live, $reset, $content, $blocks, $settingsPatch, $currentSettings, $made['marker']);
        $warnings = array_merge($warnings, $saved['warnings']);

        $after = $this->documents->resolve($fresh->doc, DocumentResolver::INTENT_WRITE);

        // 02 §5.4: the materialize job is signed for the saved state (its base_hash) and covers every block
        // still unmaterialized, in the marker's order, so Materializer::accept() can rebuild its calls (P4-V).
        $runtime = null;
        if ($unmaterializedPaths !== []) {
            try {
                $runtime = $this->materializer->queue($after, $this->sources->baseHash($after), $unmaterializedPaths);
            } catch (EngineError $e) {
                // The content is saved: a job that cannot be issued never fails the write.
                $warnings[] = Result::blockWarning(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => (string) ($e->data()['reason'] ?? 'the editor runtime cannot issue materialize jobs on this site')]);
            }
        }

        return [
            'outcome' => 'saved',
            'doc' => $after->doc,
            'source' => $after->source,
            'base_hash' => $this->sources->baseHash($after),
            'has_draft' => $after->hasDraft,
            'ops' => self::withMarkupCounts($allOps, $made['by_op']),
            'refs' => $plan['refs'] ?: self::refsOf($blocks),
            'counts' => $counts,
            'warnings' => $warnings,
            'runtime' => $runtime,
            'edit_url' => $after->editUrl ?? $fresh->editUrl,
            'ref' => $after,
            'tree' => $intended,
        ];
    }

    /**
     * Step 8-10: store $content (and the settings) where $mode says, check what was stored, clear caches.
     *
     * @param list<array<string,mixed>> $blocks the intended top level
     * @param array<string,mixed> $patch cleaned settings patch
     * @param array<string,mixed> $currentSettings
     * @param array<string,mixed> $marker the draft marker to store
     * @return array{warnings:list<array<string,mixed>>,saved_id:int}
     */
    private function save(DocumentRef $fresh, DocumentRef $base, string $mode, bool $live, bool $reset, string $content, array $blocks, array $patch, array $currentSettings, array $marker): array
    {
        $warnings = [];
        $runId = $this->currentRunId();
        $marker['run_id'] = $runId;
        $marker['at'] = gmdate('Y-m-d\TH:i:s\Z');
        $marker['user_id'] = get_current_user_id();
        $marker['l2'] = null;

        if ($mode === self::MODE_THEME_FILE) {
            $id = $this->createOverride($fresh, $content, $patch, $live);
            // 04 §11.2 step 3: the new post's mutex from here on (key 0 is still held by the caller).
            return $this->mutex->withLock($id, function () use ($fresh, $id, $content, $blocks, $live, $marker, $warnings): array {
                if (!$live) {
                    update_metadata('post', $id, DocumentResolver::DRAFT_META, $marker);
                }
                $check = $this->checkStored($fresh, $id, $content, $blocks, static function () use ($id): void {
                    // A refused first write leaves no post behind.
                    wp_delete_post($id, true);
                });
                clean_post_cache($id);
                return ['warnings' => array_merge($warnings, $check), 'saved_id' => $id];
            });
        }

        $mainId = (int) $fresh->postId;
        if ($mode === self::MODE_AUTOSAVE && !$live) {
            return $this->saveAutosave($fresh, $base, $reset, $content, $blocks, $patch, $currentSettings, $marker);
        }

        // Main post (unpublished, target live, or the override draft post).
        $before = get_post($mainId);
        $postarr = ['ID' => $mainId, 'post_content' => $content] + self::postFields($fresh, $patch);
        $previous = ['ID' => $mainId];
        foreach (array_keys($postarr) as $f) {
            if ($f !== 'ID' && $before instanceof \WP_Post) {
                $previous[$f] = (string) $before->{$f};
            }
        }
        self::otherAutosavesGuarded($mainId, function () use ($postarr): void {
            $r = wp_update_post(wp_slash(self::keepPageTemplate($postarr)), true);
            if (is_wp_error($r)) {
                throw self::internal('wp_update_post', $r);
            }
        });
        $warnings = array_merge($warnings, $this->checkStored($fresh, $mainId, $content, $blocks, static function () use ($previous): void {
            wp_update_post(wp_slash(self::keepPageTemplate($previous)));
        }));
        $this->applyMainSettings($fresh, $mainId, $patch);
        if ($mode === self::MODE_OVERRIDE) {
            update_metadata('post', $mainId, DocumentResolver::DRAFT_META, $marker);
        } elseif (($marker['unmaterialized'] ?? []) !== [] || isset($marker[\WPOS\GutenbergEngine\Ops\Create::CREATED_KEY])) {
            // Kept too while the marker says the engine created the (unpublished) document (Ops\Create, 03 §7).
            update_metadata('post', $mainId, DocumentResolver::DRAFT_META, $marker);
        } elseif (get_metadata('post', $mainId, DocumentResolver::DRAFT_META, true) !== '') {
            delete_metadata('post', $mainId, DocumentResolver::DRAFT_META);
        }
        clean_post_cache($mainId);

        return ['warnings' => $warnings, 'saved_id' => $mainId];
    }

    /**
     * The acting user's autosave (01 §5.2): created with _wp_put_post_revision( $data, true ) or updated with
     * wp_update_post() on its id, made newer than the main post, marked, and deleted again when it equals
     * live.
     *
     * @return array{warnings:list<array<string,mixed>>,saved_id:int}
     */
    private function saveAutosave(DocumentRef $fresh, DocumentRef $base, bool $reset, string $content, array $blocks, array $patch, array $currentSettings, array $marker): array
    {
        $warnings = [];
        $mainId = (int) $fresh->postId;
        $main = get_post($mainId);
        if (!$main instanceof \WP_Post) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Document', 'id' => $fresh->doc, 'doc' => $fresh->doc]);
        }
        $existing = $fresh->hasDraft || $fresh->staleDraft ? $fresh->draftId : null;
        $fields = ['post_content' => $content];
        $titleSource = $existing !== null && !$reset ? get_post($existing) : $main;
        $fields['post_title'] = array_key_exists('title', $patch) ? (string) $patch['title'] : (string) ($titleSource instanceof \WP_Post ? $titleSource->post_title : $main->post_title);
        $excerptKey = $fresh->isTemplateKind() ? 'description' : 'excerpt';
        $fields['post_excerpt'] = array_key_exists($excerptKey, $patch) ? (string) $patch[$excerptKey] : (string) ($titleSource instanceof \WP_Post ? $titleSource->post_excerpt : $main->post_excerpt);

        $pendingPatch = array_diff_key($patch, array_flip(self::DRAFT_SETTINGS));
        $liveSettings = $this->sources->settings(self::asLive($fresh));
        $pending = $reset ? [] : (array) ($marker['pending'] ?? $base->pendingSettings);
        $marker['pending'] = self::mergePending($pending, $pendingPatch, $liveSettings);

        if ($existing !== null) {
            self::captureDraft($existing);
        }
        $savedId = self::liveTemplateGuarded($mainId, fn (): int => self::otherAutosavesGuarded($mainId, function () use ($existing, $fields, $main): int {
            if ($existing !== null) {
                // wp_create_post_autosave() updates an existing autosave the same way (wp-admin/includes/post.php).
                // page_template '' keeps wp_insert_post from checking the main post's template against
                // the (empty) templates of post type revision.
                $r = wp_update_post(wp_slash(['ID' => $existing, 'page_template' => ''] + $fields), true);
            } else {
                // wp-includes/revision.php _wp_put_post_revision(): slashes the data itself, author = acting user.
                $data = get_post($main->ID, ARRAY_A);
                $r = _wp_put_post_revision(array_merge(is_array($data) ? $data : [], $fields), true);
            }
            if (is_wp_error($r) || (int) $r <= 0) {
                throw self::internal('autosave save', $r);
            }
            return (int) $r;
        }));
        $created = $existing === null;
        $previous = $created ? null : ['ID' => $existing, 'post_content' => $this->sources->content($base->targetId === $existing ? $base : self::asDraft($fresh, $existing))];
        if ($reset && !$created) {
            $previous = null;
        }

        $warnings = array_merge($warnings, $this->checkStored($fresh, $savedId, $content, $blocks, static function () use ($created, $savedId, $previous): void {
            if ($created) {
                wp_delete_post_revision($savedId);
            } elseif ($previous !== null) {
                wp_update_post(wp_slash($previous + ['page_template' => '']));
            }
        }));

        $this->ensureNewer($savedId, $mainId);
        // update_metadata on the autosave id: update_post_meta would redirect to the parent (01 §5.1).
        update_metadata('post', $savedId, DocumentResolver::DRAFT_META, $marker);

        $autosave = get_post($savedId);
        if ($autosave instanceof \WP_Post && $marker['pending'] === [] && ($marker['unmaterialized'] ?? []) === []
            && (string) $autosave->post_content === (string) $main->post_content
            && (string) $autosave->post_title === (string) $main->post_title
            && (string) $autosave->post_excerpt === (string) $main->post_excerpt) {
            // As wp_create_post_autosave() does when the autosave equals the post (wp-admin/includes/post.php).
            wp_delete_post_revision($savedId);
            $warnings[] = Result::blockWarning(ErrorCodes::GB_DRAFT_MATCHES_LIVE, [], null, null, null, $fresh->doc);
        }
        clean_post_cache($savedId);
        clean_post_cache($mainId);

        return ['warnings' => $warnings, 'saved_id' => $savedId];
    }

    /**
     * Insert the override post of a theme-file template (01 §5.3), as WP_REST_Templates_Controller::
     * prepare_item_for_database builds one from a theme template (post_name = slug, wp_theme term, area
     * term for parts, meta origin), status draft (publish for target live).
     *
     * @param array<string,mixed> $patch
     */
    private function createOverride(DocumentRef $fresh, string $content, array $patch, bool $live): int
    {
        $file = get_block_file_template($fresh->id, $fresh->postType);
        if (!$file instanceof \WP_Block_Template) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Document', 'id' => $fresh->doc, 'doc' => $fresh->doc, 'reason' => 'theme_file_missing']);
        }
        $postarr = [
            'post_type' => $fresh->postType,
            'post_status' => $live ? 'publish' : 'draft',
            'post_name' => (string) $file->slug,
            'post_title' => array_key_exists('title', $patch) ? (string) $patch['title'] : (string) $file->title,
            'post_excerpt' => array_key_exists('description', $patch) ? (string) $patch['description'] : (string) $file->description,
            'post_content' => $content,
            'meta_input' => ['origin' => (string) $file->source],
        ];
        $id = wp_insert_post(wp_slash($postarr), true);
        if (is_wp_error($id) || (int) $id <= 0) {
            throw self::internal('wp_insert_post', $id);
        }
        $id = (int) $id;
        // tax_input needs the assign_terms capability inside wp_insert_post; the terms are set directly.
        wp_set_object_terms($id, (string) $file->theme, 'wp_theme');
        if ($fresh->kind === DocumentRef::KIND_TEMPLATE_PART) {
            $area = array_key_exists('area', $patch) ? (string) $patch['area'] : (string) ($file->area ?? '');
            // _filter_block_template_part_area() (wp-includes/block-template-utils.php) maps unknown areas to uncategorized.
            wp_set_object_terms($id, function_exists('_filter_block_template_part_area') ? _filter_block_template_part_area($area) : $area, 'wp_template_part_area');
        }
        return $id;
    }

    /**
     * Step 9 (safety floor rule 2 after the save): the stored content must parse to the intended blocks.
     * A structural difference runs $restore and refuses; a byte-only one warns gb_content_filtered.
     *
     * @return list<array<string,mixed>>
     */
    private function checkStored(DocumentRef $fresh, int $postId, string $content, array $blocks, callable $restore): array
    {
        clean_post_cache($postId);
        $stored = get_post($postId);
        $storedContent = $stored instanceof \WP_Post ? (string) $stored->post_content : '';
        if ($storedContent === $content) {
            return [];
        }
        $problem = Structural::reparseProblem($blocks, Tree::parse($storedContent)->blocks(), false);
        if ($problem !== null) {
            $restore();
            clean_post_cache($postId);
            throw self::reparse($fresh, 'after the save: ' . $problem);
        }
        return [Result::blockWarning(ErrorCodes::GB_CONTENT_FILTERED, [], null, null, null, $fresh->doc)];
    }

    /**
     * Step 6: the markup of every KEY_MAKE block (02 §1), the unmaterialized list (02 §5.5) and per-op
     * markup counts.
     *
     * @param list<array<string,mixed>> $blocks
     * @param array<string,mixed> $marker the source's draft marker
     * @return array{blocks:list<array<string,mixed>>,unmaterialized:list<string>,new_unmaterialized:list<string>,marker:array<string,mixed>,by_op:array<int,array<string,int>>}
     */
    private function makeMarkup(array $blocks, Structural $structural, DocumentRef $doc, array $marker): array
    {
        $previousKeys = array_flip(array_map('strval', (array) ($marker['unmaterialized_keys'] ?? [])));
        $state = ['unmaterialized' => [], 'new' => [], 'keys' => [], 'by_op' => []];
        $walk = function (array $list, string $prefix, bool $top) use (&$walk, &$state, $structural, $doc, $previousKeys): array {
            $i = 0;
            foreach ($list as $k => $block) {
                if (!is_array($block) || ($top && Tree::isGap($block))) {
                    continue;
                }
                $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
                $i++;
                $inner = $walk(Tree::innerOf($block), $path, false);
                $block['innerBlocks'] = $inner;
                if (isset($block[self::KEY_MAKE]) && is_array($block[self::KEY_MAKE])) {
                    [$block, $kind] = $this->make($block, $structural, $doc, $path);
                    $op = $block[self::KEY_MAKE]['i'] ?? null;
                    if (is_int($op)) {
                        $state['by_op'][$op][$kind] = ($state['by_op'][$op][$kind] ?? 0) + 1;
                    }
                    unset($block[self::KEY_MAKE]);
                    if ($kind === 'unmaterialized') {
                        $state['unmaterialized'][] = $path;
                        $state['new'][] = $path;
                        $state['keys'][] = self::unmaterializedKey($block);
                    }
                } elseif (($block['blockName'] ?? null) !== null && isset($previousKeys[self::unmaterializedKey($block)])) {
                    // Still unmaterialized from an earlier write (the key survives moves).
                    $state['unmaterialized'][] = $path;
                    $state['keys'][] = self::unmaterializedKey($block);
                }
                $list[$k] = $block;
            }
            return array_values($list);
        };
        $out = $walk($blocks, '', true);
        $marker['unmaterialized'] = $state['unmaterialized'];
        $marker['unmaterialized_keys'] = array_values(array_unique($state['keys']));

        return ['blocks' => $out, 'unmaterialized' => $state['unmaterialized'], 'new_unmaterialized' => $state['new'], 'marker' => $marker, 'by_op' => $state['by_op']];
    }

    /**
     * The markup of one block: [block, markup path].
     *
     * @param array<string,mixed> $block
     * @return array{0:array<string,mixed>,1:string}
     */
    private function make(array $block, Structural $structural, DocumentRef $doc, string $path): array
    {
        $make = $block[self::KEY_MAKE];
        $name = (string) ($block['blockName'] ?? Tree::FREEFORM);
        $attrs = is_array($make['attrs'] ?? null) ? $make['attrs'] : Tree::attrsOf($block);
        $html = isset($make['html']) && is_string($make['html']) ? $make['html'] : null;
        $inner = Tree::innerOf($block);
        $n = count($inner);

        if (($block['blockName'] ?? null) === null || $name === Tree::FREEFORM) {
            // Classic content (allow_html checked by L0): its content, byte for byte (01 §4).
            $content = $html ?? (string) ($attrs['content'] ?? '');
            return [Tree::freeformBlock($content) + [self::KEY_MAKE => $make], 'caller'];
        }
        $schemas = (array) $this->rules->attributes($name);
        $facts = $this->optional(fn () => $this->registry->type($name), null);
        $fingerprint = is_array($facts) ? ($facts['fingerprint'] ?? null) : null;

        if ($name === 'core/html') {
            // core/html: its content verbatim as the markup, between the delimiters (02 §3 "on request"; allow_html
            // is L0 rule 7), on every release. 6.9 / 7.0 source `content` raw; 7.1+ has no source, save() null
            // and no renderer: the editor keeps the HTML as the block's inner content (blocks.js
            // serializeInnerContent, "Only the Custom HTML block stores static inner content") and deprecates
            // the `content` attribute, so the attribute-only form renders nothing (EVAL-F1). The html comes from
            // the caller's html, else `content`, else the block's own markup; `content` never goes in the
            // delimiter.
            $content = $html ?? (is_string($attrs['content'] ?? null) ? $attrs['content'] : self::ownMarkup($block));
            return [$this->fromHtml($block, self::commentAttrs($name, self::delimiterAttrs(array_diff_key($attrs, ['content' => true]), $schemas), $fingerprint), $content, $make), 'caller'];
        }

        // 1. dynamic (02 §1 path 1); a runtime `save: "none"` result (Materializer::accept()) is one too.
        $kind = CoreSave::save($name, is_string($fingerprint) ? $fingerprint : null);
        if (!empty($make[self::MAKE_DYNAMIC]) || $kind === CoreSave::NONE || $kind === CoreSave::INNER_ONLY || (is_array($facts) && in_array($facts['save'] ?? null, ['none', 'inner_only'], true))) {
            return [$this->assemble($block, self::commentAttrs($name, self::delimiterAttrs($attrs, $schemas), $fingerprint), self::slotContent($n), $make), 'dynamic'];
        }

        // 2. generator (02 §1 path 2).
        $generator = $this->generators[$name] ?? null;
        // A caller's html may be the only carrier of the sourced attributes (gb_push / gb_build send stored
        // markup with delimiter attributes only): the generator would write them empty, so with html it is
        // used only when every sourced attribute is given (else the caller path checks the html).
        if ($generator !== null && ($html === null || !self::missesSourced($attrs, $schemas)) && $this->proven($name, $facts) && $this->claims($generator, $name, $attrs, $n)) {
            $generated = $this->optional(fn () => $generator->save($name, $attrs, $n), null);
            if (is_string($generated)) {
                $problem = $structural->markupProblem($name, $attrs, $generated, $n);
                if ($problem !== null) {
                    throw new EngineError(ErrorCodes::GB_MARKUP_MISMATCH, ['path' => $path, 'name' => $name, 'reason' => 'generator: ' . $problem]);
                }
                return [$this->fromHtml($block, self::commentAttrs($name, self::delimiterAttrs($attrs, $schemas), $fingerprint), $generated, $make), 'generator'];
            }
        }

        // 3. caller markup (02 §1 path 3).
        if ($html !== null) {
            $problem = $structural->markupProblem($name, $attrs, $html, $n);
            if ($problem !== null) {
                throw new EngineError(ErrorCodes::GB_MARKUP_MISMATCH, ['path' => $path, 'name' => $name, 'reason' => $problem]);
            }
            return [$this->fromHtml($block, self::commentAttrs($name, self::delimiterAttrs($attrs, $schemas), $fingerprint), $html, $make), 'caller'];
        }

        // 5. unmaterialized (02 §5.5): every attribute in the delimiter, the previous markup kept.
        $all = [];
        foreach ($attrs as $k => $v) {
            if ($v !== null) {
                $all[$k] = $v;
            }
        }
        $content = Tree::contentOf($block);
        if (count(array_filter($content, 'is_null')) !== $n) {
            $content = self::slotContent($n);
        }
        return [$this->assemble($block, self::commentAttrs($name, $all, $fingerprint), $content, $make), 'unmaterialized'];
    }

    /** A block's own markup without its inner-block slots, trimmed of the framing new lines. @param array<string,mixed> $block */
    private static function ownMarkup(array $block): string
    {
        $parts = [];
        foreach (Tree::contentOf($block) as $chunk) {
            $parts[] = $chunk === null ? Tree::INNER_MARKER : (string) $chunk;
        }
        return trim(implode('', $parts), "\n");
    }

    /** @param array<string,mixed> $block @param array<string,mixed> $attrs @param list<string|null> $content */
    private function assemble(array $block, array $attrs, array $content, array $make): array
    {
        $block['attrs'] = $attrs;
        $block = Tree::withContent($block, $content);
        $block[self::KEY_MAKE] = $make;
        return $block;
    }

    /** @param array<string,mixed> $block @param array<string,mixed> $attrs */
    private function fromHtml(array $block, array $attrs, string $html, array $make): array
    {
        $made = Tree::make((string) $block['blockName'], $attrs, Tree::innerOf($block), self::framed($html));
        foreach ($block as $k => $v) {
            if (!array_key_exists($k, $made)) {
                $made[$k] = $v;
            }
        }
        $made[self::KEY_MAKE] = $make;
        return $made;
    }

    /**
     * Whether the generator claims save() of these attributes byte-exact (CoreGenerator::covers(), P3-M 65).
     * An unclaimed block takes the next path (caller html, else unmaterialized); its best-effort markup is
     * never stored. A generator without covers() claims everything it is registered for.
     *
     * @param object $generator
     * @param array<string,mixed> $attrs
     */
    private function claims($generator, string $name, array $attrs, int $n): bool
    {
        if (!method_exists($generator, 'covers')) {
            return true;
        }
        return (bool) $this->optional(fn () => $generator->covers($name, $attrs, $n), false);
    }

    /**
     * Whether $attrs leaves out a sourced attribute of the schema (block.json `source`: html, rich-text,
     * attribute, text, query, raw), whose value then lives only in the markup.
     *
     * @param array<string,mixed> $attrs
     * @param array<string,mixed> $schemas
     */
    private static function missesSourced(array $attrs, array $schemas): bool
    {
        foreach ($schemas as $key => $schema) {
            if (is_array($schema) && isset($schema['source']) && !array_key_exists($key, $attrs)) {
                return true;
            }
        }
        return false;
    }

    /** Whether a generator may be used for $name on this site (02 §3, §4). */
    private function proven(string $name, ?array $facts): bool
    {
        $proven = is_array($facts) && !empty($facts['generator_proven']);
        // The proof data (Markup\Fingerprint::proven(), via the catalogue) decides; the filter is an override
        // (true: use an unproven generator, e.g. on an internal site; false: never generate).
        return (bool) apply_filters('wpos_gb_generator_proven', $proven, $name, is_array($facts) ? ($facts['fingerprint'] ?? null) : null);
    }

    /**
     * Step 7: run the save filters WordPress will run on post_content for the acting user
     * (sanitize_post_field( 'post_content', …, 'db' ): pre_post_content and content_save_pre, where kses and
     * wp_strip_custom_css_from_blocks hook, wp-includes/post.php / kses.php / block-supports/custom-css.php),
     * and refuse a structural change.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private function predictFilters(DocumentRef $doc, array $blocks, string $content): array
    {
        $postId = (int) ($doc->targetId ?? $doc->postId ?? 0);
        $filtered = wp_unslash((string) sanitize_post_field('post_content', wp_slash($content), $postId, 'db'));
        if ($filtered === $content) {
            return [];
        }
        $reparsed = Tree::parse($filtered)->blocks();
        $warnings = [];
        $problem = Structural::reparseProblem($blocks, $reparsed, false);
        if ($problem !== null) {
            // A stripped style.css (custom CSS without edit_css) is predicted, not a mismatch (02 §2.2).
            $withoutCss = self::withoutCustomCss($blocks, $stripped);
            if ($stripped !== [] && Structural::reparseProblem($withoutCss, $reparsed, false) === null) {
                foreach ($stripped as $p) {
                    $warnings[] = Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS_STRIPPED, [], null, $p);
                }
                $blocks = $withoutCss;
            } else {
                throw self::reparse($doc, 'the save filters for this user change it: ' . $problem);
            }
        }
        foreach (Structural::markupChanges($blocks, $reparsed) as $p) {
            $warnings[] = Result::blockWarning(ErrorCodes::GB_HTML_FILTERED, [], null, $p);
        }
        return $warnings;
    }

    /**
     * Decision C: every unknown block of the current tree must still be in the new one with its bytes
     * (else drop_unknown, gb_unknown_dropped); an unknown block the new tree holds must be one of them.
     *
     * @return list<array<string,mixed>>
     */
    private function unknownBlocks(Tree $current, Tree $next, WriteOptions $opts, DocumentRef $doc): array
    {
        $bytes = static function (Tree $t): array {
            $out = [];
            foreach (Tree::preorder($t->blocks()) as $e) {
                if (!isset($e['block'][self::KEY_MAKE]) && Tree::isUnknown($t, $e['block'])) {
                    $key = serialize_block($e['block']);
                    $out[$key] = ($out[$key] ?? []);
                    $out[$key][] = Tree::nameOf($e['block']);
                }
            }
            return $out;
        };
        $before = $bytes($current);
        $after = $bytes($next);
        foreach ($after as $key => $names) {
            if (!isset($before[$key])) {
                throw new EngineError(ErrorCodes::GB_UNKNOWN_BLOCK, ['doc' => $doc->doc, 'names' => implode(', ', array_unique($names))]);
            }
        }
        $dropped = [];
        foreach ($before as $key => $names) {
            $missing = count($names) - count($after[$key] ?? []);
            for ($k = 0; $k < $missing; $k++) {
                $dropped[] = $names[0];
            }
        }
        if ($dropped === []) {
            return [];
        }
        if (!$opts->dropUnknown) {
            throw new EngineError(ErrorCodes::GB_UNKNOWN_BLOCK, ['doc' => $doc->doc, 'names' => implode(', ', array_values(array_unique($dropped))), 'needs' => 'drop_unknown']);
        }
        return [Result::blockWarning(ErrorCodes::GB_UNKNOWN_DROPPED, ['names' => implode(', ', array_values(array_unique($dropped)))], null, null, null, $doc->doc)];
    }

    /**
     * The main post's own fields of a settings patch.
     *
     * @param array<string,mixed> $patch
     * @return array<string,string>
     */
    private static function postFields(DocumentRef $doc, array $patch): array
    {
        $out = [];
        if (array_key_exists('title', $patch)) {
            $out['post_title'] = (string) $patch['title'];
        }
        if (array_key_exists('excerpt', $patch) && !$doc->isTemplateKind()) {
            $out['post_excerpt'] = (string) $patch['excerpt'];
        }
        if (array_key_exists('description', $patch) && $doc->isTemplateKind()) {
            $out['post_excerpt'] = (string) $patch['description'];
        }
        if (array_key_exists('slug', $patch) && !$doc->isTemplateKind() && is_string($patch['slug'])) {
            $out['post_name'] = $patch['slug'];
        }
        return $out;
    }

    /**
     * The settings that live outside the post row, applied to the main post (or the override).
     *
     * @param array<string,mixed> $patch
     */
    private function applyMainSettings(DocumentRef $doc, int $postId, array $patch): void
    {
        if (array_key_exists('template', $patch)) {
            // wp-includes/post-template.php get_page_template_slug() reads _wp_page_template.
            $t = $patch['template'];
            is_string($t) && $t !== '' && $t !== 'default' ? update_post_meta($postId, '_wp_page_template', $t) : delete_post_meta($postId, '_wp_page_template');
        }
        if (array_key_exists('featured_image', $patch)) {
            $img = (int) ($patch['featured_image'] ?? 0);
            // wp-includes/post.php set_post_thumbnail() / delete_post_thumbnail().
            $img > 0 ? set_post_thumbnail($postId, $img) : delete_post_thumbnail($postId);
        }
        if (array_key_exists('area', $patch) && $doc->kind === DocumentRef::KIND_TEMPLATE_PART) {
            $area = (string) $patch['area'];
            wp_set_object_terms($postId, function_exists('_filter_block_template_part_area') ? _filter_block_template_part_area($area) : $area, 'wp_template_part_area');
        }
        if (array_key_exists('sync', $patch) && $doc->kind === DocumentRef::KIND_PATTERN) {
            // wp_pattern_sync_status: "unsynced", or absent for synced (wp-includes/post.php).
            $patch['sync'] === 'unsynced' ? update_post_meta($postId, 'wp_pattern_sync_status', 'unsynced') : delete_post_meta($postId, 'wp_pattern_sync_status');
        }
        if (isset($patch['meta']) && is_array($patch['meta'])) {
            foreach ($patch['meta'] as $key => $value) {
                $value === null ? delete_post_meta($postId, (string) $key) : update_post_meta($postId, (string) $key, wp_slash($value));
            }
        }
    }

    /**
     * Make an autosave strictly newer than the main post (01 §5.4 same-second fix; draft adopt). The dates
     * are written straight to the posts table (wp_update_post would date it now and run every save hook);
     * the undo ledger records the draft first (captureDraft).
     */
    private function ensureNewer(int $autosaveId, int $postId): void
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN (%d, %d)", $autosaveId, $postId));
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
        $wpdb->update($wpdb->posts, ['post_modified_gmt' => $want, 'post_modified' => get_date_from_gmt($want)], ['ID' => $autosaveId]);
        clean_post_cache($autosaveId);
    }

    /** Record a block draft in the undo ledger before a change that fires no hook (no-op outside a run). */
    private static function captureDraft(int $autosaveId): void
    {
        if ($autosaveId > 0 && class_exists(self::UNDO_RECORDER) && method_exists(self::UNDO_RECORDER, 'captureBlockDraft')) {
            call_user_func([self::UNDO_RECORDER, 'captureBlockDraft'], $autosaveId);
        }
    }

    /** @return array<string,mixed> the decoded draft marker of the source (empty when none) */
    private function marker(DocumentRef $base): array
    {
        if ($base->targetId === null) {
            return [];
        }
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', $base->targetId, DocumentResolver::DRAFT_META, true));
        return is_array($marker) ? $marker : [];
    }

    /** @return array<string,int> */
    private function counts(Tree $tree, int $unmaterialized): array
    {
        $counts = $tree->counts();
        $counts['unmaterialized'] = $unmaterialized;
        return $counts;
    }

    private function conflict(DocumentRef $doc, string $given, string $current, Tree $currentTree, ?Tree $proposed): EngineError
    {
        $data = ['doc' => $doc->doc, 'base_hash' => $given, 'current_base_hash' => $current];
        if ($proposed !== null) {
            $diff = $this->optional(fn () => $this->diff->conflict($currentTree, $proposed, BlockDiff::CONFLICT_LIMIT), null);
            if (is_array($diff)) {
                $data['diff'] = $diff;
            }
        }
        return new EngineError(ErrorCodes::GB_CONFLICT, $data);
    }

    /**
     * @param mixed $plan
     * @return array{tree:Tree,settings:?array,ops:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>,changed:bool}
     */
    private static function plan($plan): array
    {
        if ($plan instanceof Tree) {
            return ['tree' => $plan, 'settings' => null, 'ops' => [], 'refs' => [], 'warnings' => [], 'changed' => true];
        }
        if (!is_array($plan) || !($plan['tree'] ?? null) instanceof Tree) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'the write callback returned no Tree']);
        }
        return [
            'tree' => $plan['tree'],
            'settings' => is_array($plan['settings'] ?? null) ? $plan['settings'] : null,
            'ops' => array_values((array) ($plan['ops'] ?? [])),
            'refs' => (array) ($plan['refs'] ?? []),
            'warnings' => array_values((array) ($plan['warnings'] ?? [])),
            'changed' => (bool) ($plan['changed'] ?? true),
        ];
    }

    /**
     * The settings patch without keys that would change nothing.
     *
     * @param array<string,mixed>|null $patch
     * @param array<string,mixed> $current
     * @return array<string,mixed>
     */
    private static function cleanPatch(?array $patch, array $current): array
    {
        if ($patch === null) {
            return [];
        }
        $out = [];
        foreach ($patch as $key => $value) {
            if (!in_array($key, self::SETTINGS, true)) {
                throw EngineError::invalidInput("unknown setting \"{$key}\"", ['key' => $key]);
            }
            if ($key !== 'meta' && array_key_exists($key, $current) && $current[$key] === $value) {
                continue;
            }
            if ($key !== 'meta' && !array_key_exists($key, $current) && $value === null) {
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $blocks @return list<string> paths of KEY_MAKE blocks */
    private static function madePaths(array $blocks): array
    {
        $out = [];
        foreach (Tree::preorder($blocks) as $e) {
            if (isset($e['block'][self::KEY_MAKE])) {
                $out[] = $e['path'];
            }
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $blocks @return array<string,string> */
    private static function refsOf(array $blocks): array
    {
        $out = [];
        foreach (Tree::preorder($blocks) as $e) {
            $ref = $e['block'][Tree::KEY_REF] ?? null;
            if (is_string($ref) && $ref !== '') {
                $out[$ref] = $e['path'];
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $ops
     * @param array<int,array<string,int>> $byOp
     * @return list<array<string,mixed>>
     */
    private static function withMarkupCounts(array $ops, array $byOp): array
    {
        foreach ($ops as $k => $row) {
            $i = is_array($row) ? ($row['i'] ?? null) : null;
            if (is_int($i) && isset($byOp[$i]) && !isset($row['markup'])) {
                $ops[$k]['markup'] = $byOp[$i];
            }
        }
        return array_values($ops);
    }

    /**
     * $blocks with `style.css` removed (custom CSS core strips for users without edit_css), and the paths.
     *
     * @param list<array<string,mixed>> $blocks
     * @param list<string>|null $paths out
     * @return list<array<string,mixed>>
     */
    private static function withoutCustomCss(array $blocks, ?array &$paths, string $prefix = '', bool $top = true): array
    {
        $paths ??= [];
        $i = 0;
        foreach ($blocks as $k => $b) {
            if (!is_array($b) || ($top && Tree::isGap($b))) {
                continue;
            }
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $i++;
            $attrs = Tree::attrsOf($b);
            if (isset($attrs['style']['css'])) {
                unset($attrs['style']['css']);
                if ($attrs['style'] === []) {
                    unset($attrs['style']);
                }
                $b['attrs'] = $attrs;
                $paths[] = $path;
            }
            $b['innerBlocks'] = self::withoutCustomCss(Tree::innerOf($b), $paths, $path, false);
            $blocks[$k] = $b;
        }
        return $blocks;
    }

    /** A copy of $doc reading the autosave $draftId (draft adopt). */
    private static function asDraft(DocumentRef $doc, int $draftId): DocumentRef
    {
        return new DocumentRef(
            $doc->doc, $doc->kind, $doc->id, $doc->postId, $doc->postType, $doc->status, $doc->title,
            DocumentRef::SOURCE_DRAFT, $draftId, true, false, DocumentRef::STORAGE_AUTOSAVE, $doc->draftIsOurs,
            $doc->pendingSettings, $doc->theme, $doc->area, $doc->origin, $doc->hasThemeFile, $doc->isElementor,
            $doc->lockedBy, $doc->editUrl, $doc->viewUrl, $draftId, $doc->slug,
        );
    }

    /** A copy of $doc reading the main post (live settings). */
    private static function asLive(DocumentRef $doc): DocumentRef
    {
        return new DocumentRef(
            $doc->doc, $doc->kind, $doc->id, $doc->postId, $doc->postType, $doc->status, $doc->title,
            DocumentRef::SOURCE_LIVE, $doc->postId, false, false, null, false,
            [], $doc->theme, $doc->area, $doc->origin, $doc->hasThemeFile, $doc->isElementor,
            $doc->lockedBy, $doc->editUrl, $doc->viewUrl, $doc->draftId, $doc->slug,
        );
    }

    private static function reparse(DocumentRef $doc, string $reason): EngineError
    {
        return new EngineError(ErrorCodes::GB_REPARSE_MISMATCH, ['doc' => $doc->doc, 'reason' => $reason]);
    }

    /** @param mixed $result */
    private static function internal(string $where, $result): EngineError
    {
        $data = ['where' => $where];
        if ($result instanceof \WP_Error) {
            $data['wp_error'] = ['code' => $result->get_error_code(), 'message' => $result->get_error_message()];
        }
        return EngineError::ofRole(EngineError::ROLE_INTERNAL, $data);
    }

    /**
     * Run a collaborator that may still be a placeholder: not implemented gives $default.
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
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
