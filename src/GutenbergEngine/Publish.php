<?php
/**
 * gb_publish: drafts, override drafts, pending settings and the staged kit made live, in kit →
 * patterns → parts → navigation → templates → posts order (04 §3).
 *
 * Per document (04 §3.1), one item at a time in publish order, each under its own mutex:
 *  1. resolve for a write (DocumentResolver; edit_post / edit_theme_options, the Elementor refusal); publish_post
 *     (the type's publish_posts capability) when the status changes to publish or the document is published;
 *  2. locks (Concurrency\Locks, else the resolver's post-lock holder: gb_locked unless force), the mutex, and
 *     base_hashes[doc] against the current source (gb_conflict unless force);
 *  3. guards: a stale draft is gb_draft_stale (always); unmaterialized blocks (_wpos_gb_draft.unmaterialized) are
 *     gb_unmaterialized unless force (safety floor rule 6, then a gb_unmaterialized warning); the stored L2 verdict
 *     for the draft's base_hash with invalid blocks is gb_invalid_block unless force (then a warning). No verdict
 *     while the document holds blocks that need one: gb_not_editor_validated. Its data carries `runtime`: a
 *     gb_validate mode "editor" job for the document as published when the editor runtime can issue one (its
 *     results posted to gb_validate store the verdict), else `"unreachable"` (03 §5.2: publish never waits on it);
 *  4. promote:
 *     - autosave draft: wp_update_post() of the main post with the autosave's title, content and excerpt (so
 *       revisions, save_post and caches behave as an editor save), under a pre_delete_post guard that keeps
 *       other users' autosaves; then the pending settings (decision E: slug, template, featured image, meta,
 *       area, sync; title/excerpt/description for templates), then wp_delete_post_revision() of the acting user's
 *       autosave;
 *     - converted Elementor document (FromElementor::pendingConversion, GB-FROM-EL): _elementor_edit_mode and the
 *       conversion marker deleted after the promotion, under the wpos_el_ mutex taken before the gb one (04 §11.4);
 *     - override draft: its pending settings, then wp_update_post( post_status publish ), which makes it the live
 *       template (get_block_templates() queries publish posts, block-template-utils.php:1176-1181), and its
 *       draft marker is deleted;
 *  5. a template or part the engine created as a draft (draft marker `created`, Ops\Create) is published whatever
 *     `status` says (03 §7, P5-T 9), and its marker loses `created`;
 *     status "publish" on an unpublished document: wp_update_post to publish, wp_publish_post for a scheduled
 *     post (keeping its date; wp_insert_post turns publish + a future date back into future); "keep" keeps it;
 *  6. promoted from the state before and after (the main post's title/content/excerpt/name/status, the override's
 *     status, the draft's existence), never from a flag; status, base_hash, view_url.
 *
 * Kit (04 §3.3, decision I): admin scope (when a WPOS token carries the request) and edit_theme_options; the
 * staged kit's kit_hash against base_hashes.kit; a stale staged kit is gb_draft_stale, a corrupt one gb_corrupt_data
 * (Kit\GlobalStyles). Staged section styles are flipped to live and registered in this request, the staged layer is
 * saved through core's controller in process (rest_do_request PUT /wp/v2/global-styles/<id>,
 * WP_REST_Global_Styles_Controller::update_item, so validate_custom_css, edit_css and the wp_global_styles
 * revision apply; the post is created first with get_user_data_from_wp_global_styles( $theme, true )), then the
 * font families the staged batch uninstalled are deleted (Kit\Fonts::deleteFamilies, their files recorded for undo),
 * the staged option is cleared (Kit\Staging) and the kit caches cleared (GB-KIT, P5).
 *
 * `site` names a gb_site plan (GB-SITE, P5; Site\SitePlan::stored): its items in plan order, published in publish
 * order. A document the plan created is published with status publish whatever `status` says (an unpublished new page
 * or custom template is not a draft, so `keep` would leave it unpublished, WORKPLAN P5-T 9 / P5-S); the plan's front
 * page is set (show_on_front / page_on_front) once it is published (03 §11). An unknown plan is gb_not_found.
 *
 * Failure: the first failing item stops the call. When an earlier item was published the call answers `partial`
 * with the failing item's error and the rest `skipped`; when none was, the item's error is the call's error.
 *
 * Owner: GB-PUBLISH. Spec: 04 §3, 03 §5.2, §5.4 rule 6.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Concurrency\Locks;
use WPOS\GutenbergEngine\Concurrency\Mutex;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Convert\FromElementor;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\Kit\Fonts;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\SectionStyles;
use WPOS\GutenbergEngine\Kit\Staging;
use WPOS\GutenbergEngine\Markup\Materializer;
use WPOS\GutenbergEngine\Site\SitePlan;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\EditorBridge;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Publish
{
    public const STATUS_KEEP = 'keep';
    public const STATUS_PUBLISH = 'publish';

    /** Publish order (04 §3). */
    public const ORDER = ['kit' => 0, 'pattern' => 1, 'template_part' => 2, 'navigation' => 3, 'template' => 4, 'post' => 5];

    /** The L2 verdict transient (02 §5.4: keyed by doc and base_hash, 24 h): prefix + md5(doc|base_hash). */
    public const VERDICT_PREFIX = 'wpos_gb_l2_';

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly Sources $sources = new Sources(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly Locks $locks = new Locks(),
    ) {
    }

    /**
     * The gb_publish result. Exactly one of $items, $site is usually given (OpParser checks at least one).
     *
     * @param list<string>|null $items
     * @param array<string,string> $baseHashes
     * @return array<string,mixed>
     */
    public function publish(?array $items, ?string $site, array $baseHashes, string $status, bool $force): array
    {
        if (!in_array($status, [self::STATUS_KEEP, self::STATUS_PUBLISH], true)) {
            throw EngineError::invalidInput('status must be "keep" or "publish"', ['status' => $status]);
        }
        $items = self::itemsOf($items, $site);
        $plan = $site !== null && $site !== '' ? SitePlan::stored($site) : null;

        $rows = [];
        $warnings = [];
        $done = 0;
        foreach ($items as $n => $item) {
            try {
                [$row, $w] = $item === 'kit'
                    ? $this->publishKit($baseHashes['kit'] ?? null)
                    : $this->publishDocument($item, $baseHashes[$item] ?? null, SitePlan::publishStatus($plan, $item, $status), $force);
            } catch (EngineError $e) {
                if ($done === 0) {
                    throw $e;
                }
                $rows[] = ['doc' => $item, 'outcome' => 'failed', 'error' => $e->envelope()['error'] ?? ['code' => $e->errorCode()]];
                foreach (array_slice($items, $n + 1) as $rest) {
                    $rows[] = ['doc' => $rest, 'outcome' => 'skipped'];
                }
                $rows = self::withFrontPageUrl($rows, $plan, SitePlan::publishFrontPage($plan));
                return self::result('partial', $rows, $warnings);
            }
            $rows[] = $row;
            array_push($warnings, ...$w);
            $done++;
        }

        $rows = self::withFrontPageUrl($rows, $plan, SitePlan::publishFrontPage($plan));
        $saved = array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'saved') !== [];
        return self::result($saved ? 'saved' : 'noop', $rows, $warnings);
    }

    /**
     * The front page's row with the view_url it has now that it is the front page (`/`): rows are made before the
     * plan's front page is set, so it read as /<slug>/ (EVAL-F1).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function withFrontPageUrl(array $rows, ?array $plan, bool $set): array
    {
        $front = $plan['front_page'] ?? null;
        if (!$set || !is_string($front) || preg_match('~^post:(\d+)$~', $front, $m) !== 1) {
            return $rows;
        }
        foreach ($rows as $k => $r) {
            if (($r['doc'] ?? null) === $front && array_key_exists('view_url', $r)) {
                $url = get_permalink((int) $m[1]);
                $rows[$k]['view_url'] = is_string($url) ? $url : $r['view_url'];
            }
        }
        return $rows;
    }

    // -----------------------------------------------------------------
    // Pure helpers (shared with Discard)
    // -----------------------------------------------------------------

    /**
     * The items in publish order (04 §3), duplicates dropped; `site` adds a gb_site plan's items (gb_not_found when unknown).
     *
     * @param list<string>|null $items
     * @return list<string>
     */
    public static function itemsOf(?array $items, ?string $site): array
    {
        if ($site !== null && $site !== '') {
            // The plan's items (GB-SITE), with any items given besides.
            $items = array_merge(SitePlan::itemsOf($site), $items ?? []);
        }
        if ($items === null || $items === []) {
            throw EngineError::invalidInput('give items (document references and/or "kit") or site');
        }
        $items = array_values(array_unique(array_map('strval', $items)));
        foreach ($items as $item) {
            if ($item !== 'kit' && !DocumentRef::isReference($item)) {
                throw EngineError::invalidInput("\"{$item}\" is not a document reference or \"kit\"", ['item' => $item]);
            }
        }
        $rank = static fn (string $i): int => self::ORDER[$i === 'kit' ? 'kit' : substr($i, 0, (int) strpos($i, ':'))] ?? 99;
        $order = array_flip($items);
        usort($items, static fn (string $a, string $b): int => [$rank($a), $order[$a]] <=> [$rank($b), $order[$b]]);
        return $items;
    }

    /** True when the user holding the post lock refuses the write (04 §9: the acting user's own lock never does). */
    public static function lockRefuses(?int $lockedBy, int $actingUser, bool $force): bool
    {
        return !$force && $lockedBy !== null && $lockedBy > 0 && $lockedBy !== $actingUser;
    }

    /** 04 §3.1 step 1: publish_post when the status changes to publish or the document is published. */
    public static function needsPublishCapability(string $currentStatus, string $requested): bool
    {
        return $currentStatus === 'publish' || $requested === self::STATUS_PUBLISH;
    }

    /**
     * The decoded L2 verdict for $baseHash: [has verdict, invalid count]. Shape (GB-VALIDATE, 02 §5.4):
     * {base_hash, invalid: int|list, ...}; a verdict for another base_hash is no verdict.
     *
     * @return array{0:bool,1:int}
     */
    public static function verdict(mixed $raw, string $baseHash): array
    {
        if (!is_array($raw) || ($raw['base_hash'] ?? null) !== $baseHash) {
            return [false, 0];
        }
        $invalid = $raw['invalid'] ?? null;
        if (is_array($invalid)) {
            $invalid = count($invalid);
        }
        if (!is_int($invalid) && isset($raw['results']) && is_array($raw['results'])) {
            $invalid = count(array_filter($raw['results'], static fn ($r) => is_array($r) && ($r['valid'] ?? true) === false));
        }
        return [true, max(0, is_int($invalid) ? $invalid : 0)];
    }

    /** promoted: what live shows changed, or the draft that held it is gone (04 §3.1 step 6). */
    public static function promoted(array $before, array $after, bool $hadDraft, bool $draftGone): bool
    {
        return ($hadDraft && $draftGone) || $before !== $after;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $warnings
     */
    public static function result(string $outcome, array $rows, array $warnings): array
    {
        $out = ['outcome' => $outcome, 'items' => $rows, 'warnings' => Result::dedupe($warnings)];
        $run = self::runId();
        if ($run !== null) {
            $out['undo'] = ['run_id' => $run];
        }
        return $out;
    }

    /** The undo run this call belongs to (docs/undo.md), when the ledger is recording. */
    public static function runId(): ?string
    {
        if (!class_exists('\WPOS\Undo\UndoRecorder')) {
            return null;
        }
        $id = \WPOS\Undo\UndoRecorder::currentRunId();
        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The pre_delete_post guard of 04 §3 (as the Elementor engine's): refuse to delete an autosave of
     * $postId whose author is not the acting user.
     */
    public static function refusesAutosaveDelete(int $postId, int $actingUser, string $postType, int $parent, string $postName, int $author): bool
    {
        if ($postId <= 0 || $postType !== 'revision' || $parent !== $postId || strpos($postName, $parent . '-autosave') === false) {
            return false;
        }
        return $author !== $actingUser;
    }

    // -----------------------------------------------------------------
    // Documents
    // -----------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} */
    private function publishDocument(string $ref, ?string $baseHash, string $status, bool $force): array
    {
        // A document converted in place from Elementor (gb_convert into same, 04 §3.1 step 4, §11.4): resolved
        // although it is still an Elementor page, published under the wpos_el_ mutex and then the gb one, and its
        // _elementor_edit_mode deleted after the promotion (Convert\FromElementor, GB-FROM-EL).
        $converted = FromElementor::pendingConversion($ref);
        $doc = $this->documents->resolve($ref, DocumentResolver::INTENT_WRITE, 'auto', $converted);
        // 03 §7: a template or part the engine created as a draft becomes live at gb_publish, `keep` included.
        $created = self::createdDraft($doc);
        if ($created) {
            $status = self::STATUS_PUBLISH;
        }
        $this->checkPublishCapability($doc, $status);
        $this->checkLocks($doc, $force);

        $publish = fn (): array => $this->mutex->withLock($doc->lockKey(), function () use ($ref, $baseHash, $status, $force, $converted, $created): array {
            // The state the call acts on, under the mutex.
            $doc = $this->documents->resolve($ref, DocumentResolver::INTENT_WRITE, 'auto', $converted);
            $this->checkPublishCapability($doc, $status);
            if ($doc->staleDraft) {
                throw new EngineError(ErrorCodes::GB_DRAFT_STALE, ['doc' => $doc->doc, 'draft_id' => $doc->draftId]);
            }
            $current = $this->sources->baseHash($doc);
            if (!$force && $baseHash !== null && $baseHash !== '' && !hash_equals($current, $baseHash)) {
                throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => $doc->doc, 'base_hash' => $baseHash, 'current_base_hash' => $current]);
            }
            $warnings = $this->guards($doc, $current, $force);

            $mainId = (int) $doc->postId;
            $before = $mainId > 0 ? self::snapshot($mainId) : [];
            $draftId = null;
            if ($doc->source === DocumentRef::SOURCE_DRAFT && $doc->draftStorage === DocumentRef::STORAGE_AUTOSAVE && $doc->targetId !== null) {
                $draftId = $doc->targetId;
                $this->promoteAutosave($doc, $draftId);
            } elseif ($doc->source === DocumentRef::SOURCE_DRAFT && $doc->draftStorage === DocumentRef::STORAGE_OVERRIDE && $doc->targetId !== null) {
                $draftId = $doc->targetId;
                $this->promoteOverride($doc, $draftId);
            }

            if ($status === self::STATUS_PUBLISH && $mainId > 0 && $doc->draftStorage !== DocumentRef::STORAGE_OVERRIDE && self::currentStatus($mainId) !== 'publish') {
                $this->setPublished($mainId, $doc->doc);
            }
            if ($created && $mainId > 0 && self::currentStatus($mainId) === 'publish') {
                self::forgetCreated($mainId);
            }

            $finished = $converted && $mainId > 0 && FromElementor::finishConversion($mainId);

            $after = $mainId > 0 ? self::snapshot($mainId) : [];
            $draftGone = $draftId !== null && ($doc->draftStorage === DocumentRef::STORAGE_OVERRIDE
                ? self::currentStatus($draftId) === 'publish'
                : !self::exists($draftId));
            $promoted = self::promoted($before, $after, $draftId !== null, $draftGone) || $finished;

            $now = $this->documents->resolve($doc->doc, DocumentResolver::INTENT_READ);
            $warnings = $this->withValidateJob($warnings, $now);
            if ($status === self::STATUS_KEEP && $now->kind === DocumentRef::KIND_POST && in_array($now->status, ['draft', 'pending', 'auto-draft'], true)) {
                // 04 §3.1 step 5: keep leaves it unpublished; say so (EVAL-F1).
                $warnings[] = Result::blockWarning(ErrorCodes::GB_STILL_UNPUBLISHED, ['status' => (string) $now->status], null, null, null, $now->doc);
            }
            $row = [
                'doc' => $now->doc,
                'outcome' => $promoted ? 'saved' : 'noop',
                'promoted' => $promoted,
                'status' => $now->status,
                'base_hash' => $this->sources->baseHash($now),
                'view_url' => $now->viewUrl,
            ];
            return [$row, $warnings];
        });

        return $converted ? FromElementor::withElementorLock((int) $doc->postId, $publish) : $publish();
    }

    /**
     * The publish guards (04 §3.1 step 3, 03 §5.2).
     *
     * @return list<array<string,mixed>> warnings
     */
    private function guards(DocumentRef $doc, string $baseHash, bool $force): array
    {
        $warnings = [];
        $marker = [];
        if ($doc->source === DocumentRef::SOURCE_DRAFT || $doc->source === DocumentRef::SOURCE_UNPUBLISHED) {
            $target = $doc->targetId ?? $doc->postId;
            [$marker] = $target !== null ? DocumentResolver::decodeMarker(get_metadata('post', (int) $target, DocumentResolver::DRAFT_META, true)) : [null];
            $marker = is_array($marker) ? $marker : [];
        }
        if ($doc->source === DocumentRef::SOURCE_LIVE) {
            return [];
        }
        $unmaterialized = count((array) ($marker['unmaterialized'] ?? []));
        if ($unmaterialized > 0) {
            if (!$force) {
                // Safety floor rule 6 (03 §5.4).
                throw new EngineError(ErrorCodes::GB_UNMATERIALIZED, ['doc' => $doc->doc, 'count' => $unmaterialized]);
            }
            $warnings[] = Result::blockWarning(ErrorCodes::GB_UNMATERIALIZED, ['count' => $unmaterialized, 'forced' => true], null, null, null, $doc->doc);
        }

        foreach ($this->silentBlocks($doc) as $b) {
            // A block that renders nothing on this site (EVAL-F1: core/html stored attribute-only on 7.1+).
            $warnings[] = Result::blockWarning(ErrorCodes::GB_NOT_RENDERED, ['name' => $b['name'], 'reason' => 'renders_nothing'], null, $b['path'], null, $doc->doc);
        }

        $raw = get_transient(self::VERDICT_PREFIX . md5($doc->doc . '|' . $baseHash));
        if ($raw === false && isset($marker['l2'])) {
            $raw = $marker['l2'];
        }
        [$hasVerdict, $invalid] = self::verdict($raw, $baseHash);
        if ($hasVerdict && $invalid > 0) {
            if (!$force) {
                throw new EngineError(ErrorCodes::GB_INVALID_BLOCK, ['doc' => $doc->doc, 'count' => $invalid]);
            }
            $warnings[] = Result::blockWarning(ErrorCodes::GB_INVALID_BLOCK, ['count' => $invalid, 'forced' => true], null, null, null, $doc->doc);
        }
        if (!$hasVerdict) {
            $needs = $this->needsVerdict($doc, $marker);
            if ($needs > 0) {
                // Publish does not run L2 itself (the gateway does, 03 §5.2); withValidateJob() puts a validate
                // job for the published state in place of "unreachable" when the runtime can issue one.
                $warnings[] = Result::blockWarning(ErrorCodes::GB_NOT_EDITOR_VALIDATED, ['count' => $needs, 'runtime' => 'unreachable'], null, null, null, $doc->doc);
            }
        }
        return $warnings;
    }

    /** @return list<array{path:string,name:string}> the blocks of the document that render nothing (silent()) */
    private function silentBlocks(DocumentRef $doc): array
    {
        try {
            $tree = Tree::parse($this->sources->content($doc));
        } catch (EngineError $e) {
            return [];
        }
        $registry = class_exists('\\WP_Block_Type_Registry') ? \WP_Block_Type_Registry::get_instance() : null;
        return self::silent($tree->blocks(), static function (string $name) use ($registry): ?bool {
            $type = $registry !== null ? $registry->get_registered($name) : null;
            return $type instanceof \WP_Block_Type ? $type->is_dynamic() : null;
        });
    }

    /**
     * Blocks that render nothing whatever the context: a registered static type (no render callback) with no
     * inner blocks and blank markup. render_block() prints a static block's markup, so such a block is invisible
     * on the site (core/html stored as `<!-- wp:html {"content":"…"} /-->` on WordPress 7.1+, EVAL-F1).
     *
     * @param list<array<string,mixed>> $blocks
     * @param callable(string):?bool $isDynamic null for an unregistered type
     * @return list<array{path:string,name:string}>
     */
    public static function silent(array $blocks, callable $isDynamic): array
    {
        $out = [];
        foreach (Tree::preorder($blocks) as $e) {
            $block = $e['block'];
            $name = $block['blockName'] ?? null;
            if (!is_string($name) || $name === '' || Tree::innerOf($block) !== []) {
                continue;
            }
            if (trim(implode('', array_map('strval', array_filter(Tree::contentOf($block), 'is_string')))) !== '') {
                continue;
            }
            if ($isDynamic($name) === false) {
                $out[] = ['path' => (string) $e['path'], 'name' => $name];
            }
        }
        return $out;
    }

    /**
     * gb_not_editor_validated carries a validate job for the document as published (`runtime`, the gb_validate
     * mode "editor" job: its results posted to gb_validate {doc, job, results} store the verdict) when the editor
     * runtime can issue one, else `runtime: "unreachable"` (03 §5.2: publish does not wait for a browser).
     *
     * @param list<array<string,mixed>> $warnings
     * @return list<array<string,mixed>>
     */
    private function withValidateJob(array $warnings, DocumentRef $now): array
    {
        foreach ($warnings as $k => $w) {
            if (($w['code'] ?? null) !== ErrorCodes::GB_NOT_EDITOR_VALIDATED) {
                continue;
            }
            try {
                $job = (new EditorBridge())->job($now->doc, $this->sources->baseHash($now), Materializer::validateCalls($this->sources->content($now)));
            } catch (EngineError $e) {
                continue;
            }
            $warnings[$k]['data']['runtime'] = $job;
        }
        return $warnings;
    }

    /**
     * Blocks that need an L2 verdict (03 §5.2): materialized or caller markup as the draft marker lists it
     * (`materialized`, `caller`), else the blocks of types outside core/ (no proven PHP generator covers them).
     */
    private function needsVerdict(DocumentRef $doc, array $marker): int
    {
        if (isset($marker['materialized']) || isset($marker['caller'])) {
            return count((array) ($marker['materialized'] ?? [])) + count((array) ($marker['caller'] ?? []));
        }
        try {
            $tree = Tree::parse($this->sources->content($doc));
        } catch (EngineError $e) {
            return 0;
        }
        $n = 0;
        foreach (Tree::preorder($tree->blocks()) as $node) {
            $name = Tree::nameOf($node['block']);
            if ($name !== Tree::FREEFORM && !str_starts_with($name, 'core/')) {
                $n++;
            }
        }
        return $n;
    }

    /** Step 4, autosave draft: the main post takes the draft's content, then pending settings; the autosave goes. */
    private function promoteAutosave(DocumentRef $doc, int $autosaveId): void
    {
        $mainId = (int) $doc->postId;
        $autosave = get_post($autosaveId);
        if (!$autosave instanceof \WP_Post || (int) $autosave->post_parent !== $mainId) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Draft', 'id' => $autosaveId, 'doc' => $doc->doc]);
        }
        $userId = (int) get_current_user_id();
        $guard = static function ($delete, $post) use ($mainId, $userId) {
            if ($delete !== null || !$post instanceof \WP_Post) {
                return $delete;
            }
            return self::refusesAutosaveDelete($mainId, $userId, (string) $post->post_type, (int) $post->post_parent, (string) $post->post_name, (int) $post->post_author) ? false : $delete;
        };
        add_filter('pre_delete_post', $guard, 10, 2);
        try {
            // wp_update_post() expects slashed data (wp-includes/post.php wp_insert_post → wp_unslash).
            $postarr = wp_slash([
                'ID' => $mainId,
                'post_title' => (string) $autosave->post_title,
                'post_content' => (string) $autosave->post_content,
                'post_excerpt' => (string) $autosave->post_excerpt,
            ]);
            $this->updatePost($postarr, $doc->doc, 'promote');
            $this->applyPending($doc, $mainId);
            if (self::exists($autosaveId)) {
                self::captureDraft($autosaveId);
                // wp-includes/revision.php wp_delete_post_revision().
                $deleted = wp_delete_post_revision($autosaveId);
                if (!$deleted instanceof \WP_Post && self::exists($autosaveId)) {
                    throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => $doc->doc, 'step' => 'delete_autosave', 'autosave_id' => $autosaveId]);
                }
            }
        } finally {
            remove_filter('pre_delete_post', $guard, 10);
        }
        clean_post_cache($mainId);
    }

    /** Step 4, override draft: pending settings, then publish it; its marker goes (it is the live template now). */
    private function promoteOverride(DocumentRef $doc, int $overrideId): void
    {
        $this->applyPending($doc, $overrideId);
        $this->updatePost(['ID' => $overrideId, 'post_status' => 'publish'], $doc->doc, 'publish_override');
        delete_metadata('post', $overrideId, DocumentResolver::DRAFT_META);
        clean_post_cache($overrideId);
    }

    /**
     * Decision E: the pending settings of the draft (01 §5.5) applied to the post that goes live.
     */
    private function applyPending(DocumentRef $doc, int $postId): void
    {
        $pending = $doc->pendingSettings;
        if ($pending === []) {
            return;
        }
        $postarr = ['ID' => $postId];
        if (isset($pending['slug']) && is_string($pending['slug'])) {
            $postarr['post_name'] = $pending['slug'];
        }
        if ($doc->isTemplateKind()) {
            if (isset($pending['title']) && is_string($pending['title'])) {
                $postarr['post_title'] = $pending['title'];
            }
            if (isset($pending['description']) && is_string($pending['description'])) {
                // WP_REST_Templates_Controller stores the description in post_excerpt.
                $postarr['post_excerpt'] = $pending['description'];
            }
        }
        if (count($postarr) > 1) {
            $this->updatePost(wp_slash($postarr), $doc->doc, 'pending_settings');
        }
        if (array_key_exists('template', $pending)) {
            $t = $pending['template'];
            // get_page_template_slug() reads _wp_page_template (wp-includes/post-template.php).
            ($t === null || $t === '' || $t === 'default') ? delete_post_meta($postId, '_wp_page_template') : update_post_meta($postId, '_wp_page_template', (string) $t);
        }
        if (array_key_exists('featured_image', $pending)) {
            $img = $pending['featured_image'];
            // wp-includes/post.php set_post_thumbnail() / delete_post_thumbnail().
            is_int($img) && $img > 0 ? set_post_thumbnail($postId, $img) : delete_post_thumbnail($postId);
        }
        if (isset($pending['meta']) && is_array($pending['meta'])) {
            foreach ($pending['meta'] as $key => $value) {
                $key = (string) $key;
                if ($key === '' || is_protected_meta($key, 'post')) {
                    continue;
                }
                $value === null ? delete_post_meta($postId, $key) : update_post_meta($postId, $key, wp_slash($value));
            }
        }
        if (isset($pending['area']) && is_string($pending['area']) && $doc->kind === DocumentRef::KIND_TEMPLATE_PART) {
            // The wp_template_part_area term (WP_REST_Templates_Controller::prepare_item_for_database).
            wp_set_post_terms($postId, [$pending['area']], 'wp_template_part_area', false);
        }
        if (isset($pending['sync']) && $doc->kind === DocumentRef::KIND_PATTERN) {
            // Empty meta is synced (wp-includes/post.php register_post_meta for wp_block).
            $pending['sync'] === 'unsynced' ? update_post_meta($postId, 'wp_pattern_sync_status', 'unsynced') : delete_post_meta($postId, 'wp_pattern_sync_status');
        }
    }

    /**
     * Step 5. A scheduled post goes live with wp_publish_post(): wp_update_post() turns publish with a future
     * date back into future (wp_insert_post, wp-includes/post.php).
     */
    private function setPublished(int $postId, string $doc): void
    {
        if (self::currentStatus($postId) === 'future') {
            wp_publish_post($postId);
        } else {
            $this->updatePost(['ID' => $postId, 'post_status' => 'publish'], $doc, 'set_status');
        }
        if (self::currentStatus($postId) !== 'publish') {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => $doc, 'step' => 'set_status']);
        }
    }

    /** @param array<string,mixed> $postarr */
    private function updatePost(array $postarr, string $doc, string $step): void
    {
        // The page template is set from pending settings with update_post_meta, never re-validated here (P5-S 8).
        $result = wp_update_post(Writer::keepPageTemplate($postarr), true);
        if ($result instanceof \WP_Error || (int) $result <= 0) {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => $doc, 'step' => $step, 'wp_error' => $result instanceof \WP_Error ? $result->get_error_code() : null]);
        }
    }

    private function checkPublishCapability(DocumentRef $doc, string $status): void
    {
        if ($doc->isTemplateKind() || $doc->kind === DocumentRef::KIND_NAVIGATION || $doc->postId === null) {
            return;                                    // edit_theme_options, checked by the resolver
        }
        if (!self::needsPublishCapability($doc->status, $status)) {
            return;
        }
        $type = get_post_type_object($doc->postType);
        $cap = $type !== null && isset($type->cap->publish_posts) ? (string) $type->cap->publish_posts : 'publish_posts';
        if (!current_user_can($cap)) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => $doc->doc, 'capability' => $cap]);
        }
    }

    private function checkLocks(DocumentRef $doc, bool $force): void
    {
        try {
            $this->locks->check($doc, $force);
            return;
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
        }
        // Until GB-LOCKS: the lock holder the resolver read (wp_check_post_lock semantics, 04 §9).
        if (self::lockRefuses($doc->lockedBy, (int) get_current_user_id(), $force)) {
            $user = get_userdata((int) $doc->lockedBy);
            $who = $user ? ((string) $user->display_name ?: (string) $user->user_login) : 'user #' . $doc->lockedBy;
            throw new EngineError(ErrorCodes::GB_LOCKED, ['doc' => $doc->doc, 'who' => $who, 'user_id' => $doc->lockedBy, 'reason' => 'post_lock']);
        }
    }

    // -----------------------------------------------------------------
    // Kit
    // -----------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} */
    private function publishKit(?string $kitHash): array
    {
        self::requireAdminScope('gb_publish of the kit');
        if (!current_user_can('edit_theme_options')) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options']);
        }
        $styles = new GlobalStyles();
        $state = $styles->get('raw', 'staged');           // gb_corrupt_data for a corrupt staged option
        if ($kitHash !== null && $kitHash !== '' && !hash_equals((string) $state['kit_hash'], $kitHash)) {
            throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => 'kit', 'base_hash' => $kitHash, 'current_base_hash' => $state['kit_hash']]);
        }
        if (empty($state['staged'])) {
            return [['doc' => 'kit', 'outcome' => 'noop', 'promoted' => false], []];
        }
        if (!empty($state['stale_staged'])) {
            throw new EngineError(ErrorCodes::GB_DRAFT_STALE, ['doc' => 'kit']);
        }
        $layer = is_array($state['raw'] ?? null) ? $state['raw'] : [];

        $theme = wp_get_theme();
        $id = $this->mutexKitId($theme);
        $warnings = [];
        $staging = new Staging();
        $uninstall = $staging->fonts()['uninstall'];
        $deleted = [];
        $this->mutex->withLock($id, function () use ($layer, $id, $staging, $uninstall, &$deleted): void {
            // 02 §6.6: staged section styles become live and are registered before the save keeps their styles.
            $sections = new SectionStyles();
            $rowsBefore = $sections->rows();
            $sections->publish();
            // WP_REST_Global_Styles_Controller::update_item (class-wp-rest-global-styles-controller.php, 7.1.5).
            $request = new \WP_REST_Request('PUT', '/wp/v2/global-styles/' . $id);
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode(['settings' => (object) ($layer['settings'] ?? []), 'styles' => (object) ($layer['styles'] ?? [])]));
            $response = rest_do_request($request);
            if ($response->is_error()) {
                $sections->save($rowsBefore);             // nothing published: the registrations stay staged
                $error = $response->as_error();
                $code = $error->get_error_code();
                throw $code === 'rest_forbidden' || $response->get_status() === 403
                    ? new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options', 'rest_error' => $code])
                    : EngineError::invalidInput('core refused the staged kit: ' . $error->get_error_message(), ['doc' => 'kit', 'rest_error' => $code]);
            }
            // 03 §6 / decision J: families the staged batch uninstalled are deleted now, unless the published
            // layer still references them (a later font.install or token.set brought them back).
            $deleted = (new Fonts())->deleteFamilies(array_values(array_diff($uninstall, self::fontSlugs($layer))));
            $staging->clear();
            // 04 §10: core's own per-request and transient caches of global styles, nothing else.
            \WP_Theme_JSON_Resolver::clean_cached_data();
            if (function_exists('wp_clean_theme_json_cache')) {
                wp_clean_theme_json_cache();
            }
        });
        $after = $styles->get('raw', 'user');
        $row = ['doc' => 'kit', 'outcome' => 'saved', 'promoted' => true, 'status' => 'publish', 'base_hash' => (string) $after['kit_hash']];
        if ($deleted !== []) {
            $row['fonts_deleted'] = $deleted;
        }
        return [$row, $warnings];
    }

    /** The active theme's wp_global_styles post id, created when missing (04 §11.1). */
    private function mutexKitId(\WP_Theme $theme): int
    {
        // class-wp-theme-json-resolver.php:478: $create_post true creates the empty user layer post.
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles($theme, true);
        $id = is_array($post) ? (int) ($post['ID'] ?? 0) : 0;
        if ($id <= 0) {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => 'kit', 'step' => 'global_styles_post']);
        }
        return $id;
    }

    /** The font family slugs a user layer references (every origin). @return list<string> */
    private static function fontSlugs(array $layer): array
    {
        $slugs = [];
        foreach ((array) ($layer['settings']['typography']['fontFamilies'] ?? []) as $list) {
            foreach ((array) $list as $f) {
                if (is_array($f) && isset($f['slug'])) {
                    $slugs[] = (string) $f['slug'];
                }
            }
        }
        return $slugs;
    }

    /** 06 §4: kit items need admin scope on a token-carrying request. */
    public static function requireAdminScope(string $what): void
    {
        if (!class_exists(RequestContext::class) || !RequestContext::isSet()) {
            return;
        }
        $held = RequestContext::scope();
        if (!AccessTokens::scopeAllows($held, AccessTokens::SCOPE_ADMIN)) {
            throw EngineError::make(
                ErrorCodes::GB_FORBIDDEN,
                ['doc' => 'kit', 'reason' => 'scope', 'needed' => AccessTokens::SCOPE_ADMIN, 'held' => $held],
                sprintf('This token has "%s" scope, but %s needs "admin".', $held, $what)
            );
        }
    }

    // -----------------------------------------------------------------

    /** @return array<string,string> what live shows of a post */
    private static function snapshot(int $postId): array
    {
        clean_post_cache($postId);
        $p = get_post($postId);
        if (!$p instanceof \WP_Post) {
            return [];
        }
        return [
            'title' => (string) $p->post_title, 'content' => (string) $p->post_content, 'excerpt' => (string) $p->post_excerpt,
            'name' => (string) $p->post_name, 'status' => (string) $p->post_status,
            'template' => (string) get_post_meta($postId, '_wp_page_template', true),
            'thumbnail' => (string) get_post_meta($postId, '_thumbnail_id', true),
        ];
    }

    /**
     * True when $doc is a template or template part the engine created as a draft and that is still unpublished
     * (the `created` key of its draft marker, Ops\Create): gb_publish makes it live whatever `status` says (03 §7,
     * WORKPLAN P5-T 9). A custom template has no theme file, so it is an unpublished document, not an override draft.
     */
    public static function createdDraft(DocumentRef $doc): bool
    {
        if (!in_array($doc->kind, [DocumentRef::KIND_TEMPLATE, DocumentRef::KIND_TEMPLATE_PART], true)
            || $doc->postId === null || $doc->source !== DocumentRef::SOURCE_UNPUBLISHED || $doc->status !== 'draft') {
            return false;
        }
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', (int) $doc->postId, DocumentResolver::DRAFT_META, true));
        return is_array($marker) && isset($marker[Ops\Create::CREATED_KEY]);
    }

    /** After the publish of a created draft: its marker loses `created` (and goes when nothing else is in it). */
    private static function forgetCreated(int $postId): void
    {
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', $postId, DocumentResolver::DRAFT_META, true));
        if (!is_array($marker)) {
            return;
        }
        unset($marker[Ops\Create::CREATED_KEY]);
        if (((array) ($marker['unmaterialized'] ?? [])) === []) {
            delete_metadata('post', $postId, DocumentResolver::DRAFT_META);
        } else {
            update_metadata('post', $postId, DocumentResolver::DRAFT_META, $marker);
        }
    }

    private static function currentStatus(int $postId): string
    {
        clean_post_cache($postId);
        $s = get_post_status($postId);
        return is_string($s) ? $s : '';
    }

    private static function exists(int $postId): bool
    {
        clean_post_cache($postId);
        return get_post($postId) instanceof \WP_Post;
    }

    /**
     * Record the autosave with its dates in the undo ledger before it is deleted (GB-UNDO's recorder method
     * when present, else the Elementor engine's autosave capture; a no-op outside a run).
     */
    public static function captureDraft(int $autosaveId): void
    {
        $recorder = '\WPOS\Undo\UndoRecorder';
        if ($autosaveId <= 0 || !class_exists($recorder)) {
            return;
        }
        foreach (['captureBlockDraft', 'captureElementorDraft'] as $method) {
            if (method_exists($recorder, $method)) {
                $recorder::$method($autosaveId);
                return;
            }
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
