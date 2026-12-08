<?php
/**
 * A JSON Schema (2020-12) validator for the subset the engine contracts use,
 * shared by the engines
 * (08 §1 lint keyword list): $ref, type, enum, const, properties, required,
 * additionalProperties, items, minItems, maxItems, minProperties, minimum,
 * maximum, minLength, maxLength, pattern, oneOf, anyOf, allOf, default.
 * description, $comment, $schema, $id and format are annotations.
 *
 * Values are PHP decodings of JSON with objects as arrays, so an empty array
 * is accepted as both an empty object and an empty list (JSON {} and []
 * decode the same).
 *
 * validate() returns the value with defaults applied (for properties absent
 * from an object) and integral floats turned into ints, plus the errors.
 * A oneOf whose branches all pin the same property with const (e.g. the
 * el_apply `op` field) is treated as a discriminated union, so an error names the
 * branch the caller meant instead of "matched none".
 *
 * @package WPOS\Engine\Contract
 */

namespace WPOS\Engine\Contract;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data (or programmer errors), never printed as HTML.

class SchemaValidator
{
    /** @var array<string,mixed> */
    private array $defs;

    /** @var list<string> paths whose maxItems is not checked here (the caller checks them as limits) */
    private array $skipMaxItems;

    /**
     * @param array<string,mixed>|null $defs common.json $defs; null = defaultDefs() (an engine's generated contracts)
     * @param list<string> $skipMaxItems e.g. ['ops']: Limits reports those as <prefix>too_large (06 §4)
     */
    public function __construct(?array $defs = null, array $skipMaxItems = [])
    {
        $this->defs = $defs ?? static::defaultDefs();
        $this->skipMaxItems = $skipMaxItems;
    }

    /**
     * The $defs used when none are given: none here; an engine's subclass
     * answers its generated common.json $defs.
     *
     * @return array<string,mixed>
     */
    protected static function defaultDefs(): array
    {
        return [];
    }

    /**
     * @param mixed $value
     * @param array<string,mixed>|bool $schema
     * @return array{0:mixed,1:list<array{path:string,message:string}>} [normalised value, errors]
     */
    public function validate($value, $schema, string $path = ''): array
    {
        $errors = [];
        $out = $this->check($value, $schema, $path, $errors);
        return [$out, $errors];
    }

    /**
     * @param mixed $value
     * @param array<string,mixed>|bool $schema
     * @param list<array{path:string,message:string}> $errors
     * @return mixed
     */
    private function check($value, $schema, string $path, array &$errors)
    {
        if ($schema === true) {
            return $value;
        }
        if ($schema === false) {
            $this->err($errors, $path, 'is not allowed');
            return $value;
        }
        if (isset($schema['$ref'])) {
            $resolved = $this->resolve((string) $schema['$ref']);
            $siblings = $schema;
            unset($siblings['$ref']);
            $value = $this->check($value, $resolved, $path, $errors);
            if ($siblings === [] ) {
                return $value;
            }
            $schema = $siblings;
        }

        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            $intLike = (int) $value;
        } else {
            $intLike = null;
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            $ok = false;
            foreach ($types as $t) {
                if ($this->isType($value, (string) $t)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $this->err($errors, $path, 'must be ' . implode(' or ', $types) . ', got ' . $this->typeName($value));
                return $value;
            }
            if ($intLike !== null && in_array('integer', $types, true)) {
                $value = $intLike;
            }
        }

        if (array_key_exists('const', $schema) && !$this->equal($value, $schema['const'])) {
            $this->err($errors, $path, 'must be ' . $this->show($schema['const']));
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $hit = false;
            foreach ($schema['enum'] as $e) {
                if ($this->equal($value, $e)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                $this->err($errors, $path, 'must be one of ' . implode(', ', array_map([$this, 'show'], $schema['enum'])) . ', got ' . $this->show($value));
            }
        }

        if (is_string($value)) {
            $len = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            if (isset($schema['minLength']) && $len < (int) $schema['minLength']) {
                $this->err($errors, $path, $schema['minLength'] == 1 ? 'must not be empty' : "must be at least {$schema['minLength']} characters");
            }
            if (isset($schema['maxLength']) && $len > (int) $schema['maxLength']) {
                $this->err($errors, $path, "must be at most {$schema['maxLength']} characters");
            }
            if (isset($schema['pattern'])) {
                $re = '~' . str_replace('~', '\~', (string) $schema['pattern']) . '~u';
                if (@preg_match($re, $value) !== 1) {
                    $this->err($errors, $path, 'does not match ' . $schema['pattern']);
                }
            }
        }

        if ((is_int($value) || is_float($value))) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $this->err($errors, $path, "must be at least {$schema['minimum']}");
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $this->err($errors, $path, "must be at most {$schema['maximum']}");
            }
        }

