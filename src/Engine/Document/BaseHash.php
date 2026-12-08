<?php
/**
 * base_hash (spec/elementor-engine 01 §5): first 16 hex of sha256(
 * source_kind | post_status | canonical_json(tree) | canonical_json(settings) ),
 * where canonical_json sorts object keys recursively. Shared by the engines.
 *
 * Pure: no WordPress, no builder. An engine gives its error class; the
 * failures below raise its <prefix>internal.
 *
 * Canonical JSON rules (08 §2: key order, unicode, slashes):
 * - A PHP list (array_is_list) is a JSON array; its order is kept.
 * - Any other PHP array, and any object, is a JSON object; its keys are cast
 *   to strings and sorted by byte order (strcmp), recursively.
 * - Empty containers: an empty PHP array, an empty stdClass and any other
 *   empty object all encode as `[]`. Once JSON is decoded into PHP arrays
 *   `{}` and `[]` are the same value, so both spellings of an empty settings
 *   bag hash alike.
 * - Strings: unicode, slashes and line terminators (U+2028/U+2029) are not
 *   escaped; no unicode normalisation (the bytes are hashed). Invalid UTF-8
 *   becomes U+FFFD instead of failing the hash.
 * - Numbers: as json_encode writes them (an integral float such as 1.0 is
 *   written `1`). The string "10" and the integer 10 differ. NaN and
 *   infinities are not JSON and raise <prefix>internal.
 * - JsonSerializable objects are canonicalised from jsonSerialize(); other
 *   objects from their public properties. Resources raise <prefix>internal.
 *
 * @package WPOS\Engine\Document
 */

namespace WPOS\Engine\Document;

defined('ABSPATH') || exit;

use WPOS\Engine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

class BaseHash
{
    /** json_encode flags for scalars and keys (08 §2). */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Length of base_hash in hex characters (01 §5). */
    public const LENGTH = 16;

    /** Guard against self-referencing objects. */
    private const MAX_DEPTH = 512;

    /** @var class-string<EngineError> */
    private string $errorClass;

    /** @param class-string<EngineError> $errorClass the engine's error class (its <prefix>internal is raised) */
    public function __construct(string $errorClass)
    {
        $this->errorClass = EngineError::assertClass($errorClass);
    }

    /**
     * @param string $sourceKind the engine's source kind (Elementor: draft | live | unpublished)
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $pageSettings
     * @return string 16 lowercase hex characters
     *
     * @see spec/elementor-engine/01-document-model.md §5
     */
    public function compute(string $sourceKind, string $postStatus, array $tree, array $pageSettings): string
    {
        $input = $sourceKind . '|' . $postStatus . '|'
            . $this->canonicalJson($tree) . '|'
            . $this->canonicalJson($pageSettings);

        return substr(hash('sha256', $input), 0, self::LENGTH);
    }

    /**
     * JSON with object keys sorted recursively, lists kept in order, unicode
     * and slashes unescaped (08 §2: key order, unicode, slashes).
     *
     * @param mixed $value
     */
    public function canonicalJson($value): string
    {
        return $this->encode($value, 0);
    }

    /** @param mixed $value */
    private function encode($value, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw $this->internal(['reason' => 'canonical_json: nesting too deep']);
        }

        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $this->scalar($value);
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw $this->internal(['reason' => 'canonical_json: non-finite number']);
            }
            return $this->scalar($value);
        }
        if ($value instanceof \JsonSerializable) {
            return $this->encode($value->jsonSerialize(), $depth + 1);
        }
        if (is_object($value)) {
            // Always an object, even when its properties are named 0, 1, ...
            return $this->object(get_object_vars($value), $depth);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = $this->encode($item, $depth + 1);
                }
                return '[' . implode(',', $parts) . ']';
            }
            return $this->object($value, $depth);
        }

        throw $this->internal(['reason' => 'canonical_json: unsupported ' . get_debug_type($value)]);
    }

    /** @param array<array-key,mixed> $members */
    private function object(array $members, int $depth): string
    {
        if ($members === []) {
            return '[]';
        }
        $keys = array_map('strval', array_keys($members));
        usort($keys, 'strcmp');

        $parts = [];
        foreach ($keys as $key) {
            // PHP turns numeric-string keys back into ints; lookup works either way.
            $parts[] = $this->scalar($key) . ':' . $this->encode($members[$key], $depth + 1);
        }
        return '{' . implode(',', $parts) . '}';
    }

    /** @param scalar|null $value */
    private function scalar($value): string
    {
        $json = json_encode($value, self::JSON_FLAGS);
        if ($json === false) {
            throw $this->internal(['reason' => 'canonical_json: ' . json_last_error_msg()]);
        }
        return $json;
    }

    /** @param array<string,mixed> $data */
    private function internal(array $data): EngineError
    {
        return ($this->errorClass)::ofRole(EngineError::ROLE_INTERNAL, $data);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
