<?php
/**
 * Builders for the shapes every write returns (spec/elementor-engine 03 §5,
 * common.json write_result / warning / verify_result), shared by the engines.
 *
 * Components build results only through an engine's final subclass, so the
 * shape cannot drift from the contract. A builder given a value the contract
 * does not allow throws the engine's <prefix>internal: that is a bug in the
 * caller, not bad input. Everything resolves through late static binding:
 * errors(), SOURCES and DRIVERS are the subclass's.
 *
 * @package WPOS\Engine
 */

namespace WPOS\Engine;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

abstract class Result
{
    public const OUTCOMES = ['saved', 'dry_run', 'noop', 'partial'];
    public const OP_OUTCOMES = ['saved', 'dry_run', 'noop', 'failed', 'skipped'];
    /** Document sources a write may report; an engine may redeclare it. */
    public const SOURCES = ['draft', 'live', 'unpublished'];
    /** Drivers an op row may name; an engine with drivers redeclares it (none by default). */
    public const DRIVERS = [];

    /**
     * The engine's error class (a final subclass of Engine\EngineError):
     * refused builders throw its <prefix>internal, warnings read its registry.
     *
     * @return class-string<EngineError>
     */
    abstract protected static function errors(): string;

    /**
     * A write result (03 §5).
     *
     * @param list<array<string,mixed>> $ops per-op rows from op()
     * @param array<string,string> $refs ref => minted id
     * @param list<array<string,mixed>> $warnings rows from warning()
     * @param array<string,mixed>|null $verify a verify() row when verify was asked for
     * @param array<string,mixed> $extra tool-specific keys (e.g. Elementor's el_publish `promoted`); never overrides the core keys
     * @return array<string,mixed>
     */
    public static function write(
        string $outcome,
        int $postId,
        string $source,
        string $baseHash,
        array $ops = [],
        array $refs = [],
        array $warnings = [],
        ?string $runId = null,
        ?array $verify = null,
        ?string $editUrl = null,
        array $extra = []
    ): array {
        static::expect(in_array($outcome, static::OUTCOMES, true), "outcome {$outcome}");
        static::expect($postId >= 1, 'post_id');
        static::expect(in_array($source, static::SOURCES, true), "source {$source}");
        static::expect(preg_match('/^[0-9a-f]{16}$/', $baseHash) === 1, 'base_hash');

        $out = [
            'outcome' => $outcome,
            'post_id' => $postId,
            'source' => $source,
            'base_hash' => $baseHash,
        ];
        if ($ops !== []) {
            $out['ops'] = array_values($ops);
        }
        if ($refs !== []) {
            $out['refs'] = $refs;
        }
        $out['warnings'] = static::dedupe($warnings);
        if ($runId !== null && $runId !== '') {
            $out['undo'] = ['run_id' => $runId];
        }
        if ($verify !== null) {
            $out['verify'] = $verify;
        }
        if ($editUrl !== null) {
            $out['edit_url'] = $editUrl;
        }
        foreach ($extra as $k => $v) {
            if (!array_key_exists($k, $out)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * One row of write_result.ops (03 §2, §5).
     *
     * @param array<string,mixed>|null $error an EngineError envelope's inner `error` for a failed op
     * @return array<string,mixed>
     */
    public static function op(int $i, string $op, string $outcome, ?string $driver = null, ?string $id = null, ?string $ref = null, ?array $error = null): array
    {
        static::expect($i >= 0, 'op index');
        static::expect(in_array($outcome, static::OP_OUTCOMES, true), "op outcome {$outcome}");
        static::expect($driver === null || in_array($driver, static::DRIVERS, true), "driver {$driver}");

        $row = ['i' => $i, 'op' => $op];
        if ($driver !== null) {
            $row['driver'] = $driver;
        }
        $row['outcome'] = $outcome;
        if ($id !== null) {
            $row['id'] = $id;
        }
        if ($ref !== null) {
            $row['ref'] = $ref;
        }
        if ($error !== null) {
            $row['error'] = $error;
        }
        return $row;
    }

    /** The op row for an op that failed with $e. */
    public static function failedOp(int $i, string $op, EngineError $e, ?string $driver = null, ?string $id = null): array
    {
        return static::op($i, $op, 'failed', $driver, $id, null, $e->envelope()['error']);
    }

    /**
     * A warning (07; common.json warning). The message comes from the registry
     * with placeholders filled from $data.
     *
     * @param array<string,mixed> $data
     * @return array{code:string,message:string,i?:int,id?:string,key?:string}
     */
    public static function warning(string $code, array $data = [], ?int $i = null, ?string $id = null, ?string $key = null): array
    {
        $def = static::errors()::definition($code);
        static::expect($def !== null && $def['kind'] !== 'error', "warning code {$code}");

        $fill = $data;
        if ($id !== null && !isset($fill['id'])) {
            $fill['id'] = $id;
        }
        if ($key !== null && !isset($fill['key'])) {
            $fill['key'] = $key;
        }
        if ($i !== null && !isset($fill['i'])) {
            $fill['i'] = $i;
        }
        $row = ['code' => $code, 'message' => EngineError::fill($def['message'], $fill)];
        if ($i !== null) {
            $row['i'] = $i;
        }
        if ($id !== null) {
            $row['id'] = $id;
        }
        if ($key !== null) {
            $row['key'] = $key;
        }
        return $row;
    }

    /**
     * verify_result (04 §6).
     *
     * @param list<array{id:string,type?:string,reason?:string}> $missing
     * @return array<string,mixed>
     */
    public static function verify(bool $rendered, array $missing = [], ?int $htmlBytes = null): array
    {
        foreach ($missing as $m) {
            static::expect(is_array($m) && isset($m['id']) && is_string($m['id']), 'verify missing row');
        }
        $out = ['rendered' => $rendered, 'missing' => array_values($missing)];
        if ($htmlBytes !== null) {
            $out['html_bytes'] = $htmlBytes;
        }
        return $out;
    }

    /**
     * The batch outcome from its op rows (03 §2, §5): any failed op after a
     * saved one is partial; all dry_run is dry_run; nothing saved is noop.
     *
     * @param list<array<string,mixed>> $ops
     */
    public static function outcomeOf(array $ops): string
    {
        $seen = array_count_values(array_map(static fn (array $o): string => (string) $o['outcome'], $ops));
        $saved = $seen['saved'] ?? 0;
        $failed = $seen['failed'] ?? 0;
        if ($failed > 0) {
            // A refused batch is an error, not a result; a failure next to
            // saved work is what partial means.
            return 'partial';
        }
        if ($saved > 0) {
            return 'saved';
        }
        if (($seen['dry_run'] ?? 0) > 0) {
            return 'dry_run';
        }
        return 'noop';
    }

    /**
     * Drop exact duplicate warnings, keep first-seen order.
     *
     * @param list<array<string,mixed>> $warnings
     * @return list<array<string,mixed>>
     */
    public static function dedupe(array $warnings): array
    {
        $seen = [];
        $out = [];
        foreach ($warnings as $w) {
            $k = (string) json_encode($w);
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $w;
            }
        }
        return $out;
    }

    private static function expect(bool $ok, string $what): void
    {
        if (!$ok) {
            $errors = static::errors();
            throw new $errors($errors::codeOf(EngineError::ROLE_INTERNAL), ['builder' => 'Result', 'bad' => $what]);
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
