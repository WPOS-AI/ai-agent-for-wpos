<?php
/**
 * Builders for the shapes every write returns (03 §5, common.json
 * write_result / warning / verify_result).
 *
 * Components build results only through here, so the shape cannot drift from
 * the contract. A builder given a value the contract does not allow throws
 * el_internal: that is a bug in the caller, not bad input.
 *
 * The builders live in the shared core (WPOS\Engine\Result); this
 * class names Elementor's error class and its drivers (v3, v4).
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

final class Result extends \WPOS\Engine\Result
{
    public const SOURCES = ['draft', 'live', 'unpublished'];
    public const DRIVERS = ['v3', 'v4'];

    protected static function errors(): string
    {
        return EngineError::class;
    }
}
