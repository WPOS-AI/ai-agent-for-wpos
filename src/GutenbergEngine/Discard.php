<?php
/**
 * gb_discard: drop drafts and the staged kit; what=customization resets a template or part to the
 * theme (04 §4).
 *
 * Items as for gb_publish (Publish::itemsOf: publish order, `site` adds a gb_site plan's items, Site\SitePlan), one at a time
 * under its own mutex, after the locks (gb_locked unless force) and base_hashes[doc] (gb_conflict unless force).
 *
 * what: "draft" (default, 04 §4.1) — live content is never touched:
 *  - autosave draft (live or stale): the acting user's autosave is deleted (wp_delete_post_revision,
 *    wp-includes/revision.php); its pending settings go with it; `discarded: false` when there was none. Other
 *    users' autosaves are not the acting user's draft and are never looked at;
 *  - override draft: the override post is deleted (wp_delete_post( $id, true )); the theme file stays live;
 *  - kit: the staged option (wpos_gb_kit_staged) is deleted and the staged changes of wpos_gb_block_styles dropped
 *    (Kit\SectionStyles::discard: a staged change of a live style gets its live version back). Fonts the staged batch
 *    installed stay installed (live and inert, decision J) and are listed as `fonts_installed`.
 * what: "customization" (04 §4.2): template and template_part items with a theme file only. The stored override
 *  post (published or draft) and with it the acting user's autosave of it are deleted (wp_delete_post( $id, true )
 *  deletes the post's revisions, wp-includes/post.php), so the theme file is live again (`reset: true`). A template
 *  without a theme file is gb_invalid_input reason no_theme_file; any other kind gb_invalid_input.
 *
 * A page converted in place from Elementor and not yet published (FromElementor::pendingConversion, gb_convert
 * into same, 04 §11.4) is still an Elementor page: it is resolved anyway, as gb_publish does, under the wpos_el_
 * mutex taken before the gb one. what "draft" drops the converted draft (the acting user's autosave) and the
 * conversion marker; `_elementor_data` and `_elementor_edit_mode` are not touched, so the page is the Elementor
 * page again. A conversion written to the main post (a draft page, marker storage "main") has no separate
 * draft: the marker goes and Elementor renders `_elementor_data` again (WORKPLAN P56-INT).
 *
 * Failure as for gb_publish: the first failing item stops the call (partial when an earlier item was discarded).
 *
 * Owner: GB-PUBLISH. Spec: 04 §4.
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
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\SectionStyles;
use WPOS\GutenbergEngine\Kit\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Discard
{
    public const WHAT_DRAFT = 'draft';
    public const WHAT_CUSTOMIZATION = 'customization';

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly Sources $sources = new Sources(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly Locks $locks = new Locks(),
    ) {
    }

    /**
     * The gb_discard result.
     *
     * @param list<string>|null $items
     * @param array<string,string> $baseHashes
     * @return array<string,mixed>
     */
    public function discard(?array $items, ?string $site, string $what, array $baseHashes, bool $force): array
    {
        if (!in_array($what, [self::WHAT_DRAFT, self::WHAT_CUSTOMIZATION], true)) {
            throw EngineError::invalidInput('what must be "draft" or "customization"', ['what' => $what]);
        }
        $items = Publish::itemsOf($items, $site);
        if ($what === self::WHAT_CUSTOMIZATION) {
            // Refuse before anything is deleted: customization is for templates and parts only.
            foreach ($items as $item) {
                $kind = $item === 'kit' ? 'kit' : DocumentRef::parse($item)['kind'];
                if ($kind !== DocumentRef::KIND_TEMPLATE && $kind !== DocumentRef::KIND_TEMPLATE_PART) {
                    throw EngineError::make(
                        ErrorCodes::GB_INVALID_INPUT,
                        ['doc' => $item, 'reason' => 'not_a_template', 'what' => $what],
                        "Invalid input: what \"customization\" resets templates and template parts only, not {$item}."
                    );
                }
            }
        }

        $rows = [];
        $done = 0;
        foreach ($items as $n => $item) {
            try {
                $row = $item === 'kit'
                    ? $this->discardKit($baseHashes['kit'] ?? null, $force)
                    : $this->discardDocument($item, $what, $baseHashes[$item] ?? null, $force);
            } catch (EngineError $e) {
                if ($done === 0) {
                    throw $e;
                }
                $rows[] = ['doc' => $item, 'outcome' => 'failed', 'error' => $e->envelope()['error']];
                foreach (array_slice($items, $n + 1) as $rest) {
                    $rows[] = ['doc' => $rest, 'outcome' => 'skipped'];
                }
                return Publish::result('partial', $rows, []);
            }
            $rows[] = $row;
            $done++;
        }
        $saved = array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'saved') !== [];
        return Publish::result($saved ? 'saved' : 'noop', $rows, []);
    }

    /** @return array<string,mixed> */
    private function discardDocument(string $ref, string $what, ?string $baseHash, bool $force): array
    {
        // An in-place Elementor conversion before its publish (as Publish::publishDocument).
        $converted = $what === self::WHAT_DRAFT && FromElementor::pendingConversion($ref);
        $doc = $this->documents->resolve($ref, DocumentResolver::INTENT_WRITE, 'auto', $converted);
        if ($what === self::WHAT_CUSTOMIZATION && $doc->hasThemeFile !== true) {
            throw EngineError::make(
                ErrorCodes::GB_INVALID_INPUT,
                ['doc' => $doc->doc, 'reason' => 'no_theme_file'],
                "Invalid input: {$doc->doc} has no theme file to reset to (no_theme_file)."
            );
        }
        $this->checkLocks($doc, $force);

        $discard = fn (): array => $this->mutex->withLock($doc->lockKey(), function () use ($ref, $what, $baseHash, $force, $converted): array {
            $doc = $this->documents->resolve($ref, DocumentResolver::INTENT_WRITE, 'auto', $converted);
            if (!$force && $baseHash !== null && $baseHash !== '') {
                $current = $this->sources->baseHash($doc);
                if (!hash_equals($current, $baseHash)) {
                    throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => $doc->doc, 'base_hash' => $baseHash, 'current_base_hash' => $current]);
                }
            }
            if ($what === self::WHAT_CUSTOMIZATION) {
                return $this->reset($doc);
            }
            $row = $this->dropDraft($doc);
            if ($converted && $doc->postId !== null && FromElementor::dropConversion((int) $doc->postId)) {
                $row = $this->row($doc->doc, true, null);
            }
            return $row;
        });

        return $converted ? FromElementor::withElementorLock((int) $doc->postId, $discard) : $discard();
    }

    /** 04 §4.1 for one document. */
    private function dropDraft(DocumentRef $doc): array
    {
        $discarded = false;
        if ($doc->draftStorage === DocumentRef::STORAGE_OVERRIDE && $doc->draftId !== null) {
            $override = get_post($doc->draftId);
            if ($override instanceof \WP_Post && $override->post_status === 'draft' && $override->post_type === $doc->postType) {
                // The theme file stays live (01 §5.3).
                wp_delete_post($doc->draftId, true);
                $discarded = !self::exists($doc->draftId);
            }
        } elseif ($doc->draftId !== null && $doc->postId !== null && $doc->draftId !== $doc->postId) {
            $autosave = get_post($doc->draftId);
            // Only the acting user's autosave of this document (DocumentResolver::draftState reads that user's).
            if ($autosave instanceof \WP_Post && $autosave->post_type === 'revision' && (int) $autosave->post_parent === $doc->postId
                && (int) $autosave->post_author === (int) get_current_user_id()) {
                Publish::captureDraft($doc->draftId);
                wp_delete_post_revision($doc->draftId);
                $discarded = !self::exists($doc->draftId);
                clean_post_cache($doc->postId);
            }
        }
        return $this->row($doc->doc, $discarded, null);
    }

    /** 04 §4.2: the stored override goes, the theme file is live again. */
    private function reset(DocumentRef $doc): array
    {
        $reset = false;
        if ($doc->postId !== null) {
            $post = get_post($doc->postId);
            if ($post instanceof \WP_Post && $post->post_type === $doc->postType) {
                // wp_delete_post( force ) deletes the post's revisions and autosaves too (wp-includes/post.php).
                wp_delete_post($doc->postId, true);
                $reset = !self::exists($doc->postId);
            }
        }
        return $this->row($doc->doc, $reset, $reset);
    }

    /** @return array<string,mixed> */
    private function row(string $ref, bool $discarded, ?bool $reset): array
    {
        $row = ['doc' => $ref, 'outcome' => $discarded ? 'saved' : 'noop', 'discarded' => $discarded];
        if ($reset !== null) {
            $row['reset'] = $reset;
        }
        return $row;
    }

    /** 04 §4.1, kit. */
    private function discardKit(?string $kitHash, bool $force): array
    {
        Publish::requireAdminScope('gb_discard of the kit');
        if (!current_user_can('edit_theme_options')) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options']);
        }
        $staged = get_option(GlobalStyles::STAGED_OPTION, null);
        $sections = new SectionStyles();
        $stagedRows = $sections->registrations('staged');
        if (($staged === null || $staged === false || $staged === '') && $stagedRows === []) {
            return ['doc' => 'kit', 'outcome' => 'noop', 'discarded' => false];
        }
        if (!$force && $kitHash !== null && $kitHash !== '') {
            try {
                $current = (string) (new GlobalStyles())->get('raw', 'staged')['kit_hash'];
            } catch (EngineError $e) {
                $current = '';                         // a corrupt staged kit can always be discarded (07 gb_corrupt_data hint)
            }
            if ($current !== '' && !hash_equals($current, $kitHash)) {
                throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => 'kit', 'base_hash' => $kitHash, 'current_base_hash' => $current]);
            }
        }
        // Fonts the staged batch installed stay installed (live and inert, decision J); the result lists them.
        try {
            $installed = (new Staging())->fonts()['installed'];
        } catch (EngineError $e) {
            $installed = [];                          // a corrupt staged option has no list
        }
        delete_option(GlobalStyles::STAGED_OPTION);
        $sections->discard();                         // staged registrations go, live versions come back
        $row = ['doc' => 'kit', 'outcome' => 'saved', 'discarded' => true];
        if ($installed !== []) {
            $row['fonts_installed'] = $installed;
        }
        return $row;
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
        if (Publish::lockRefuses($doc->lockedBy, (int) get_current_user_id(), $force)) {
            $user = get_userdata((int) $doc->lockedBy);
            $who = $user ? ((string) $user->display_name ?: (string) $user->user_login) : 'user #' . $doc->lockedBy;
            throw new EngineError(ErrorCodes::GB_LOCKED, ['doc' => $doc->doc, 'who' => $who, 'user_id' => $doc->lockedBy, 'reason' => 'post_lock']);
        }
    }

    private static function exists(int $postId): bool
    {
        clean_post_cache($postId);
        return get_post($postId) instanceof \WP_Post;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
