<?php
/**
 * The Twig context for a WooCommerce template override.
 *
 * WooCommerce hands templates live objects ($product, $cart, $order ...). The
 * Twig sandbox refuses every method and property of an object it has not been
 * told about, so `{{ product.get_name() }}` threw, the shim swallowed the
 * exception, and the product page rendered nothing at all (WOO-BLANK). Rather
 * than open the sandbox to WooCommerce's whole object model (get_data(),
 * get_meta(), ... reach private meta, and WC_Order reaches customer data), the
 * override sees a plain-data view of each object: scalars and arrays only, the
 * fields a storefront template needs, keyed by name (`product.name`,
 * `product.price_html`, `cart.count`). Any other object is dropped.
 *
 * @package WPOS
 */

namespace WPOS\WooCommerce;

defined('ABSPATH') || exit;

final class ContextBuilder {

    /** Recursion guard for objects that reference each other. */
    private const MAX_DEPTH = 4;

    /**
     * WC_Data keys never handed to a template. An order's data carries the
     * buyer's IP and user agent, the payment processor's transaction id, the
     * cart hash and the order key (which is itself the credential for the
     * order's "pay" and "view" links): none of it belongs in markup a theme
     * author writes, and an override on a shared page could print it to anyone.
     */
    private const HIDDEN_DATA_KEYS = [
        'meta_data', 'customer_ip_address', 'customer_user_agent', 'transaction_id',
        'cart_hash', 'order_key', 'created_via',
    ];

    /**
     * The context for an override of WooCommerce template $name.
     *
     * @param array<string,mixed> $args The variables WooCommerce extracted into the template scope.
     * @return array<string,mixed>
     */
    public static function build(array $args, string $name): array {
        $context = [];
        foreach ($args as $key => $value) {
            $context[$key] = self::plain($value);
        }

        // The cart, when the template did not receive one.
        if (!isset($context['cart']) && function_exists('WC')) {
            $wc = WC();
            if (is_object($wc) && isset($wc->cart) && is_object($wc->cart)) {
                $context['cart'] = self::plain($wc->cart);
            }
        }

        // The current product on a single-product / loop context: Twig users
        // expect `product` without any setup.
        if (!isset($context['product']) && function_exists('wc_get_product')) {
            global $post;
            if ($post && isset($post->ID)) {
                $product = wc_get_product($post->ID);
                if ($product) {
                    $context['product'] = self::plain($product);
                }
            }
        }

        // The template name, so a shared override can branch on it.
        $context['_wpos_wc_template'] = $name;

        return $context;
    }

    /**
     * A value as plain data: scalars and arrays of them.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plain($value, int $depth = 0) {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::plain($v, $depth + 1);
            }
            return $out;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('c');
        }
        if ($value instanceof \WC_Product) {
            return self::product($value, $depth);
        }
        if ($value instanceof \WC_Cart) {
            return self::cart($value);
        }
        if ($value instanceof \WC_Data) {
            return self::data($value, $depth);
        }

        // Any other object is not exposed. (A Stringable is: it prints as itself.)
        return $value instanceof \Stringable ? (string) $value : null;
    }

    /**
     * A WC_Data object's properties (orders, coupons, customers ...), without
     * its meta (which can hold private keys) or the keys in HIDDEN_DATA_KEYS.
     *
     * @return array<string,mixed>
     */
    private static function data(\WC_Data $object, int $depth): array {
        $data = $object->get_data();
        foreach (self::HIDDEN_DATA_KEYS as $hidden) {
            unset($data[$hidden]);
        }

        $out = self::plain($data, $depth + 1);
        $out['id'] = $object->get_id();

        return is_array($out) ? $out : ['id' => $object->get_id()];
    }

    /**
     * @return array<string,mixed>
     */
    private static function product(\WC_Product $product, int $depth): array {
        $out = self::data($product, $depth);

        $imageId = (int) $product->get_image_id();
        $image = $imageId ? wp_get_attachment_image_url($imageId, 'woocommerce_single') : '';
        if (!$image && function_exists('wc_placeholder_img_src')) {
            $image = wc_placeholder_img_src('woocommerce_single');
        }

        $categories = [];
        foreach ((array) $product->get_category_ids() as $termId) {
            $term = get_term((int) $termId, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $link = get_term_link($term);
                $categories[] = [
                    'id'   => (int) $term->term_id,
                    'name' => $term->name,
                    'slug' => $term->slug,
                    'url'  => is_wp_error($link) ? '' : $link,
                ];
            }
        }

        $gallery = [];
        foreach ((array) $product->get_gallery_image_ids() as $galleryId) {
            $url = wp_get_attachment_image_url((int) $galleryId, 'woocommerce_single');
            if ($url) {
                $gallery[] = $url;
            }
        }

        return array_merge($out, [
            'permalink'         => get_permalink($product->get_id()),
            'price_html'        => self::markup($product->get_price_html()),
            'on_sale'           => (bool) $product->is_on_sale(),
            'in_stock'          => (bool) $product->is_in_stock(),
            'purchasable'       => (bool) $product->is_purchasable(),
            'type'              => $product->get_type(),
            'image_url'         => (string) $image,
            'gallery_urls'      => $gallery,
            'categories'        => $categories,
            'rating'            => (float) $product->get_average_rating(),
            'review_count'      => (int) $product->get_review_count(),
            'add_to_cart_url'   => $product->add_to_cart_url(),
            'add_to_cart_text'  => $product->add_to_cart_text(),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function cart(\WC_Cart $cart): array {
        $items = [];
        foreach ((array) $cart->get_cart() as $key => $item) {
            $product = $item['data'] ?? null;
            $items[] = [
                'key'        => (string) $key,
                'product_id' => (int) ($item['product_id'] ?? 0),
                'quantity'   => (int) ($item['quantity'] ?? 0),
                'name'       => $product instanceof \WC_Product ? $product->get_name() : '',
                'permalink'  => $product instanceof \WC_Product ? get_permalink($product->get_id()) : '',
                'price_html' => $product instanceof \WC_Product ? self::markup($product->get_price_html()) : '',
                'line_total' => (float) ($item['line_total'] ?? 0),
            ];
        }

        return [
            'is_empty'     => (bool) $cart->is_empty(),
            'count'        => (int) $cart->get_cart_contents_count(),
            'items'        => $items,
            'subtotal'     => self::markup($cart->get_cart_subtotal()),
            'total'        => self::markup($cart->get_cart_total()),
            'cart_url'     => function_exists('wc_get_cart_url') ? wc_get_cart_url() : '',
            'checkout_url' => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '',
        ];
    }

    /**
     * WooCommerce's own price/total markup, printed as markup: output is
     * escaped automatically, which showed `<span class="woocommerce-Price-amount">`
     * as text. Sanitised with the post allowlist plus <bdi>, which WooCommerce
     * wraps amounts in. Without kses (not WordPress) it stays a string, which
     * is escaped where it is printed.
     *
     * @return \Twig\Markup|string
     */
    private static function markup($html) {
        $html = is_string($html) ? $html : '';
        if (!function_exists('wp_kses') || !function_exists('wp_kses_allowed_html')) {
            return $html;
        }
        $allowed = wp_kses_allowed_html('post');
        $allowed['bdi'] = [];

        return new \Twig\Markup(wp_kses($html, $allowed), 'UTF-8');
    }
}
