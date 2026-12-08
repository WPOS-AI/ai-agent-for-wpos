<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

/**
 * A client-generated ULID correlating all facts written by a single apply
 * (CONTRACT §3/§6). Resubmitting a run is a no-op via `uq_event` on the facts
 * it writes — the run_id itself carries NO unique constraint; it is correlation
 * only.
 */
final class RunId
{
    public const LENGTH = 26;

    /** Crockford base32 alphabet (excludes I, L, O, U). */
    private const ULID_RE = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    private function __construct(public readonly string $value)
    {
    }

    /**
     * @throws InvalidArgumentException when not a 26-char Crockford ULID.
     */
    public static function fromString(string $value): self
    {
        $upper = strtoupper($value);
        if (!preg_match(self::ULID_RE, $upper)) {
            throw new InvalidArgumentException('RunId must be a 26-char Crockford base32 ULID.');
        }

        return new self($upper);
    }

    public static function isValid(string $value): bool
    {
        return (bool) preg_match(self::ULID_RE, strtoupper($value));
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
