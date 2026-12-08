<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

/**
 * Validates a `schema_type_options` object against the {@see SchemaNode}
 * registered for the declared `schema_type` (SPEC §2.2a).
 *
 * Validation walks the node graph recursively (nested `node`/`node[]`
 * properties resolve their referenced node from the registry). Each failure is
 * collected as a {@see SchemaValidationError}; the caller translates a non-empty
 * list into an AgentError of code VALIDATION_ERROR with
 * `details.field_errors[].kind = 'value_schema_violation'`.
 *
 * The validator is pure and stateless — it never throws on invalid input data,
 * only on a programmer error (e.g. an unregistered nested node_ref, which is a
 * registry-definition bug, not user input).
 */
final class SchemaValidator
{
    public function __construct(private readonly SchemaNodeRegistry $registry)
    {
    }

    /**
     * @param array<string, mixed> $options the schema_type_options object
     *
     * @return list<SchemaValidationError> empty when valid
     */
    public function validate(string $schemaType, array $options): array
    {
        $node = $this->registry->get($schemaType);
        if ($node === null) {
            return [new SchemaValidationError(
                '',
                SchemaValidationError::REASON_UNKNOWN_TYPE,
                'No registered SchemaNode for schema_type "' . $schemaType . '".',
            )];
        }

        return $this->validateAgainstNode($node, $options, '');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<SchemaValidationError>
     */
    private function validateAgainstNode(SchemaNode $node, array $options, string $prefix): array
    {
        $errors = [];

        // Required properties present (and non-null).
        foreach ($node->required as $name) {
            if (!array_key_exists($name, $options) || $options[$name] === null) {
                $errors[] = new SchemaValidationError(
                    self::join($prefix, $name),
                    SchemaValidationError::REASON_MISSING_REQUIRED,
                    'Required property "' . $name . '" is missing.',
                );
            }
        }

        foreach ($options as $name => $value) {
            $pointer = self::join($prefix, (string) $name);
            $prop = $node->property((string) $name);

            if ($prop === null) {
                if ($node->forbidsAdditional()) {
                    $errors[] = new SchemaValidationError(
                        $pointer,
                        SchemaValidationError::REASON_UNKNOWN_PROPERTY,
                        'Unknown property "' . $name . '" is not allowed (additional=forbid).',
                    );
                }
                // passthrough: unknown property carried through verbatim — no error.
                continue;
            }

            if ($value === null) {
                // A null for an optional, declared property is treated as absent.
                continue;
            }

            $errors = [...$errors, ...$this->validateProperty($prop, $value, $pointer)];
        }

        return $errors;
    }

    /**
     * @return list<SchemaValidationError>
     */
    private function validateProperty(SchemaProperty $prop, mixed $value, string $pointer): array
    {
        if ($prop->isNode()) {
            return $this->validateNestedNode($prop, $value, $pointer);
        }

        if ($prop->isNodeList()) {
            if (!is_array($value) || !array_is_list($value)) {
                return [new SchemaValidationError(
                    $pointer,
                    SchemaValidationError::REASON_TYPE_MISMATCH,
                    'Property "' . $pointer . '" must be an array of nodes.',
                )];
            }
            $errors = [];
            foreach ($value as $i => $item) {
                $errors = [...$errors, ...$this->validateNestedNode($prop, $item, $pointer . '/' . $i)];
            }

            return $errors;
        }

        return $this->validateScalar($prop, $value, $pointer);
    }

    /**
     * @return list<SchemaValidationError>
     */
    private function validateNestedNode(SchemaProperty $prop, mixed $value, string $pointer): array
    {
        if (!is_array($value)) {
            return [new SchemaValidationError(
                $pointer,
                SchemaValidationError::REASON_TYPE_MISMATCH,
                'Property "' . $pointer . '" must be an object (nested ' . (string) $prop->nodeRef . ').',
            )];
        }

        $nested = $this->registry->get((string) $prop->nodeRef);
        if ($nested === null) {
            // Registry-definition bug — the node references an unregistered type.
            return [new SchemaValidationError(
                $pointer,
                SchemaValidationError::REASON_UNKNOWN_TYPE,
                'Nested node_ref "' . (string) $prop->nodeRef . '" is not registered.',
            )];
        }

        /** @var array<string, mixed> $value */
        return $this->validateAgainstNode($nested, $value, $pointer);
    }

    /**
     * @return list<SchemaValidationError>
     */
    private function validateScalar(SchemaProperty $prop, mixed $value, string $pointer): array
    {
        $ok = match ($prop->type) {
            SchemaProperty::TYPE_STRING => is_string($value),
            SchemaProperty::TYPE_NUMBER => is_int($value) || is_float($value),
            SchemaProperty::TYPE_BOOLEAN => is_bool($value),
            SchemaProperty::TYPE_URL => is_string($value) && self::looksLikeUrl($value),
            SchemaProperty::TYPE_DATE => is_string($value) && self::looksLikeDate($value),
            default => false,
        };

        if (!$ok) {
            return [new SchemaValidationError(
                $pointer,
                SchemaValidationError::REASON_TYPE_MISMATCH,
                'Property "' . $pointer . '" must be of type ' . $prop->type . '.',
            )];
        }

        if ($prop->enumValues !== [] && is_scalar($value) && !in_array($value, $prop->enumValues, true)) {
            return [new SchemaValidationError(
                $pointer,
                SchemaValidationError::REASON_ENUM_VIOLATION,
                'Property "' . $pointer . '" must be one of the allowed values.',
            )];
        }

        return [];
    }

    private static function join(string $prefix, string $name): string
    {
        return $prefix === '' ? $name : $prefix . '/' . $name;
    }

    private static function looksLikeUrl(string $value): bool
    {
        // Accept absolute http(s) URLs and protocol-relative — the common JSON-LD cases.
        return (bool) preg_match('#^(https?://|//)#i', $value)
            || filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    private static function looksLikeDate(string $value): bool
    {
        // ISO 8601 date or date-time (schema.org Date / DateTime). Lenient on the time portion.
        return (bool) preg_match(
            '#^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$#',
            $value,
        );
    }
}
