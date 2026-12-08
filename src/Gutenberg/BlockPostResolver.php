<?php
/**
 * Decides which posts the Gutenberg block routes may read and rewrite.
 *
 * The routes used to accept pages only, so a blog post (or any custom post
 * type) had no block-editing path. They now take post, page and public custom types,
 * minus structural/internal types (templates, synced patterns, Elementor library), and they
 * check the capability of THAT post's own type (edit_post / read_post resolve
 * to edit_posts, edit_pages or a custom type's own primitive caps).
 *
 * Pure logic: the caller passes the loaded post, its type object and a
 * capability callback, so the rules are testable without WordPress.
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockPostResolver
{
    /**
     * Structural or internal types. Several are public or REST-visible, but a
     * block rewrite there edits site structure (templates, synced patterns,
     * navigation, global styles) or Elementor-owned data, not page content.
     * An operator can still opt one in with the allow-list filter.
     */
    private const DENIED = [
        'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache',
        'user_request', 'custom_css', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face',
        'wp_template', 'wp_template_part', 'wp_block',
        'elementor_library', 'e-floating-buttons', 'e-landing-page',
        // Woo money records (mirrors the backend MONEY_POST_TYPES).
        'shop_order', 'shop_order_refund', 'shop_coupon', 'shop_subscription', 'shop_order_placehold',
    ];

    /**
     * Default rule: post and page, plus custom types that are public AND
     * publicly queryable (a front-end content type), minus DENIED. REST-only
     * or private types are refused. The filter wpos_gutenberg_block_post_types
     * receives the explicit allow-list (['post', 'page']); any slug in the
     * returned list is allowed, even one in DENIED or a non-public type.
     *
     * @param object|null $typeObject  Result of get_post_type_object().
     * @param bool|null   $blockEditor post_type_supports('editor') && use_block_editor_for_post_type(), computed
     *                                 by the WordPress-side caller; null skips the check (unit tests).
     */
    public static function typeAllowed(?object $typeObject, string $type, ?bool $blockEditor = null): bool
    {
        if ($typeObject === null) {
            return false;
        }

        // post, page and any type the filter adds return true just below, BEFORE the
        // classic-editor check: they are the caller's explicit opt-in, so a site
        // running the Classic Editor plugin still gets block markup written into
        // them (that is how WordPress stores it). Only the implicit public-type
        // rule honours $blockEditor.
        $explicit = ['post', 'page'];
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wpos_gutenberg_block_post_types', $explicit);
            $explicit = is_array($filtered) ? $filtered : $explicit;
        }
        if (in_array($type, $explicit, true)) {
            return true;
        }
        if (in_array($type, self::DENIED, true) || in_array($type, \WPOS\SiteAgents\SiteAgents::NEVER_INDEX, true)) {
            return false;
        }
        // Classic-editor types (no editor support, or the block editor is off for
        // them) would get block markup written into them. null = not checked.
        if ($blockEditor === false) {
            return false;
        }

        return !empty($typeObject->public) && !empty($typeObject->publicly_queryable);
    }

    /** True when reading this post would expose more than the public front end shows. */
    private static function isRestricted(object $post): bool
    {
        $status = (string) ($post->post_status ?? 'publish');
        $password = (string) ($post->post_password ?? '');

        return $status !== 'publish' || $password !== '';
    }

    /**
     * @param object|null   $post          Loaded post (get_post) or null.
     * @param object|null   $typeObject    get_post_type_object($post->post_type).
     * @param string|null   $requestedType Optional post_type argument from the caller.
     * @param bool          $write         True for set/add/remove, false for read.
     * @param callable|null $can           fn(string $cap, int $postId): bool for the acting user, or null when
     *                                     the route's ActionCapabilities spec already enforced it upstream.
     * @param bool|null     $blockEditor   See typeAllowed().
     * @return array{ok:true}|array{ok:false,status:int,error:string}
     */
    public static function check(?object $post, ?object $typeObject, ?string $requestedType, bool $write, ?callable $can = null, ?bool $blockEditor = null): array
    {
        $requestedType = $requestedType !== null ? trim($requestedType) : '';
        $label = $requestedType !== '' ? $requestedType : 'Post';

        if ($post === null || !self::typeAllowed($typeObject, (string) $post->post_type, $blockEditor)) {
            return ['ok' => false, 'status' => 404, 'error' => "{$label} not found"];
        }

        if ($requestedType !== '' && $requestedType !== $post->post_type) {
            return [
                'ok' => false,
                'status' => 404,
                'error' => "{$requestedType} not found: id {$post->ID} is a {$post->post_type}",
            ];
        }

        // Writes, and reads of anything not openly published (password, private,
        // draft, pending, future, trash), need edit_post. read_post alone maps to
        // read for a subscriber on some of those and is not enough.
        $primitive = ($write || self::isRestricted($post)) ? 'edit_post' : 'read_post';
        $cap = (string) ($typeObject->cap->{$primitive} ?? $primitive);
        // Fail closed: a restricted read with no capability callback cannot be verified.
        if (($can === null && $primitive === 'edit_post' && !$write) || ($can !== null && !$can($cap, (int) $post->ID))) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => $write
                    ? "You are not allowed to edit this {$post->post_type}"
                    : "You are not allowed to read this {$post->post_type}",
            ];
        }

        return ['ok' => true];
    }
}
