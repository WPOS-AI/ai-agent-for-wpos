<?php
/**
 * The one exception every Gutenberg engine component throws for a refusal
 * (spec/gutenberg-engine/07-errors.md).
 *
 * Built from a code of contracts/errors.json (generated into
 * Contract\ErrorCodes): status, retryable flag, message and hint come from
 * the registry, with {placeholders} filled from $data. Doors turn it into the
 * error envelope: REST answers HTTP status + envelope, MCP an isError result
 * whose text is the envelope JSON, the Abilities door a WP_Error.
 *
 * The behaviour lives in the shared core (WPOS\Engine\EngineError,
 * docs/engine-core.md); this class only names the Gutenberg registry and the
 * `gb_` prefix, so shared code raises gb_internal, gb_too_large, gb_busy, ...
 * as this class.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;

final class EngineError extends \WPOS\Engine\EngineError
{
    public const PREFIX = 'gb_';

    /**
     * A `{name}` message filled from `block` when only that is given (e.g. gb_unknown_type from the GBX parser,
     * whose message printed a literal {name}, EVAL-F1).
     *
     * @param array<string,mixed> $data
     */
    public function __construct(string $code, array $data = [], ?string $message = null, ?\Throwable $previous = null)
    {
        if (!array_key_exists('name', $data) && is_string($data['block'] ?? null)) {
            $data['name'] = $data['block'];
        }
        parent::__construct($code, $data, $message, $previous);
    }

    /** @see spec/gutenberg-engine/07-errors.md */
    public static function registry(): array
    {
        return ErrorCodes::ALL;
    }

    public static function prefix(): string
    {
        return self::PREFIX;
    }
}
