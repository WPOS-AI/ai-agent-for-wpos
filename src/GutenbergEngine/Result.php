<?php
/**
 * Builders for the shapes Gutenberg writes return (03 §13, common.json
 * write_result / warning / op_result / verify_result).
 *
 * Components build results only through here, so the shape cannot drift from
 * the contract. A builder given a value the contract does not allow throws
 * gb_internal: that is a bug in the caller, not bad input.
 *
 * The shared builders (WPOS\Engine\Result: op(), warning(),
 * verify(), ...) are keyed by an integer post id, as the Elementor contracts
 * are. Gutenberg results name the document by `doc` ("<kind>:<id>", 01 §1),
 * and a theme-file template has no post, so documentWrite() is the write
 * builder for gb_* tools, and blockOp(), blockWarning() and blockVerify()
 * replace the shared op(), warning() and verify(), whose rows carry an
 * Elementor element `id` where Gutenberg rows carry a block `path`.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Document\DocumentRef;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Result extends \WPOS\Engine\Result
{
    /** 01 §5: staged is the kit's source (and a gb_site plan's) as well. */
    public const SOURCES = ['draft', 'live', 'unpublished', 'staged'];

    /** common.json counts keys, in contract order. */
    public const COUNT_KEYS = ['blocks', 'html_blocks', 'freeform', 'unknown', 'unmaterialized'];

    protected static function errors(): string
    {
        return EngineError::class;
    }

    /**
     * A document write result (common.json write_result, 03 §13).
     *
     * @param list<array<string,mixed>> $ops per-op rows (op_result)
     * @param array<string,string> $refs ref => path in the saved tree
     * @param array<string,int>|null $counts common.json counts
     * @param list<array<string,mixed>> $warnings rows from warning()
     * @param array<string,mixed>|null $verify a verify_result row when verify was asked for
     * @param array<string,mixed>|null $runtime a runtime_job when one is offered (02 §5.4)
     * @return array<string,mixed>
     */
    public static function documentWrite(
        string $outcome,
        string $doc,
        string $source,
        string $baseHash,
        ?bool $hasDraft = null,
        array $ops = [],
        array $refs = [],
        ?array $counts = null,
        array $warnings = [],
        ?string $runId = null,
        ?array $verify = null,
        ?array $runtime = null,
        ?string $editUrl = null
    ): array {
        self::check(in_array($outcome, static::OUTCOMES, true), "outcome {$outcome}");
        self::check(DocumentRef::isReference($doc), "doc {$doc}");
        self::check(in_array($source, static::SOURCES, true), "source {$source}");
        self::check(preg_match('/^[0-9a-f]{16}$/', $baseHash) === 1, 'base_hash');

        $out = ['outcome' => $outcome, 'doc' => $doc, 'source' => $source];
        if ($hasDraft !== null) {
            $out['has_draft'] = $hasDraft;
        }
        $out['base_hash'] = $baseHash;
        if ($ops !== []) {
            $out['ops'] = array_values($ops);
        }
        if ($refs !== []) {
            $out['refs'] = $refs;
        }
        if ($counts !== null) {
            $row = [];
            foreach (self::COUNT_KEYS as $k) {
                self::check(isset($counts[$k]) && is_int($counts[$k]) && $counts[$k] >= 0, "counts.{$k}");
                $row[$k] = $counts[$k];
            }
            $out['counts'] = $row;
        }
        $out['warnings'] = static::dedupe($warnings);
        if ($runtime !== null) {
            $out['runtime'] = $runtime;
        }
        if ($runId !== null && $runId !== '') {
            $out['undo'] = ['run_id' => $runId];
        }
        if ($verify !== null) {
            $out['verify'] = $verify;
        }
        if ($editUrl !== null && $editUrl !== '') {
            $out['edit_url'] = $editUrl;
        }
        return $out;
    }

    /**
     * One op row (common.json op_result).
     *
     * @param list<string>|null $paths every path an op wrote (insert of several nodes, wrap)
     * @param array<string,int> $markup written blocks per markup path (02 §1)
     * @param array<string,mixed>|null $error the error envelope's `error` of a failed op
     * @return array<string,mixed>
     */
    public static function blockOp(int $i, string $op, string $outcome, ?string $path = null, ?array $paths = null, ?string $ref = null, array $markup = [], ?array $error = null): array
    {
        self::check($i >= 0, 'op i');
        self::check(in_array($outcome, static::OP_OUTCOMES, true), "op outcome {$outcome}");
        self::check($path === null || self::isPath($path), "op path {$path}");
        $row = ['i' => $i, 'op' => $op, 'outcome' => $outcome];
        if ($path !== null) {
            $row['path'] = $path;
        }
        if ($paths !== null) {
            foreach ($paths as $p) {
                self::check(is_string($p) && self::isPath($p), 'op paths');
            }
            $row['paths'] = array_values($paths);
        }
        if ($ref !== null) {
            $row['ref'] = $ref;
        }
        if ($markup !== []) {
            foreach ($markup as $k => $n) {
                self::check(is_string($k) && is_int($n) && $n >= 0, 'op markup');
            }
            $row['markup'] = $markup;
        }
        if ($error !== null) {
            $row['error'] = $error;
        }
        return $row;
    }

    /**
     * A warning row (common.json warning). The message comes from the
     * registry with placeholders filled from $data (and path, doc, key, i).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function blockWarning(string $code, array $data = [], ?int $i = null, ?string $path = null, ?string $key = null, ?string $doc = null): array
    {
        $def = EngineError::definition($code);
        self::check($def !== null && $def['kind'] !== 'error', "warning code {$code}");
        $fill = $data + array_filter(['path' => $path, 'doc' => $doc, 'key' => $key, 'i' => $i], static fn ($v) => $v !== null);
        $row = ['code' => $code, 'message' => EngineError::fill($def['message'], $fill)];
        foreach (['i' => $i, 'path' => $path, 'key' => $key, 'doc' => $doc] as $k => $v) {
            if ($v !== null) {
                $row[$k] = $v;
            }
        }
        if ($data !== []) {
            $row['data'] = $data;
        }
        return $row;
    }

    /**
     * verify_result (04 §8).
     *
     * @param list<array{path:string,name?:string,reason?:string}> $missing
     * @return array<string,mixed>
     */
    public static function blockVerify(bool $rendered, array $missing = [], ?int $htmlBytes = null): array
    {
        foreach ($missing as $m) {
            self::check(is_array($m) && isset($m['path']) && is_string($m['path']) && self::isPath($m['path']), 'verify missing row');
        }
        $out = ['rendered' => $rendered, 'missing' => array_values($missing)];
        if ($htmlBytes !== null) {
            $out['html_bytes'] = $htmlBytes;
        }
        return $out;
    }

    /** A block path (01 §3.1). */
    public static function isPath(string $path): bool
    {
        return preg_match('/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*$/', $path) === 1;
    }

    private static function check(bool $ok, string $what): void
    {
        if (!$ok) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['builder' => 'Result', 'bad' => $what]);
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
