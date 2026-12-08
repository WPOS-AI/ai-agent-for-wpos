<?php
namespace WPOS\BuilderBridge\Builders;

defined('ABSPATH') || exit;

/**
 * Divi page builder adapter (handles Divi 4 shortcodes + Divi 5 blocks).
 *
 * Divi 4: content stored as [et_pb_section]...[/et_pb_section] shortcodes.
 *         Multiple meta field fallback sources checked in priority order.
 * Divi 5: content stored as <!-- wp:divi/ --> block comments in post_content.
 *
 * Ported from Respira's class-builder-divi.php with WpcElement output.
 */
class DiviAdapter implements BuilderInterface {

    /**
     * Dynamic module map for WPOS widgets registered at runtime.
     * Populated by DiviModuleRegistry::register() so [et_pb_wpc_*] shortcodes
     * survive read/write round-trips.
     *
     * Structure matches MODULE_MAP: tag => [type, content_keys, is_paired]
     * Keys are the FULL tag (e.g. "wpc_hero_section") — i.e. the part after "et_pb_".
     */
    private static array $dynamicModuleMap = [];

    /**
     * During a Divi 4 write: the HTML bodies already on the page (text, code
     * and other inner content, as read), and the placeholders that stand in
     * for them while the page is filtered. See contentForWrite().
     *
     * @var array<string,true>
     */
    private array $existingBodies = [];
    /** @var array<string,string> placeholder => body */
    private array $shielded = [];
    private string $shieldNonce = '';

    /**
     * Register a dynamic module mapping for shortcode round-trip support.
     *
     * @param string $tag    Full shortcode tag (e.g. "et_pb_wpc_hero_section")
     * @param array  $config Module map entry [type, content_keys, is_paired]
     */
    public static function registerDynamicModule(string $tag, array $config): void {
        // Strip "et_pb_" prefix if present so keys align with MODULE_MAP convention
        $key = str_starts_with($tag, 'et_pb_') ? substr($tag, 6) : $tag;
        self::$dynamicModuleMap[$key] = $config;
    }

