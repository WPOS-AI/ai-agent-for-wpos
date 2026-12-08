<?php
/**
 * Contract-driven MCP door helpers, shared by the engines (the pure part of
 * spec/elementor-engine 06 §2): tool definitions straight from the contracts
 * (description, annotations, the input schema with every $ref inlined) and
 * the isError result that carries an engine error envelope.
 *
 * Listing rules, scopes and the acting user stay in each engine's tools class.
 *
 * @package WPOS\Engine\Doors
 */

namespace WPOS\Engine\Doors;

defined('ABSPATH') || exit;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use WPOS\Engine\EngineError;

final class ContractMcpDoor
{
    /**
     * Tool definitions as registered.
     *
     * @param list<string> $names
     * @param callable(string): array<string,mixed> $contractOf a tool's contract (description, annotations)
     * @param callable(string): array<string,mixed> $mcpInputSchemaOf a tool's MCP input schema
     * @return list<array{name:string,description:string,annotations:ToolAnnotations,input_schema:array<string,mixed>}>
     */
    public static function definitions(array $names, callable $contractOf, callable $mcpInputSchemaOf): array
    {
        $out = [];
        foreach ($names as $name) {
            $c = $contractOf($name);
            $a = $c['annotations'];
            $out[] = [
                'name' => $name,
                'description' => $c['description'],
                'annotations' => new ToolAnnotations(
                    readOnlyHint: $a['readOnlyHint'] ?? null,
                    destructiveHint: $a['destructiveHint'] ?? null,
                    idempotentHint: $a['idempotentHint'] ?? null,
                ),
                'input_schema' => $mcpInputSchemaOf($name),
            ];
        }
        return $out;
    }

    /** An isError tool result carrying the error envelope as JSON text. */
    public static function errorResult(EngineError $e): CallToolResult
    {
        $json = (string) json_encode($e->envelope(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return CallToolResult::error([new TextContent($json)]);
    }
}
