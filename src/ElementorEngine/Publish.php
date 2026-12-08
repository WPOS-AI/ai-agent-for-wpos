<?php
/**
 * el_publish and el_discard (04 §3, §4). The engine's own publish for every
 * Elementor version (Elementor's publish-document is not used, 02 §2):
 * permission (edit_post; publish_post when the status changes to publish or
 * the document is published), locks, mutex, base_hash against the draft;
 * with a live draft, one $main->save( [elements, settings] ), title carried,
 * the acting user's autosave deleted, a pre_delete_post guard keeping other
 * users' autosaves, the MCP mutation marker set again; status:"publish"
 * publishes a non-published document; `promoted` computed from state.
 *
 * Readings of points the spec leaves open (reported to the coordinator):
 *  - A stale draft (01 §4.3) refuses el_publish with el_draft_stale, force or
 *    not (force overrides locks and base_hash only); el_discard deletes it.
 *  - "Already published" (step 1) means post_status publish; private does not
 *    need publish_post unless status:"publish" is asked for.
 *  - el_conflict data: post_id, base_hash (the one sent, for the message),
 *    current_base_hash, and diff (live → draft) when there is a draft.
 *  - A scheduled post asked to publish goes live with wp_publish_post().
 *  - The draft's page template (`_wp_page_template` on the autosave, staged
 *    by el_settings) is a document setting (03) carried by step 3.
 *  - Document::save() writes settings and title before elements: when
 *    Elementor throws during the save, live may already be partly updated;
 *    the error says so (live_may_be_partly_updated) and the draft is kept.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Concurrency\Locks;
use WPOS\ElementorEngine\Concurrency\Mutex;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\Diff;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Publish
{
    public const STATUS_KEEP = 'keep';
    public const STATUS_PUBLISH = 'publish';

    /**
     * Elementor's special page settings (core/settings/page/manager.php:316
     * get_special_settings_names(), Elementor 3.0-4.3.5) that are not carried
     * from the draft as stored: post_status is step 4's decision (04 §3),
     * post_title is taken from the draft's post row, and template from the
     * draft's _wp_page_template meta.
     */
    private const NOT_CARRIED_SETTINGS = ['post_status', 'post_title', 'template'];

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly Locks $locks = new Locks(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly Css $css = new Css(),
        private readonly Diff $diff = new Diff(),
    ) {
    }

    /**
     * @param string $status keep | publish
     * @return array<string,mixed> el_publish output_schema (write_result + promoted, status, view_url)
     * @throws EngineError el_forbidden, el_locked, el_busy, el_conflict, el_draft_stale
     *
     * @see spec/elementor-engine/04-lifecycle.md §3
     */
    public function publish(DocumentRef $doc, string $status, ?string $baseHash, bool $force): array
    {
        if (!in_array($status, [self::STATUS_KEEP, self::STATUS_PUBLISH], true)) {
            throw EngineError::invalidInput('status must be "keep" or "publish"', ['status' => $status]);
        }
        // Step 1: edit_post was checked by DocumentResolver; publish_post here.
        $this->checkPublishCapability($doc->postId, $doc->status, $status);
        // Step 2: locks, then the mutex, then base_hash against the draft.
        $this->locks->check($doc->postId, $force);

        return $this->mutex->withLock($doc->postId, function () use ($doc, $status, $baseHash, $force): array {
            // Re-resolve under the mutex: the state the call acts on.
            $before = $this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE);
            $this->checkPublishCapability($before->postId, $before->status, $status);
            if ($before->staleDraft) {
                // 01 §4.3: Elementor no longer shows this autosave as the draft; the caller decides.
                throw new EngineError(ErrorCodes::EL_DRAFT_STALE, ['post_id' => $before->postId]);
            }
            $this->checkBaseHash($before, $baseHash, $force);

            $userId = (int) get_current_user_id();
            $draftId = $before->hasDraft ? $before->autosaveId : null;

            // Step 3: make the live draft the main document.
            if ($draftId !== null) {
                $this->promote($before, $draftId, $userId);
            }

            // Step 4: status "publish" on a document that is not published; keep keeps it.
            $statusChanged = false;
            if ($status === self::STATUS_PUBLISH && $this->currentStatus($before->postId) !== 'publish') {
                $this->setPublished($before->postId);
                $statusChanged = true;
            }

            // Step 5: promoted from the state before and after, never from a flag.
            $after = $this->documents->resolve($before->postId, DocumentResolver::INTENT_WRITE);
            $draftGone = $draftId !== null && !$this->postExists($draftId);
            $promoted = self::promoted($before->hasDraft, $after->hasDraft, $draftGone);

            $extra = ['promoted' => $promoted, 'status' => $after->status];
            if ($after->viewUrl !== null) {
                $extra['view_url'] = $after->viewUrl;
            }

            return Result::write(
                ($promoted || $statusChanged) ? 'saved' : 'noop',
                $after->postId,
                $after->source,
                $this->documents->baseHash($after),
                [],
                [],
                [],
                self::runId(),
                null,
                null,
                $extra
            );
        });
    }

    /**
     * Delete the acting user's autosave; discarded:false when there was none.
     *
     * @return array<string,mixed> el_discard output_schema
     * @throws EngineError el_locked, el_busy, el_conflict
     *
     * @see spec/elementor-engine/04-lifecycle.md §4
     */
    public function discard(DocumentRef $doc, ?string $baseHash, bool $force): array
    {
        $this->locks->check($doc->postId, $force);

        return $this->mutex->withLock($doc->postId, function () use ($doc, $baseHash, $force): array {
            $before = $this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE);
            $this->checkBaseHash($before, $baseHash, $force);

            $discarded = false;
            // The acting user's autosave, live or stale (a stale one is what el_draft_stale
            // tells the caller to discard, 07).
            if ($before->autosaveId !== null && $this->postExists($before->autosaveId)) {
                // The undo ledger records the draft with its dates first: the deletion hook
                // records only its content, and a stale draft would come back live (01 §4.3).
                self::captureDraft($before->autosaveId);
                $this->deleteAutosave($before->postId, $before->autosaveId);
                $discarded = !$this->postExists($before->autosaveId);
            }

            $after = $this->documents->resolve($before->postId, DocumentResolver::INTENT_WRITE);

            return Result::write(
                $discarded ? 'saved' : 'noop',
                $after->postId,
                $after->source,
                $this->documents->baseHash($after),
                [],
                [],
                [],
                self::runId(),
                null,
                null,
                ['discarded' => $discarded]
            );
        });
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * 04 §3 step 1: publish_post is needed when the status will change to
     * publish, or when the document is already published (editing live content).
     */
    public static function needsPublishCapability(string $currentStatus, string $requested): bool
    {
        return $currentStatus === 'publish' || $requested === self::STATUS_PUBLISH;
    }

    /**
     * The one Document::save() payload of step 3: the draft's elements and
     * page settings, with the draft's title as Elementor's special page
     * setting post_title, which Page\Manager::ajax_before_save_settings() sets
     * on the main post in the same wp_update_post (core/settings/page/manager.php:109,
     * Elementor 3.0-4.3.5). The title is always sent when it is not empty, so
     * the settings part of save() runs even for empty draft settings
     * (Document::save() skips empty settings, core/base/document.php:860,
     * Elementor 4.3.5) and live settings become the draft's (an empty set
     * deletes the meta, Page\Manager::save_settings_to_db(), manager.php:204).
     *
     * The draft's page template goes as the special setting `template`: without
     * it ajax_before_save_settings() re-reads the MAIN post's _wp_page_template
     * and writes that back, losing the draft's (core/settings/page/manager.php:157-168,
     * Elementor 4.3.5). An empty draft template sends nothing, so live keeps its own.
     *
     * @param list<array<string,mixed>> $elements
     * @param array<string,mixed> $settings
     * @return array{elements:list<array<string,mixed>>,settings:array<string,mixed>}
     */
    public static function saveData(array $elements, array $settings, string $draftTitle, string $draftTemplate = ''): array
    {
        foreach (self::NOT_CARRIED_SETTINGS as $key) {
            unset($settings[$key]);
        }
        if (trim($draftTitle) !== '') {
            $settings['post_title'] = $draftTitle;
        }
        if (trim($draftTemplate) !== '') {
            $settings['template'] = $draftTemplate;
        }

        return ['elements' => array_values($elements), 'settings' => $settings];
    }

    /**
     * `promoted` (04 §3 step 5): there was a live draft before, and after the
     * call that autosave is gone and the acting user has no live draft.
     */
    public static function promoted(bool $hadDraftBefore, bool $hasDraftAfter, bool $draftGone): bool
    {
        return $hadDraftBefore && !$hasDraftAfter && $draftGone;
    }

    /**
     * The pre_delete_post guard of 04 §3: refuse to delete an autosave of
     * $postId whose author is not the acting user. An autosave is a revision
     * whose post_name holds "<parent>-autosave" (wp_is_post_autosave(),
     * wp-includes/revision.php).
     */
    public static function refusesAutosaveDelete(
        int $postId,
        int $actingUser,
        string $postType,
        int $parent,
        string $postName,
        int $author
    ): bool {
        if ($postId <= 0 || $postType !== 'revision' || $parent !== $postId) {
            return false;
        }
        if (strpos($postName, $parent . '-autosave') === false) {
            return false;
        }

        return $author !== $actingUser;
    }

    // ------------------------------------------------------------------

    private function checkPublishCapability(int $postId, string $currentStatus, string $requested): void
    {
        if (self::needsPublishCapability($currentStatus, $requested) && !current_user_can('publish_post', $postId)) {
            throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $postId, 'capability' => 'publish_post']);
        }
    }

    /** base_hash against the current source (the draft when there is one); force skips it. */
    private function checkBaseHash(DocumentRef $doc, ?string $baseHash, bool $force): void
    {
        if ($baseHash === null || $baseHash === '' || $force) {
            return;
        }
        $current = $this->documents->baseHash($doc);
        if (hash_equals($current, $baseHash)) {
            return;
        }
        $data = ['post_id' => $doc->postId, 'base_hash' => $baseHash, 'current_base_hash' => $current];
        $diff = $this->conflictDiff($doc);
        if ($diff !== null) {
            $data['diff'] = $diff;
        }

        throw new EngineError(ErrorCodes::EL_CONFLICT, $data);
    }

    /**
     * The bounded diff an el_conflict carries (01 §5): live → draft, what
     * publish would make live. Omitted without a draft, or while the diff
     * component answers an error (it is another task's, WORKPLAN EL-DIFF).
     *
     * @return array<string,mixed>|null
     */
    private function conflictDiff(DocumentRef $doc): ?array
    {
        if ($doc->source !== DocumentRef::SOURCE_DRAFT) {
            return null;
        }
        try {
            $live = $this->documents->resolve($doc->postId, DocumentResolver::INTENT_READ, DocumentRef::SOURCE_LIVE);

            return $this->diff->trees($this->documents->elements($live), $this->documents->elements($doc));
        } catch (EngineError $e) {
            return null;
        }
    }

    /**
     * Step 3: one $main->save( [elements, settings] ) with the draft's
     * content, the pre_delete_post guard around it, the acting user's
     * autosave deleted, the MCP mutation marker set again, CSS.
     */
    private function promote(DocumentRef $draft, int $draftId, int $userId): void
    {
        // What Elementor shows as the draft (DocumentResolver::elements falls back to live
        // for an empty autosave, as Document::get_elements_data does).
        $elements = $this->documents->elements($draft);
        $settings = $this->documents->pageSettings($draft);
        $draftPost = get_post($draftId);
        $title = $draftPost instanceof \WP_Post ? (string) $draftPost->post_title : '';
        // The draft's template, staged on the autosave by el_settings (update_metadata writes revisions too,
        // core/settings/page/manager.php:167, Elementor 4.3.5); get_post_meta would read the parent's.
        $template = get_metadata('post', $draftId, '_wp_page_template', true);
        $template = is_string($template) ? $template : '';

        $postId = $draft->postId;
        $main = $this->mainDocument($postId);
        $data = self::saveData($elements, $settings, $title, $template);

        // Page\Manager::ajax_before_save_settings() deletes wp_get_post_autosave( $id ), with no
        // user filter, after saving a published post's settings (core/settings/page/manager.php:133-136,
        // Elementor 4.3.5); that can be another person's draft. The guard keeps those.
        $guard = static function ($delete, $post) use ($postId, $userId) {
            if ($delete !== null || !$post instanceof \WP_Post) {
                return $delete;
            }

            return self::refusesAutosaveDelete(
                $postId,
                $userId,
                (string) $post->post_type,
                (int) $post->post_parent,
                (string) $post->post_name,
                (int) $post->post_author
            ) ? false : $delete;
        };
        add_filter('pre_delete_post', $guard, 10, 2);
        try {
            // Document::save( [ 'elements', 'settings' ] ) (core/base/document.php:812, Elementor 3.0-4.3.5):
            // saves settings then elements, deletes the post CSS (:884) and the element cache, and fires
            // elementor/document/after_save, which clears Editor_Sync_State's markers.
            $saved = $main->save($data);
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Settings and title are saved before elements (core/base/document.php:860-874, Elementor 4.3.5):
            // a throw from save_elements leaves them changed on live. The draft is kept for a retry.
            $message = $e->getMessage();
            throw new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
                'post_id' => $postId,
                'elementor_message' => $message,
                'elementor' => ['code' => (string) ($e->getCode() ?: get_class($e)), 'message' => $message],
                'step' => 'promote',
                'live_may_be_partly_updated' => true,
            ], null, $e);
        } finally {
            remove_filter('pre_delete_post', $guard, 10);
        }
        if ($saved === false) {
            // Document::save() returns false when !is_editable_by_current_user() (core/base/document.php:838, Elementor 4.3.5).
            throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $postId, 'capability' => 'edit_post']);
        }

        // A post converted in its draft becomes an Elementor document on live only now
        // (Document::set_is_built_with_elementor, core/base/document.php:954, Elementor 3.0-4.3.5;
        // Document::save() does not set _elementor_edit_mode).
        if (method_exists($main, 'is_built_with_elementor') && !$main->is_built_with_elementor() && method_exists($main, 'set_is_built_with_elementor')) {
            $main->set_is_built_with_elementor(true);
        }

        if ($this->postExists($draftId)) {
            $this->deleteAutosave($postId, $draftId);
        }

        $this->setMutationMarker($postId);
        $this->css->afterSave($postId, Css::treeHoldsAtomic($elements), true);
    }

    /** The main post's Elementor document object. */
    private function mainDocument(int $postId): object
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            throw new EngineError(ErrorCodes::EL_ELEMENTOR_INACTIVE);
        }
        // Documents_Manager::get( $id, false ) (core/documents-manager.php, Elementor 3.0-4.3.5): not
        // from the in-request cache, so it holds the current post row.
        $document = \Elementor\Plugin::$instance->documents->get($postId, false);
        if (!is_object($document) || !method_exists($document, 'save')) {
            throw new EngineError(ErrorCodes::EL_NOT_ELEMENTOR, ['post_id' => $postId]);
        }

        return $document;
    }

    /** Delete one autosave of $postId (wp_delete_post_revision); el_internal when WordPress refuses. */
    private function deleteAutosave(int $postId, int $autosaveId): void
    {
        $deleted = wp_delete_post_revision($autosaveId);
        if (!$deleted instanceof \WP_Post && $this->postExists($autosaveId)) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['post_id' => $postId, 'autosave_id' => $autosaveId, 'step' => 'delete_autosave']);
        }
    }

    /**
     * Step 4. A scheduled post goes live with wp_publish_post(): wp_update_post()
     * turns 'publish' with a future date back into 'future' (wp_insert_post(),
     * wp-includes/post.php).
     */
    private function setPublished(int $postId): void
    {
        if ($this->currentStatus($postId) === 'future') {
            wp_publish_post($postId);
        } else {
            $result = wp_update_post(['ID' => $postId, 'post_status' => 'publish'], true);
            if ($result instanceof \WP_Error || (int) $result <= 0) {
                throw new EngineError(ErrorCodes::EL_INTERNAL, ['post_id' => $postId, 'step' => 'set_status']);
            }
        }
        clean_post_cache($postId);
        if ($this->currentStatus($postId) !== 'publish') {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['post_id' => $postId, 'step' => 'set_status']);
        }
    }

    /**
     * Editor_Sync_State::set_mcp_mutation() (modules/mcp/utils/editor-sync-state.php, Elementor 4.3.5)
     * is cleared by its on_document_saved() during after_save: set again so an open editor offers to
     * reload (04 §3, §7). Feature-detected: absent on older Elementor.
     */
    private function setMutationMarker(int $postId): void
    {
        $class = '\Elementor\Modules\Mcp\Utils\Editor_Sync_State';
        if (class_exists($class) && method_exists($class, 'set_mcp_mutation')) {
            $class::set_mcp_mutation($postId);
        }
    }

    private function currentStatus(int $postId): string
    {
        clean_post_cache($postId);
        $status = get_post_status($postId);

        return is_string($status) ? $status : '';
    }

    private function postExists(int $postId): bool
    {
        clean_post_cache($postId);

        return get_post($postId) instanceof \WP_Post;
    }

    /**
     * Record the autosave, with its dates, in the WPOS undo ledger before el_discard
     * deletes it (src/Undo/UndoRecorder.php captureElementorDraft; a no-op outside an
     * undo run and where the ledger is not loaded), so a restore gives a stale draft back
     * stale and a live one live.
     */
    private static function captureDraft(int $autosaveId): void
    {
        $recorder = '\WPOS\Undo\UndoRecorder';
        if ($autosaveId > 0 && class_exists($recorder) && method_exists($recorder, 'captureElementorDraft')) {
            $recorder::captureElementorDraft($autosaveId);
        }
    }

    /** The undo run this write belongs to (docs/undo.md), when the ledger is recording. */
    private static function runId(): ?string
    {
        if (!class_exists('\WPOS\Undo\UndoRecorder')) {
            return null;
        }
        $id = \WPOS\Undo\UndoRecorder::currentRunId();

        return is_string($id) && $id !== '' ? $id : null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
