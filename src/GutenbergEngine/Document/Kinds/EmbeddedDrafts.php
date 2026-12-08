<?php
/**
 * Preview overlay for documents rendered *inside* other documents: synced patterns (`core/block {ref}`) and
 * navigation menus (`core/navigation {ref}`) whose draft is in the overlay (WORKPLAN gap P3-O2 63).
 *
 * The overlay's the_posts filter (Preview::overlayPosts) cannot reach them: both blocks load their post with
 * get_post( ref ), not a query, and get_post() has no filter (WP_Post::get_instance(), wp-includes/class-wp-
 * post.php). Writing the draft into the object cache instead is ruled out: with a persistent object cache it
 * would show the draft to every visitor. So, for the preview request only:
 *
 * - core/block: the registered type's render_callback is wrapped. For a `ref` in the overlay the wrapper
 *   renders as render_block_core_block() does (wp-includes/blocks/block.php:19-91, 7.1.5) from the draft's
 *   content: the published, password-less main post is required as core requires it, embeds run, block hooks
 *   apply against the main post, the parsed draft becomes the instance's inner blocks (so the instance's
 *   `content` overrides still reach them through `pattern/overrides` context) and it renders with
 *   `dynamic: false`; recursion is stopped as core stops it. Every other ref goes to core's callback.
 *   The wrapper is installed on the registered type now, or at `init` (late) when the overlay is applied at
 *   plugin load before core registers its blocks.
 * - core/navigation: WP_Navigation_Block_Renderer::get_inner_blocks() (wp-includes/blocks/navigation.php:518-566)
 *   offers `block_core_navigation_render_inner_blocks` with the inner blocks but not the attributes, so
 *   `pre_render_block` notes the attributes of the navigation block about to render (get_inner_blocks() runs
 *   at the start of its render, before any inner block renders) and the filter returns the draft's blocks
 *   for a `ref` in the overlay, built as get_inner_blocks_from_navigation_post() builds them (:322-347: empty
 *   blocks filtered, block hooks against the main post, a WP_Block_List with the attributes as context).
 *   The menu's accessible name still comes from the live title (get_navigation_name()).
 *
 * Owner: GB-NAV / GB-PATTERNS-WRITE (called by Preview::applyOverlay / removeOverlay).
 *
 * @package WPOS\GutenbergEngine\Document\Kinds
 */

namespace WPOS\GutenbergEngine\Document\Kinds;

defined('ABSPATH') || exit;

final class EmbeddedDrafts
{
    /** @var array<int,int> main post id => draft (autosave) id, for wp_block and wp_navigation posts */
    private static array $map = [];

    /** @var callable|null core's core/block render_callback, while wrapped */
    private static $original = null;

    /** @var array<string,mixed>|null attributes of the core/navigation block rendering now */
    private static ?array $navigation = null;

    /** @var array<int,bool> */
    private static array $seen = [];

    /**
     * Apply for the overlay's `posts` map (main id => autosave id).
     *
     * @param array<int|string,int|string> $posts
     */
    public static function apply(array $posts): void
    {
        self::remove();
        foreach ($posts as $main => $draft) {
            $type = function_exists('get_post_type') ? get_post_type((int) $main) : false;
            if ($type === 'wp_block' || $type === 'wp_navigation') {
                self::$map[(int) $main] = (int) $draft;
            }
        }
        if (self::$map === []) {
            return;
        }
        add_filter('pre_render_block', [self::class, 'noteNavigation'], 10, 2);
        add_filter('block_core_navigation_render_inner_blocks', [self::class, 'navigationBlocks'], 10, 1);
        if (!self::wrapBlock()) {
            add_action('init', [self::class, 'wrapBlock'], PHP_INT_MAX);
        }
    }

    /** Undo apply(). */
    public static function remove(): void
    {
        if (function_exists('remove_filter')) {
            remove_filter('pre_render_block', [self::class, 'noteNavigation'], 10);
            remove_filter('block_core_navigation_render_inner_blocks', [self::class, 'navigationBlocks'], 10);
            remove_filter('init', [self::class, 'wrapBlock'], PHP_INT_MAX);
        }
        if (self::$original !== null && class_exists('\WP_Block_Type_Registry')) {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered('core/block');
            if ($type !== null && $type->render_callback === [self::class, 'renderBlock']) {
                $type->render_callback = self::$original;
            }
        }
        self::$original = null;
        self::$map = [];
        self::$navigation = null;
        self::$seen = [];
    }

