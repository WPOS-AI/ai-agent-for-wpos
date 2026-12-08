<?php
/**
 * Size limits of the Gutenberg engine (spec/gutenberg-engine/06 §6).
 *
 * | Limit                                         | Value  | Filter                                   |
 * |-----------------------------------------------|--------|------------------------------------------|
 * | Request body                                  | 1 MiB  | wpos_gb_max_request_bytes                |
 * | Ops per gb_apply                              | 200    | wpos_gb_max_ops (2nd arg the tool name)  |
 * | Ops per gb_kit                                | 100    | wpos_gb_max_ops                          |
 * | Items per gb_publish / gb_discard / gb_preview include | 100 | wpos_gb_max_ops                     |
 * | Items per gb_media                            | 20     | wpos_gb_max_ops                          |
 * | Blocks per document after a write             | 5,000  | wpos_gb_max_nodes                        |
 * | Response body                                 | 2 MiB  | —                                        |
 *
 * The filters may only raise a limit; a lower filtered value is ignored.
 * Over a limit: gb_too_large (413) with {what, limit}.
 *
 * The checks live in the shared core (WPOS\Engine\Limits); this
 * class configures them with the gb error class, the wpos_gb_ filter prefix
 * and the batch tools. The shared core names the block limit "nodes", so its
 * filter is wpos_gb_max_nodes; 06 §6 calls it wpos_gb_max_blocks
 * (WORKPLAN.md § Spec disagreements, GB-FOUND item).
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

final class Limits extends \WPOS\Engine\Limits
{
    public const APPLY_OPS = 200;
    public const KIT_OPS = 100;
    public const PUBLISH_ITEMS = 100;
    public const MEDIA_ITEMS = 20;

    /** Filter prefix of the Gutenberg engine's limits. */
    public const FILTER_PREFIX = 'wpos_gb_';

    /** Batch tool => the input array whose length is the limit (Engine::run step 5). */
    public const BATCH_FIELDS = [
        'gb_apply' => 'ops',
        'gb_kit' => 'ops',
        'gb_publish' => 'items',
        'gb_discard' => 'items',
        'gb_preview' => 'include',
        'gb_media' => 'items',
    ];

    public function __construct()
    {
        parent::__construct(EngineError::class, self::FILTER_PREFIX, [
            'gb_apply' => self::APPLY_OPS,
            'gb_kit' => self::KIT_OPS,
            'gb_publish' => self::PUBLISH_ITEMS,
            'gb_discard' => self::PUBLISH_ITEMS,
            'gb_preview' => self::PUBLISH_ITEMS,
            'gb_media' => self::MEDIA_ITEMS,
        ]);
    }
}
