<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * One property descriptor inside a {@see SchemaNode} (SPEC §2.2a).
 *
 * A property is typed as one of the constrained subset of JSON Schema
 * Draft 2020-12 scalar kinds, or as a nested node (`node` / `node[]`) that
 * references another registered SchemaNode by its `schema_type` via `nodeRef`.
 *
 * `enumValues` (when non-empty) closes the value set for a scalar type.
 */
final class SchemaProperty
{
    public const TYPE_STRING = 'string';
    public const TYPE_NUMBER = 'number';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_URL = 'url';
    public const TYPE_DATE = 'date';
    public const TYPE_NODE = 'node';
    public const TYPE_NODE_LIST = 'node[]';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_STRING,
        self::TYPE_NUMBER,
        self::TYPE_BOOLEAN,
        self::TYPE_URL,
        self::TYPE_DATE,
        self::TYPE_NODE,
        self::TYPE_NODE_LIST,
    ];

    /**
     * @param string       $type       one of self::TYPES
     * @param string|null  $nodeRef    schema_type of the nested SchemaNode (required iff type is node/node[])
     * @param list<scalar> $enumValues optional closed value set (scalar types only)
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $nodeRef = null,
        public readonly array $enumValues = [],
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unknown SchemaProperty type "' . $type . '".');
        }
        if (self::isNodeType($type) && ($nodeRef === null || $nodeRef === '')) {
            throw new InvalidArgumentException('SchemaProperty of type "' . $type . '" requires a node_ref.');
        }
        if (!self::isNodeType($type) && $nodeRef !== null) {
            throw new InvalidArgumentException('node_ref is only valid for node/node[] properties.');
        }
        if ($enumValues !== [] && self::isNodeType($type)) {
            throw new InvalidArgumentException('enum is only valid for scalar properties.');
        }
    }

    public function isNode(): bool
    {
        return $this->type === self::TYPE_NODE;
    }

    public function isNodeList(): bool
    {
        return $this->type === self::TYPE_NODE_LIST;
    }

    public function isAnyNode(): bool
    {
        return self::isNodeType($this->type);
    }

    /**
     * Construct from the wire descriptor shape (SPEC §2.2a properties map value).
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException on a missing/invalid type
     */
    public static function fromArray(array $data): self
    {
        $type = $data['type'] ?? null;
        if (!is_string($type)) {
            throw new InvalidArgumentException('SchemaProperty.type must be a string.');
        }

        $nodeRef = isset($data['node_ref']) ? (string) $data['node_ref'] : null;

        $enum = [];
        if (isset($data['enum']) && is_array($data['enum'])) {
            foreach ($data['enum'] as $value) {
                if (is_scalar($value)) {
                    $enum[] = $value;
                }
            }
        }

        return new self($type, $nodeRef, $enum);
    }

    /**
     * @return array{type: string, node_ref?: string, enum?: list<scalar>}
     */
    public function toArray(): array
    {
        $out = ['type' => $this->type];
        if ($this->nodeRef !== null) {
            $out['node_ref'] = $this->nodeRef;
        }
        if ($this->enumValues !== []) {
            $out['enum'] = $this->enumValues;
        }

        return $out;
    }

    private static function isNodeType(string $type): bool
    {
        return $type === self::TYPE_NODE || $type === self::TYPE_NODE_LIST;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
