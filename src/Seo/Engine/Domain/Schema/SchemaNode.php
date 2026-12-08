<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * The JSON-Schema-ish shape that constrains a `schema_type_options` object for a
 * given `schema_type` (SPEC §2.2a). One registered SchemaNode exists per
 * supported schema.org @type (Article, Product, Event, …).
 *
 * A node declares its expected schema.org @type, a `properties` map (each a
 * {@see SchemaProperty}), a `required[]` list of property names, and an
 * `additional` policy (`forbid` rejects unknown props; `passthrough` carries
 * them verbatim into the JSON-LD output).
 */
final class SchemaNode
{
    public const ADDITIONAL_FORBID = 'forbid';
    public const ADDITIONAL_PASSTHROUGH = 'passthrough';

    /** @var list<string> */
    public const ADDITIONAL_POLICIES = [self::ADDITIONAL_FORBID, self::ADDITIONAL_PASSTHROUGH];

    /**
     * @param string                       $schemaType the schema.org @type this node validates
     * @param array<string, SchemaProperty> $properties property name => descriptor
     * @param list<string>                 $required   property names that MUST be present
     * @param string                       $additional forbid|passthrough
     */
    public function __construct(
        public readonly string $schemaType,
        public readonly array $properties,
        public readonly array $required = [],
        public readonly string $additional = self::ADDITIONAL_PASSTHROUGH,
    ) {
        if ($schemaType === '') {
            throw new InvalidArgumentException('SchemaNode.schema_type must not be empty.');
        }
        if (!in_array($additional, self::ADDITIONAL_POLICIES, true)) {
            throw new InvalidArgumentException('SchemaNode.additional must be forbid|passthrough.');
        }
        foreach ($properties as $name => $prop) {
            if (!is_string($name) || $name === '') {
                throw new InvalidArgumentException('SchemaNode property names must be non-empty strings.');
            }
            if (!$prop instanceof SchemaProperty) {
                throw new InvalidArgumentException('SchemaNode properties must be SchemaProperty instances.');
            }
        }
        foreach ($required as $name) {
            if (!array_key_exists($name, $properties)) {
                throw new InvalidArgumentException('Required property "' . $name . '" is not declared on SchemaNode "' . $schemaType . '".');
            }
        }
    }

    public function hasProperty(string $name): bool
    {
        return array_key_exists($name, $this->properties);
    }

    public function property(string $name): ?SchemaProperty
    {
        return $this->properties[$name] ?? null;
    }

    public function forbidsAdditional(): bool
    {
        return $this->additional === self::ADDITIONAL_FORBID;
    }

    /**
     * Build a SchemaNode from the wire SchemaNode descriptor (SPEC §2.2a).
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException on a malformed descriptor
     */
    public static function fromArray(array $data): self
    {
        $schemaType = $data['schema_type'] ?? null;
        if (!is_string($schemaType)) {
            throw new InvalidArgumentException('SchemaNode.schema_type is required.');
        }

        $rawProps = $data['properties'] ?? null;
        if (!is_array($rawProps)) {
            throw new InvalidArgumentException('SchemaNode.properties is required.');
        }

        $properties = [];
        foreach ($rawProps as $name => $descriptor) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('SchemaNode property names must be strings.');
            }
            if (!is_array($descriptor)) {
                throw new InvalidArgumentException('SchemaNode property "' . $name . '" descriptor must be an object.');
            }
            $properties[$name] = SchemaProperty::fromArray($descriptor);
        }

        $required = [];
        if (isset($data['required']) && is_array($data['required'])) {
            foreach ($data['required'] as $name) {
                if (is_string($name)) {
                    $required[] = $name;
                }
            }
        }

        $additional = isset($data['additional']) && is_string($data['additional'])
            ? $data['additional']
            : self::ADDITIONAL_PASSTHROUGH;

        return new self($schemaType, $properties, $required, $additional);
    }

    /**
     * @return array{schema_type: string, properties: array<string, array<string, mixed>>, required: list<string>, additional: string}
     */
    public function toArray(): array
    {
        $props = [];
        foreach ($this->properties as $name => $prop) {
            $props[$name] = $prop->toArray();
        }

        return [
            'schema_type' => $this->schemaType,
            'properties' => $props,
            'required' => array_values($this->required),
            'additional' => $this->additional,
        ];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
