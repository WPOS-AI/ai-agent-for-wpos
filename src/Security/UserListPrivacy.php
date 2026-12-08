<?php
/**
 * "Hide the user list from visitors" (PG-095).
 *
 * WordPress answers /wp-json/wp/v2/users to anyone with the slug of every
 * author, and on most sites the slug is the login name. When the owner turns
 * this on (option OPTION, default off so nothing changes for themes that read
 * the route signed out):
 *
 *   - a signed-out web request to the users routes (list or single, pretty or
 *     ?rest_route= form) gets 401. Checked in `rest_authentication_errors`
 *     at priority 101, after WordPress's own cookie check, which is the
 *     approach wpos.ai's snippet 129 proved: the filter only runs for the HTTP
 *     request WordPress serves, so internal rest_do_request() calls (the block
 *     editor's preloads, the site MCP's RestBridge, the agent's route lookup)
 *     are untouched. Application passwords and cookies sign the request in
 *     before it, so they keep working;
 *   - a signed-in user who can neither list users nor edit posts (a
 *     subscriber, a customer) only gets their own record (`/users/me` or
 *     their id), so a shop's customers cannot list its authors either;
 *   - user objects embedded in signed-out responses (`?_embed` on posts) lose
 *     their slug and their author-archive link;
 *   - `?author=N` on the front end answers 404 for visitors instead of
 *     redirecting to /author/<slug>/ (the classic login enumeration; left
 *     alone with plain permalinks, where it is the archive's own URL);
 *   - the users sitemap is removed and oEmbed's author_url points at the home
 *     page instead of the author archive.
 *
 * Author archive URLs that a theme prints itself still carry the slug: the
 * fix for those is a nickname-based slug, which only the owner can choose.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class UserListPrivacy
{
    public const OPTION = 'wpos_hide_user_list';

    public static function init(): void
    {
        if (!self::enabled()) {
            return;
        }
        add_filter('rest_authentication_errors', [self::class, 'restAuthenticationErrors'], 101);
        add_filter('rest_prepare_user', [self::class, 'prepareUser'], 10, 3);
        add_filter('wp_sitemaps_add_provider', [self::class, 'sitemapProvider'], 10, 2);
        add_filter('oembed_response_data', [self::class, 'oembedData'], 10, 2);
        add_action('template_redirect', [self::class, 'blockAuthorScan'], 1);
    }

    public static function enabled(): bool
    {
        return (bool) apply_filters('wpos_hide_user_list', (bool) get_option(self::OPTION, false));
    }

    public static function set(bool $on): void
    {
        update_option(self::OPTION, $on);
    }

    /** What the site profile, the REST route and the MCP tool report. */
    public static function view(): array
    {
        return [
            'hide_user_list' => self::enabled(),
            'recommended'    => true,
            'effect'         => 'Signed-out requests to /wp-json/wp/v2/users get 401, subscribers and customers only see themselves, ?author=N scans get 404, the users sitemap is removed and oEmbed hides author links. Signed-in editors, application passwords and WPOS tools keep working.',
        ];
    }

    /**
     * The users route this REST path addresses, or null when it is not one.
     * Matching mirrors WordPress's router: case-insensitive, repeated and
     * trailing slashes ignored.
     *
     * @return array{target: string}|null target is '' for the list, 'me' or a numeric id
     */
    public static function usersRoute(string $route): ?array
    {
        $path = strtolower((string) preg_replace('#/+#', '/', '/' . trim(rawurldecode($route))));
        if (!preg_match('#^/wp/v2/users(?:/([^/]+))?(?:/.*)?/?$#', $path, $m)) {
            return null;
        }
        return ['target' => rtrim((string) ($m[1] ?? ''), '/')];
    }

    /**
     * Pure policy. null = let WordPress decide (core still checks its own
     * permissions after us); otherwise the error to return.
     *
     * @return array{code: string, message: string, status: int}|null
     */
    public static function decide(string $route, int $userId, bool $canListUsers, bool $canEditPosts): ?array
    {
        $users = self::usersRoute($route);
        if ($users === null) {
            return null;
        }
        if ($userId <= 0) {
            return ['code' => 'rest_not_logged_in', 'message' => 'The user list is private on this site.', 'status' => 401];
        }
        if ($canListUsers || $canEditPosts) {
            return null;
        }
        $target = $users['target'];
        if ($target === 'me' || ($target !== '' && ctype_digit($target) && (int) $target === $userId)) {
            return null;
        }
        return ['code' => 'rest_forbidden', 'message' => 'You can only see your own account.', 'status' => 403];
    }

    /** @param mixed $result */
    public static function restAuthenticationErrors($result)
    {
        // Another check already refused, or a non-cookie auth already said yes
        // for a signed-in user: theirs is the answer when it is an error.
        if (is_wp_error($result)) {
            return $result;
        }
        $route = self::currentRestRoute();
        if ($route === '') {
            return $result;
        }
        $deny = self::decide($route, get_current_user_id(), current_user_can('list_users'), current_user_can('edit_posts'));
        if ($deny === null) {
            return $result;
        }
        return new \WP_Error($deny['code'], $deny['message'], ['status' => $deny['status']]);
    }

    private static function currentRestRoute(): string
    {
        $wp = $GLOBALS['wp'] ?? null;
        if (is_object($wp) && !empty($wp->query_vars['rest_route'])) {
            return (string) $wp->query_vars['rest_route'];
        }
        return isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
    }

    /**
     * @param \WP_REST_Response $response
     * @param mixed $user
     * @param mixed $request
     */
    public static function prepareUser($response, $user, $request)
    {
        if (get_current_user_id() > 0 || !is_object($response) || !method_exists($response, 'get_data')) {
            return $response;
        }
        $data = $response->get_data();
        if (is_array($data)) {
            $response->set_data(self::redactUser($data));
        }
        return $response;
    }

    /** A user object as a visitor may see it: no slug, no archive link. */
    public static function redactUser(array $data): array
    {
        unset($data['slug']);
        if (array_key_exists('link', $data)) {
            $data['link'] = home_url('/');
        }
        return $data;
    }

    /** @param mixed $provider */
    public static function sitemapProvider($provider, string $name)
    {
        return $name === 'users' ? false : $provider;
    }

    /** @param mixed $data */
    public static function oembedData($data, $post)
    {
        if (is_array($data) && isset($data['author_url'])) {
            $data['author_url'] = home_url('/');
        }
        return $data;
    }

    /**
     * `?author=N` on the front end: 404 for visitors instead of a redirect to
     * the slug. With plain permalinks `?author=N` IS the author archive URL,
     * so it is left alone there.
     */
    public static function blockAuthorScan(): void
    {
        if (is_user_logged_in() || is_admin() || !isset($_GET['author']) || (string) get_option('permalink_structure') === '') {
            return;
        }
        global $wp_query;
        if (is_object($wp_query) && method_exists($wp_query, 'set_404')) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();
        // Stop redirect_canonical (priority 10) from sending /author/<slug>/.
        remove_action('template_redirect', 'redirect_canonical');
    }
}
