<?php
/**
 * The plugins WPOS knows how to switch on.
 *
 * From a source scan of 368 WordPress.org plugins (the 300 most popular plus
 * builders, forms, SEO, commerce and automation) on 2026-09-18: 55 register
 * abilities, 39 of them as soon as they are active, and 16 only behind a
 * gate of their own. Those gates are what this file encodes: a filter that
 * defaults to false, an option nobody surfaces, an experiment, a missing API
 * key. Everything not listed here is handled by the dormant scan and by
 * rules (see Attribution and Rules): WPOS can research a plugin it has never
 * seen and open it the same way.
 *
 * When a plugin changes its gate, fix the entry and its version note. The
 * gate sentence is shown to the owner verbatim.
 *
 * @package WPOS\Abilities\Providers
 */

namespace WPOS\Abilities\Providers;

defined('ABSPATH') || exit;

final class KnownProviders
{
    /** @var array<string,Provider>|null */
    private static ?array $all = null;

    /** @return array<string,Provider> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $list = [
            // ---------------------------------------------------- filters
            new Provider(
                'acf',
                'Advanced Custom Fields',
                ['advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php'],
                ['acf'],
                'ACF registers abilities only when its code-level "enable_acf_ai" setting is on; there is no admin toggle. Field groups, post types and taxonomies also need their own "Allow AI Access" box ticked to appear in the data abilities.',
                'https://www.advancedcustomfields.com/resources/',
                static fn (): ?bool => function_exists('acf_get_setting') ? !acf_get_setting('enable_acf_ai') : null,
                static function (): void {
                    add_filter('acf/settings/enable_acf_ai', '__return_true');
                },
                null,
                'Verified on ACF 6.8.10.'
            ),
            new Provider(
                'jetpack',
                'Jetpack',
                ['jetpack/jetpack.php', 'jetpack-boost/jetpack-boost.php', 'jetpack-search/jetpack-search.php', 'jetpack-backup/jetpack-backup.php'],
                ['jetpack'],
                'Jetpack ships abilities (stats, forms, backup, Boost) behind the "jetpack_wp_abilities_enabled" rollout filter, which defaults to false.',
                null,
                static fn (): ?bool => !apply_filters('jetpack_wp_abilities_enabled', false),
                static function (): void {
                    add_filter('jetpack_wp_abilities_enabled', '__return_true');
                },
                null,
                'Verified on Jetpack 16.2 and Jetpack Boost.'
            ),
            new Provider(
                'woocommerce-paypal-payments',
                'WooCommerce PayPal Payments',
                ['woocommerce-paypal-payments/woocommerce-paypal-payments.php'],
                [],
                'PayPal Payments adds its abilities to WooCommerce only when the "woocommerce_paypal_payments_abilities_enabled" filter returns true (default false).',
                null,
                static fn (): ?bool => !apply_filters('woocommerce_paypal_payments_abilities_enabled', false),
                static function (): void {
                    add_filter('woocommerce_paypal_payments_abilities_enabled', '__return_true');
                },
                null,
                'Verified on 4.1.3. Read-only abilities.'
            ),

            // ---------------------------------------------------- options
            self::optionProvider(
                'woocommerce-gateway-stripe',
                'WooCommerce Stripe Gateway',
                ['woocommerce-gateway-stripe/woocommerce-gateway-stripe.php'],
                'Stripe\'s abilities sit behind its "_wcstripe_feature_abilities" feature flag, off by default.',
                '_wcstripe_feature_abilities',
                [],
                'yes',
                'no',
                'Verified on 11.0.0. Read-only abilities.'
            ),
            self::optionProvider(
                'ultimate-addons-for-elementor',
                'Ultimate Addons for Elementor',
                ['header-footer-elementor/header-footer-elementor.php', 'ultimate-elementor/ultimate-elementor.php'],
                'UAE registers its abilities only when "Enable abilities" is on in its MCP settings (option uae_mcp_settings).',
                'uae_mcp_settings',
                ['enable_abilities'],
                true,
                false,
                'Verified on 1.0.24.'
            ),
            new Provider(
                'premium-addons-for-elementor',
                'Premium Addons for Elementor',
                ['premium-addons-for-elementor/premium-addons-for-elementor.php'],
                [],
                'Premium Addons treats "AI abilities" as an opt-in element in its element settings (option pa_save_settings, key premium-ai-abilities).',
                null,
                static function (): ?bool {
                    $saved = get_option('pa_save_settings', null);
                    return is_array($saved) ? empty($saved['premium-ai-abilities']) : true;
                },
                null,
                static function (bool $enable): ?\WP_Error {
                    $saved = get_option('pa_save_settings', null);
                    if (!is_array($saved)) {
                        // No saved settings yet: start from the plugin's own view so
                        // writing one key does not switch every widget off.
                        $helper = '\PremiumAddons\Admin\Includes\Admin_Helper';
                        $saved = class_exists($helper) && method_exists($helper, 'get_enabled_elements')
                            ? (array) $helper::get_enabled_elements()
                            : [];
                    }
                    $saved['premium-ai-abilities'] = $enable ? 1 : 0;
                    update_option('pa_save_settings', $saved);
                    wp_cache_delete('pa_elements', 'premium_addons');
                    return null;
                },
                'Verified on the 2026-09 release.'
            ),
            self::optionProvider(
                'fluentform',
                'Fluent Forms',
                ['fluentform/fluentform.php'],
                'Fluent Forms registers abilities only when MCP is enabled in its settings (option _fluentform_mcp_settings, enabled = yes). Writes still ask for a dry-run confirmation.',
                '_fluentform_mcp_settings',
                ['enabled'],
                'yes',
                'no',
                'Verified on 6.2.14.'
            ),
            self::optionProvider(
                'speedycache',
                'SpeedyCache',
                ['speedycache/speedycache.php'],
                'SpeedyCache registers abilities only when "AI abilities" is enabled in its options (speedycache_options → ai_abilities → enabled).',
                'speedycache_options',
                ['ai_abilities', 'enabled'],
                true,
                false
            ),
            self::optionProvider(
                'gosmtp',
                'GoSMTP',
                ['gosmtp/gosmtp.php'],
                'GoSMTP registers abilities only when "AI abilities" is enabled in its options (gosmtp_options → ai_abilities → enabled).',
                'gosmtp_options',
                ['ai_abilities', 'enabled'],
                true,
                false
            ),
            self::optionProvider(
                'burst-statistics',
                'Burst Statistics',
                ['burst-statistics/burst.php', 'burst-pro/burst-pro.php'],
                'Burst registers its read-only analytics abilities only when "Enable Abilities API" is on in its settings (burst_options_settings → enable_abilities_api).',
                'burst_options_settings',
                ['enable_abilities_api'],
                true,
                false
            ),
            self::optionProvider(
                'siteseo',
                'SiteSEO',
                ['siteseo/siteseo.php'],
                'SiteSEO registers abilities only when its "Abilities" feature toggle is on (option siteseo_toggle → toggle-abilities).',
                'siteseo_toggle',
                ['toggle-abilities'],
                '1',
                '0'
            ),
            self::optionProvider(
                'surerank',
                'SureRank',
                ['surerank/surerank.php'],
                'SureRank gates its abilities on "Enable MCP" in its settings (surerank_settings → enable_mcp).',
                'surerank_settings',
                ['enable_mcp'],
                true,
                false
            ),
            self::optionProvider(
                'simple-history',
                'Simple History',
                ['simple-history/index.php'],
                'Simple History ships abilities as an experimental feature (option simple_history_experimental_features_enabled). Enabling it turns on its other experimental features too.',
                'simple_history_experimental_features_enabled',
                [],
                1,
                0
            ),
            new Provider(
                'surecart',
                'SureCart',
                ['surecart/surecart.php'],
                [],
                'SureCart registers abilities unless "MCP abilities" is switched off (option surecart_mcp_abilities_enabled, on by default). Editing abilities have a second switch, surecart_mcp_edit_enabled.',
                null,
                static fn (): ?bool => !get_option('surecart_mcp_abilities_enabled', true),
                null,
                static function (bool $enable): ?\WP_Error {
                    update_option('surecart_mcp_abilities_enabled', $enable);
                    return null;
                }
            ),

            // ------------------------------------------------ experiments
            // WPOS reaches Elementor 4.3+'s abilities in the MCP module's own
            // registry (Introspect\ElementorRegistry), so Elementor's "Elementor
            // MCP" setting is neither required nor touched here: switching it on
            // would also start Elementor's own MCP server (/elementor/mcp,
            // application passwords), surface WPOS does not need. The one blocker
            // left is the Atomic Editor, which gates the V4 abilities
            // (modules/mcp/utils/mcp-v4-gate.php:42-48, Elementor 4.3.5). Opening
            // that gate stays what it was: the owner's explicit choice on the
            // Abilities page, never automatic.
            new Provider(
                'elementor',
                'Elementor',
                ['elementor/elementor.php'],
                ['elementor'],
                'Elementor 4.3+ abilities are available through WPOS\'s elementor_* tools as soon as Elementor is active; Elementor\'s own "Elementor MCP" setting is not needed. The 17 V4 ones (build-composition, manage-elements, classes, variables, components) refuse until the Atomic Editor is on (Elementor → Settings → Atomic Editor).',
                'https://github.com/orgs/elementor/discussions/37152',
                static function (): ?bool {
                    if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->experiments)) {
                        return null;
                    }
                    return !\Elementor\Plugin::$instance->experiments->is_feature_active('e_atomic_elements');
                },
                null,
                static function (bool $enable): ?\WP_Error {
                    update_option('elementor_experiment-e_atomic_elements', $enable ? 'active' : 'inactive');
                    return null;
                },
                'Verified on 4.3.5. Takes effect on the next request.'
            ),

            // ------------------------------------------ not ours to open
            new Provider(
                'akismet',
                'Akismet',
                ['akismet/akismet.php'],
                ['akismet'],
                'Akismet registers abilities once an API key is connected. Connect Akismet in its own settings; WPOS cannot supply a key.',
                'https://akismet.com/',
                static fn (): ?bool => class_exists('\Akismet') && method_exists('\Akismet', 'get_api_key') ? !\Akismet::get_api_key() : null
            ),
            new Provider(
                'wordpress-seo',
                'Yoast SEO',
                ['wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php'],
                ['yoast'],
                'Yoast registers abilities when indexables are enabled (they are off on non-production environments unless Yoast is told otherwise).',
                null,
                static function (): ?bool {
                    if (!function_exists('YoastSEO')) {
                        return null;
                    }
                    try {
                        return !YoastSEO()->helpers->indexable->should_index_indexables();
                    } catch (\Throwable $e) {
                        return null;
                    }
                },
                static function (): void {
                    add_filter('Yoast\WP\SEO\should_index_indexables', '__return_true');
                },
                null,
                'Verified on 28.5.'
            ),
        ];

        $out = [];
        foreach ($list as $provider) {
            $out[$provider->id] = $provider;
        }

        /**
         * Filters the known ability providers. Add a Provider to teach WPOS a
         * plugin's gate without shipping a release.
         *
         * @param array<string,Provider> $providers
         */
        $filtered = apply_filters('wpos_ability_providers', $out);

