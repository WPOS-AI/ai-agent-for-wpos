<?php
/**
 * base_hash (01 §5): first 16 hex of sha256( source_kind | post_status |
 * canonical_json(tree) | canonical_json(page_settings) ), where
 * canonical_json sorts object keys recursively.
 *
 * Pure: no WordPress, no Elementor. The hash and the canonical JSON rules
 * (08 §2) live in the shared core (WPOS\Engine\Document\BaseHash);
 * this class raises its failures as el_internal.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\EngineError;

final class BaseHash extends \WPOS\Engine\Document\BaseHash
{
    public function __construct()
    {
        parent::__construct(EngineError::class);
    }
}
