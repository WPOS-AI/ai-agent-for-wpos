<?php
/**
 * WooCommerce Template Override — Conflict Detector
 *
 * @package WPOS
 */

namespace WPOS\WooCommerce;

defined('ABSPATH') || exit;

/**
 * Detects third-party page-builder / FSE systems that already hijack
 * WooCommerce templates on this site. Returned alongside our override
 * status so callers (Claude, an admin UI) can warn the user instead of
 * silently producing an override that won't fire.
 *
 * Conflict precedence in WooCommerce's template_include chain:
 *   1. Elementor Pro 'Theme Builder' (filter template_include, prio 11+)
 *   2. Divi Theme Builder              (filter template_include + body class)
 *   3. FSE block templates             (when theme is block-based + WC adds
 *                                      a matching wp_template post)
 *   4. WC's own wc_get_template flow   <-- where THIS feature interposes
 *
 * If any of 1–3 fire above WC's flow, our wc_get_template filter won't be
 * reached for that page at all. v1: detect + warn. v2: optionally inject a
 * shim higher in the chain (out of scope here).
 *
 * Results are memoized per-request — none of these probes is expensive but
 * the endpoints can call detectForTemplate() once per allowlisted row.
 */
class ConflictDetector {

    /**
     * Map WC template_name → Elementor Pro WC template_type meta values.
     * Multiple types can collide on one template (e.g. archive-product
     * is shadowed by both "wc-archive-products" and "product-archive").
     *
     * @var array<string,string[]>
     */
    private const ELEMENTOR_TYPE_MAP = [
        'single-product.php'           => ['single-product', 'product'],
        'content-product.php'          => ['single-product', 'product'],
        'content-single-product.php'   => ['single-product', 'product'],
        'archive-product.php'          => ['wc-archive-products', 'product-archive', 'archive'],
        'cart/cart.php'                => ['wc-cart'],
        'checkout/form-checkout.php'   => ['wc-checkout'],
        'checkout/thankyou.php'        => ['wc-thankyou'],
        'myaccount/dashboard.php'      => ['wc-account-dashboard'],
        'myaccount/my-account.php'     => ['wc-account-dashboard'],
    ];

    /**
     * Map WC template_name → FSE block template slug WC ships under the
     * "woocommerce/woocommerce" provider when the active theme is block-based.
     *
     * @var array<string,string>
     */
    private const FSE_SLUG_MAP = [
        'single-product.php'         => 'single-product',
        'content-product.php'        => 'single-product',
        'content-single-product.php' => 'single-product',
        'archive-product.php'        => 'archive-product',
        'cart/cart.php'              => 'page-cart',
        'checkout/form-checkout.php' => 'page-checkout',
        'checkout/thankyou.php'      => 'order-received',
    ];

    /**
     * Cache of Elementor template_type → post IDs found, populated lazily on
     * first probe in a request. null until probed.
     *
     * @var array<string,int[]>|null
     */
    private static ?array $elementorIndex = null;

    /**
     * Cache of "is Divi TB active with at least one layout".
     */
    private static ?bool $diviHasLayouts = null;

    /**
     * Cache of FSE template slugs the active block theme provides.
     *
     * @var array<int,string>|null
     */
    private static ?array $fseSlugs = null;

