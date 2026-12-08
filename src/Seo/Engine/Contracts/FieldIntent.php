<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * An explicit write intent for a single field (CONTRACT §3).
 *
 * Intent is ALWAYS explicit — never inferred from null/empty:
 *   set     = write the given value
 *   clear   = revert the field to its default (incumbent-specific)
 *   inherit = leave the field untouched
 *
 * `value` is present iff op === set; its PHP type depends on the FieldId
 * (string for title, RobotsDirective for robots, array for additional_keyphrases, …).
 */
final class FieldIntent
{
    public const OP_SET = 'set';
    public const OP_CLEAR = 'clear';
    public const OP_INHERIT = 'inherit';

    /** @var list<string> */
    public const OPS = [self::OP_SET, self::OP_CLEAR, self::OP_INHERIT];

    private function __construct(
        public readonly string $op,
        public readonly mixed $value,
        public readonly bool $hasValue,
    ) {
    }

    public static function set(mixed $value): self
    {
        return new self(self::OP_SET, $value, true);
    }

    public static function clear(): self
    {
        return new self(self::OP_CLEAR, null, false);
    }

    public static function inherit(): self
    {
        return new self(self::OP_INHERIT, null, false);
    }

    /**
     * @param array{op?: mixed, value?: mixed} $data wire shape
     *
     * @throws InvalidArgumentException on an unknown op or a value present
     *         when op !== set; callers translate this into INTENT_INVALID.
     */
    public static function fromArray(array $data): self
    {
        $op = $data['op'] ?? null;
        if (!is_string($op) || !in_array($op, self::OPS, true)) {
            throw new InvalidArgumentException('FieldIntent.op must be one of: ' . implode(', ', self::OPS) . '.');
        }

        $hasValue = array_key_exists('value', $data);
        if ($op === self::OP_SET && !$hasValue) {
            throw new InvalidArgumentException('FieldIntent op=set requires a value.');
        }
        if ($op !== self::OP_SET && $hasValue) {
            throw new InvalidArgumentException('FieldIntent value is only allowed when op=set.');
        }

        return match ($op) {
            self::OP_SET => self::set($data['value']),
            self::OP_CLEAR => self::clear(),
            default => self::inherit(),
        };
    }

    /**
     * @return array{op: string, value?: mixed}
     */
    public function toArray(): array
    {
        $out = ['op' => $this->op];
        if ($this->op === self::OP_SET) {
            $out['value'] = $this->value instanceof RobotsDirective ? $this->value->toArray() : $this->value;
        }

        return $out;
    }

    public function isSet(): bool
    {
        return $this->op === self::OP_SET;
    }

    public function isClear(): bool
    {
        return $this->op === self::OP_CLEAR;
    }

    public function isInherit(): bool
    {
        return $this->op === self::OP_INHERIT;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
