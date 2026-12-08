<?php
/**
 * The JSON Schema subset validator of the engine contracts
 * (spec/gutenberg-engine/08 §1), with the Gutenberg contracts' common.json
 * $defs as its default $defs.
 *
 * The validator is the shared core's
 * (WPOS\Engine\Contract\SchemaValidator); see it for the keyword
 * subset, defaults, integral floats and discriminated oneOf.
 *
 * @package WPOS\GutenbergEngine\Contract
 */

namespace WPOS\GutenbergEngine\Contract;

defined('ABSPATH') || exit;

final class SchemaValidator extends \WPOS\Engine\Contract\SchemaValidator
{
    /** @return array<string,mixed> common.json $defs of the generated contracts */
    protected static function defaultDefs(): array
    {
        return ToolContracts::commonDefs();
    }
}
