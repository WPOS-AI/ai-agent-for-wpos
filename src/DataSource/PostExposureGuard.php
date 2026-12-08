<?php
/**
 * Decides what a post-backed data source may show on the public front end.
 *
 * PostsSource and CurrentPostSource turn a WP_Post into a template context.
 * Without these checks a widget renders the raw post body, every custom field
 * and any status the widget author typed into the config to whoever loads the
 * page, which turns "password protected", "private" and "draft" into cosmetic
 * labels (H10, XB-PRIV, CPT-PW).
 *
 * @package WPOS
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

final class PostExposureGuard
{
    /**
     * Viewers who may be shown non-public statuses. Authors of widget
     * configs are not necessarily trusted with private content, but a viewer
     * who can already edit other people's posts can read them anyway.
     */
    private const PRIVILEGED_CAP = 'edit_others_posts';

    /**
     * Can the current viewer be shown posts that are not publicly published?
     */
    public static function viewerMayReadNonPublic(): bool
    {
        return current_user_can(self::PRIVILEGED_CAP);
    }

    /**
     * Is $status a status whose posts the whole world may read?
     */
    public static function isPublicStatus(string $status): bool
    {
        if ($status === 'publish') {
            return true;
        }
        $object = get_post_status_object($status);
        return $object !== null && $object !== false && !empty($object->public);
    }

    /**
     * Reduce a configured post_status (string, comma list or array) to what
     * this viewer may query. Anonymous / low-privilege viewers get only public
     * statuses, whatever the widget config says; 'any' and unknown statuses
     * collapse to 'publish'.
     *
     * @param mixed $requested Config value (may be absent)
     * @return string[] Statuses to hand to WP_Query (never empty)
     */
    public static function allowedStatuses($requested): array
    {
        $list = is_array($requested) ? $requested : explode(',', (string) $requested);
        $list = array_values(array_filter(array_map(
            static fn ($s) => strtolower(trim((string) $s)),
            $list
        ), static fn ($s) => $s !== ''));

        if ($list === []) {
            return ['publish'];
        }

        if (self::viewerMayReadNonPublic()) {
            // 'any' is WP's own "everything the user may read" keyword.
            return $list;
        }

        $public = array_values(array_filter($list, [self::class, 'isPublicStatus']));
        return $public === [] ? ['publish'] : array_values(array_unique($public));
    }

    /**
     * True when every status in the list is public (so the result is the same
     * for every viewer and safe to share through a cache).
     *
     * @param string[] $statuses
     */
    public static function allPublic(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if (!self::isPublicStatus((string) $status)) {
                return false;
            }
        }
        return true;
    }

    /**
     * May this viewer be shown this post at all?
     */
    public static function canExpose(\WP_Post $post): bool
    {
        if (self::isPublicStatus((string) $post->post_status)) {
            return true;
        }
        return current_user_can('read_post', $post->ID);
    }

    /**
     * Must the body (content, excerpt, raw content, meta, ACF) be withheld?
     *
     * $shared = the result may be cached and served to other visitors, so the
     * answer must not depend on who is asking. A password cookie belongs to
     * one visitor, so a shared result withholds every password-protected post;
     * a per-request result honours post_password_required() as core does.
     */
    public static function isBodyGated(\WP_Post $post, bool $shared): bool
    {
        if ($shared) {
            return (string) $post->post_password !== '';
        }
        return post_password_required($post);
    }

    /**
     * Is this meta key one that must never reach a template context?
     */
    public static function isProtectedMetaKey(string $key, int $postId = 0): bool
    {
        $protected = strpos($key, '_') === 0 || is_protected_meta($key, 'post');

        if (!$protected) {
            return false;
        }

        /**
         * Opt a specific protected key back in (e.g. `_thumbnail_id`).
         *
         * @param bool   $expose  Whether to expose it (default false)
         * @param string $key     Meta key
         * @param int    $post_id Post the key is read from
         */
        return !apply_filters('wpos/data_source/expose_protected_meta', false, $key, $postId);
    }

    /**
     * Drop protected (`_`-prefixed) keys from a get_post_meta() result.
     *
     * @param array $meta   Meta as returned by get_post_meta($id)
     * @param int   $postId Post the meta belongs to
     * @return array
     */
    public static function publicMeta(array $meta, int $postId = 0): array
    {
        $public = [];
        foreach ($meta as $key => $value) {
            if (!self::isProtectedMetaKey((string) $key, $postId)) {
                $public[$key] = $value;
            }
        }
        return $public;
    }
}