    /**
     * Data-driven map of Divi modules to WpcElement types.
     *
     * Each entry: tag => [type, content_keys, is_paired]
     * content_keys maps WpcElement content field => Divi source:
     *   'title' => 'title'          — reads from shortcode attr named 'title'
     *   'text'  => '_inner'         — reads from shortcode inner content
     *   'icon'  => 'font_icon'      — reads from shortcode attr named 'font_icon'
     *
     * Keys are the tag portion AFTER 'et_pb_' (matching the $tag variable from the regex).
     */
    private const MODULE_MAP = [
        'blurb' => [
            'type' => 'blurb',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'icon' => 'font_icon', 'image' => 'image', 'url' => 'url'],
            'is_paired' => true,
        ],
        'cta' => [
            'type' => 'cta',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'button_text' => 'button_text', 'button_url' => 'button_url'],
            'is_paired' => true,
        ],
        'testimonial' => [
            'type' => 'testimonial',
            'content_keys' => ['author' => 'author', 'company' => 'company', 'url' => 'url', 'portrait_url' => 'portrait_url', 'text' => '_inner'],
            'is_paired' => true,
        ],
        'team_member' => [
            'type' => 'team_member',
            'content_keys' => ['name' => 'name', 'position' => 'position', 'image_url' => 'image_url', 'text' => '_inner'],
            'is_paired' => true,
        ],
        'fullwidth_header' => [
            'type' => 'fullwidth_header',
            'content_keys' => [
                'title' => 'title', 'subhead' => 'subhead', 'text' => '_inner',
                'button_one_text' => 'button_one_text', 'button_one_url' => 'button_one_url',
                'button_two_text' => 'button_two_text', 'button_two_url' => 'button_two_url',
            ],
            'is_paired' => true,
        ],
        'accordion' => [
            'type' => 'accordion',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'toggle' => [
            'type' => 'toggle',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'open' => 'open'],
            'is_paired' => true,
        ],
        'slider' => [
            'type' => 'slider',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'slide' => [
            'type' => 'slide',
            'content_keys' => ['heading' => 'heading', 'text' => '_inner', 'button_text' => 'button_text', 'button_link' => 'button_link', 'background_image' => 'background_image'],
            'is_paired' => true,
        ],
        'tabs' => [
            'type' => 'tabs',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'tab' => [
            'type' => 'tab',
            'content_keys' => ['title' => 'title', 'text' => '_inner'],
            'is_paired' => true,
        ],
        'pricing_tables' => [
            'type' => 'pricing_tables',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'pricing_table' => [
            'type' => 'pricing_table',
            'content_keys' => [
                'title' => 'title', 'subtitle' => 'subtitle', 'currency' => 'currency',
                'sum' => 'sum', 'per' => 'per', 'button_text' => 'button_text',
                'button_url' => 'button_url', 'text' => '_inner',
            ],
            'is_paired' => true,
        ],
        'countdown_timer' => [
            'type' => 'countdown',
            'content_keys' => ['title' => 'title', 'date_time' => 'date_time'],
            'is_paired' => false,
        ],
        'number_counter' => [
            'type' => 'number_counter',
            'content_keys' => ['title' => 'title', 'number' => 'number', 'percent_sign' => 'percent_sign'],
            'is_paired' => false,
        ],

        // ── Content & Blog ─────────────────────────
        'blog' => [
            'type' => 'blog',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories', 'meta_date' => 'meta_date'],
            'is_paired' => false,
        ],
        'post_title' => [
            'type' => 'post_title',
            'content_keys' => ['title' => 'title', 'meta' => 'meta'],
            'is_paired' => false,
        ],
        'post_nav' => [
            'type' => 'post_nav',
            'content_keys' => ['in_same_term' => 'in_same_term'],
            'is_paired' => false,
        ],
        'comments' => [
            'type' => 'comments',
            'content_keys' => [],
            'is_paired' => false,
        ],

        // ── Forms & Interactive ────────────────────
        'contact_form' => [
            'type' => 'contact_form',
            'content_keys' => ['title' => 'title', 'email' => 'email', 'success_message' => 'success_message', 'submit_button_text' => 'submit_button_text'],
            'is_paired' => true,
            'has_children' => true,
        ],
        'contact_field' => [
            'type' => 'contact_field',
            'content_keys' => ['field_id' => 'field_id', 'field_title' => 'field_title', 'field_type' => 'field_type', 'required_mark' => 'required_mark', 'conditional_logic' => 'conditional_logic'],
            'is_paired' => false,
        ],
        'login' => [
            'type' => 'login',
            'content_keys' => ['title' => 'title', 'current_page_redirect' => 'current_page_redirect'],
            'is_paired' => false,
        ],
        'signup' => [
            'type' => 'signup',
            'content_keys' => ['title' => 'title', 'provider' => 'provider', 'button_text' => 'button_text', 'description' => 'description', 'success_message' => 'success_message'],
            'is_paired' => true,
        ],
        'search' => [
            'type' => 'search',
            'content_keys' => ['placeholder' => 'placeholder', 'exclude_pages' => 'exclude_pages', 'exclude_posts' => 'exclude_posts'],
            'is_paired' => false,
        ],

        // ── Media & Gallery ────────────────────────
        'gallery' => [
            'type' => 'gallery',
            'content_keys' => ['gallery_ids' => 'gallery_ids', 'gallery_orderby' => 'gallery_orderby', 'posts_number' => 'posts_number', 'show_title_and_caption' => 'show_title_and_caption'],
            'is_paired' => false,
        ],
        'audio' => [
            'type' => 'audio',
            'content_keys' => ['audio' => 'audio', 'title' => 'title', 'artist_name' => 'artist_name'],
            'is_paired' => false,
        ],
        'video_slider' => [
            'type' => 'video_slider',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'video_slider_item' => [
            'type' => 'video_slider_item',
            'content_keys' => ['src' => 'src', 'image_src' => 'image_src'],
            'is_paired' => false,
        ],

        // ── Navigation & Menus ─────────────────────
        'menu' => [
            'type' => 'menu',
            'content_keys' => ['menu_id' => 'menu_id', 'menu_style' => 'menu_style', 'submenu_direction' => 'submenu_direction'],
            'is_paired' => false,
        ],
        'sidebar' => [
            'type' => 'sidebar',
            'content_keys' => ['area' => 'area', 'orientation' => 'orientation'],
            'is_paired' => false,
        ],

        // ── Social ─────────────────────────────────
        'social_media_follow' => [
            'type' => 'social_media_follow',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'social_media_follow_network' => [
            'type' => 'social_network',
            'content_keys' => ['social_network' => 'social_network', 'url' => 'url', 'content' => '_inner'],
            'is_paired' => true,
        ],

        // ── Maps ───────────────────────────────────
        'map' => [
            'type' => 'map',
            'content_keys' => ['address' => 'address', 'address_lat' => 'address_lat', 'address_lng' => 'address_lng', 'zoom_level' => 'zoom_level', 'mouse_wheel' => 'mouse_wheel'],
            'is_paired' => true,
            'has_children' => true,
        ],
        'map_pin' => [
            'type' => 'map_pin',
            'content_keys' => ['title' => 'title', 'pin_address' => 'pin_address', 'pin_address_lat' => 'pin_address_lat', 'pin_address_lng' => 'pin_address_lng', 'content' => '_inner'],
            'is_paired' => true,
        ],

        // ── Counters & Stats ───────────────────────
        'counters' => [
            'type' => 'bar_counters',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'counter' => [
            'type' => 'bar_counter',
            'content_keys' => ['percent' => 'percent', 'text' => '_inner'],
            'is_paired' => true,
        ],
        'circle_counter' => [
            'type' => 'circle_counter',
            'content_keys' => ['title' => 'title', 'number' => 'number', 'percent_sign' => 'percent_sign'],
            'is_paired' => false,
        ],

        // ── Portfolio ──────────────────────────────
        'portfolio' => [
            'type' => 'portfolio',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories', 'fullwidth' => 'fullwidth'],
            'is_paired' => false,
        ],
        'filterable_portfolio' => [
            'type' => 'filterable_portfolio',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories', 'fullwidth' => 'fullwidth', 'show_pagination' => 'show_pagination'],
            'is_paired' => false,
        ],

        // ── Fullwidth variants ─────────────────────
        'fullwidth_slider' => [
            'type' => 'fullwidth_slider',
            'content_keys' => [],
            'is_paired' => true,
            'has_children' => true,
        ],
        'fullwidth_image' => [
            'type' => 'fullwidth_image',
            'content_keys' => ['src' => 'src', 'alt' => 'alt', 'url' => 'url'],
            'is_paired' => false,
        ],
        'fullwidth_menu' => [
            'type' => 'fullwidth_menu',
            'content_keys' => ['menu_id' => 'menu_id', 'menu_style' => 'menu_style'],
            'is_paired' => false,
        ],
        'fullwidth_post_title' => [
            'type' => 'fullwidth_post_title',
            'content_keys' => ['title' => 'title', 'meta' => 'meta', 'author' => 'author', 'date' => 'date', 'categories' => 'categories', 'comments' => 'comments', 'featured_image' => 'featured_image'],
            'is_paired' => false,
        ],
        'fullwidth_post_slider' => [
            'type' => 'fullwidth_post_slider',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories'],
            'is_paired' => false,
        ],
        'fullwidth_portfolio' => [
            'type' => 'fullwidth_portfolio',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories'],
            'is_paired' => false,
        ],
        'fullwidth_code' => [
            'type' => 'fullwidth_code',
            'content_keys' => ['text' => '_inner'],
            'is_paired' => true,
        ],

        // ── Post/Dynamic Content ───────────────────
        'post_slider' => [
            'type' => 'post_slider',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories', 'use_manual_excerpt' => 'use_manual_excerpt'],
            'is_paired' => false,
        ],

        // ── WooCommerce ────────────────────────────
        'shop' => [
            'type' => 'shop',
            'content_keys' => ['type' => 'type', 'posts_number' => 'posts_number', 'columns_number' => 'columns_number', 'include_categories' => 'include_categories', 'orderby' => 'orderby'],
            'is_paired' => false,
        ],
        'wc_title' => [
            'type' => 'wc_title',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_price' => [
            'type' => 'wc_price',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_add_to_cart' => [
            'type' => 'wc_add_to_cart',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_images' => [
            'type' => 'wc_images',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_description' => [
            'type' => 'wc_description',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_rating' => [
            'type' => 'wc_rating',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_reviews' => [
            'type' => 'wc_reviews',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_related_products' => [
            'type' => 'wc_related_products',
            'content_keys' => ['posts_number' => 'posts_number', 'columns_number' => 'columns_number'],
            'is_paired' => false,
        ],
        'wc_upsells' => [
            'type' => 'wc_upsells',
            'content_keys' => ['posts_number' => 'posts_number', 'columns_number' => 'columns_number'],
            'is_paired' => false,
        ],
        'wc_meta' => [
            'type' => 'wc_meta',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_tabs' => [
            'type' => 'wc_tabs',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_breadcrumb' => [
            'type' => 'wc_breadcrumb',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_cart_notice' => [
            'type' => 'wc_cart_notice',
            'content_keys' => [],
            'is_paired' => false,
        ],
        'wc_gallery' => [
            'type' => 'wc_gallery',
            'content_keys' => [],
            'is_paired' => false,
        ],
    ];

    /**
     * Divi 5 block model — equivalent of MODULE_MAP for divi/<block_slug>
     * blocks. Same module families, same content_keys semantics, but block
     * attrs are read directly off $block['attrs'] instead of parsed
     * shortcode attributes, and `_inner` reads from $block['innerHTML'].
     *
     * Keys are the WpcElement `type` value (so divi5BlockToWpc / wpcToDivi5Block
     * can look up by either direction). `block_slug` overrides the default
     * convention where block slug == element type (e.g. element type
     * "countdown" maps to block "divi/countdown" — not "divi/countdown_timer"
     * since Divi 5 uses different slugs for some modules).
     *
     * Long-tail modules (Woo sub-modules, fullwidth_*, post_*) deliberately
     * fall through to the html escape hatch — the Divi 5 schema is still
     * stabilising on those and we'd rather lossy-but-safe than guess wrong.
     * Add entries here as we confirm specific slugs against real Divi 5 sites.
     */
    private const DIVI5_MODULE_MAP = [
        'blurb' => [
            'type' => 'blurb',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'icon' => 'font_icon', 'image' => 'image', 'url' => 'url'],
            'has_children' => false,
        ],
        'cta' => [
            'type' => 'cta',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'button_text' => 'button_text', 'button_url' => 'button_url'],
            'has_children' => false,
        ],
        'testimonial' => [
            'type' => 'testimonial',
            'content_keys' => ['author' => 'author', 'company' => 'company', 'url' => 'url', 'portrait_url' => 'portrait_url', 'text' => '_inner'],
            'has_children' => false,
        ],
        'team_member' => [
            'type' => 'team_member',
            'content_keys' => ['name' => 'name', 'position' => 'position', 'image_url' => 'image_url', 'text' => '_inner'],
            'has_children' => false,
        ],
        'accordion' => [
            'type' => 'accordion',
            'content_keys' => [],
            'has_children' => true,
        ],
        'toggle' => [
            'type' => 'toggle',
            'content_keys' => ['title' => 'title', 'text' => '_inner', 'open' => 'open'],
            'has_children' => false,
        ],
        'tabs' => [
            'type' => 'tabs',
            'content_keys' => [],
            'has_children' => true,
        ],
        'tab' => [
            'type' => 'tab',
            'content_keys' => ['title' => 'title', 'text' => '_inner'],
            'has_children' => false,
        ],
        'slider' => [
            'type' => 'slider',
            'content_keys' => [],
            'has_children' => true,
        ],
        'slide' => [
            'type' => 'slide',
            'content_keys' => ['heading' => 'heading', 'text' => '_inner', 'button_text' => 'button_text', 'button_link' => 'button_link', 'background_image' => 'background_image'],
            'has_children' => false,
        ],
        'pricing_tables' => [
            'type' => 'pricing_tables',
            'content_keys' => [],
            'has_children' => true,
        ],
        'pricing_table' => [
            'type' => 'pricing_table',
            'content_keys' => [
                'title' => 'title', 'subtitle' => 'subtitle', 'currency' => 'currency',
                'sum' => 'sum', 'per' => 'per', 'button_text' => 'button_text',
                'button_url' => 'button_url', 'text' => '_inner',
            ],
            'has_children' => false,
        ],
        'countdown' => [
            'type' => 'countdown',
            'content_keys' => ['title' => 'title', 'date_time' => 'date_time'],
            'has_children' => false,
            'block_slug' => 'countdown_timer',
        ],
        'number_counter' => [
            'type' => 'number_counter',
            'content_keys' => ['title' => 'title', 'number' => 'number', 'percent_sign' => 'percent_sign'],
            'has_children' => false,
        ],
        'bar_counters' => [
            'type' => 'bar_counters',
            'content_keys' => [],
            'has_children' => true,
            'block_slug' => 'counters',
        ],
        'bar_counter' => [
            'type' => 'bar_counter',
            'content_keys' => ['percent' => 'percent', 'text' => '_inner'],
            'has_children' => false,
            'block_slug' => 'counter',
        ],
        'circle_counter' => [
            'type' => 'circle_counter',
            'content_keys' => ['title' => 'title', 'number' => 'number', 'percent_sign' => 'percent_sign'],
            'has_children' => false,
        ],
        'blog' => [
            'type' => 'blog',
            'content_keys' => ['posts_number' => 'posts_number', 'include_categories' => 'include_categories', 'meta_date' => 'meta_date'],
            'has_children' => false,
        ],
        'gallery' => [
            'type' => 'gallery',
            'content_keys' => ['gallery_ids' => 'gallery_ids', 'gallery_orderby' => 'gallery_orderby', 'posts_number' => 'posts_number', 'show_title_and_caption' => 'show_title_and_caption'],
            'has_children' => false,
        ],
        'contact_form' => [
            'type' => 'contact_form',
            'content_keys' => ['title' => 'title', 'email' => 'email', 'success_message' => 'success_message', 'submit_button_text' => 'submit_button_text'],
            'has_children' => true,
        ],
        'contact_field' => [
            'type' => 'contact_field',
            'content_keys' => ['field_id' => 'field_id', 'field_title' => 'field_title', 'field_type' => 'field_type', 'required_mark' => 'required_mark', 'conditional_logic' => 'conditional_logic'],
            'has_children' => false,
        ],
        'menu' => [
            'type' => 'menu',
            'content_keys' => ['menu_id' => 'menu_id', 'menu_style' => 'menu_style', 'submenu_direction' => 'submenu_direction'],
            'has_children' => false,
        ],
        'social_media_follow' => [
            'type' => 'social_media_follow',
            'content_keys' => [],
            'has_children' => true,
        ],
        'social_network' => [
            'type' => 'social_network',
            'content_keys' => ['social_network' => 'social_network', 'url' => 'url', 'content' => '_inner'],
            'has_children' => false,
            'block_slug' => 'social_media_follow_network',
        ],
        'audio' => [
            'type' => 'audio',
            'content_keys' => ['audio' => 'audio', 'title' => 'title', 'artist_name' => 'artist_name'],
            'has_children' => false,
        ],
        'fullwidth_header' => [
            'type' => 'fullwidth_header',
            'content_keys' => [
                'title' => 'title', 'subhead' => 'subhead', 'text' => '_inner',
                'button_one_text' => 'button_one_text', 'button_one_url' => 'button_one_url',
                'button_two_text' => 'button_two_text', 'button_two_url' => 'button_two_url',
            ],
            'has_children' => false,
        ],
        'login' => [
            'type' => 'login',
            'content_keys' => ['title' => 'title', 'current_page_redirect' => 'current_page_redirect'],
            'has_children' => false,
        ],
        'signup' => [
            'type' => 'signup',
            'content_keys' => ['title' => 'title', 'provider' => 'provider', 'button_text' => 'button_text', 'description' => 'description', 'success_message' => 'success_message'],
            'has_children' => false,
        ],
        'search' => [
            'type' => 'search',
            'content_keys' => ['placeholder' => 'placeholder', 'exclude_pages' => 'exclude_pages', 'exclude_posts' => 'exclude_posts'],
            'has_children' => false,
        ],
        'comments' => [
            'type' => 'comments',
            'content_keys' => [],
            'has_children' => false,
        ],
        'post_title' => [
            'type' => 'post_title',
            'content_keys' => ['title' => 'title', 'meta' => 'meta'],
            'has_children' => false,
        ],
    ];

    // ----------------------------------------------------------------
    // BuilderInterface
    // ----------------------------------------------------------------

    public function detect(): bool {
        $theme = wp_get_theme();
        return 'Divi' === $theme->get( 'Name' )
            || 'Divi' === $theme->get_template()
            || defined( 'ET_BUILDER_PLUGIN_VERSION' )
            || function_exists( 'et_pb_is_pagebuilder_used' )
            || class_exists( 'ET_Builder_Element' );
    }

    public function isBuilderUsed( int $postId ): bool {
        if ( 'on' === get_post_meta( $postId, '_et_pb_use_builder', true ) ) {
            return true;
        }
        $post = get_post( $postId );
        if ( ! $post ) {
            return false;
        }
        if ( $this->hasDivi5Blocks( $post->post_content ) ) {
            return true;
        }
        if ( preg_match( '/\[et_pb_/', $post->post_content ) ) {
            return true;
        }
        $alt = get_post_meta( $postId, '_et_pb_layout_content', true );
        if ( ! empty( $alt ) && is_string( $alt ) && preg_match( '/\[et_pb_/', $alt ) ) {
            return true;
        }
        return false;
    }

    public function getSlug(): string {
        return $this->isDivi5Runtime() ? 'divi5' : 'divi4';
    }

    public function read( int $postId ): array {
        $post = get_post( $postId );
        if ( ! $post ) {
            return [];
        }
        if ( $this->isDivi5Runtime() || $this->hasDivi5Blocks( $post->post_content ) ) {
            return $this->readDivi5( $post );
        }
        return $this->readDivi4( $postId, $post );
    }

    public function write( int $postId, array $elements ): bool|\WP_Error {
        $post = get_post( $postId );
        if ( ! $post ) {
            return new \WP_Error( 'wpcbridge_not_found', 'Post not found.' );
        }
        if ( $this->isDivi5Runtime() || $this->hasDivi5Blocks( $post->post_content ) ) {
            return $this->writeDivi5( $postId, $elements );
        }
        return $this->writeDivi4( $postId, $elements );
    }

    public function updateElement( int $postId, string $nativeId, array $patch ): bool|\WP_Error {
        $elements = $this->read( $postId );
        $found    = $this->patchInTree( $elements, $nativeId, $patch );
        if ( ! $found ) {
            // Leaving the caller with just the id it already sent is a dead end.
            // Return what the post actually contains so the patch can be re-aimed
            // in one step instead of guessing or re-reading blind.
            $available = [];
            $this->collectNativeIds( $elements, $available );

            // The ids go in the MESSAGE, not just the data: BridgeEndpoints::wpError()
            // returns only `code` and `message`, so anything parked in the error data
            // never reaches a REST caller.
            $shown = array_slice( $available, 0, 40 );
            $listing = empty( $shown )
                ? 'This post has no Divi elements.'
                : 'Available ids: ' . implode( ', ', $shown )
                    . ( count( $available ) > count( $shown ) ? sprintf( ' (+%d more)', count( $available ) - count( $shown ) ) : '' );

            // Deliberately no 'status' key. wpError() falls back to 400 for a
            // bare WP_Error, and that 400 is pinned behaviour
            // (BridgeEndpointsTest::testPatchingAnElementThatIsNotThereAnswersFourHundredNotFourOhFour).
            // Whether this condition should be a 404 is a real question, but it is
            // an API-contract change and does not belong in the id-stability fix.
            return new \WP_Error(
                'wpcbridge_not_found',
                "Divi element '{$nativeId}' not found on post {$postId}. "
                    . 'Element ids encode position in the tree, so they change when elements are '
                    . 'added, removed or reordered — re-read the post and patch against a current id. '
                    . $listing,
                [
                    'requested_id'    => $nativeId,
                    'available_ids'   => array_slice( $available, 0, 100 ),
                    'available_count' => count( $available ),
                ]
            );
        }
        return $this->write( $postId, $elements );
    }

    /**
     * Flatten every `_native_id` in the tree, depth-first, as "id (type)".
     */
    private function collectNativeIds( array $elements, array &$out ): void {
        foreach ( $elements as $el ) {
            if ( ! empty( $el['_native_id'] ) ) {
                $out[] = $el['_native_id'] . ' (' . ( $el['type'] ?? 'unknown' ) . ')';
            }
            if ( ! empty( $el['children'] ) && is_array( $el['children'] ) ) {
                $this->collectNativeIds( $el['children'], $out );
            }
        }
    }

    // ----------------------------------------------------------------
    // Divi 4 — read
    // ----------------------------------------------------------------

    private function readDivi4( int $postId, \WP_Post $post ): array {
        $content = $this->getDivi4Content( $postId, $post );
        if ( empty( $content ) ) {
            return [];
        }
        return $this->parseShortcodeTree( $content, 'divi4' );
    }

    private function getDivi4Content( int $postId, \WP_Post $post ): string {
        // Priority: post_content > _et_pb_page_layout > _et_pb_layout_content > _et_pb_page_content.
        if ( preg_match( '/\[et_pb_/', $post->post_content ) ) {
            return $post->post_content;
        }

        $layout = get_post_meta( $postId, '_et_pb_page_layout', true );
        if ( ! empty( $layout ) ) {
            $data = maybe_unserialize( $layout );
            if ( is_array( $data ) ) {
                return $this->arrayToShortcodes( $data );
            }
            if ( is_string( $data ) && preg_match( '/\[et_pb_/', $data ) ) {
                return $data;
            }
        }

        $layoutContent = get_post_meta( $postId, '_et_pb_layout_content', true );
        if ( ! empty( $layoutContent ) ) {
            $data = json_decode( $layoutContent, true );
            if ( is_array( $data ) ) {
                return $this->arrayToShortcodes( $data );
            }
            if ( is_string( $layoutContent ) && preg_match( '/\[et_pb_/', $layoutContent ) ) {
                return $layoutContent;
            }
        }

        $pageContent = get_post_meta( $postId, '_et_pb_page_content', true );
        if ( ! empty( $pageContent ) ) {
            $data = maybe_unserialize( $pageContent );
            if ( is_string( $data ) ) {
                return $data;
            }
        }

        return '';
    }

    /**
     * Parse Divi shortcodes at a given level.
     *
     * Uses a simple level-by-level strategy that matches the strict
     * Divi hierarchy: section > row > column > widget.
     *
     * Supports self-closing ([et_pb_image /]) and pair ([et_pb_text]...[/et_pb_text]) forms.
     */
    private function parseShortcodeTree( string $content, string $builderSlug, string $path = '' ): array {
        $elements = [];
        $offset   = 0;
        $len      = strlen( $content );
        $index    = 0;

        while ( $offset < $len ) {
            // Try to match a paired shortcode: [et_pb_TAG attrs]CONTENT[/et_pb_TAG]
            // or a self-closing shortcode: [et_pb_TAG attrs /] or [et_pb_TAG attrs]
            $pairedPattern = '/\[et_pb_([a-z_]+)((?:[^\[\]]|\[[^\[\]]*\])*?)\](.*?)\[\/et_pb_\1\]/s';
            $selfPattern   = '/\[et_pb_([a-z_]+)((?:[^\[\]]|\[[^\[\]]*\])*?)\/?\]/s';

            $foundPaired = preg_match( $pairedPattern, $content, $pMatch, PREG_OFFSET_CAPTURE, $offset );
            $foundSelf   = preg_match( $selfPattern, $content, $sMatch, PREG_OFFSET_CAPTURE, $offset );

            if ( ! $foundPaired && ! $foundSelf ) {
                break;
            }

            // Choose whichever appears first.
            $usePaired = $foundPaired && ( ! $foundSelf || $pMatch[0][1] <= $sMatch[0][1] );

            if ( $usePaired ) {
                $tag     = $pMatch[1][0];
                $attrs   = $this->parseShortcodeAttrs( $pMatch[2][0] );
                $inner   = $pMatch[3][0] ?? '';
                $matchAt = $pMatch[0][1];
                $matchLen = strlen( $pMatch[0][0] );
            } else {
                $tag     = $sMatch[1][0];
                $attrs   = $this->parseShortcodeAttrs( $sMatch[2][0] );
                $inner   = '';
                $matchAt = $sMatch[0][1];
                $matchLen = strlen( $sMatch[0][0] );
            }

            // Positional path, NOT a content hash.
            //
            // This used to be md5( $tag . $matchAt . $inner ), which could not
            // survive the read → patch round trip it is the contract for:
            //   - $matchAt is the byte offset in post_content, so editing ANY
            //     earlier element shifted every later element's id;
            //   - $inner is the element's own content, so patching an element
            //     changed its own id, breaking the second patch to it.
            // Either way the client's remembered id stopped resolving and the
            // bridge answered "Divi element '<id>' not found".
            //
            // A path like "divi_0_1_2" depends only on structure, so it holds
            // across content edits — the common case. It changes when elements
            // are inserted, removed or reordered, which is honest: the element
            // the caller addressed genuinely moved.
            $childPath = ( $path === '' ) ? (string) $index : $path . '_' . $index;
            $nativeId  = 'divi_' . $childPath;
            $el        = $this->diviShortcodeToWpc( $tag, $attrs, $inner, $nativeId, $builderSlug, $childPath );
            if ( $el !== null ) {
                $elements[] = $el;
            }

            $index++;
            $offset = $matchAt + $matchLen;
        }

        return $elements;
    }

    /**
     * Convert a parsed Divi shortcode to a WpcElement.
     *
     * NOTE: $tag is the portion AFTER "et_pb_" (e.g. "section", "text", "blurb")
     * because the regex captures et_pb_([a-z_]+).
     */
    private function diviShortcodeToWpc( string $tag, array $attrs, string $inner, string $nativeId, string $builderSlug, string $path = '' ): ?array {
        $base = [
            '_builder'   => $builderSlug,
            '_native_id' => $nativeId,
            'id'         => 'dv_' . substr( md5( $nativeId ), 0, 8 ),
            // Preserve ALL raw Divi shortcode attrs (background_color, padding, fonts, etc.)
            // so round-trip read → modify → write keeps all existing styling intact.
            'divi_attrs' => $attrs,
        ];

        $children = [];
        if ( ! empty( trim( $inner ) ) ) {
            // Thread the path down so a child's id encodes its position in the
            // whole tree, not just among its siblings.
            $children = $this->parseShortcodeTree( $inner, $builderSlug, $path );
        }

        switch ( $tag ) {
            case 'section':
                $sectionData = [ 'type' => 'section', 'children' => $children ];
                if ( isset( $attrs['specialty'] ) && $attrs['specialty'] === 'on' ) {
                    $sectionData['specialty'] = true;
                }
                if ( isset( $attrs['fullwidth'] ) && $attrs['fullwidth'] === 'on' ) {
                    $sectionData['fullwidth'] = true;
                }
                return array_merge( $base, $sectionData );

            case 'row':
                return array_merge( $base, [ 'type' => 'row', 'children' => $children ] );
            case 'row_inner':
                return array_merge( $base, [ 'type' => 'row', 'inner' => true, 'children' => $children ] );

            case 'column':
                return array_merge( $base, [ 'type' => 'column', 'children' => $children ] );
            case 'column_inner':
                return array_merge( $base, [ 'type' => 'column', 'inner' => true, 'children' => $children ] );

            case 'text':
                return array_merge( $base, [
                    'type'    => 'text',
                    'content' => [ 'text' => trim( $inner ) ],
                ] );

            case 'heading':
                return array_merge( $base, [
                    'type'    => 'heading',
                    'content' => [
                        'text'  => $attrs['title'] ?? trim( $inner ),
                        'level' => $attrs['level'] ?? 'h2',
                    ],
                ] );

            case 'image':
                return array_merge( $base, [
                    'type'    => 'image',
                    'content' => [
                        'src' => $attrs['src'] ?? $attrs['url'] ?? '',
                        'alt' => $attrs['alt_text'] ?? $attrs['alt'] ?? '',
                    ],
                ] );

            case 'button':
                return array_merge( $base, [
                    'type'    => 'button',
                    'content' => [
                        'label' => $attrs['button_text'] ?? '',
                        'url'   => $attrs['button_url'] ?? '',
                    ],
                ] );

            case 'code':
                return array_merge( $base, [
                    'type'    => 'html',
                    'content' => [ 'html' => trim( $inner ) ],
                ] );

            case 'video': {
                // Normalize video source to 'src', remove stale alternate keys from divi_attrs
                $videoSrc = $attrs['src'] ?? $attrs['youtube_url'] ?? $attrs['vimeo_url'] ?? '';
                if ( ! isset( $attrs['src'] ) && $videoSrc !== '' ) {
                    $base['divi_attrs']['src'] = $videoSrc;
                    unset( $base['divi_attrs']['youtube_url'], $base['divi_attrs']['vimeo_url'] );
                }
                return array_merge( $base, [
                    'type'    => 'video',
                    'content' => [ 'src' => $videoSrc ],
                ] );
            }

            case 'space':
            case 'spacer':
                return array_merge( $base, [ 'type' => 'spacer' ] );

            case 'divider':
                return array_merge( $base, [ 'type' => 'divider' ] );

            default:
                // WPOS widget modules: wpc_* tags → type "wpc_*" with attrs passthrough.
                // Works even when et_builder_ready hasn't fired (e.g. during REST API calls).
                if ( str_starts_with( $tag, 'wpc_' ) ) {
                    return array_merge( $base, [
                        'type'    => $tag,
                        'content' => [],
                    ] );
                }

                // Check MODULE_MAP + dynamicModuleMap for known Divi modules
                $map = self::MODULE_MAP[ $tag ] ?? self::$dynamicModuleMap[ $tag ] ?? null;
                if ( $map !== null ) {
                    $contentData = [];
                    foreach ( $map['content_keys'] as $wpcKey => $diviSource ) {
                        if ( $diviSource === '_inner' ) {
                            $contentData[ $wpcKey ] = trim( $inner );
                        } elseif ( isset( $attrs[ $diviSource ] ) ) {
                            $contentData[ $wpcKey ] = $attrs[ $diviSource ];
                        }
                    }
                    $result = array_merge( $base, [
                        'type'    => $map['type'],
                        'content' => $contentData,
                    ] );
                    if ( ! empty( $map['has_children'] ) && ! empty( $children ) ) {
                        $result['children'] = $children;
                    }
                    return $result;
                }
                // Truly unknown Divi module: pass through as html so Claude can see it.
                return array_merge( $base, [
                    'type'    => 'html',
                    'content' => [ 'html' => "<!-- divi module: {$tag} -->" . $inner ],
                ] );
        }
    }

    // ----------------------------------------------------------------
    // Divi 4 — write
    // ----------------------------------------------------------------

    private function writeDivi4( int $postId, array $elements ): bool|\WP_Error {
        // What is on the page now: its HTML bodies are kept byte for byte when
        // the new tree still carries them (see contentForWrite()).
        $post = get_post( $postId );
        $this->existingBodies = [];
        if ( $post instanceof \WP_Post ) {
            $existing = $this->getDivi4Content( $postId, $post );
            if ( $existing !== '' ) {
                $this->collectBodies( $this->parseShortcodeTree( $existing, 'divi4' ), $this->existingBodies );
            }
        }
        $this->shielded    = [];
        $this->shieldNonce = bin2hex( random_bytes( 8 ) );

        try {
            $shortcodes = $this->elementsToShortcodes( $elements );
            $content    = $this->contentForWrite( $shortcodes );
        } finally {
            $this->existingBodies = [];
            $this->shielded       = [];
        }
        if ( is_wp_error( $content ) ) {
            return $content;
        }

        // Save current content as fallback before overwriting
        $current = get_post_field( 'post_content', $postId );
        if ( ! empty( $current ) ) {
            // update_post_meta() unslashes its input, so it is given slashed text.
            update_post_meta( $postId, '_et_pb_old_content', wp_slash( $current ) );
        }

        $result = self::storeContent( $postId, $content );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        update_post_meta( $postId, '_et_pb_use_builder', 'on' );
        $this->clearDiviCache( $postId );
        return true;
    }

    private function elementsToShortcodes( array $elements ): string {
        $parts = [];
        foreach ( $elements as $el ) {
            $parts[] = $this->elementToShortcode( $el );
        }
        return implode( "\n", array_filter( $parts ) );
    }

    private function elementToShortcode( array $el ): string {
        $type      = $el['type'] ?? 'html';
        $content   = $el['content'] ?? [];
        $children  = $el['children'] ?? [];
        // divi_attrs carries all raw Divi shortcode attributes (background_color, padding,
        // text_font, module_alignment, custom_css_main_element, etc.). These are merged with
        // semantic attrs so that styling is preserved through full round-trip writes.
        $diviAttrs = $el['divi_attrs'] ?? [];

        switch ( $type ) {
            case 'section': {
                $inner       = $this->elementsToShortcodes( $children );
                $sectionAttrs = $diviAttrs;
                if ( ! empty( $el['specialty'] ) ) {
                    $sectionAttrs['specialty'] = 'on';
                }
                if ( ! empty( $el['fullwidth'] ) ) {
                    $sectionAttrs['fullwidth'] = 'on';
                }
                $attrStr = $this->attrsToString( $sectionAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_section{$attrStr}]\n{$inner}\n[/et_pb_section]";
            }

            case 'row': {
                $inner   = $this->elementsToShortcodes( $children );
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                $rowTag  = ! empty( $el['inner'] ) ? 'et_pb_row_inner' : 'et_pb_row';
                return "[{$rowTag}{$attrStr}]\n{$inner}\n[/{$rowTag}]";
            }

            case 'column': {
                $inner    = $this->elementsToShortcodes( $children );
                $colAttrs = array_merge( [ 'type' => '4_4' ], $diviAttrs );
                $attrStr  = $this->attrsToString( $colAttrs );
                $colTag   = ! empty( $el['inner'] ) ? 'et_pb_column_inner' : 'et_pb_column';
                return "[{$colTag} {$attrStr}]\n{$inner}\n[/{$colTag}]";
            }

            case 'container': {
                $inner = $this->elementsToShortcodes( $children );
                return "[et_pb_section]\n[et_pb_row]\n[et_pb_column type=\"4_4\"]\n{$inner}\n[/et_pb_column]\n[/et_pb_row]\n[/et_pb_section]";
            }

            case 'heading': {
                // divi_attrs first, semantic content wins (so patches take effect).
                $merged  = array_merge(
                    $diviAttrs,
                    [ 'title' => $content['text'] ?? '', 'level' => $content['level'] ?? 'h2' ]
                );
                $attrStr = $this->attrsToString( $merged );
                return "[et_pb_heading {$attrStr} /]";
            }

            case 'text': {
                $text    = $this->body( $content['text'] ?? '' );
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_text{$attrStr}]{$text}[/et_pb_text]";
            }

            case 'image': {
                $merged  = array_merge(
                    $diviAttrs,
                    [ 'src' => $content['src'] ?? '', 'alt_text' => $content['alt'] ?? '' ]
                );
                $attrStr = $this->attrsToString( $merged );
                return "[et_pb_image {$attrStr} /]";
            }

            case 'button': {
                $merged  = array_merge(
                    $diviAttrs,
                    [ 'button_text' => $content['label'] ?? '', 'button_url' => $content['url'] ?? '' ]
                );
                $attrStr = $this->attrsToString( $merged );
                return "[et_pb_button {$attrStr} /]";
            }

            case 'html': {
                $html    = $this->body( $content['html'] ?? '' );
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_code{$attrStr}]{$html}[/et_pb_code]";
            }

            case 'video': {
                $merged  = array_merge( $diviAttrs, [ 'src' => $content['src'] ?? '' ] );
                $attrStr = $this->attrsToString( $merged );
                return "[et_pb_video {$attrStr}][/et_pb_video]";
            }

            case 'spacer': {
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_spacer{$attrStr} /]";
            }

            case 'divider': {
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_divider{$attrStr} /]";
            }

            default: {
                // WPOS widget modules: wpc_* types → [et_pb_wpc_*] shortcode.
                // Works even when et_builder_ready hasn't fired (e.g. during REST API calls).
                // The type becomes the shortcode's tag: only a widget module's own spelling may.
                if ( preg_match( '/^wpc_[a-z0-9_]+$/', $type ) ) {
                    $attrStr = $this->attrsToString( $diviAttrs );
                    $attrStr = $attrStr ? ' ' . $attrStr : '';
                    return "[et_pb_{$type}{$attrStr} /]";
                }

                // Check MODULE_MAP + dynamicModuleMap for known mapped types
                $diviTag  = null;
                $mapEntry = null;
                foreach ( array_merge( self::MODULE_MAP, self::$dynamicModuleMap ) as $mapTag => $entry ) {
                    if ( $entry['type'] === $type ) {
                        $diviTag  = $mapTag;
                        $mapEntry = $entry;
                        break;
                    }
                }
                if ( $diviTag !== null && $mapEntry !== null ) {
                    $merged = $diviAttrs;
                    foreach ( $mapEntry['content_keys'] as $wpcKey => $diviSource ) {
                        if ( $diviSource !== '_inner' && isset( $content[ $wpcKey ] ) ) {
                            $merged[ $diviSource ] = $content[ $wpcKey ];
                        }
                    }
                    $attrStr = $this->attrsToString( $merged );
                    $attrStr = $attrStr ? ' ' . $attrStr : '';
                    $innerText = '';
                    foreach ( $mapEntry['content_keys'] as $wpcKey => $diviSource ) {
                        if ( $diviSource === '_inner' && isset( $content[ $wpcKey ] ) ) {
                            $innerText = $this->body( $content[ $wpcKey ] );
                            break;
                        }
                    }
                    if ( ! empty( $children ) ) {
                        $innerText = $this->elementsToShortcodes( $children );
                    }
                    if ( $mapEntry['is_paired'] ) {
                        return "[et_pb_{$diviTag}{$attrStr}]{$innerText}[/et_pb_{$diviTag}]";
                    }
                    return "[et_pb_{$diviTag}{$attrStr} /]";
                }
                // Truly unknown type: wrap content in et_pb_code so it's preserved
                $html    = $this->body( $content['html'] ?? $content['text'] ?? '' );
                $attrStr = $this->attrsToString( $diviAttrs );
                $attrStr = $attrStr ? ' ' . $attrStr : '';
                return "[et_pb_code{$attrStr}]{$html}[/et_pb_code]";
            }
        }
    }

    // ----------------------------------------------------------------
    // Divi 5 — read
    // ----------------------------------------------------------------

    private function readDivi5( \WP_Post $post ): array {
        $blocks = parse_blocks( $post->post_content );
        return $this->divi5BlocksToWpc( $blocks );
    }

    private function divi5BlocksToWpc( array $blocks ): array {
        $result = [];
        foreach ( $blocks as $block ) {
            $el = $this->divi5BlockToWpc( $block );
            if ( $el !== null ) {
                $result[] = $el;
            }
        }
        return $result;
    }

    private function divi5BlockToWpc( array $block ): ?array {
        $name    = $block['blockName'] ?? '';
        $attrs   = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];
        $inner   = trim( $block['innerHTML'] ?? '' );
        $children = ! empty( $block['innerBlocks'] )
            ? $this->divi5BlocksToWpc( $block['innerBlocks'] )
            : [];

        if ( strpos( $name, 'divi/' ) !== 0 ) {
            // Whitespace between blocks has no name; a named block with no HTML
            // (<!-- wp:latest-posts /-->, a synced pattern) is content all the same.
            if ( $name === '' && empty( $inner ) && empty( $children ) ) {
                return null;
            }
            return [
                'id'         => 'dv5_' . substr( md5( $name . $inner ), 0, 8 ),
                'type'       => 'html',
                'content'    => [ 'html' => serialize_block( $block ) ],
                '_builder'   => 'divi5',
                '_native_id' => $attrs['id'] ?? ( $name . '_' . md5( $inner ) ),
                // Written back as it was read (a core/html embed kept its script; it used to become divi/code).
                '_raw_block' => $block,
            ];
        }

        $slug    = substr( $name, strlen( 'divi/' ) );
        $nativeId = $attrs['id'] ?? ( $name . '_' . md5( $inner ) );
        // Mirror the Divi 4 read path: surface every raw attr in `divi_attrs`
        // so write-back is lossless. Type-specific cases below additionally
        // extract recognised keys into `content` for ergonomic editing.
        $base     = [
            'id'         => 'dv5_' . substr( md5( $nativeId ), 0, 8 ),
            '_builder'   => 'divi5',
            '_native_id' => $nativeId,
            '_raw_block' => $block,
            'divi_attrs' => $attrs,
        ];

        // WPOS widget block: divi/wpc-<safeName> → type "wpc_<safeName>"
        // (same naming the Divi 4 [et_pb_wpc_*] shortcode path uses, just with
        // hyphens instead of underscores per WP block-slug convention).
        if ( strncmp( $slug, 'wpc-', 4 ) === 0 ) {
            $widgetSafeName = str_replace( '-', '_', substr( $slug, 4 ) );
            return array_merge( $base, [
                'type'    => 'wpc_' . $widgetSafeName,
                'content' => [],
            ] );
        }

        // Native Divi 5 modules — read the same module families the Divi 4
        // MODULE_MAP covers. Content keys come straight off block attrs;
        // children are surfaced for paired-tree modules. Anything not handled
        // here falls through to the html escape hatch via the default branch.
        $mapped = self::DIVI5_MODULE_MAP[ $slug ] ?? null;
        if ( $mapped !== null ) {
            $contentData = [];
            foreach ( $mapped['content_keys'] as $wpcKey => $blockKey ) {
                if ( $blockKey === '_inner' ) {
                    $contentData[ $wpcKey ] = $inner;
                } elseif ( isset( $attrs[ $blockKey ] ) ) {
                    $contentData[ $wpcKey ] = $attrs[ $blockKey ];
                }
            }
            $result = array_merge( $base, [
                'type'    => $mapped['type'],
                'content' => $contentData,
            ] );
            if ( ! empty( $mapped['has_children'] ) && ! empty( $children ) ) {
                $result['children'] = $children;
            }
            return $result;
        }

        return match ( $slug ) {
            'section' => array_merge( $base, [ 'type' => 'section', 'children' => $children ] ),
            'row'     => array_merge( $base, [ 'type' => 'row', 'children' => $children ] ),
            'column'  => array_merge( $base, [ 'type' => 'column', 'children' => $children ] ),
            'text', 'body-text' => array_merge( $base, [
                'type'    => 'text',
                'content' => [ 'text' => $inner ],
            ] ),
            'heading' => array_merge( $base, [
                'type'    => 'heading',
                'content' => [ 'text' => trim( wp_strip_all_tags( $inner ) ), 'level' => $attrs['level'] ?? 'h2', '_raw_html' => $inner ],
            ] ),
            'image' => array_merge( $base, [
                'type'    => 'image',
                'content' => [ 'src' => $attrs['src'] ?? '', 'alt' => $attrs['alt'] ?? '' ],
            ] ),
            'button', 'cta' => array_merge( $base, [
                'type'    => 'button',
                'content' => [ 'label' => wp_strip_all_tags( $inner ), 'url' => $attrs['url'] ?? '' ],
            ] ),
            'code' => array_merge( $base, [
                'type'    => 'html',
                'content' => [ 'html' => $inner ],
            ] ),
            'video' => array_merge( $base, [
                'type'    => 'video',
                'content' => [ 'src' => $attrs['src'] ?? '' ],
            ] ),
            'space', 'spacer' => array_merge( $base, [ 'type' => 'spacer' ] ),
            'divider'         => array_merge( $base, [ 'type' => 'divider' ] ),
            default => array_merge( $base, [
                'type'    => 'html',
                'content' => [ 'html' => serialize_block( $block ) ],
            ] ),
        };
    }

    // ----------------------------------------------------------------
    // Divi 5 — write
    // ----------------------------------------------------------------

    private function writeDivi5( int $postId, array $elements ): bool|\WP_Error {
        // kses the HTML inside the blocks, not the serialised page: kses reads a
        // block's `<!-- wp:divi/x {json} -->` comment as HTML and rewrites the
        // JSON in it (`\u0026` becomes `\u0026amp;`, `\u003c...\u003e` is dropped),
        // which corrupts every attribute holding an `&` or a `<`, URLs included.
        // As on Divi 4 (contentForWrite()), HTML the page already holds is kept
        // as it is: a patch writes the whole page back.
        $existing      = [];
        $existingAttrs = [];
        $post          = get_post( $postId );
        if ( $post instanceof \WP_Post && function_exists( 'parse_blocks' ) ) {
            $parsed = parse_blocks( (string) $post->post_content );
            self::collectBlockHtml( $parsed, $existing );
            self::collectAttrStrings( $parsed, $existingAttrs );
        }
        $blocks  = $this->wpcToDivi5Blocks( $elements );
        $invalid = self::invalidBlockName( $blocks );
        if ( $invalid !== null ) {
            return new \WP_Error( 'wpcbridge_invalid_block_name', sprintf( 'Invalid block name "%s": nothing was written.', substr( $invalid, 0, 80 ) ) );
        }
        $blocks  = self::filterBlocks( $blocks, $existing, $existingAttrs );
        $content = wp_slash( serialize_blocks( $blocks ) );
        $result  = self::storeContent( $postId, $content );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $this->clearDiviCache( $postId );
        return true;
    }

    private function wpcToDivi5Blocks( array $elements ): array {
        return array_values( array_filter( array_map( [ $this, 'wpcToDivi5Block' ], $elements ) ) );
    }

    private function wpcToDivi5Block( array $el ): ?array {
        // A block read from the page is written back as it was read, with only
        // the `content` that differs from what reading it gives applied to it.
        // `content` is a lossy VIEW of the block (a heading's text without its
        // tag; an unlisted divi/* module's `html` is the whole serialised
        // block), and writing every view back re-made every block on the page
        // on every patch: the heading lost its tag, the module doubled its
        // delimiters each time, and the result was new HTML that the
        // existing-content check then filtered (#410 follow-up review). A
        // patch has already been applied to the block (patchInTree()), and a
        // request can never supply one (BridgeEndpoints strips `_raw_block`).
        if ( isset( $el['_raw_block'] ) && is_array( $el['_raw_block'] ) ) {
            $block   = $el['_raw_block'];
            $content = is_array( $el['content'] ?? null ) ? $el['content'] : [];
            $read    = $this->divi5BlockToWpc( $block )['content'] ?? [];
            foreach ( [ 'text', 'html' ] as $key ) {
                if ( isset( $content[ $key ] ) && is_string( $content[ $key ] ) && $content[ $key ] !== ( $read[ $key ] ?? null ) ) {
                    $block['innerHTML']    = $content[ $key ];
                    $block['innerContent'] = [ $content[ $key ] ];
                }
            }
            if ( isset( $el['divi_attrs'] ) && is_array( $el['divi_attrs'] ) ) {
                $block['attrs'] = array_merge( $block['attrs'] ?? [], $el['divi_attrs'] );
            }
            if ( ! empty( $el['children'] ) ) {
                $block['innerBlocks'] = $this->wpcToDivi5Blocks( $el['children'] );
            }
            return $block;
        }

        $type      = $el['type'] ?? 'html';
        $content   = $el['content'] ?? [];
        $children  = $el['children'] ?? [];
        // A core block reads as `html` holding the serialised block; written back
        // as it was read (a PUT of a GET), it is that block again, not a divi/code
        // wrapping it (whose kses pass stripped an admin's embed).
        if ( $type === 'html' && is_string( $content['html'] ?? null ) ) {
            $asBlock = self::singleSerialisedBlock( $content['html'] );
            if ( $asBlock !== null ) {
                return $asBlock;
            }
        }
        // divi_attrs carries every raw Divi block attribute (background_color,
        // padding, fonts, animation, hover states, responsive variants, …).
        // Pre-v2.1.239 these were silently dropped on Divi 5 writes — see the
        // hard-coded `attrs => []` in the previous version.
        $diviAttrs = is_array( $el['divi_attrs'] ?? null ) ? $el['divi_attrs'] : [];

        // WPOS widget modules: type "wpc_<safeName>" → divi/wpc-<safeName>
        // block. Block slugs are kebab-case per WP convention; the
        // DiviModuleRegistry registers each widget as both a [et_pb_wpc_*]
        // shortcode (Divi 4) and a divi/wpc-* block (Divi 5) so the same
        // widget renders natively on either page model.
        if ( strncmp( $type, 'wpc_', 4 ) === 0 ) {
            $widgetSafeName = substr( $type, 4 );
            $blockSlug = 'wpc-' . str_replace( '_', '-', $widgetSafeName );
            return [
                'blockName'    => 'divi/' . $blockSlug,
                'attrs'        => $diviAttrs,
                'innerHTML'    => '',
                'innerContent' => [],
                'innerBlocks'  => [],
            ];
        }

        // Native Divi 5 module families (DIVI5_MODULE_MAP) — round-trip the
        // same surface the Divi 4 MODULE_MAP covers. Content fields write
        // through to block attrs; `_inner` fields write through to innerHTML.
        $mapped = self::DIVI5_MODULE_MAP[ $type ] ?? null;
        if ( $mapped !== null ) {
            $merged = $diviAttrs;
            $innerHtml = '';
            foreach ( $mapped['content_keys'] as $wpcKey => $blockKey ) {
                if ( ! isset( $content[ $wpcKey ] ) ) {
                    continue;
                }
                if ( $blockKey === '_inner' ) {
                    $innerHtml = $content[ $wpcKey ];
                } else {
                    $merged[ $blockKey ] = $content[ $wpcKey ];
                }
            }
            $innerBlocks = ( ! empty( $mapped['has_children'] ) && ! empty( $children ) )
                ? $this->wpcToDivi5Blocks( $children )
                : [];
            return self::withInnerBlocks( [
                'blockName'    => 'divi/' . ( $mapped['block_slug'] ?? $type ),
                'attrs'        => $merged,
                'innerHTML'    => $innerHtml,
                'innerContent' => $innerHtml === '' ? [] : [ $innerHtml ],
            ], $innerBlocks );
        }

        return match ( $type ) {
            'section'   => self::withInnerBlocks( [ 'blockName' => 'divi/section', 'attrs' => $diviAttrs, 'innerHTML' => '', 'innerContent' => [] ], $this->wpcToDivi5Blocks( $children ) ),
            'row'       => self::withInnerBlocks( [ 'blockName' => 'divi/row',     'attrs' => $diviAttrs, 'innerHTML' => '', 'innerContent' => [] ], $this->wpcToDivi5Blocks( $children ) ),
            'column'    => self::withInnerBlocks( [ 'blockName' => 'divi/column',  'attrs' => $diviAttrs, 'innerHTML' => '', 'innerContent' => [] ], $this->wpcToDivi5Blocks( $children ) ),
            'heading'   => self::headingBlock( $diviAttrs, (string) ( $content['text'] ?? '' ), (string) ( $content['level'] ?? 'h2' ) ),
            'text'      => [ 'blockName' => 'divi/text',    'attrs' => $diviAttrs, 'innerHTML' => $content['text'] ?? '', 'innerContent' => [ $content['text'] ?? '' ], 'innerBlocks' => [] ],
            'image'     => [ 'blockName' => 'divi/image',   'attrs' => array_merge( $diviAttrs, [ 'src' => $content['src'] ?? '', 'alt' => $content['alt'] ?? '' ] ), 'innerHTML' => '', 'innerContent' => [], 'innerBlocks' => [] ],
            'button'    => [ 'blockName' => 'divi/button',  'attrs' => array_merge( $diviAttrs, [ 'url' => $content['url'] ?? '' ] ), 'innerHTML' => esc_html( $content['label'] ?? '' ), 'innerContent' => [ esc_html( $content['label'] ?? '' ) ], 'innerBlocks' => [] ],
            'video'     => [ 'blockName' => 'divi/video',   'attrs' => array_merge( $diviAttrs, [ 'src' => $content['src'] ?? '' ] ), 'innerHTML' => '', 'innerContent' => [], 'innerBlocks' => [] ],
            'spacer'    => [ 'blockName' => 'divi/space',   'attrs' => $diviAttrs, 'innerHTML' => '', 'innerContent' => [], 'innerBlocks' => [] ],
            'divider'   => [ 'blockName' => 'divi/divider', 'attrs' => $diviAttrs, 'innerHTML' => '', 'innerContent' => [], 'innerBlocks' => [] ],
            'html'      => [ 'blockName' => 'divi/code',    'attrs' => $diviAttrs, 'innerHTML' => $content['html'] ?? '', 'innerContent' => [ $content['html'] ?? '' ], 'innerBlocks' => [] ],
            default     => [ 'blockName' => 'divi/code',    'attrs' => $diviAttrs, 'innerHTML' => $content['html'] ?? '', 'innerContent' => [ $content['html'] ?? '' ], 'innerBlocks' => [] ],
        };
    }

    // ----------------------------------------------------------------
    // Page-level settings
    // ----------------------------------------------------------------

    /**
     * Read page-level Divi settings (layout, background, custom CSS, etc.)
     */
    public function getPageSettings(int $postId): array {
        $settings = [];

        // Core builder meta
        $settings['use_builder'] = get_post_meta($postId, '_et_pb_use_builder', true) ?: 'off';
        $settings['page_layout'] = get_post_meta($postId, '_et_pb_page_layout', true) ?: 'default';
        $settings['side_nav'] = get_post_meta($postId, '_et_pb_side_nav', true) ?: 'off';
        $settings['post_hide_nav'] = get_post_meta($postId, '_et_pb_post_hide_nav', true) ?: 'default';
        $settings['show_title'] = get_post_meta($postId, '_et_pb_show_title', true) ?: 'on';

        // Page template
        $template = get_page_template_slug($postId);
        $settings['page_template'] = $template ?: 'default';

        // Custom CSS
        $settings['custom_css'] = get_post_meta($postId, '_et_pb_custom_css', true) ?: '';

        // Page background
        $settings['page_background_color'] = get_post_meta($postId, '_et_pb_page_background_color', true) ?: '';

        // Divi layout settings stored as JSON
        $diviSettings = get_post_meta($postId, '_et_pb_builder_settings', true);
        if (!empty($diviSettings)) {
            $parsed = is_string($diviSettings) ? json_decode($diviSettings, true) : $diviSettings;
            if (is_array($parsed)) {
                $settings['builder_settings'] = $parsed;
            }
        }

        // Gutter width (1-4, default 3)
        $settings['gutter_width'] = get_post_meta($postId, '_et_pb_gutter_width', true) ?: '3';

        // Color palette override for this page
        $settings['color_palette'] = get_post_meta($postId, '_et_pb_color_palette', true) ?: '';

        // Section/row/module spacing defaults
        $settings['section_padding'] = get_post_meta($postId, '_et_pb_section_padding', true) ?: '';

        return $settings;
    }

    /**
     * Write page-level Divi settings.
     */
    public function setPageSettings(int $postId, array $settings): bool|\WP_Error {
        $post = get_post($postId);
        if (!$post) {
            return new \WP_Error('wpcbridge_not_found', 'Post not found.');
        }

        $metaMap = [
            'use_builder' => '_et_pb_use_builder',
            'page_layout' => '_et_pb_page_layout',
            'side_nav' => '_et_pb_side_nav',
            'post_hide_nav' => '_et_pb_post_hide_nav',
            'show_title' => '_et_pb_show_title',
            'custom_css' => '_et_pb_custom_css',
            'page_background_color' => '_et_pb_page_background_color',
            'gutter_width' => '_et_pb_gutter_width',
            'color_palette' => '_et_pb_color_palette',
            'section_padding' => '_et_pb_section_padding',
        ];

        foreach ($metaMap as $key => $metaKey) {
            if (array_key_exists($key, $settings)) {
                update_post_meta($postId, $metaKey, wp_slash(sanitize_text_field($settings[$key])));
            }
        }

        // Handle builder_settings as JSON
        if (isset($settings['builder_settings']) && is_array($settings['builder_settings'])) {
            // JSON is full of backslashes (\" \/ \uXXXX) that update_post_meta()
            // would strip from unslashed input, leaving invalid JSON behind.
            update_post_meta($postId, '_et_pb_builder_settings', wp_slash(wp_json_encode($settings['builder_settings'])));
        }

        // Handle page template separately
        if (isset($settings['page_template'])) {
            $template = $settings['page_template'] === 'default' ? '' : $settings['page_template'];
            update_post_meta($postId, '_wp_page_template', wp_slash($template));
        }

        $this->clearDiviCache($postId);
        return true;
    }

    // ----------------------------------------------------------------
    // Global Divi theme settings
    // ----------------------------------------------------------------

    /**
     * Read global Divi theme customizer settings.
     *
     * Returns an empty payload (with `divi_present: false`) on sites where
     * Divi isn't loaded — without this guard, calling et_get_option() bare
     * fatals as "Call to undefined function et_get_option()" on
     * Gutenberg-only / non-Divi sites the moment the MCP server probes
     * GET /wpcursor-bridge/v1/theme/styles.
     */
    public static function getGlobalStyles(): array {
        if (!\function_exists('et_get_option')) {
            return ['divi_present' => false];
        }

        $styles = ['divi_present' => true];

        // Color palette (8 default colors)
        $palette = et_get_option('color_palette', false);
        if ($palette) {
            $styles['color_palette'] = array_map('trim', explode('|', $palette));
        }

        // Typography
        $styles['body_font'] = et_get_option('body_font', 'Open Sans');
        $styles['body_font_size'] = et_get_option('body_font_size', '14');
        $styles['body_font_height'] = et_get_option('body_font_height', '1.7');
        $styles['header_font'] = et_get_option('header_font', 'Open Sans');
        $styles['header_font_size'] = et_get_option('header_font_size', '30');

        // Layout
        $styles['content_width'] = et_get_option('content_width', '1080');
        $styles['gutter_width'] = et_get_option('gutter_width', '3');
        $styles['use_sidebar'] = et_get_option('use_sidebar', 'yes');
        $styles['sidebar'] = et_get_option('sidebar', 'right');

        // Colors
        $styles['accent_color'] = et_get_option('accent_color', '#2ea3f2');
        $styles['primary_nav_bg'] = et_get_option('primary_nav_bg', '#ffffff');
        $styles['primary_nav_font_color'] = et_get_option('primary_nav_font_color', 'rgba(0,0,0,0.6)');
        $styles['primary_nav_font_color_active'] = et_get_option('primary_nav_font_color_active', '#2ea3f2');
        $styles['header_color'] = et_get_option('header_color', '#666666');
        $styles['body_text_color'] = et_get_option('body_text_color', '#666666');

        // Buttons
        $styles['all_buttons_font_size'] = et_get_option('all_buttons_font_size', '20');
        $styles['all_buttons_text_color'] = et_get_option('all_buttons_text_color', '#ffffff');
        $styles['all_buttons_bg_color'] = et_get_option('all_buttons_bg_color', 'rgba(0,0,0,0)');
        $styles['all_buttons_border_width'] = et_get_option('all_buttons_border_width', '2');
        $styles['all_buttons_border_color'] = et_get_option('all_buttons_border_color', '#ffffff');
        $styles['all_buttons_border_radius'] = et_get_option('all_buttons_border_radius', '3');
        $styles['all_buttons_font'] = et_get_option('all_buttons_font', 'Open Sans');
        $styles['all_buttons_icon'] = et_get_option('all_buttons_icon', '5');

        // Responsive
        $styles['tablet_header_font_size'] = et_get_option('tablet_header_font_size', '');
        $styles['phone_header_font_size'] = et_get_option('phone_header_font_size', '');
        $styles['tablet_body_font_size'] = et_get_option('tablet_body_font_size', '');
        $styles['phone_body_font_size'] = et_get_option('phone_body_font_size', '');

        // Footer
        $styles['footer_bg'] = et_get_option('footer_bg', '#222222');
        $styles['footer_columns'] = et_get_option('footer_columns', '4');
        $styles['show_footer_social_icons'] = et_get_option('show_footer_social_icons', 'on');

        return $styles;
    }

    // ----------------------------------------------------------------
    // Shared helpers
    // ----------------------------------------------------------------

    /**
     * post_content, ready for wp_update_post().
     *
     * Two things wp_update_post() would otherwise leave to chance:
     *
     * - kses. WordPress filters post_content only for a user without
     *   unfiltered_html, and the Bridge runs as either: an API-key call has no
     *   user (filtered), an administrator's nonce call does not (unfiltered),
     *   so the same write stored different markup depending on the door it
     *   came through. Filtering here makes every write go through the same
     *   `post` allowlist.
     *
     *   The allowlist applies to what the write brings, not to what the page
     *   already holds. A patch reads the whole page and writes it all back,
     *   and filtering all of it took every existing iframe, script and style
     *   off the page to change one heading (and left script bodies as visible
     *   text). So an HTML body the page already holds, byte for byte, stands
     *   behind a placeholder (see body()) while the page is filtered, and is
     *   put back after. Every new body is filtered on its own first, so it
     *   cannot leave an open tag that swallows a placeholder; the whole page is
     *   still filtered after, which covers anything reaching the markup some
     *   other way. A placeholder that does not survive refuses the write
     *   rather than drop content.
     * - slashes. wp_update_post() unslashes its input, so backslashes in the
     *   content (a code module's JS string, a Windows path, a CSS escape) were
     *   silently stripped from the page.
     */
    private function contentForWrite( string $content ): string|\WP_Error {
        $filtered = wp_kses_post( $content );

        foreach ( $this->shielded as $placeholder => $original ) {
            if ( substr_count( $filtered, $placeholder ) !== 1 ) {
                return new \WP_Error( 'wpcbridge_write_refused', 'The page could not be filtered without changing content it already holds; nothing was written.' );
            }
            $filtered = str_replace( $placeholder, $original, $filtered );
        }

        return wp_slash( $filtered );
    }

    /**
     * An HTML body for the Divi 4 markup: one the page already holds is
     * shielded from the page filter (see contentForWrite()); a new one is
     * filtered now.
     */
    private function body( $value ): string {
        $value = is_scalar( $value ) ? (string) $value : '';
        if ( $value === '' ) {
            return '';
        }
        if ( isset( $this->existingBodies[ $value ] ) ) {
            $placeholder = 'wpcbridgekeep' . $this->shieldNonce . 'n' . count( $this->shielded ) . 'x';
            $this->shielded[ $placeholder ] = $value;

            return $placeholder;
        }

        return wp_kses_post( $value );
    }

    /**
     * Every HTML body in the tree: the `content` keys elementToShortcode()
     * prints between a module's tags (never one it prints as an attribute).
     *
     * @param array<string,true> $out
     */
    private function collectBodies( array $elements, array &$out ): void {
        foreach ( $elements as $el ) {
            if ( ! is_array( $el ) ) {
                continue;
            }
            $content = is_array( $el['content'] ?? null ) ? $el['content'] : [];
            foreach ( $this->bodyKeys( (string) ( $el['type'] ?? 'html' ) ) as $key ) {
                if ( isset( $content[ $key ] ) && is_string( $content[ $key ] ) && $content[ $key ] !== '' ) {
                    $out[ $content[ $key ] ] = true;
                }
            }
            if ( ! empty( $el['children'] ) && is_array( $el['children'] ) ) {
                $this->collectBodies( $el['children'], $out );
            }
        }
    }

    /** The content keys of a $type element that elementToShortcode() prints as its body. */
    private function bodyKeys( string $type ): array {
        switch ( $type ) {
            case 'text':
                return [ 'text' ];
            case 'html':
                return [ 'html' ];
            case 'section': case 'row': case 'column': case 'container': case 'heading':
            case 'image': case 'button': case 'video': case 'spacer': case 'divider':
                return [];
        }
        if ( str_starts_with( $type, 'wpc_' ) ) {
            return [];
        }
        foreach ( array_merge( self::MODULE_MAP, self::$dynamicModuleMap ) as $entry ) {
            if ( $entry['type'] === $type ) {
                return array_keys( array_filter( $entry['content_keys'], static fn( $source ) => $source === '_inner' ) );
            }
        }

        return [ 'html', 'text' ]; // printed as an et_pb_code body
    }

    /**
     * wp_kses_post() over the HTML of every block (and its inner blocks),
     * leaving the block delimiters and their JSON attributes alone. Attribute
     * values are stored JSON-escaped (`<` as \u003c), so they are inert in
     * post_content. A chunk of HTML the page already holds ($existing) is left
     * as it is.
     *
     * @param array<string,true> $existing
     */
    private static function filterBlocks( array $blocks, array $existing = [], array $existingAttrs = [] ): array {
        $filter = static fn( string $html ): string => isset( $existing[ $html ] ) ? $html : wp_kses_post( $html );

        foreach ( $blocks as &$block ) {
            // Attribute values too: Divi 5 keeps module content in them
            // (content.innerContent.desktop.value, a blurb's title, …), and core's
            // block-attribute kses is detached for the write like the rest.
            if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
                $block['attrs'] = self::filterAttrs( $block['attrs'], $existingAttrs );
            }
            if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
                $block['innerHTML'] = $filter( $block['innerHTML'] );
            }
            if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
                foreach ( $block['innerContent'] as $i => $chunk ) {
                    if ( is_string( $chunk ) ) {
                        $block['innerContent'][ $i ] = $filter( $chunk );
                    }
                }
            }
            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
                $block['innerBlocks'] = self::filterBlocks( $block['innerBlocks'], $existing, $existingAttrs );
            }
        }
        unset( $block );

        return $blocks;
    }

    /**
     * $block with $innerBlocks placed: one null in innerContent per inner block,
     * which is where serialize_block() prints them. `[ null ]` printed only the
     * first child of a section, row or column written from elements.
     */
    private static function withInnerBlocks( array $block, array $innerBlocks ): array {
        $block['innerBlocks'] = $innerBlocks;
        foreach ( $innerBlocks as $unused ) {
            $block['innerContent'][] = null;
        }
        if ( $block['innerContent'] === [] ) {
            $block['innerContent'] = [ (string) $block['innerHTML'] ];
        }
        return $block;
    }

    /** A divi/heading block whose HTML keeps its heading tag, as a patch writes it. */
    private static function headingBlock( array $attrs, string $text, string $level ): array {
        $level = preg_match( '/^h[1-6]$/', $level ) ? $level : 'h2';
        $html  = "<{$level}>" . esc_html( $text ) . "</{$level}>";

        return [ 'blockName' => 'divi/heading', 'attrs' => array_merge( $attrs, [ 'level' => $level ] ), 'innerHTML' => $html, 'innerContent' => [ $html ], 'innerBlocks' => [] ];
    }

    /**
     * The block $html serialises, when it is exactly one named block (and
     * nothing else but whitespace), else null.
     */
    private static function singleSerialisedBlock( string $html ): ?array {
        if ( ! function_exists( 'parse_blocks' ) || strpos( ltrim( $html ), '<!-- wp:' ) !== 0 ) {
            return null;
        }
        $named = [];
        foreach ( parse_blocks( $html ) as $block ) {
            if ( ! empty( $block['blockName'] ) ) {
                $named[] = $block;
            } elseif ( trim( (string) ( $block['innerHTML'] ?? '' ) ) !== '' ) {
                return null;
            }
        }
        return count( $named ) === 1 ? $named[0] : null;
    }

    /**
     * The first block name (in the whole tree) that is not a well-formed
     * `namespace/name` (the characters parse_blocks() accepts), or null. serialize_blocks() prints the name into the
     * `<!-- wp:… -->` delimiter as it is, and the page is stored with core's
     * kses detached (storeContent()), so a name carrying `-->` and markup was
     * stored as live HTML (#410 follow-up review). Freeform chunks have no name.
     */
    private static function invalidBlockName( array $blocks ): ?string {
        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                return '(not a block)';
            }
            $name = $block['blockName'] ?? null;
            if ( $name !== null && ( ! is_string( $name ) || ! preg_match( '#^[a-z][a-z0-9_-]*/[a-z][a-z0-9_-]*$#', $name ) ) ) {
                return is_string( $name ) ? $name : gettype( $name );
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                $inner = is_array( $block['innerBlocks'] ) ? self::invalidBlockName( $block['innerBlocks'] ) : '(innerBlocks)';
                if ( $inner !== null ) {
                    return $inner;
                }
            }
        }
        return null;
    }

    /**
     * Every string in block attributes through the post allowlist, as core's
     * filter_block_kses_value() does for a user without unfiltered_html -
     * except a string the page's blocks already hold (see filterBlocks()).
     *
     * @param array<string,true> $existing
     */
    private static function filterAttrs( array $attrs, array $existing ): array {
        foreach ( $attrs as $key => $value ) {
            if ( is_array( $value ) ) {
                $attrs[ $key ] = self::filterAttrs( $value, $existing );
            } elseif ( is_string( $value ) && $value !== '' && ! isset( $existing[ $value ] ) ) {
                $attrs[ $key ] = wp_kses_post( $value );
            }
        }
        return $attrs;
    }

    /**
     * Every string in the attributes of parsed blocks.
     *
     * @param array<string,true> $out
     */
    private static function collectAttrStrings( array $blocks, array &$out ): void {
        $walk = static function ( $value ) use ( &$walk, &$out ): void {
            if ( is_array( $value ) ) {
                foreach ( $value as $item ) {
                    $walk( $item );
                }
            } elseif ( is_string( $value ) && $value !== '' ) {
                $out[ $value ] = true;
            }
        };
        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }
            $walk( $block['attrs'] ?? [] );
            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
                self::collectAttrStrings( $block['innerBlocks'], $out );
            }
        }
    }

    /**
     * Every innerHTML / innerContent chunk in parsed blocks.
     *
     * @param array<string,true> $out
     */
    private static function collectBlockHtml( array $blocks, array &$out ): void {
        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }
            if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) && $block['innerHTML'] !== '' ) {
                $out[ $block['innerHTML'] ] = true;
            }
            foreach ( (array) ( $block['innerContent'] ?? [] ) as $chunk ) {
                if ( is_string( $chunk ) && $chunk !== '' ) {
                    $out[ $chunk ] = true;
                }
            }
            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
                self::collectBlockHtml( $block['innerBlocks'], $out );
            }
        }
    }

    /**
     * Save already-filtered, already-slashed content. WordPress's own kses
     * filters are detached for the call: it would filter a caller without
     * unfiltered_html a second time, and for block markup that second pass is
     * the one that corrupts the attributes (see filterBlocks()).
     */
    private static function storeContent( int $postId, string $slashedContent ): int|\WP_Error {
        return \WPOS\BuilderBridge\Bridge\DuplicateManager::withoutKses(
            fn() => wp_update_post( [ 'ID' => $postId, 'post_content' => $slashedContent ], true )
        );
    }

    private function isDivi5Runtime(): bool {
        return function_exists( 'et_builder_d5_enabled' ) && et_builder_d5_enabled();
    }

    private function hasDivi5Blocks( string $content ): bool {
        return strpos( $content, '<!-- wp:divi/' ) !== false;
    }

    private function parseShortcodeAttrs( string $attrStr ): array {
        $attrs = [];
        // Match key="value" or key='value' or key=value — handles escaped quotes inside values.
        preg_match_all( '/(\w+)=(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|([^\s\]]*))/', $attrStr, $matches, PREG_SET_ORDER );
        foreach ( $matches as $m ) {
            $val = $m[2] !== '' ? $m[2] : ( $m[3] !== '' ? $m[3] : $m[4] );
            $attrs[ $m[1] ] = stripslashes( $val );
        }
        return $attrs;
    }

    private function attrsToString( array $attrs ): string {
        $parts = [];
        foreach ( $attrs as $k => $v ) {
            // The key is printed into the shortcode as it is: only a shortcode attribute name may.
            if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', (string) $k ) ) {
                continue;
            }
            $parts[] = $k . '="' . esc_attr( is_scalar( $v ) ? (string) $v : '' ) . '"';
        }
        return implode( ' ', $parts );
    }

    private function arrayToShortcodes( array $data ): string {
        // Simple recursive conversion for serialized Divi layout arrays.
        $parts = [];
        foreach ( $data as $item ) {
            if ( is_array( $item ) ) {
                $tag   = $item['type'] ?? 'et_pb_text';
                $attrs = $this->attrsToString( $item['attrs'] ?? [] );
                $inner = isset( $item['children'] ) ? $this->arrayToShortcodes( $item['children'] ) : ( $item['content'] ?? '' );
                $parts[] = "[{$tag} {$attrs}]{$inner}[/{$tag}]";
            }
        }
        return implode( "\n", $parts );
    }

    private function patchInTree( array &$elements, string $nativeId, array $patch ): bool {
        foreach ( $elements as &$el ) {
            if ( ( $el['_native_id'] ?? '' ) === $nativeId ) {
                // Determine if type is changing
                $typeChanged = isset( $patch['type'] ) && $patch['type'] !== ( $el['type'] ?? '' );

                if ( isset( $patch['content'] ) ) {
                    $el['content'] = array_merge( $el['content'] ?? [], $patch['content'] );
                }
                if ( isset( $patch['style'] ) ) {
                    $el['style'] = array_merge( $el['style'] ?? [], $patch['style'] );
                }
                if ( isset( $patch['divi_attrs'] ) ) {
                    // Merge so callers can add or override individual Divi shortcode attrs
                    // without replacing the entire set (e.g. just change background_color).
                    $el['divi_attrs'] = array_merge( $el['divi_attrs'] ?? [], $patch['divi_attrs'] );
                }
                if ( isset( $patch['type'] ) ) {
                    $el['type'] = $patch['type'];
                }

                // For Divi 5: merge patches into raw block instead of destroying it.
                if ( isset( $el['_raw_block'] ) ) {
                    if ( $typeChanged ) {
                        // Type changed: unset raw block so write() re-synthesizes from scratch.
                        unset( $el['_raw_block'] );
                    } else {
                        // Type unchanged: merge content/attrs into the raw block directly.
                        $content = $el['content'] ?? [];

                        // innerHTML/innerContent updates for text/html content
                        if ( isset( $content['text'] ) ) {
                            $text = $content['text'];
                            // For headings, re-wrap in the heading tag to preserve block structure
                            if ( ( $el['type'] ?? '' ) === 'heading' ) {
                                $level = $content['level'] ?? $el['_raw_block']['attrs']['level'] ?? 'h2';
                                $text  = "<{$level}>" . esc_html( $text ) . "</{$level}>";
                            }
                            $el['_raw_block']['innerHTML']    = $text;
                            $el['_raw_block']['innerContent'] = [ $text ];
                        }
                        if ( isset( $content['html'] ) ) {
                            // A core block's `html` view is the serialised block: an edit of that
                            // view is the block, not new inner HTML to nest inside it again.
                            $asBlock = self::singleSerialisedBlock( (string) $content['html'] );
                            if ( $asBlock !== null && strpos( (string) ( $el['_raw_block']['blockName'] ?? '' ), 'divi/' ) !== 0 ) {
                                $el['_raw_block'] = $asBlock;
                            } else {
                                $el['_raw_block']['innerHTML']    = $content['html'];
                                $el['_raw_block']['innerContent'] = [ $content['html'] ];
                            }
                        }

                        // Block attrs updates for content fields stored in attrs (src, alt, url, level, label)
                        $attrFields = [ 'src', 'alt', 'url', 'level' ];
                        foreach ( $attrFields as $field ) {
                            if ( isset( $content[ $field ] ) ) {
                                $el['_raw_block']['attrs'][ $field ] = $content[ $field ];
                            }
                        }
                        // label → innerHTML for buttons
                        if ( isset( $content['label'] ) ) {
                            $el['_raw_block']['innerHTML']    = esc_html( $content['label'] );
                            $el['_raw_block']['innerContent'] = [ esc_html( $content['label'] ) ];
                        }

                        // Merge divi_attrs into block attrs
                        if ( isset( $patch['divi_attrs'] ) ) {
                            $el['_raw_block']['attrs'] = array_merge(
                                $el['_raw_block']['attrs'] ?? [],
                                $patch['divi_attrs']
                            );
                        }

                        // The element's views now describe the patched block, so the write
                        // (wpcToDivi5Block()) does not take a stale view for an edit.
                        $reread = $this->divi5BlockToWpc( $el['_raw_block'] );
                        if ( is_array( $reread ) ) {
                            $el['content'] = $reread['content'] ?? [];
                        }
                    }
                }

                return true;
            }
            if ( ! empty( $el['children'] ) && $this->patchInTree( $el['children'], $nativeId, $patch ) ) {
                return true;
            }
        }
        return false;
    }

    // ----------------------------------------------------------------
    // Divi cache invalidation
    // ----------------------------------------------------------------

    /**
     * Clear Divi's CSS/asset cache after writing content so the new styles
     * render on the next page load without needing a manual Builder save.
     *
     * Divi builds per-post CSS from shortcode attrs and caches it aggressively.
     * Without this, an API write may succeed but the page still shows stale CSS
     * (old colours, no padding, wrong fonts) until the user opens the Builder.
     */
    private function clearDiviCache( int $postId ): void {
        // 1. Invalidate per-post dynamic asset meta — Divi regenerates CSS on next load.
        delete_post_meta( $postId, '_et_dynamic_assets_version' );
        delete_post_meta( $postId, '_et_dynamic_assets_modules_digest' );

        // 2. Use ET Core's built-in cache clear function (Divi 4.x / ET Core ≥ 3.x).
        if ( function_exists( 'et_core_clear_cache' ) ) {
            et_core_clear_cache();
        }

        // 3. Delete physical static CSS cache files for this post (Divi 4 file-based cache).
        $this->deleteStaticCacheFiles( $postId );

        // 4. Fire the action Divi uses to signal a builder save.
        do_action( 'et_pb_api_post_save', $postId );

        // 5. Clear Divi transient caches
        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_et_core_page_resource_%' OR option_name LIKE '_transient_timeout_et_core_page_resource_%'"
        );
        delete_transient( '_et_dynamic_assets_loading' );

        // 6. Flush persistent object cache if available
        if ( wp_using_ext_object_cache() ) {
            wp_cache_flush();
        }
    }

    private function deleteStaticCacheFiles( int $postId ): void {
        $uploadDir  = wp_upload_dir();
        $cacheRoots = [
            WP_CONTENT_DIR . '/et-cache/',
            WP_CONTENT_DIR . '/cache/et/',
            $uploadDir['basedir'] . '/et-cache/',
        ];

        foreach ( $cacheRoots as $root ) {
            // Per-post subdirectory (Divi 4.18+).
            $postDir = $root . $postId . '/';
            if ( is_dir( $postDir ) ) {
                foreach ( glob( $postDir . '*.css' ) ?: [] as $f ) {
                    wp_delete_file( $f );
                }
            }
            // Dynamic-asset files named with post ID prefix.
            foreach ( glob( $root . "dynamic-assets-{$postId}*.css" ) ?: [] as $f ) {
                wp_delete_file( $f );
            }
        }
    }
}
