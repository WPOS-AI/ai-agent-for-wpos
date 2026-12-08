<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * WooCommerce product finder for the agent.
 *
 * Always LIVE: price, sale and stock come from WooCommerce at the moment the
 * visitor asks, per variation, never from the search index (which only
 * refreshes when a product is saved, not when an order changes stock). That is
 * the "the bot recommended something I can't buy" failure this exists to
 * prevent.
 *
 * Read-only for visitors: it returns product facts and add-to-cart links; the
 * visitor's own browser does the adding, on the site, through WooCommerce.
 */
final class ProductFinder
{
    private const MAX_RESULTS = 5;

    public static function available(): bool
    {
        return function_exists('wc_get_product') && class_exists('\WC_Product');
    }

    /**
     * @param array{query?:string,max_price?:float|int|string,in_stock_only?:bool} $args
     */
    public static function search(array $args): array
    {
        if (!self::available()) {
            return ['ok' => true, 'shop' => false, 'products' => []];
        }
        $query = trim(wp_strip_all_tags((string) ($args['query'] ?? '')));
        if ($query === '' || mb_strlen($query) > 200) {
            return ['ok' => true, 'shop' => true, 'products' => []];
        }
        $maxPrice = isset($args['max_price']) && is_numeric($args['max_price']) ? (float) $args['max_price'] : null;
        $inStockOnly = !empty($args['in_stock_only']);

        $ids = self::matchingIds($query);
        $out = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!$product || $product->get_status() !== 'publish' || $product->get_catalog_visibility() === 'hidden') {
                continue;
            }
            $view = self::view($product);
            if ($inStockOnly && !$view['in_stock']) {
                continue;
            }
            if ($maxPrice !== null && $view['price'] !== null && $view['price'] > $maxPrice) {
                continue;
            }
            $out[] = $view;
            if (count($out) >= self::MAX_RESULTS) {
                break;
            }
        }
        return ['ok' => true, 'shop' => true, 'currency' => get_woocommerce_currency(), 'products' => $out];
    }

    /** Product ids for a query: WooCommerce's own search (title, content, SKU), variations folded into parents. */
    private static function matchingIds(string $query): array
    {
        if (!class_exists('\WC_Product_Data_Store_CPT')) {
            return [];
        }
        $store = new \WC_Product_Data_Store_CPT();
        $ids = $store->search_products($query, '', true, false, 30);
        // Natural questions ("do you sell a thermostat in black?") rarely match as a
        // phrase; fall back to the longest words.
        if (!array_filter($ids)) {
            $words = array_filter(preg_split('/\W+/u', mb_strtolower($query)), static fn($w) => mb_strlen($w) >= 4);
            usort($words, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            foreach (array_slice($words, 0, 3) as $word) {
                $ids = array_merge($ids, $store->search_products($word, '', true, false, 20));
            }
        }
        $parents = [];
        foreach (array_filter(array_map('intval', $ids)) as $id) {
            $parent = wp_get_post_parent_id($id);
            $parents[$parent ?: $id] = true;
        }
        return array_keys($parents);
    }

    private static function view(\WC_Product $p): array
    {
        $image = wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail');
        $view = [
            'id'          => $p->get_id(),
            'name'        => html_entity_decode($p->get_name(), ENT_QUOTES),
            'url'         => get_permalink($p->get_id()),
            'image'       => $image ?: null,
            'type'        => $p->get_type(),
            'price'       => $p->get_price() === '' ? null : (float) $p->get_price(),
            'price_text'  => trim(html_entity_decode(wp_strip_all_tags(wc_price((float) $p->get_price())), ENT_QUOTES)),
            'regular'     => $p->get_regular_price() === '' ? null : (float) $p->get_regular_price(),
            'regular_text'=> $p->get_regular_price() === '' ? null : trim(html_entity_decode(wp_strip_all_tags(wc_price((float) $p->get_regular_price())), ENT_QUOTES)),
            'on_sale'     => $p->is_on_sale(),
            'in_stock'    => $p->is_in_stock(),
            'stock_left'  => self::lowStock($p),
            'summary'     => mb_substr(trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($p->get_short_description() ?: $p->get_description()))), 0, 300),
            'add_to_cart' => null,
            'variations'  => [],
        ];

        if ($p->is_type('variable')) {
            $prices = [];
            foreach ($p->get_children() as $vid) {
                $v = wc_get_product($vid);
                if (!$v || $v->get_status() !== 'publish') {
                    continue;
                }
                $attrs = [];
                foreach ($v->get_variation_attributes() as $key => $value) {
                    $attrs[wc_attribute_label(str_replace('attribute_', '', $key), $p)] = $value;
                }
                $price = $v->get_price() === '' ? null : (float) $v->get_price();
                if ($price !== null) {
                    $prices[] = $price;
                }
                $view['variations'][] = [
                    'id'          => $vid,
                    'options'     => $attrs,
                    'price'       => $price,
                    'price_text'  => trim(html_entity_decode(wp_strip_all_tags(wc_price((float) $price)), ENT_QUOTES)),
                    'in_stock'    => $v->is_in_stock(),
                    'stock_left'  => self::lowStock($v),
                    'add_to_cart' => $v->is_in_stock() && $v->is_purchasable()
                        ? add_query_arg(array_merge(['add-to-cart' => $p->get_id(), 'variation_id' => $vid], $v->get_variation_attributes()), wc_get_cart_url())
                        : null,
                ];
            }
            if ($prices) {
                $min = min($prices);
                $max = max($prices);
                $view['price'] = $min;
                $view['price_text'] = $min === $max
                    ? trim(html_entity_decode(wp_strip_all_tags(wc_price($min)), ENT_QUOTES))
                    : trim(html_entity_decode(wp_strip_all_tags(wc_price($min) . ' – ' . wc_price($max)), ENT_QUOTES));
            }
        } elseif ($p->is_in_stock() && $p->is_purchasable() && $p->is_type('simple')) {
            $view['add_to_cart'] = add_query_arg('add-to-cart', $p->get_id(), wc_get_cart_url());
        }
        return $view;
    }

    /** Remaining stock when it is worth saying ("only 3 left"), else null. */
    private static function lowStock(\WC_Product $p): ?int
    {
        if (!$p->managing_stock()) {
            return null;
        }
        $qty = (int) $p->get_stock_quantity();
        return $qty > 0 && $qty <= 5 ? $qty : null;
    }
}