        if (is_array($value) && array_is_list($value) && $this->wantsList($schema, $value)) {
            $n = count($value);
            if (isset($schema['minItems']) && $n < (int) $schema['minItems']) {
                $this->err($errors, $path, $schema['minItems'] == 1 ? 'must not be empty' : "must have at least {$schema['minItems']} items");
            }
            if (isset($schema['maxItems']) && $n > (int) $schema['maxItems'] && !in_array($path, $this->skipMaxItems, true)) {
                $this->err($errors, $path, "must have at most {$schema['maxItems']} items");
            }
            if (isset($schema['items'])) {
                foreach ($value as $i => $item) {
                    $value[$i] = $this->check($item, $schema['items'], "{$path}[{$i}]", $errors);
                }
            }
        }

        if (is_array($value) && $this->isObject($value) && $this->wantsObject($schema)) {
            $value = $this->checkObject($value, $schema, $path, $errors);
        }

        if (isset($schema['allOf'])) {
            foreach ($schema['allOf'] as $sub) {
                $value = $this->check($value, $sub, $path, $errors);
            }
        }
        if (isset($schema['anyOf'])) {
            $value = $this->anyOf($value, $schema['anyOf'], $path, $errors);
        }
        if (isset($schema['oneOf'])) {
            $value = $this->oneOf($value, $schema['oneOf'], $path, $errors);
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $value
     * @param array<string,mixed> $schema
     * @param list<array{path:string,message:string}> $errors
     * @return array<string,mixed>
     */
    private function checkObject(array $value, array $schema, string $path, array &$errors): array
    {
        $props = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        foreach ((array) ($schema['required'] ?? []) as $req) {
            if (!array_key_exists($req, $value)) {
                // A required enum names its values (EVAL2: gb_kit token.set without "type").
                $enum = isset($props[$req]['enum']) && is_array($props[$req]['enum']) ? $props[$req]['enum'] : null;
                $this->err($errors, $this->join($path, (string) $req), 'is required' . ($enum !== null ? ' (one of ' . implode(', ', array_map([$this, 'show'], $enum)) . ')' : ''));
            }
        }
        if (isset($schema['minProperties']) && count($value) < (int) $schema['minProperties']) {
            $this->err($errors, $path, $schema['minProperties'] == 1 ? 'must have at least one key' : "must have at least {$schema['minProperties']} keys");
        }
        $additional = $schema['additionalProperties'] ?? true;
        foreach ($value as $k => $v) {
            $k = (string) $k;
            if (array_key_exists($k, $props)) {
                $value[$k] = $this->check($v, $props[$k], $this->join($path, $k), $errors);
            } elseif ($additional === false) {
                $this->err($errors, $this->join($path, $k), 'is not a known field' . ($props !== [] ? ' (known: ' . implode(', ', array_keys($props)) . ')' : ''));
            } elseif (is_array($additional)) {
                $value[$k] = $this->check($v, $additional, $this->join($path, $k), $errors);
            }
        }
        foreach ($props as $k => $p) {
            if (!array_key_exists($k, $value) && is_array($p) && array_key_exists('default', $p)) {
                $value[$k] = $p['default'];
            }
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @param list<array<string,mixed>> $branches
     * @param list<array{path:string,message:string}> $errors
     * @return mixed
     */
    private function oneOf($value, array $branches, string $path, array &$errors)
    {
        $disc = $this->discriminator($branches);
        if ($disc !== null && is_array($value) && $this->isObject($value)) {
            $allowed = array_map(static fn (array $b) => $b['properties'][$disc]['const'], $branches);
            if (!array_key_exists($disc, $value)) {
                $this->err($errors, $this->join($path, $disc), 'is required (one of ' . implode(', ', array_map([$this, 'show'], $allowed)) . ')');
                return $value;
            }
            foreach ($branches as $b) {
                if ($this->equal($value[$disc], $b['properties'][$disc]['const'])) {
                    return $this->check($value, $b, $path, $errors);
                }
            }
            $this->err($errors, $this->join($path, $disc), 'unknown ' . $disc . ' ' . $this->show($value[$disc]) . '; expected one of ' . implode(', ', array_map([$this, 'show'], $allowed)));
            return $value;
        }

        $passed = [];
        $firstErrors = null;
        foreach ($branches as $i => $b) {
            $e = [];
            $v = $this->check($value, $b, $path, $e);
            if ($e === []) {
                $passed[] = $v;
            } elseif ($firstErrors === null || count($e) < count($firstErrors)) {
                $firstErrors = $e;
            }
        }
        if (count($passed) === 1) {
            return $passed[0];
        }
        if (count($passed) > 1) {
            $this->err($errors, $path, 'matches more than one allowed shape');
            return $value;
        }
        $this->err($errors, $path, 'matches none of the allowed shapes' . ($firstErrors ? ' (closest: ' . $firstErrors[0]['path'] . ' ' . $firstErrors[0]['message'] . ')' : ''));
        return $value;
    }

    /**
     * @param mixed $value
     * @param list<array<string,mixed>> $branches
     * @param list<array{path:string,message:string}> $errors
     * @return mixed
     */
    private function anyOf($value, array $branches, string $path, array &$errors)
    {
        foreach ($branches as $b) {
            $e = [];
            $v = $this->check($value, $b, $path, $e);
            if ($e === []) {
                return $v;
            }
        }
        $this->err($errors, $path, 'matches none of the allowed shapes');
        return $value;
    }

    /** @param list<array<string,mixed>> $branches */
    private function discriminator(array $branches): ?string
    {
        $candidate = null;
        foreach ($branches as $b) {
            $found = null;
            foreach ((array) ($b['properties'] ?? []) as $k => $p) {
                if (is_array($p) && array_key_exists('const', $p)) {
                    $found = (string) $k;
                    break;
                }
            }
            if ($found === null || ($candidate !== null && $candidate !== $found)) {
                return null;
            }
            $candidate = $found;
        }
        return $candidate;
    }

    /** @return array<string,mixed> */
    private function resolve(string $ref): array
    {
        if (preg_match('~^(?:\.\./)?(?:common\.json)?#/\$defs/([A-Za-z0-9_]+)$~', $ref, $m) !== 1 || !isset($this->defs[$m[1]])) {
            throw new \InvalidArgumentException('unresolved $ref ' . $ref);
        }
        return $this->defs[$m[1]];
    }

    /** @param mixed $v */
    private function isType($v, string $t): bool
    {
        switch ($t) {
            case 'object':
                return is_array($v) && $this->isObject($v);
            case 'array':
                return is_array($v) && array_is_list($v);
            case 'string':
                return is_string($v);
            case 'integer':
                return is_int($v) || (is_float($v) && floor($v) === $v);
            case 'number':
                return is_int($v) || is_float($v);
            case 'boolean':
                return is_bool($v);
            case 'null':
                return $v === null;
        }
        return false;
    }

    /** @param array<mixed> $v */
    private function isObject(array $v): bool
    {
        return $v === [] || !array_is_list($v);
    }

    /** @param array<string,mixed> $schema */
    private function wantsObject(array $schema): bool
    {
        $types = isset($schema['type']) ? (array) $schema['type'] : null;
        if ($types !== null) {
            return in_array('object', $types, true);
        }
        return isset($schema['properties']) || isset($schema['required']) || isset($schema['additionalProperties']) || isset($schema['minProperties']);
    }

    /**
     * @param array<string,mixed> $schema
     * @param array<mixed> $value
     */
    private function wantsList(array $schema, array $value): bool
    {
        $types = isset($schema['type']) ? (array) $schema['type'] : null;
        if ($types !== null) {
            return in_array('array', $types, true);
        }
        return $value !== [] && (isset($schema['items']) || isset($schema['minItems']) || isset($schema['maxItems']));
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private function equal($a, $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        return $a === $b;
    }

    /** @param mixed $v */
    private function show($v): string
    {
        return is_string($v) ? '"' . $v . '"' : (string) json_encode($v);
    }

    /** @param mixed $v */
    private function typeName($v): string
    {
        if (is_array($v)) {
            return array_is_list($v) && $v !== [] ? 'array' : 'object';
        }
        return match (true) {
            $v === null => 'null',
            is_bool($v) => 'boolean',
            is_int($v) => 'integer',
            is_float($v) => 'number',
            is_string($v) => 'string',
            default => gettype($v),
        };
    }

    private function join(string $path, string $key): string
    {
        return $path === '' ? $key : $path . '.' . $key;
    }

    /** @param list<array{path:string,message:string}> $errors */
    private function err(array &$errors, string $path, string $message): void
    {
        $errors[] = ['path' => $path === '' ? '(input)' : $path, 'message' => $message];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