    /**
     * Find all conflicts for one WC template name.
     *
     * @param string $templateName e.g. "single-product.php".
     * @return array<int,array{source:string, template_name:string, note:string, source_id?:int}>
     */
    public function detectForTemplate(string $templateName): array {
        $conflicts = [];

        if (isset(self::ELEMENTOR_TYPE_MAP[$templateName])) {
            foreach ($this->probeElementor() as $type => $postIds) {
                if (!in_array($type, self::ELEMENTOR_TYPE_MAP[$templateName], true)) {
                    continue;
                }
                foreach ($postIds as $postId) {
                    $conflicts[] = [
                        'source'        => 'elementor-pro',
                        'template_name' => $templateName,
                        'source_id'     => $postId,
                        'note'          => sprintf(
                            'Elementor Pro has a "%s" template (post #%d) that hijacks WooCommerce\'s template chain '
                            . 'BEFORE wc_get_template. Your override will not render on this template until that '
                            . 'Elementor template is disabled or its display conditions are narrowed.',
                            $type,
                            $postId
                        ),
                    ];
                }
            }
        }

        if ($this->probeDivi()) {
            // Divi TB doesn't expose a fine-grained "template X is overridden" flag
            // through stable public API, so we surface one generic warning instead
            // of pretending to be precise.
            $conflicts[] = [
                'source'        => 'divi-theme-builder',
                'template_name' => $templateName,
                'note'          => 'Divi Theme Builder is active with at least one layout. If a TB layout '
                    . 'targets product/cart/checkout/account pages it will replace this template before WC\'s '
                    . 'own filter runs and your override will not fire. Check the Theme Builder dashboard for '
                    . 'a layout that includes this page.',
            ];
        }

        if (isset(self::FSE_SLUG_MAP[$templateName])) {
            $slug = self::FSE_SLUG_MAP[$templateName];
            if (in_array($slug, $this->probeFse(), true)) {
                $conflicts[] = [
                    'source'        => 'fse-block-template',
                    'template_name' => $templateName,
                    'note'          => sprintf(
                        'A block (FSE) template named "%s" is registered for this site. Block themes serve '
                        . 'block templates instead of PHP templates, so your override will not fire while the '
                        . 'active theme is block-based and this template is present.',
                        $slug
                    ),
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Lazy probe for Elementor Pro WC templates.
     * Returns map of template_type meta value → array of post IDs.
     *
     * @return array<string,int[]>
     */
    private function probeElementor(): array {
        if (self::$elementorIndex !== null) {
            return self::$elementorIndex;
        }
        self::$elementorIndex = [];

        // post_type_exists() is the cheapest way to bail when Elementor / EP
        // isn't installed without paying for a get_posts round trip.
        if (!post_type_exists('elementor_library')) {
            return self::$elementorIndex;
        }

        // Collect every type we care about in a single query.
        $allTypes = array_values(array_unique(
            array_merge(...array_values(self::ELEMENTOR_TYPE_MAP))
        ));

        $posts = get_posts([
            'post_type'      => 'elementor_library',
            'post_status'    => 'publish',
            'numberposts'    => 50, // pathological-case cap
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                [
                    'key'     => '_elementor_template_type',
                    'value'   => $allTypes,
                    'compare' => 'IN',
                ],
            ],
        ]);

        if (empty($posts)) {
            return self::$elementorIndex;
        }

        foreach ($posts as $postId) {
            $type = (string) get_post_meta($postId, '_elementor_template_type', true);
            if ($type === '') {
                continue;
            }
            self::$elementorIndex[$type] = self::$elementorIndex[$type] ?? [];
            self::$elementorIndex[$type][] = (int) $postId;
        }

        return self::$elementorIndex;
    }

    /**
     * Lazy probe for Divi Theme Builder.
     */
    private function probeDivi(): bool {
        if (self::$diviHasLayouts !== null) {
            return self::$diviHasLayouts;
        }

        // Divi TB requires either the Divi theme OR Divi Builder plugin.
        $hasDivi = defined('ET_BUILDER_THEME_VERSION') || defined('ET_BUILDER_PLUGIN_VERSION');
        if (!$hasDivi) {
            return self::$diviHasLayouts = false;
        }

        // Theme Builder layouts live as 'et_theme_builder' posts (Divi 4+).
        if (post_type_exists('et_theme_builder')) {
            $found = get_posts([
                'post_type'     => 'et_theme_builder',
                'post_status'   => 'publish',
                'numberposts'   => 1,
                'fields'        => 'ids',
                'no_found_rows' => true,
            ]);
            if (!empty($found)) {
                return self::$diviHasLayouts = true;
            }
        }

        // Older Divi versions used an option blob; check defensively.
        $optionVal = get_option('et_theme_builder_template_settings_v2');
        if (is_array($optionVal) && !empty($optionVal)) {
            return self::$diviHasLayouts = true;
        }

        return self::$diviHasLayouts = false;
    }

    /**
     * Lazy probe for FSE block templates that match the WC slugs we care
     * about. Returns the SLUG list (not full template objects).
     *
     * @return array<int,string>
     */
    private function probeFse(): array {
        if (self::$fseSlugs !== null) {
            return self::$fseSlugs;
        }
        self::$fseSlugs = [];

        // Only block themes serve block templates. wp_is_block_theme() was
        // added in WP 5.9; guard for safety on older WP.
        if (!function_exists('wp_is_block_theme') || !wp_is_block_theme()) {
            return self::$fseSlugs;
        }
        if (!function_exists('get_block_templates')) {
            return self::$fseSlugs;
        }

        $slugs = array_values(array_unique(self::FSE_SLUG_MAP));

        try {
            $templates = get_block_templates([
                'slug__in' => $slugs,
            ], 'wp_template');
        } catch (\Throwable $e) {
            return self::$fseSlugs;
        }

        foreach ($templates as $tpl) {
            if (isset($tpl->slug) && is_string($tpl->slug)) {
                self::$fseSlugs[] = $tpl->slug;
            }
        }

        self::$fseSlugs = array_values(array_unique(self::$fseSlugs));
        return self::$fseSlugs;
    }
}
