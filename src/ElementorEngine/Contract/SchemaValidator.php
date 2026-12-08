<?php
/**
 * The JSON Schema subset validator of the engine contracts (08 §1), with
 * the Elementor contracts' common.json $defs as its default $defs.
 *
 * The validator is the shared core's
 * (WPOS\Engine\Contract\SchemaValidator); see it for the keyword
 * subset, defaults, integral floats and discriminated oneOf.
 *
 * @package WPOS\ElementorEngine\Contract
 */

namespace WPOS\ElementorEngine\Contract;

defined('ABSPATH') || exit;

final class SchemaValidator extends \WPOS\Engine\Contract\SchemaValidator
{
    /** @return array<string,mixed> common.json $defs of the generated contracts */
    protected static function defaultDefs(): array
    {
        return ToolContracts::commonDefs();
    }
}
