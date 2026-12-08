<?php
/**
 * Control tab normalizer
 *
 * One place that decides which panel tab a control section belongs to, so
 * every builder reads the same `tab` value the same way. It deliberately
 * references no builder classes (Elementor, Divi) and can run without any.
 *
 * @package WPOS
 */

namespace WPOS\Control;

defined('ABSPATH') || exit;

class TabNormalizer {

    public const CONTENT  = 'content';
    public const STYLE    = 'style';
    public const ADVANCED = 'advanced';

    /**
     * Canonical tab name for a raw `tab` value.
     *
     * Case and surrounding whitespace are ignored; anything that is not one of
     * the three known tabs (a typo, an array, null) falls back to $default.
     *
     * @param mixed  $tab     Raw tab value from a control/section definition
     * @param string $default Tab to use when $tab is missing or unknown
     * @return string 'content' | 'style' | 'advanced'
     */
    public static function normalize($tab, string $default = self::CONTENT): string {
        if (is_string($tab)) {
            $tab = strtolower(trim($tab));
            if ($tab === self::CONTENT || $tab === self::STYLE || $tab === self::ADVANCED) {
                return $tab;
            }
        }

        return $default;
    }

    /**
     * Whether a raw `tab` value names a tab we know.
     *
     * @param mixed $tab Raw tab value
     * @return bool
     */
    public static function isKnown($tab): bool {
        return is_string($tab)
            && in_array(strtolower(trim($tab)), [self::CONTENT, self::STYLE, self::ADVANCED], true);
    }

    /**
     * Divi tab slug for a raw `tab` value. Divi has a General tab and an
     * Advanced (design) tab only, so `style` and `advanced` both land on
     * `advanced`.
     *
     * @param mixed  $tab     Raw tab value
     * @param string $default Tab to assume when $tab is missing or unknown
     * @return string 'general' | 'advanced'
     */
    public static function toDivi($tab, string $default = self::CONTENT): string {
        return self::normalize($tab, $default) === self::CONTENT ? 'general' : 'advanced';
    }
}
