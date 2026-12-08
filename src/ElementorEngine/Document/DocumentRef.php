<?php
/**
 * A resolved document: which post, which source, and the draft state, as
 * DocumentResolver found them (01 §1, §4). Immutable; a write re-resolves
 * under the mutex (02 §3.5 step 1) and gets a new one.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

final class DocumentRef
{
    public const SOURCE_DRAFT = 'draft';
    public const SOURCE_LIVE = 'live';
    public const SOURCE_UNPUBLISHED = 'unpublished';

    /**
     * @param int $postId the main post (a revision or autosave id is resolved to its parent first, 01 §1)
     * @param string $source draft | live | unpublished (01 §4.1)
     * @param int $targetId the post whose data the source points at: the acting user's autosave for draft, else postId
     * @param int|null $autosaveId the acting user's autosave of postId, live or stale, or null
     * @param bool $hasDraft the acting user has a live draft (01 §4.3)
     * @param bool $staleDraft the acting user has an autosave Elementor no longer treats as a draft (01 §4.3)
     * @param bool $draftIsOurs the autosave carries _wpos_el_draft (01 §4.2)
     * @param bool $isElementor Elementor returns a document and is_built_with_elementor() (01 §1)
     * @param int|null $lockedBy user id holding the WordPress post lock (01 §1)
     */
    public function __construct(
        public readonly int $postId,
        public readonly string $postType,
        public readonly string $status,
        public readonly string $title,
        public readonly ?string $docType,
        public readonly string $source,
        public readonly int $targetId,
        public readonly ?int $autosaveId = null,
        public readonly bool $hasDraft = false,
        public readonly bool $staleDraft = false,
        public readonly bool $draftIsOurs = false,
        public readonly bool $isElementor = true,
        public readonly ?int $lockedBy = null,
        public readonly ?string $editUrl = null,
        public readonly ?string $viewUrl = null,
    ) {
    }

    /** publish and private documents are edited in the draft (01 §4.1). */
    public function editsInDraft(): bool
    {
        return in_array($this->status, ['publish', 'private'], true);
    }

    /**
     * The fields of common.json `document` this object knows; readers add
     * versions, base_hash and element_count.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'post_id' => $this->postId,
            'title' => $this->title,
            'post_type' => $this->postType,
            'status' => $this->status,
            'doc_type' => $this->docType,
            'edit_url' => $this->editUrl,
            'view_url' => $this->viewUrl,
            'source' => $this->source,
            'has_draft' => $this->hasDraft,
            'stale_draft' => $this->staleDraft,
            'locked_by' => $this->lockedBy,
        ], static fn ($v, string $k): bool => $v !== null || $k === 'locked_by', ARRAY_FILTER_USE_BOTH);
    }
}
