<?php
/**
 * The one exception every engine component throws for a refusal (07).
 *
 * Built from a code of contracts/errors.json (generated into
 * Contract\ErrorCodes): status, retryable flag, message and hint come from
 * the registry, with {placeholders} filled from $data. Doors turn it into the
 * error envelope: REST answers HTTP status + envelope, MCP an isError result
 * whose text is the envelope JSON.
 *
 * The behaviour lives in the shared core (WPOS\Engine\EngineError);
 * this class only names the Elementor registry and the `el_` prefix, so the
 * shared core raises Elementor codes (el_internal, el_too_large, el_busy, ...)
 * as this class.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;

final class EngineError extends \WPOS\Engine\EngineError
{
    public const PREFIX = 'el_';

    /** @see spec/elementor-engine/07-errors.md */
    public static function registry(): array
    {
        return ErrorCodes::ALL;
    }

    public static function prefix(): string
    {
        return self::PREFIX;
    }
}
