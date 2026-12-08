<?php
/**
 * Synchronous block lints (EWB #668, spec §4.7): what the server can tell about blocks before the editor
 * sees them, from the merged schema (BlockSchema). They are warnings, never refusals.
 *
 * - unknown_block: the name is in no layer (server, block.json/JS scan, editor snapshot): the editor shows it
 *   as an unsupported block.
 * - parent_violation: a block with `parent` sits under another block (or at the root), or one with `ancestor`
 *   has no such ancestor. The editor flags it; content is kept.
 * - sourced_attr_in_json: an attribute whose source is html/attribute/text/rich-text/query/tag/raw was given in
 *   the comment JSON. The editor ignores it and reads the HTML.
 * - type_mismatch: an attrs value whose JSON type contradicts a trusted schema type (the editor's, or a
 *   server schema that is not a stub).
 * - dynamic_with_html: a server-rendered block was given inner HTML although the editor's own serialisation of
 *   it is self-closing.
 * - schema_unverified: the block's schema has verify_in_editor true.
 *
 * Whether markup matches what the block's save() produces is not something PHP can decide (save() is
 * JavaScript, blocks.js validateBlock): that is the editor's job (gutenberg_validate_blocks).
 *
 * Pure (tests/Unit/Gutenberg/BlockLintTest.php).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockLint
{
    public const CODES = ['unknown_block', 'parent_violation', 'sourced_attr_in_json', 'type_mismatch', 'dynamic_with_html', 'schema_unverified'];

    /** At most this many lints are returned. */
    public const MAX = 100;

    /**
     * Lint parsed blocks (parse_blocks() shape) against merged schema rows.
     *
     * @param list<array<string,mixed>> $blocks
     * @param array<string,array<string,mixed>> $schema BlockSchema::merge() rows by name
     * @return list<array<string,mixed>>
     */
    public static function lint(array $blocks, array $schema): array
    {
        $out = [];
        $seenUnverified = [];
        self::walk($blocks, $schema, '', [], $out, $seenUnverified);
        return array_slice($out, 0, self::MAX);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param array<string,array<string,mixed>> $schema
     * @param list<string> $ancestors names from the root down to the direct parent
     * @param list<array<string,mixed>> $out
     * @param array<string,true> $seenUnverified
     */
    private static function walk(array $blocks, array $schema, string $prefix, array $ancestors, array &$out, array &$seenUnverified): void
    {
        $i = 0;
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            if (!is_string($name) || $name === '') {
                continue; // freeform / whitespace gaps are not blocks to lint
            }
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $i++;
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $row = $schema[$name] ?? null;

            if ($row === null) {
                $out[] = self::lintRow('unknown_block', $path, $name, "{$name} is not registered on this site (server, plugin files or editor snapshot); the editor will show it as an unsupported block.");
            } else {
                $direct = $ancestors === [] ? null : $ancestors[count($ancestors) - 1];
                $parents = is_array($row['parent'] ?? null) ? $row['parent'] : [];
                if ($parents !== [] && !in_array($direct, $parents, true)) {
                    $where = $direct === null ? 'at the top level' : "inside {$direct}";
                    $out[] = self::lintRow('parent_violation', $path, $name, "{$name} must be a direct child of " . implode(' or ', $parents) . "; it is {$where}.");
                }
                $allowed = is_array($row['ancestor'] ?? null) ? $row['ancestor'] : [];
                if ($allowed !== [] && array_intersect($allowed, $ancestors) === []) {
                    $out[] = self::lintRow('parent_violation', $path, $name, "{$name} must be inside " . implode(' or ', $allowed) . '.');
                }

                $schemaAttrs = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
                $trustedTypes = ($row['attributes_from'] ?? null) === 'editor'
                    || (($row['attributes_from'] ?? null) === 'server' && ($row['schema_status'] ?? '') === 'server_only');
                foreach ($attrs as $key => $value) {
                    $def = $schemaAttrs[$key] ?? null;
                    if (!is_array($def)) {
                        continue;
                    }
                    $source = $def['source'] ?? null;
                    if (is_string($source) && in_array($source, BlockSchema::HTML_SOURCES, true)) {
                        $sel = isset($def['selector']) ? " ({$def['selector']}" . (isset($def['attribute']) ? " {$def['attribute']}" : '') . ')' : '';
                        $out[] = self::lintRow('sourced_attr_in_json', $path, $name, "{$name}.{$key} is read from the block's HTML{$sel}, source {$source}; the value in the comment JSON is ignored by the editor. Put it in innerHTML.", ['attribute' => (string) $key]);
                        continue;
                    }
                    if ($trustedTypes && isset($def['type']) && !self::typeMatches($def['type'], $value)) {
                        $want = is_array($def['type']) ? implode('|', $def['type']) : (string) $def['type'];
                        $out[] = self::lintRow('type_mismatch', $path, $name, "{$name}.{$key} should be {$want}, got " . self::jsonType($value) . '.', ['attribute' => (string) $key]);
                    }
                }

                $html = trim((string) ($block['innerHTML'] ?? ''));
                $sample = $row['sample_markup'] ?? null;
                if (($row['is_dynamic'] ?? null) === true && $html !== '' && is_string($sample) && self::selfClosing($sample)) {
                    $out[] = self::lintRow('dynamic_with_html', $path, $name, "{$name} is rendered by the server and the editor saves it without inner HTML; the HTML given is not used.");
                }

                if (!empty($row['verify_in_editor']) && !isset($seenUnverified[$name])) {
                    $seenUnverified[$name] = true;
                    $out[] = self::lintRow('schema_unverified', $path, $name, "{$name}'s schema is " . ($row['schema_status'] ?? 'unverified') . ': the editor may find this block invalid. Build it from sample_markup when there is one, then check it with gutenberg_validate_blocks.', ['schema_status' => $row['schema_status'] ?? null]);
                }
            }

            $inner = is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : [];
            if ($inner !== []) {
                self::walk($inner, $schema, $path, array_merge($ancestors, [$name]), $out, $seenUnverified);
            }
        }
    }

    /**
     * Non-core block names in parsed blocks (for write responses).
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<string>
     */
    public static function thirdPartyNames(array $blocks): array
    {
        $names = [];
        $stack = $blocks;
        while ($stack !== []) {
            $b = array_shift($stack);
            $n = is_array($b) ? ($b['blockName'] ?? null) : null;
            if (is_string($n) && $n !== '' && !str_starts_with($n, 'core/')) {
                $names[$n] = true;
            }
            if (is_array($b) && is_array($b['innerBlocks'] ?? null)) {
                array_push($stack, ...$b['innerBlocks']);
            }
        }
        $names = array_keys($names);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * The `block_lints` and `validation` keys a Gutenberg write response carries (spec §4.7 "after saving").
     *
     * @param list<array<string,mixed>> $blocks parsed blocks that were written
     * @param array<string,array<string,mixed>> $schema
     * @return array<string,mixed>
     */
    public static function writeReport(array $blocks, array $schema, ?int $postId): array
    {
        $out = ['block_lints' => self::lint($blocks, $schema)];
        $third = self::thirdPartyNames($blocks);
        if ($third !== []) {
            $out['validation'] = [
                'status' => 'unverified',
                'third_party_blocks' => $third,
                'next' => $postId !== null ? "gutenberg_validate_blocks(id={$postId})" : 'gutenberg_validate_blocks',
            ];
        }
        return $out;
    }

    /** @param string|list<string> $type */
    public static function typeMatches($type, $value): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'number' => is_int($value) || is_float($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ($value === [] || !array_is_list($value)),
                'null' => $value === null,
                default => true, // unknown or non-standard types (advgb uses "html") are not judged
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private static function jsonType($value): string
    {
        return match (true) {
            is_string($value) => 'string',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            $value === null => 'null',
            is_array($value) && array_is_list($value) && $value !== [] => 'array',
            is_array($value) => 'object',
            default => gettype($value),
        };
    }

    /** `<!-- wp:ns/name {...} /-->` with nothing else. */
    private static function selfClosing(string $markup): bool
    {
        return (bool) preg_match('#^\s*<!--\s+wp:[a-z0-9/-]+(\s+\{.*\})?\s+/-->\s*$#s', $markup);
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private static function lintRow(string $code, string $path, string $name, string $message, array $extra = []): array
    {
        return ['code' => $code, 'path' => $path, 'name' => $name, 'message' => $message] + $extra;
    }
}