        return self::$all = is_array($filtered) ? array_filter($filtered, static fn ($p): bool => $p instanceof Provider) : $out;
    }

    public static function get(string $id): ?Provider
    {
        return self::all()[$id] ?? null;
    }

    /** The provider that ships a plugin file, if any. */
    public static function forPluginFile(string $file): ?Provider
    {
        foreach (self::all() as $provider) {
            if (in_array($file, $provider->pluginFiles, true)) {
                return $provider;
            }
        }

        return null;
    }

    public static function forget(): void
    {
        self::$all = null;
    }

    /**
     * A provider whose gate is one value inside one option.
     *
     * @param list<string> $pluginFiles
     * @param list<string> $path Keys into the option's array; [] when the option is the flag itself.
     * @param mixed $on
     * @param mixed $off
     */
    private static function optionProvider(string $id, string $label, array $pluginFiles, string $gate, string $option, array $path, $on, $off, string $note = ''): Provider
    {
        $read = static function () use ($option, $path) {
            $value = get_option($option, null);
            foreach ($path as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    return null;
                }
                $value = $value[$key];
            }
            return $value;
        };

        return new Provider(
            $id,
            $label,
            $pluginFiles,
            [],
            $gate,
            null,
            static function () use ($read, $on): ?bool {
                $value = $read();
                // Loose on purpose: plugins store 'yes', '1', 1 and true for the same thing.
                return !($value == $on && $value !== null && $value !== false && $value !== '' && $value !== 'no' && $value !== '0'); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
            },
            null,
            static function (bool $enable) use ($option, $path, $on, $off): ?\WP_Error {
                $target = $enable ? $on : $off;
                if ($path === []) {
                    update_option($option, $target);
                    return null;
                }
                $root = get_option($option, []);
                $root = is_array($root) ? $root : [];
                $ref = &$root;
                foreach ($path as $i => $key) {
                    if ($i === count($path) - 1) {
                        $ref[$key] = $target;
                    } else {
                        if (!isset($ref[$key]) || !is_array($ref[$key])) {
                            $ref[$key] = [];
                        }
                        $ref = &$ref[$key];
                    }
                }
                unset($ref);
                update_option($option, $root);
                return null;
            },
            $note
        );
    }
}
