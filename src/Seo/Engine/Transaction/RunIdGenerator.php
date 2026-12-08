<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RunId;

/**
 * Mints a fresh RunId (a 26-char Crockford base32 ULID) correlating every fact
 * written by one apply. The run_id carries NO unique constraint — it is purely
 * correlation; idempotency rides on each fact's event_ulid (CONTRACT §6).
 */
interface RunIdGenerator
{
    public function generate(): RunId;
}

/**
 * Random ULID-shaped generator. We emit a valid Crockford-base32 26-char string
 * (timestamp-prefixed for rough sortability) so RunId::fromString accepts it.
 */
final class RandomRunIdGenerator implements RunIdGenerator
{
    /** Crockford base32 alphabet (excludes I, L, O, U) — matches RunId's grammar. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function generate(): RunId
    {
        // 48-bit millisecond timestamp → first 10 chars (ULID convention),
        // then 16 chars of randomness. The exact layout is irrelevant to the
        // contract; only the 26-char Crockford shape is.
        $timeMs = (int) (microtime(true) * 1000);
        $time = '';
        for ($i = 0; $i < 10; $i++) {
            $time = self::ALPHABET[$timeMs % 32] . $time;
            $timeMs = intdiv($timeMs, 32);
        }

        $rand = '';
        for ($i = 0; $i < 16; $i++) {
            $rand .= self::ALPHABET[random_int(0, 31)];
        }

        return RunId::fromString($time . $rand);
    }
}
