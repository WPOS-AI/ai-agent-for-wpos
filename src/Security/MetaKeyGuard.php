<?php
/**
 * Meta-key normalisation shared by every endpoint that takes a caller-supplied
 * meta key and writes it to a wp_*meta table.
 *
 * WHY: wp_postmeta / wp_termmeta / wp_commentmeta / wp_usermeta `meta_key` use a
 * utf8mb4 collation (utf8mb4_unicode_520_ci on WordPress's default schema) that
 * treats a key decorated with a zero-width space, BOM, word joiner, no-break
 * space, padding or a different case as EQUAL to the real key in the
 * `WHERE meta_key = %s` that update_metadata()/delete_metadata() run. Core's
 * is_protected_meta() is a literal PHP `_`-prefix test, so a decorated
 * `_order_total` is "not protected" while the SQL write lands on the REAL
 * `_order_total` row. The check must use the same equality the database uses.
 *
 * The rule: a key that is not plain ASCII `[A-Za-z0-9_.:-]` (1..255 chars) is
 * not accepted at all; a plain key is compared case-folded.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class MetaKeyGuard
{
    /** wp_*meta.meta_key is varchar(255); longer keys are truncated by MySQL in non-strict mode. */
    public const MAX_LENGTH = 255;

    /** Is this key made only of the characters real plugins use (ASCII letters, digits, _ . : -)? */
    public static function isPlain(string $key): bool
    {
        return strlen($key) <= self::MAX_LENGTH && preg_match('/\A[A-Za-z0-9_.:\-]+\z/', $key) === 1;
    }

    /** The form used for protected/blocked comparisons: trimmed, ASCII-lowercased. */
    public static function fold(string $key): string
    {
        return strtolower(trim($key));
    }

    /**
     * Is a (plain) key protected for the given meta type? Case-folded `_` prefix
     * plus core's own filterable is_protected_meta(), asked about the key as sent
     * and as folded so a filter that registered one spelling covers the other.
     * A key that is not plain is always treated as protected.
     */
    public static function isProtected(string $key, string $type = 'post'): bool
    {
        if (!self::isPlain($key)) {
            return true;
        }
        $folded = self::fold($key);
        if ($folded[0] === '_') {
            return true;
        }
        if (!function_exists('is_protected_meta')) {
            return false;
        }

        return (bool) \is_protected_meta($key, $type) || (bool) \is_protected_meta($folded, $type);
    }

    /**
     * Does a request body name a key MySQL could read as another key? Looks at
     * `meta` (object keys), `meta_input` (object keys), `meta_key` and WooCommerce's
     * top-level `meta_data[].key`. Numeric
     * keys (PHP turns "5" into int 5) are plain.
     *
     * @param array<string,mixed> $params
     */
    public static function bodyHasNonPlainKey(array $params): bool
    {
        foreach (['meta', 'meta_input'] as $field) {
            $meta = $params[$field] ?? null;
            if (is_string($meta)) {
                $decoded = json_decode($meta, true);
                $meta = is_array($decoded) ? $decoded : null;
            }
            if (is_array($meta)) {
                foreach (array_keys($meta) as $key) {
                    if (is_string($key) && !self::isPlain($key)) {
                        return true;
                    }
                }
            }
        }
        // WooCommerce REST: top-level meta_data = [{key, value}] on an order, product
        // or customer is written to that object's meta table. (Line-item meta_data
        // is order-item meta with human-readable keys and is left alone.)
        if (isset($params['meta_data']) && is_array($params['meta_data'])) {
            foreach ($params['meta_data'] as $entry) {
                if (is_array($entry) && isset($entry['key']) && is_string($entry['key'])
                    && $entry['key'] !== '' && !self::isPlain($entry['key'])) {
                    return true;
                }
            }
        }
        $single = $params['meta_key'] ?? null;
        // Not trimmed: padding is one of the look-alikes, so a padded key is refused here
        // even though the handler would trim a flat meta_key itself.
        if (is_string($single) && $single !== '' && !self::isPlain($single)) {
            return true;
        }

        return false;
    }

    /**
     * Refusal for a field NAME handed to ACF's update_field()/delete_field():
     * when the name is not a registered field ACF writes it as raw post meta, so
     * the same collation rules apply. ACF names and `field_*` keys are plain
     * ASCII; a leading `_` is ACF's own reference row.
     *
     * @return string|null Message, or null when the name is acceptable.
     */
    public static function acfFieldRefusal(string $name): ?string
    {
        if (!self::isPlain($name)) {
            return 'Field name must be plain ASCII letters, digits, underscore, dot, colon or hyphen.';
        }
        if (self::fold($name)[0] === '_') {
            return 'Field names starting with an underscore are WordPress/ACF internals and are not writable here.';
        }

        return null;
    }
}
