<?php
/**
 * Pure helpers for duplicating a post's meta: which keys belong to the source
 * and must not be copied, and how to slash a value so add_metadata()'s single
 * wp_unslash() leaves it exactly as read.
 */

namespace WPOS\Content;

defined('ABSPATH') || exit;

final class PostCopy
{
    /** Per-post state that describes the SOURCE post (render cache, edit lock, redirect history, our own backups). */
    private const SKIP_KEYS = [
        '_elementor_css', '_elementor_page_assets', '_edit_lock', '_wp_old_slug', '_ewb_elementor_snapshots',
    ];

    public static function shouldCopyMetaKey(string $key): bool
    {
        if (in_array($key, self::SKIP_KEYS, true)) {
            return false;
        }

        return strpos($key, '_wpcbridge_backup_') !== 0;
    }

    /**
     * May the caller's duplicate write skip kses? Only an actor holding
     * unfiltered_html may: the copy carries caller-supplied fields (new_title)
     * next to the copied content, so detaching kses for anyone else would let
     * an Author publish unfiltered HTML. No actor (an X-MCP-API-Key call with
     * no acting user, or a request-token call) keeps kses, exactly as create
     * and update through the same key do.
     *
     * @param object|null $actor A verified WP_User (anything with has_cap()), or null.
     */
    public static function mayBypassKses(?object $actor): bool
    {
        return $actor !== null && (bool) $actor->has_cap('unfiltered_html');
    }

    /**
     * Like wp_slash(), but also reaches strings inside objects: add_metadata()
     * unslashes with map_deep(), which does recurse into object properties.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function slash($value)
    {
        if (is_string($value)) {
            return addslashes($value);
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::slash($v);
            }

            return $value;
        }
        if (is_object($value)) {
            $copy = clone $value;
            foreach (get_object_vars($copy) as $k => $v) {
                $copy->$k = self::slash($v);
            }

            return $copy;
        }

        return $value;
    }
}
