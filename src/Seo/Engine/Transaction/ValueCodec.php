<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RobotsDirective;

/**
 * Canonical JSON encoding + hashing of field values, shared by plan-time diff
 * computation and apply-time fact construction so a value's `value_hash` is
 * identical whichever path produced it.
 *
 * RobotsDirective is normalized to its canonical array first; everything else
 * is encoded as-is. Encoding uses JSON_UNESCAPED_SLASHES to match the rest of
 * the kernel (Fact/state fakes, FactFactory) byte-for-byte.
 */
final class ValueCodec
{
    /**
     * Canonical JSON of a value (null encodes to the literal JSON null).
     */
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_UNESCAPED_SLASHES) ?: 'null';
    }

    /**
     * sha256 of the canonical JSON — the `value_hash` stored on facts/state.
     */
    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /**
     * Decode a stored value_json back to a PHP-native value (associative).
     */
    public static function decode(?string $json): mixed
    {
        if ($json === null) {
            return null;
        }

        return json_decode($json, true);
    }

    private static function normalize(mixed $value): mixed
    {
        return $value instanceof RobotsDirective ? $value->toArray() : $value;
    }
}
