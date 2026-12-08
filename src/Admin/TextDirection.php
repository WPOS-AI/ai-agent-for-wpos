<?php
/**
 * Layout direction of the WPOS plugin UI.
 *
 * By default the plugin follows the WordPress admin language (is_rtl()). A
 * user can override it from Settings → Language without touching their
 * WordPress language: 'ltr' or 'rtl' forces that direction on every WPOS
 * screen (the chat app and the plugin's admin pages); 'auto' goes back to
 * following WordPress. Stored per user, like the WordPress profile language
 * it sits beside.
 *
 * Only the plugin's own content changes direction. WordPress's chrome (admin
 * menu, admin bar) always keeps the admin language's direction, which is why
 * the chat root's offsets are keyed off body.rtl rather than the plugin's dir.
 */

namespace WPOS\Admin;

if (!defined('ABSPATH')) {
    exit;
}

final class TextDirection {

    public const META_KEY = 'wpos_text_direction';

    public const AUTO = 'auto';

    /** Accepted preference values, default first. */
    public const PREFERENCES = [self::AUTO, 'ltr', 'rtl'];

    /**
     * A preference value from untrusted input, or null when it is not one of
     * PREFERENCES.
     */
    public static function sanitize($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        return in_array($value, self::PREFERENCES, true) ? $value : null;
    }

    /**
     * The direction to render: a forced preference wins, 'auto' (or anything
     * unrecognised) follows the WordPress admin language.
     */
    public static function resolve(?string $preference, bool $wpIsRtl): string {
        $preference = self::sanitize($preference);
        if ($preference === 'ltr' || $preference === 'rtl') {
            return $preference;
        }
        return self::wordpress($wpIsRtl);
    }

    /** Direction of the WordPress admin language itself. */
    public static function wordpress(?bool $wpIsRtl = null): string {
        if ($wpIsRtl === null) {
            $wpIsRtl = function_exists('is_rtl') && is_rtl();
        }
        return $wpIsRtl ? 'rtl' : 'ltr';
    }

    /** The user's saved preference; 'auto' when unset or unreadable. */
    public static function preference(int $userId = 0): string {
        if (!function_exists('get_user_meta') || !function_exists('get_current_user_id')) {
            return self::AUTO;
        }
        $userId = $userId > 0 ? $userId : (int) get_current_user_id();
        if ($userId <= 0) {
            return self::AUTO;
        }
        return self::sanitize(get_user_meta($userId, self::META_KEY, true)) ?? self::AUTO;
    }

    /**
     * Save the preference. 'auto' deletes the meta so an untouched user and a
     * user who switched back look the same.
     */
    public static function save(int $userId, string $preference): bool {
        $preference = self::sanitize($preference);
        if ($preference === null || $userId <= 0) {
            return false;
        }
        if ($preference === self::AUTO) {
            delete_user_meta($userId, self::META_KEY);
            return true;
        }
        update_user_meta($userId, self::META_KEY, $preference);
        return true;
    }

    /**
     * The direction WPOS renders in, from both Settings choices:
     *  - a forced Layout direction ('ltr' / 'rtl') wins;
     *  - otherwise a language picked in Settings → Language decides (Urdu,
     *    Arabic, Hebrew, Persian… are RTL);
     *  - otherwise (both 'auto') the WordPress admin language does, which is
     *    the behaviour before either setting existed.
     * Mirrors effectiveDirection() in chat-react/src/i18n/languages.ts.
     */
    public static function effective(?string $directionPreference, ?string $languagePreference, bool $wpIsRtl): string {
        $direction = self::sanitize($directionPreference);
        if ($direction === 'ltr' || $direction === 'rtl') {
            return $direction;
        }
        $language = $languagePreference === null ? null : UiLanguage::sanitize($languagePreference);
        if ($language !== null && $language !== UiLanguage::AUTO) {
            return UiLanguage::isRtl($language) ? 'rtl' : 'ltr';
        }
        return self::wordpress($wpIsRtl);
    }

    /** Direction for the current request (see effective()). */
    public static function current(): string {
        return self::effective(self::preference(), UiLanguage::preference(), function_exists('is_rtl') && is_rtl());
    }

    /**
     * Opening tag for a server-rendered WPOS admin page, or '' when the page
     * already has the direction it needs. With the default 'auto' nothing is
     * emitted, so existing pages render exactly as before; a forced direction
     * that differs from WordPress's wraps the page content in dir="".
     */
    public static function pageWrapperOpen(?string $direction = null, ?string $wordpress = null): string {
        $direction = $direction ?? self::current();
        $wordpress = $wordpress ?? self::wordpress();
        if ($direction === $wordpress) {
            return '';
        }
        return '<div class="wpos-dir-wrap" dir="' . ($direction === 'rtl' ? 'rtl' : 'ltr') . '">';
    }

    /** Closing tag matching pageWrapperOpen(). */
    public static function pageWrapperClose(?string $direction = null, ?string $wordpress = null): string {
        $direction = $direction ?? self::current();
        $wordpress = $wordpress ?? self::wordpress();
        return $direction === $wordpress ? '' : '</div>';
    }
}
