<?php
/**
 * Keeps the admin URLs from before the WPOS rename working.
 *
 * The admin pages moved from `wpcursor-*` slugs to `wpos*` slugs. Links to the
 * old URLs live on outside the plugin: the WPOS backend and its emails link to
 * `admin.php?page=wpcursor-ewb` and `?page=wpcursor-settings`, and site owners
 * have them bookmarked. A request for an old slug is sent to the new one, with
 * every other query argument kept.
 *
 * It runs on `admin_menu` at priority 0: wp-admin/menu.php fires that hook and
 * only afterwards refuses a page slug nobody registered, so this is the last
 * point at which the old URL can still be answered with a redirect.
 *
 * @package WPOS\Admin
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

final class LegacySlugRedirect
{
    /**
     * Old admin page slug => new slug. The keys are the pre-rename slugs
     * (old-name aliases, kept only so old links still resolve).
     */
    public const SLUGS = [
        'wpcursor-ewb'          => 'wpos',
        'wpcursor-ewb-snippets' => 'wpos-snippets',
        'wpcursor-chat'         => 'wpos-chat',
        'wpcursor-settings'     => 'wpos-settings',
        'wpcursor-widgets'      => 'wpos-widgets',
        'wpcursor-widget-new'   => 'wpos-widget-new',
        'wpcursor-widget-edit'  => 'wpos-widget-edit',
        'wpcursor-snippets'     => 'wpos-snippets',
        'wpcursor-snippet-runs' => 'wpos-snippet-runs',
        'wpcursor-snippet-edit' => 'wpos-snippet-edit',
        'wpcursor-snippet-new'  => 'wpos-snippet-new',
        'wpcursor-file-editor'  => 'wpos-file-editor',
        'wpcursor-optimization' => 'wpos-optimization',
        'wpcursor-seo'          => 'wpos-seo',
        'wpcursor-seo-engine'   => 'wpos-seo-engine',
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'maybeRedirect'], 0);
    }

    /** The new slug for $page, or null when $page is not an old slug. */
    public static function newSlug(string $page): ?string
    {
        return self::SLUGS[$page] ?? null;
    }

    public static function maybeRedirect(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect between two GET URLs; nothing is changed.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        $new = $page !== '' ? self::newSlug($page) : null;
        if ($new === null || wp_doing_ajax()) {
            return;
        }

        global $pagenow;
        $script = is_string($pagenow) && $pagenow !== '' ? $pagenow : 'admin.php';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
        $args = is_array($_GET) ? wp_unslash($_GET) : [];
        $args['page'] = $new;
        $args = array_map(static fn($v) => is_array($v) ? $v : (string) $v, $args);

        $base = is_network_admin() ? network_admin_url($script) : admin_url($script);
        wp_safe_redirect(add_query_arg(urlencode_deep($args), $base), 302);
        exit;
    }
}
