<?php
/**
 * The running state of one gb_apply batch (ApplyExecutor): the document, flags, the base_hash bids were
 * read with, the op index, warnings, and which op removed which start-state block (01 §3.2 removed_by).
 *
 * KEY_MARK is an internal block key on a move target while TreeOps moves it (never serialized:
 * serialize_block() reads only blockName, attrs, innerBlocks and innerContent, wp-includes/blocks.php).
 *
 * Owner: GB-APPLY.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Tree\TreeOps;

final class ApplyContext
{
    public const KEY_MARK = 'wpos:mark';

    public int $i = 0;

    /** A tree whose block registry decides what is registered (decision C). */
    public ?Tree $registry = null;

    /** @var list<array<string,mixed>> */
    public array $warnings = [];

    /** @var array<int,int> start-state index => op that removed it */
    private array $removedBy = [];

    public function __construct(
        public readonly DocumentRef $doc,
        public readonly WriteOptions $opts,
        public readonly string $baseHash,
        public readonly TreeOps $ops,
    ) {
    }

    /** @param array<string,mixed> $warning */
    public function warn(array $warning): void
    {
        $this->warnings[] = $warning;
    }

    /** Record every start-state block of $block's subtree as removed by the current op. */
    public function removed(?array $block): void
    {
        if ($block === null) {
            return;
        }
        foreach (Tree::preorder([$block]) as $entry) {
            if (isset($entry['block'][Tree::KEY_INDEX])) {
                $this->removedBy[(int) $entry['block'][Tree::KEY_INDEX]] ??= $this->i;
            }
        }
    }

    public function removedIndex(int $index): void
    {
        $this->removedBy[$index] ??= $this->i;
    }

    public function removedBy(int $index): ?int
    {
        return $this->removedBy[$index] ?? null;
    }
}
