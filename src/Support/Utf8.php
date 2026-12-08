<?php
/**
 * Code point <-> UTF-8 conversion without mbstring.
 *
 * mbstring is optional on PHP, and WordPress only polyfills mb_chr() and
 * mb_ord() from 7.1. The plugin supports 6.9, so it does the conversion itself.
 *
 * @package WPOS\Support
 */

namespace WPOS\Support;

defined('ABSPATH') || exit;

final class Utf8
{
    /**
     * The UTF-8 encoding of a code point, or '' for a value that is not a
     * Unicode scalar (negative, a surrogate, or above U+10FFFF), where
     * mb_chr() returns false.
     */
    public static function chr(int $code): string
    {
        if ($code < 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
            return '';
        }
        if ($code < 0x80) {
            return chr($code);
        }
        if ($code < 0x800) {
            return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
        }
        if ($code < 0x10000) {
            return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        }
        return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F))
            . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }

    /**
     * The code point of the first character of a UTF-8 string, or 0 for an
     * empty string or a malformed lead byte.
     */
    public static function ord(string $char): int
    {
        if ($char === '') {
            return 0;
        }
        $b0 = ord($char[0]);
        if ($b0 < 0x80) {
            return $b0;
        }
        if ($b0 >= 0xF0 && strlen($char) >= 4) {
            return (($b0 & 0x07) << 18) | ((ord($char[1]) & 0x3F) << 12) | ((ord($char[2]) & 0x3F) << 6) | (ord($char[3]) & 0x3F);
        }
        if ($b0 >= 0xE0 && strlen($char) >= 3) {
            return (($b0 & 0x0F) << 12) | ((ord($char[1]) & 0x3F) << 6) | (ord($char[2]) & 0x3F);
        }
        if ($b0 >= 0xC0 && strlen($char) >= 2) {
            return (($b0 & 0x1F) << 6) | (ord($char[1]) & 0x3F);
        }
        return 0;
    }
}
