<?php
/**
 * Language of the WPOS plugin UI, chosen in Settings → Language.
 *
 * 'auto' (the default) follows the WordPress user locale, so an untouched
 * install renders exactly as before. Any other value is a BCP 47 language
 * code ('ur', 'ar', 'zh-CN', 'pt-BR'…) that the React app looks up in its
 * own catalogs, falling back to English for anything untranslated. The list
 * of offered languages lives with the catalogs (chat-react/src/i18n); this
 * class only validates the shape of a code and knows which scripts are RTL.
 * Stored per user, beside the WordPress profile language — which it never
 * changes.
 */

namespace WPOS\Admin;

if (!defined('ABSPATH')) {
    exit;
}

final class UiLanguage {

    public const META_KEY = 'wpos_ui_language';

    public const AUTO = 'auto';

    /** Primary language subtags written right-to-left. Mirrors RTL_LANGUAGES in chat-react/src/i18n/languages.ts. */
    public const RTL_LANGUAGES = ['ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'ckb', 'dv', 'yi'];

    /**
     * 'auto', a canonical BCP 47 code ('zh-CN' from 'zh_cn'), or null when
     * the input is not a language code at all.
     */
    public static function sanitize($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strtolower($value) === self::AUTO) {
            return self::AUTO;
        }
        return self::canonical($value);
    }

    /** 'fr_FR' / 'FR-fr' → 'fr-FR'; null for anything that isn't a language tag. */
    public static function canonical(string $locale): ?string {
        $tag = str_replace('_', '-', trim($locale));
        if (!preg_match('/^([a-zA-Z]{2,3})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}|[0-9]{3}))?$/', $tag, $m)) {
            return null;
        }
        $out = strtolower($m[1]);
        if (!empty($m[2])) {
            $out .= '-' . ucfirst(strtolower($m[2]));
        }
        if (!empty($m[3])) {
            $out .= '-' . strtoupper($m[3]);
        }
        return $out;
    }

    /** The WordPress locale of the current user ('ar', 'fr_FR'…). */
    public static function wordpressLocale(): string {
        if (function_exists('get_user_locale')) {
            return (string) get_user_locale();
        }
        return function_exists('get_locale') ? (string) get_locale() : 'en_US';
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

    /** Save the preference; 'auto' deletes the meta. */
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

    /** The language to render: the preference, or the WordPress locale for 'auto'. */
    public static function resolve(?string $preference, string $wordpressLocale): string {
        $preference = $preference === null ? null : self::sanitize($preference);
        if ($preference !== null && $preference !== self::AUTO) {
            return $preference;
        }
        return self::canonical($wordpressLocale) ?? 'en';
    }

    /** Language for the current request. */
    public static function current(): string {
        return self::resolve(self::preference(), self::wordpressLocale());
    }

    /** Whether a language is written right-to-left. */
    public static function isRtl(?string $code): bool {
        $canonical = $code === null ? null : self::canonical($code);
        if ($canonical === null) {
            return false;
        }
        return in_array(explode('-', $canonical)[0], self::RTL_LANGUAGES, true);
    }
}
