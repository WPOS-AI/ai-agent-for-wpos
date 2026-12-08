<?php
/**
 * el_diff: the acting user's draft against live, node by node (03 §1;
 * contracts/tools/el_diff.json). Also the bounded diff an el_conflict error
 * carries (01 §5).
 *
 * Change rules (trees()):
 * - Nodes are matched by `id` across the whole tree, so a node that changes
 *   parent is one `moved` change, not a remove plus an add. A node without a
 *   string or integer id is skipped (its children hang under the nearest
 *   identified ancestor); a duplicated id counts at its first position in
 *   document order.
 * - `added` / `removed` name the top of an added or removed subtree only; the
 *   descendants are implied (a removed container removes its children).
 * - `moved`: the parent changed, or the node is out of order among the
 *   siblings that stayed under the same parent, with the fewest moves (the
 *   siblings of a longest common subsequence keep their place). Inserting or
 *   removing a sibling does not move the others.
 * - `changed`: the node's own content differs; `keys` lists the settings
 *   keys that differ, then any other node field that differs (`widgetType`,
 *   `elType`, `isInner`, ...), each group sorted. Values compare by
 *   canonical JSON (01 §5), so `{}` and `[]` are equal and key order does not
 *   matter. A node can be both moved and changed (two entries).
 * - Order: document order of $after for added/moved/changed, then removed in
 *   document order of $before. Deterministic, so truncation is too.
 *
 * The tree diff is the shared core's (WPOS\Engine\Document\TreeDiff),
 * configured with Elementor's node shape; diff() (draft against live through
 * DocumentResolver) is Elementor's own.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

use WPOS\Engine\Document\TreeDiff;

final class Diff
{
    public const MAX_CHANGES = TreeDiff::MAX_CHANGES;

    /** The shared tree diff over Elementor's node shape (id / elements / settings). */
    private readonly TreeDiff $tree;

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly BaseHash $hash = new BaseHash(),
    ) {
        $this->tree = new TreeDiff($this->hash, 'id', 'elements', 'settings', [self::class, 'nodeType']);
    }

    /**
     * The acting user's draft against live. Only publish/private documents
     * have drafts (01 §4.1); for any other document, or when the user has no
     * autosave, has_draft is false and there are no changes. A stale draft
     * (01 §4.3) is diffed too, reported with has_draft false and stale_draft
     * true, so the caller can choose between draft:"adopt" and draft:"reset".
     * The whole diff is returned (el_diff has no truncation field); the
     * transport's response size limit still applies (06 §4). base_hash is the
     * current hash of what a source-auto read shows (01 §5 "every read").
     *
     * @return array<string,mixed> el_diff output_schema
     * @see spec/elementor-engine/03-operations.md §1
     */
    public function diff(DocumentRef $doc): array
    {
        $out = [
            'has_draft' => false,
            'stale_draft' => false,
            'changes' => [],
            'settings_changed' => [],
        ];

        if ($doc->editsInDraft() && $doc->autosaveId !== null && ($doc->hasDraft || $doc->staleDraft)) {
            $live = self::withSource($doc, DocumentRef::SOURCE_LIVE, $doc->postId);
            // DocumentResolver::elements() falls back to live when the autosave holds no
            // elements, as Elementor's editor does (core/base/document.php, Elementor 4.3.5).
            $draft = self::withSource($doc, DocumentRef::SOURCE_DRAFT, $doc->autosaveId);

            $out['has_draft'] = $doc->hasDraft;
            $out['stale_draft'] = $doc->staleDraft;
            $out['changes'] = $this->trees($this->documents->elements($live), $this->documents->elements($draft), PHP_INT_MAX)['changes'];
            $out['settings_changed'] = $this->changedKeys($this->documents->pageSettings($live), $this->documents->pageSettings($draft));
        }

        $out['base_hash'] = $this->documents->baseHash($doc);

        return $out;
    }

    /**
     * Node-level changes from $before to $after (added, removed, moved,
     * changed settings), at most $limit entries plus a truncated flag.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return array{changes:list<array<string,mixed>>,truncated:bool,total:int}
     */
    public function trees(array $before, array $after, int $limit = self::MAX_CHANGES): array
    {
        return $this->tree->trees($before, $after, $limit);
    }

    // ------------------------------------------------------------------
    // Pure helpers
    // ------------------------------------------------------------------

    /**
     * A node's type as el_diff reports it: widgetType for a widget, else
     * elType (stored element format of includes/base/element-base.php
     * get_raw_data, Elementor 3.0-4.3.5).
     *
     * @param array<string,mixed> $node
     */
    public static function nodeType(array $node): string
    {
        $elType = is_string($node['elType'] ?? null) ? $node['elType'] : '';
        if ($elType === 'widget' && is_string($node['widgetType'] ?? null) && $node['widgetType'] !== '') {
            return $node['widgetType'];
        }

        return $elType;
    }

    /**
     * Positions (values of $seq) forming one longest strictly increasing
     * subsequence, O(n log n). With unique sibling ids this is the longest
     * common subsequence of the old and new sibling orders.
     *
     * @param list<int> $seq
     * @return list<int>
     */
    public static function longestIncreasing(array $seq): array
    {
        return TreeDiff::longestIncreasing($seq);
    }

    /**
     * Top-level keys whose values differ, compared by canonical JSON, sorted
     * (TreeDiff::changedKeys).
     *
     * @param array<array-key,mixed> $before
     * @param array<array-key,mixed> $after
     * @return list<string>
     */
    private function changedKeys(array $before, array $after): array
    {
        return $this->tree->changedKeys($before, $after);
    }

    private static function withSource(DocumentRef $doc, string $source, int $targetId): DocumentRef
    {
        return new DocumentRef(
            $doc->postId,
            $doc->postType,
            $doc->status,
            $doc->title,
            $doc->docType,
            $source,
            $targetId,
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
}
