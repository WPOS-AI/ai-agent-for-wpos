<?php
/**
 * Contract-driven REST door helpers, shared by the engines (the pure part of
 * spec/elementor-engine 06 §1): WordPress route patterns from each tool
 * contract's `rest` {method, path}, and the tool input of a request (path
 * parameters plus query string or JSON body, HTTP strings converted to the
 * schema type).
 *
 * Authentication, capabilities and the acting user stay in each engine's
 * endpoints class; nothing here registers a route or decides access.
 *
 * @package WPOS\Engine\Doors
 */

namespace WPOS\Engine\Doors;

defined('ABSPATH') || exit;

use WPOS\Engine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data (or programmer errors), never printed as HTML.

final class ContractRestDoor
{
    /**
     * The routes of the tools' contracts, grouped by WordPress route pattern
     * (relative to $namespace).
     *
     * @param list<string> $tools tool names, in registration order
     * @param callable(string): array<string,mixed> $contractOf a tool's contract (needs `rest`)
     * @param string $namespace REST namespace every contract path starts with (e.g. "wpcursor-ewb/v2")
     * @param array<string,string> $pathParams path parameter => regex
     * @param string $label engine label for the error text (e.g. "el")
     * @return array<string,list<array{method:string,tool:string,path:string}>> route => endpoints
     */
    public static function routes(array $tools, callable $contractOf, string $namespace, array $pathParams, string $label): array
    {
        $out = [];
        foreach ($tools as $tool) {
            $rest = $contractOf($tool)['rest'];
            $path = (string) $rest['path'];
            if (!str_starts_with($path, $namespace . '/')) {
                throw new \LogicException("{$label} route outside " . $namespace . ": {$path}");
            }
            $route = (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($pathParams): string {
                if (!isset($pathParams[$m[1]])) {
                    throw new \LogicException('no pattern for path parameter ' . $m[1]);
                }
                return '(?P<' . $m[1] . '>' . $pathParams[$m[1]] . ')';
            }, substr($path, strlen($namespace)));
            $out[$route][] = ['method' => strtoupper((string) $rest['method']), 'tool' => $tool, 'path' => $path];
        }
        return $out;
    }

    /**
     * The tool input from a request: path parameters, plus the query string
     * (GET) or the JSON/body parameters (others). Keys in $reserved or
     * starting with "_" are transport, never input. Query and path values are
     * strings over HTTP and are converted to the property's schema type.
     *
     * @param array<string,mixed> $props the tool's input_schema properties
     * @param callable(): array<string,mixed> $defs common.json $defs (for a $ref'd property)
     * @param list<string> $reserved
     * @param class-string<EngineError> $errorClass
     * @return array<string,mixed>
     * @throws EngineError <prefix>invalid_input when a body value contradicts the URL
     */
    public static function input(array $props, callable $defs, \WP_REST_Request $request, array $reserved, string $errorClass): array
    {
        if ($request->get_method() === 'GET') {
            $input = self::coerce((array) $request->get_query_params(), $props, $defs);
        } else {
            $json = $request->get_json_params();
            $input = is_array($json) ? $json : (array) $request->get_body_params();
        }
        foreach (array_keys($input) as $k) {
            if (in_array($k, $reserved, true) || str_starts_with((string) $k, '_')) {
                unset($input[$k]);
            }
        }

        foreach (self::coerce((array) $request->get_url_params(), $props, $defs) as $k => $v) {
            if (array_key_exists($k, $input) && $input[$k] !== $v) {
                throw EngineError::assertClass($errorClass)::invalidInput("{$k} in the body differs from the URL");
            }
            $input[$k] = $v;
        }
        return $input;
    }

    /**
     * HTTP string values converted to their property's schema type (integer,
     * integer enum, number, boolean, comma-separated array); others as given.
     *
     * @param array<string,mixed> $values
     * @param array<string,mixed> $props
     * @param callable(): array<string,mixed> $defs
     * @return array<string,mixed>
     */
    public static function coerce(array $values, array $props, callable $defs): array
    {
        foreach ($values as $k => $v) {
            if (!is_string($v) || !isset($props[$k]) || !is_array($props[$k])) {
                continue;
            }
            $schema = self::deref($props[$k], $defs);
            $types = (array) ($schema['type'] ?? []);
            $enumInts = isset($schema['enum']) && array_filter($schema['enum'], 'is_int') !== [];
            if ((in_array('integer', $types, true) || $enumInts) && preg_match('/^-?\d+$/', $v) === 1) {
                $values[$k] = (int) $v;
            } elseif (in_array('number', $types, true) && is_numeric($v)) {
                $values[$k] = $v + 0;
            } elseif (in_array('boolean', $types, true) && in_array(strtolower($v), ['true', '1', 'false', '0'], true)) {
                $values[$k] = in_array(strtolower($v), ['true', '1'], true);
            } elseif (in_array('array', $types, true)) {
                $values[$k] = $v === '' ? [] : array_map('trim', explode(',', $v));
            }
        }
        return $values;
    }

    /**
     * @param array<string,mixed> $schema
     * @param callable(): array<string,mixed> $defs
     * @return array<string,mixed>
     */
    private static function deref(array $schema, callable $defs): array
    {
        if (isset($schema['$ref']) && preg_match('~#/\$defs/([A-Za-z0-9_]+)$~', (string) $schema['$ref'], $m) === 1) {
            return $defs()[$m[1]] ?? $schema;
        }
        return $schema;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
