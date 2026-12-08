<?php
/**
 * Size limits of an engine's transport (spec/elementor-engine 06 §4),
 * shared by the engines.
 *
 * | Limit                          | Default | Filter                             |
 * |--------------------------------|---------|------------------------------------|
 * | Request body                   | 1 MiB   | <filter prefix>max_request_bytes   |
 * | Ops per batch tool             | per tool| <filter prefix>max_ops ($default, $tool) |
 * | Nodes per document after write | 5,000   | <filter prefix>max_nodes           |
 * | Response body                  | 2 MiB   | —                                  |
 *
 * An engine configures it once (its error class, its filter prefix such as
 * `wpos_el_`, and its batch tools with their op limits; the first batch
 * tool is the default of maxOps() and the limit of a tool it does not list)
 * and may redeclare REQUEST_BYTES, NODES and RESPONSE_BYTES.
 *
 * The filters "may raise" the limits, so a filtered value below the default
 * is ignored. Over a limit: <prefix>too_large (413) with {what, limit}.
 *
 * @package WPOS\Engine
 */

namespace WPOS\Engine;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data (or programmer errors), never printed as HTML.

class Limits
{
    public const REQUEST_BYTES = 1048576;
    public const NODES = 5000;
    public const RESPONSE_BYTES = 2097152;

    /** @var class-string<EngineError> */
    private string $errorClass;

    private string $filterPrefix;

    /** @var non-empty-array<string,int> */
    private array $batchOps;

    /**
     * @param class-string<EngineError> $errorClass the engine's error class
     * @param string $filterPrefix e.g. "wpos_el_": filters are <prefix>max_ops, <prefix>max_request_bytes, <prefix>max_nodes
     * @param non-empty-array<string,int> $batchOps batch tool => default op limit; the first is the default tool
     */
    public function __construct(string $errorClass, string $filterPrefix, array $batchOps)
    {
        if ($batchOps === []) {
            throw new \InvalidArgumentException('Limits needs at least one batch tool');
        }
        $this->errorClass = EngineError::assertClass($errorClass);
        $this->filterPrefix = $filterPrefix;
        $this->batchOps = array_map('intval', $batchOps);
    }

    /** The filter prefix (e.g. "wpos_el_"). */
    public function filterPrefix(): string
    {
        return $this->filterPrefix;
    }

    /** The batch tool maxOps() and checkOps() use when given none. */
    public function defaultBatchTool(): string
    {
        return (string) array_key_first($this->batchOps);
    }

    /** Max ops for a batch tool (06 §4); filter <prefix>max_ops($default, $tool). */
    public function maxOps(?string $tool = null): int
    {
        $tool ??= $this->defaultBatchTool();
        $default = $this->batchOps[$tool] ?? $this->batchOps[$this->defaultBatchTool()];
        return $this->raised($this->filterPrefix . 'max_ops', $default, $tool);
    }

    /** 06 §4; filter <prefix>max_request_bytes. */
    public function maxRequestBytes(): int
    {
        return $this->raised($this->filterPrefix . 'max_request_bytes', static::REQUEST_BYTES);
    }

    /** 06 §4; filter <prefix>max_nodes. */
    public function maxNodes(): int
    {
        return $this->raised($this->filterPrefix . 'max_nodes', static::NODES);
    }

    /** 06 §4 (no filter). */
    public function maxResponseBytes(): int
    {
        return static::RESPONSE_BYTES;
    }

    /** @throws EngineError <prefix>too_large */
    public function checkRequestBytes(int $bytes): void
    {
        $limit = $this->maxRequestBytes();
        if ($bytes > $limit) {
            throw $this->tooLarge('The request body', $limit . ' bytes', ['bytes' => $bytes]);
        }
    }

    /** @throws EngineError <prefix>too_large */
    public function checkOps(int $count, ?string $tool = null): void
    {
        $tool ??= $this->defaultBatchTool();
        $limit = $this->maxOps($tool);
        if ($count > $limit) {
            throw $this->tooLarge("The {$tool} batch ({$count} ops)", $limit . ' ops', ['ops' => $count]);
        }
    }

    /** Nodes in a document after a write (06 §4). @throws EngineError <prefix>too_large */
    public function checkNodes(int $count): void
    {
        $limit = $this->maxNodes();
        if ($count > $limit) {
            throw $this->tooLarge("The document ({$count} elements)", $limit . ' elements', ['nodes' => $count]);
        }
    }

    /**
     * A read response (06 §4: a read over it answers <prefix>too_large with
     * the node count).
     *
     * @throws EngineError <prefix>too_large
     */
    public function checkResponseBytes(int $bytes, ?int $nodeCount = null): void
    {
        $limit = $this->maxResponseBytes();
        if ($bytes > $limit) {
            $data = ['bytes' => $bytes];
            if ($nodeCount !== null) {
                $data['nodes'] = $nodeCount;
            }
            throw $this->tooLarge('The response' . ($nodeCount !== null ? " ({$nodeCount} elements)" : ''), $limit . ' bytes', $data);
        }
    }

    /** Bytes of a JSON-encoded value, as a door would send or receive it. */
    public static function jsonBytes($value): int
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? 0 : strlen($json);
    }

    private function raised(string $filter, int $default, ...$args): int
    {
        $value = function_exists('apply_filters') ? apply_filters($filter, $default, ...$args) : $default;
        $value = is_numeric($value) ? (int) $value : $default;
        return max($default, $value);
    }

    /** @param array<string,mixed> $data */
    private function tooLarge(string $what, string $limit, array $data): EngineError
    {
        return ($this->errorClass)::ofRole(EngineError::ROLE_TOO_LARGE, ['what' => $what, 'limit' => $limit] + $data);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