    /** Wrap core/block's render_callback; false when the type is not registered yet. */
    public static function wrapBlock(): bool
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return false;
        }
        $type = \WP_Block_Type_Registry::get_instance()->get_registered('core/block');
        if ($type === null || !is_callable($type->render_callback)) {
            return false;
        }
        if ($type->render_callback !== [self::class, 'renderBlock']) {
            self::$original = $type->render_callback;
            $type->render_callback = [self::class, 'renderBlock'];
        }
        return true;
    }

    /**
     * core/block render_callback while wrapped.
     *
     * @param array<string,mixed> $attributes
     * @param string $content
     * @param \WP_Block $block
     */
    public static function renderBlock($attributes, $content, $block)
    {
        $ref = (int) ($attributes['ref'] ?? 0);
        $draft = self::draftOf($ref, 'wp_block');
        if ($draft === null || !$block instanceof \WP_Block) {
            return self::$original !== null ? call_user_func(self::$original, $attributes, $content, $block) : '';
        }
        [$main, $autosave] = $draft;
        if (!empty($main->post_password) || isset(self::$seen[$ref])) {
            return '';
        }
        self::$seen[$ref] = true;
        // blocks/block.php:47-50: embeds of the pattern's content.
        global $wp_embed;
        $markup = (string) $autosave->post_content;
        if (is_object($wp_embed)) {
            $markup = $wp_embed->run_shortcode($markup);
            $markup = $wp_embed->autoembed($markup);
        }
        if (function_exists('apply_block_hooks_to_content_from_post_object')) {
            $markup = apply_block_hooks_to_content_from_post_object($markup, $main);
        }
        // blocks/block.php:80-85: the pattern's blocks as the instance's inner blocks, rendered statically.
        $block->parsed_block['innerBlocks'] = parse_blocks($markup);
        $block->parsed_block['innerContent'] = array_fill(0, count($block->parsed_block['innerBlocks']), null);
        if (method_exists($block, 'refresh_context_dependents')) {
            $block->refresh_context_dependents();
        }
        $out = $block->render(['dynamic' => false]);
        unset(self::$seen[$ref]);
        return $out;
    }

    /**
     * pre_render_block: note the attributes of a core/navigation block about to render.
     *
     * @param mixed $pre
     * @param array<string,mixed> $parsed
     * @return mixed
     */
    public static function noteNavigation($pre, $parsed)
    {
        if (is_array($parsed) && ($parsed['blockName'] ?? null) === Navigation::BLOCK) {
            self::$navigation = is_array($parsed['attrs'] ?? null) ? $parsed['attrs'] : [];
        }
        return $pre;
    }

    /**
     * block_core_navigation_render_inner_blocks: the draft's blocks for a navigation in the overlay.
     *
     * @param mixed $inner WP_Block_List
     * @return mixed
     */
    public static function navigationBlocks($inner)
    {
        $attrs = self::$navigation;
        if ($attrs === null) {
            return $inner;
        }
        $ref = (int) ($attrs['ref'] ?? ($attrs['navigationMenuId'] ?? 0));
        $draft = self::draftOf($ref, 'wp_navigation');
        if ($draft === null || !class_exists('\WP_Block_List')) {
            return $inner;
        }
        [$main, $autosave] = $draft;
        $blocks = parse_blocks((string) $autosave->post_content);
        // navigation.php:333-344: whitespace-only blocks out, then block hooks against the navigation post.
        $blocks = function_exists('block_core_navigation_filter_out_empty_blocks')
            ? block_core_navigation_filter_out_empty_blocks($blocks)
            : array_values(array_filter($blocks, static fn ($b): bool => !(($b['blockName'] ?? null) === null && trim((string) ($b['innerHTML'] ?? '')) === '')));
        if (function_exists('apply_block_hooks_to_content_from_post_object')) {
            $blocks = parse_blocks(apply_block_hooks_to_content_from_post_object(serialize_blocks($blocks), $main));
        }
        return new \WP_Block_List($blocks, $attrs);
    }

    /**
     * [main post, autosave] of a published $type post whose draft is in the overlay, or null.
     *
     * @return array{0:\WP_Post,1:\WP_Post}|null
     */
    private static function draftOf(int $ref, string $type): ?array
    {
        if ($ref <= 0 || !isset(self::$map[$ref])) {
            return null;
        }
        $main = get_post($ref);
        $autosave = get_post(self::$map[$ref]);
        // Only published posts render (blocks/block.php:41, navigation.php:331).
        if (!$main instanceof \WP_Post || $main->post_type !== $type || $main->post_status !== 'publish'
            || !$autosave instanceof \WP_Post || (int) $autosave->post_parent !== $ref) {
            return null;
        }
        return [$main, $autosave];
    }
}
