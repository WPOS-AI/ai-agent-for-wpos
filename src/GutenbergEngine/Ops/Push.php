<?php
/**
 * gb_push: replace a whole tree from a full read's nodes or markup (03 §3.2). Exactly one of $blocks,
 * $markup is non-null (OpParser), and base_hash is required unless force (OpParser; the writer then
 * compares it, gb_conflict with the conflict diff).
 *
 * - `blocks`: a `full` (or `tree`) read's nodes, edited. A node whose name, attrs and html equal the
 *   current block at the same `bid` keeps its bytes; the others go through the markup path (the writer's
 *   markup step). A tree carrying `inner_truncated` or `read_reduced` is gb_invalid_input (01 §8).
 * - `markup`: parsed with parse_blocks(); a block equal to the current block at the same path keeps its
 *   bytes, the others are caller markup checked at L0; the markup's own top-level whitespace is kept.
 * - `blocks: []` / `markup: ""` empties the document (for a published document, its draft).
 * - Unknown blocks the pushed tree leaves out need drop_unknown (the writer, gb_unknown_dropped).
 * - One op row, op `push`.
 *
 * Owner: GB-PUSH. Spec: 03 §3.2.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Tree\Tree;

final class Push
{
    public function __construct(private readonly ?ApplyExecutor $executor = null)
    {
    }

    /**
     * The gb_push result (write_result).
     */
    public function push(DocumentRef $doc, ?array $blocks, ?string $markup, WriteOptions $opts): array
    {
        if (($blocks === null) === ($markup === null)) {
            throw EngineError::invalidInput('pass exactly one of blocks, markup');
        }
        $op = $blocks !== null
            ? ['op' => ApplyExecutor::OP_REPLACE_ALL, 'nodes' => array_values($blocks)]
            // parse_blocks() (wp-includes/blocks.php) of the pushed markup.
            : ['op' => ApplyExecutor::OP_REPLACE_ALL, 'parsed' => Tree::parse($markup)->blocks(), 'match' => 'path'];

        $result = ($this->executor ?? new ApplyExecutor())->apply($doc, [$op], $opts);
        foreach ((array) ($result['ops'] ?? []) as $k => $row) {
            $result['ops'][$k]['op'] = 'push';
        }
        return $result;
    }
}
