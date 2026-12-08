<?php
/**
 * Validates a tool input against its contract (contracts/tools/<tool>.json
 * input_schema) and the runtime cross-field rules the schemas cannot express
 * (06 §2), and returns it normalised (defaults applied).
 *
 * Refusals are el_invalid_input with data {reason, errors[]}: reason is the
 * first problem in plain words, errors lists up to MAX_ERRORS {path, message}.
 *
 * Batch sizes are limits, not input errors (06 §4): the contract's maxItems
 * on el_apply/el_kit `ops` documents the default; Limits (with its filters)
 * enforces it as el_too_large, so this parser does not check that maxItems.
 *
 * Cross-field rules (each stated in the contract description or 03):
 * - el_push: base_hash or force: true (01 §5, 03 §3).
 * - el_settings: at least one of settings, title, template, popup (contract description).
 * - el_build: content is a string for format=xml and a node array for
 *   format=json; extras only with format=xml (03 §3).
 * - el_build, el_apply add/move/copy: at most one of position, before, after.
 * - el_apply add: exactly one of node, nodes (03 §2).
 * - el_apply move: says where to (parent, position, before or after).
 * - el_apply convert: only as the first op (03 §2).
 * - el_create: template_type only with type=template (contract description).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\SchemaValidator;
use WPOS\ElementorEngine\Contract\ToolContracts;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class OpParser
{
    public const MAX_ERRORS = 10;

    /** Batch arrays whose maxItems is a limit (06 §4), keyed by tool. */
    private const LIMITED_BATCHES = ['el_apply' => 'ops', 'el_kit' => 'ops'];

    /**
     * @param array<string,mixed> $input decoded JSON (objects as arrays)
     * @return array<string,mixed> the input with defaults applied
     * @throws EngineError el_invalid_input
     *
     * @see spec/elementor-engine/06-transport.md §2
     */
    public function parse(string $tool, array $input): array
    {
        $contract = ToolContracts::tool($tool);
        if ($contract === null) {
            throw EngineError::invalidInput("unknown operation \"{$tool}\"");
        }
        $skip = isset(self::LIMITED_BATCHES[$tool]) ? [self::LIMITED_BATCHES[$tool]] : [];
        [$value, $errors] = (new SchemaValidator(null, $skip))->validate($input, $contract['input_schema']);
        if ($errors !== []) {
            throw $this->refuse($errors);
        }

        $problems = $this->crossField($tool, $value);
        if ($problems !== []) {
            throw $this->refuse($problems);
        }
        return $value;
    }

    /**
     * The runtime rules the contract schemas cannot express (see class doc).
     *
     * @param array<string,mixed> $in a schema-valid input
     * @return list<array{path:string,message:string}>
     */
    public function crossField(string $tool, array $in): array
    {
        $p = [];
        switch ($tool) {
            case 'el_push':
                if (!isset($in['base_hash']) && empty($in['force'])) {
                    $p[] = ['path' => 'base_hash', 'message' => 'is required unless force is true (send the base_hash from el_get view=full)'];
                }
                break;

            case 'el_settings':
                if (!array_key_exists('settings', $in) && !array_key_exists('title', $in) && !array_key_exists('template', $in) && !array_key_exists('popup', $in)) {
                    $p[] = ['path' => '(input)', 'message' => 'pass at least one of settings, title, template, popup'];
                }
                break;

            case 'el_build':
                $xml = ($in['format'] ?? null) === 'xml';
                if ($xml && !is_string($in['content'] ?? null)) {
                    $p[] = ['path' => 'content', 'message' => 'must be an XML string for format=xml'];
                }
                if (!$xml && !is_array($in['content'] ?? null)) {
                    $p[] = ['path' => 'content', 'message' => 'must be an array of nodes for format=json'];
                }
                if (!$xml && array_key_exists('extras', $in)) {
                    $p[] = ['path' => 'extras', 'message' => 'is only for format=xml'];
                }
                $this->placement($in, '', $p);
                break;

            case 'el_apply':
                foreach ($in['ops'] as $i => $op) {
                    $path = "ops[{$i}]";
                    switch ($op['op']) {
                        case 'add':
                            $hasNode = array_key_exists('node', $op);
                            $hasNodes = array_key_exists('nodes', $op);
                            if ($hasNode === $hasNodes) {
                                $p[] = ['path' => $path, 'message' => 'add needs exactly one of node, nodes'];
                            }
                            $this->placement($op, $path, $p);
                            break;
                        case 'move':
                            if (!array_key_exists('parent', $op) && !isset($op['position']) && !isset($op['before']) && !isset($op['after'])) {
                                $p[] = ['path' => $path, 'message' => 'move needs parent, position, before or after'];
                            }
                            $this->placement($op, $path, $p);
                            break;
                        case 'copy':
                            $this->placement($op, $path, $p);
                            break;
                        case 'convert':
                            if ($i !== 0) {
                                $p[] = ['path' => $path, 'message' => 'convert must be the first op'];
                            }
                            break;
                    }
                }
                break;

            case 'el_create':
                if (array_key_exists('template_type', $in) && ($in['type'] ?? 'page') !== 'template') {
                    $p[] = ['path' => 'template_type', 'message' => 'is only for type=template'];
                }
                break;
        }
        return $p;
    }

    /**
     * @param array<string,mixed> $in
     * @param list<array{path:string,message:string}> $p
     */
    private function placement(array $in, string $path, array &$p): void
    {
        $given = array_values(array_filter(['position', 'before', 'after'], static fn (string $k): bool => array_key_exists($k, $in)));
        if (count($given) > 1) {
            $p[] = ['path' => $path === '' ? '(input)' : $path, 'message' => 'use only one of position, before, after (got ' . implode(', ', $given) . ')'];
        }
    }

    /** @param list<array{path:string,message:string}> $errors */
    private function refuse(array $errors): EngineError
    {
        $first = $errors[0];
        $reason = ($first['path'] === '(input)' ? '' : $first['path'] . ' ') . $first['message'];
        if (count($errors) > 1) {
            $reason .= sprintf(' (and %d more)', count($errors) - 1);
        }
        return EngineError::invalidInput($reason, ['errors' => array_slice($errors, 0, self::MAX_ERRORS)]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
