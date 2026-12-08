<?php
/**
 * Size limits (06 §4).
 *
 * | Limit                         | Value  | Filter                     |
 * |-------------------------------|--------|----------------------------|
 * | Request body                  | 1 MiB  | wpos_el_max_request_bytes  |
 * | Ops per el_apply              | 200    | wpos_el_max_ops            |
 * | Ops per el_kit                | 100    | wpos_el_max_ops (2nd arg "el_kit") |
 * | Nodes per document after write| 5,000  | wpos_el_max_nodes          |
 * | Response body                 | 2 MiB  | —                          |
 *
 * The spec says the filters "may raise" the limits, so a filtered value
 * below the default is ignored. Over a limit: el_too_large (413) with
 * {what, limit}.
 *
 * The checks live in the shared core (WPOS\Engine\Limits); this
 * class configures them with Elementor's error class, the wpos_el_ filter
 * prefix and the el_apply / el_kit batch tools. maxOps() and checkOps()
 * default to el_apply.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

final class Limits extends \WPOS\Engine\Limits
{
    public const APPLY_OPS = 200;
    public const KIT_OPS = 100;

    /** Filter prefix of the Elementor engine's limits. */
    public const FILTER_PREFIX = 'wpos_el_';

    /** manage-elements operations per call (02 §2, 03 §2); not a caller limit. */
    public const V4_GROUP_OPS = 50;

    public function __construct()
    {
        parent::__construct(EngineError::class, self::FILTER_PREFIX, [
            'el_apply' => self::APPLY_OPS,
            'el_kit' => self::KIT_OPS,
        ]);
    }
}
