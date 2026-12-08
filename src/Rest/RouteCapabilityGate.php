<?php
/**
 * One route -> WordPress capability table for every Command Center route that
 * is NOT a content route.
 *
 * WpEndpoints declares its capability per route (ActionCapabilities::ATTR).
 * The other REST classes (themes, components, templates, widgets, options,
 * snippets, bundles, users, ...) only ever asked "is this caller trusted?", so
 * an Editor chatting with WPOS could still have it initialise, edit and
 * activate a theme — things WordPress itself only lets an administrator do.
 *
 * Rather than edit some 150 route registrations, the table below is checked
 * from one filter. `rest_request_before_callbacks` runs after WordPress has
 * matched the route and before anything executes, so a denial here means the
 * action never starts.
 *
 * IDENTITY follows ActionCapabilities: the signed-in WordPress user on a
 * cookie/nonce request, or — on an X-MCP-API-Key call — the user named by
 * X-WPCursor-Acting-User-Id. No header means the key holder's original full
 * trust (an owner session or automation); a header that will not resolve to a
 * real user is refused, never trusted. The gate only ever DENIES: it does not
 * replace each route's own permission_callback, which still runs afterwards.
 *
 * Capabilities are checked with user_can() at request time, so a role changed
 * mid-session applies to the next action, and a plugin's custom role or
 * capability is honoured because nothing here looks at role names.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

final class RouteCapabilityGate
{
    private const PREFIX = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * WcTemplateEndpoints registers under wpcursor/v1, not the wpcursor-ewb/v2
     * namespace everything else in the table lives in. The backend's wc-templates
     * MCP client calls that URL, so the routes cannot move; the gate reads it as
     * if it were under PREFIX instead. Only these paths are recognised under it.
     */
    private const WC_PREFIX = '/' . \WPOS\Core\LegacyProtocol::NS_V1;

    private const WRITE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function register(): void
    {
        add_filter('rest_request_before_callbacks', [$this, 'enforce'], 10, 3);
    }

    /**
     * Route rules, first match wins. Each: [method list|'*'|'WRITE', regex over
     * the path after the namespace, capability, plain-language label, an
     * optional route-param name whose value is passed to a meta capability, and
     * an optional SECOND capability that must also be held].
     *
     * The patterns are matched case-insensitively (see match()): WordPress
     * matches registered routes with the `i` flag, so /Widgets and /SNIPPETS
     * reach the same handlers as /widgets and /snippets.
     *
     * @return array<int, array{0:string|array,1:string,2:string,3:string,4?:?string,5?:string}>
     */
    public static function rules(): array
    {
        $write = 'WRITE';

        return [
            // Elementor Engine (spec/elementor-engine/06 §1). Defence in depth: the el_* routes
            // declare ActionCapabilities::ATTR, which enforce() honours before reaching this table,
            // so these rows only matter if a route stops declaring it. Kit writes and raw abilities
            // are site design; reads and document writes are page work (the engine adds edit_post
            // per document).
            ['*', '#^/el/(kit/ops|abilities/run)$#', 'manage_options', 'change the Elementor design system or run Elementor abilities'],
            ['GET', '#^/el(/|$)#', 'edit_posts', 'read Elementor pages'],
            [$write, '#^/el/documents(/|$)#', 'edit_posts', 'edit Elementor pages'],
            // Gutenberg Engine (spec/gutenberg-engine/06 §1), defence in depth as above: the gb_* routes
            // declare ActionCapabilities::ATTR themselves.
            ['*', '#^/gb/(kit/ops|site|theme|abilities/run)$#', 'edit_theme_options', 'change global styles, build the site, manage theme files or run abilities'],
            ['*', '#^/gb(/|$)#', 'edit_posts', 'read or edit block content'],

            // Design system: themes, components, templates. Editors cannot
            // touch these in wp-admin either (edit_theme_options / switch_themes).
            ['POST', '#^/themes/\d+/activate$#', 'switch_themes', 'activate themes'],
            // Routes that STORE theme / component / template / store-template code
            // (Twig, CSS, JS) need unfiltered_html on top of the design capability,
            // for the same reason as the widget routes below (decision D3).
            [
                ['POST', 'PUT', 'PATCH'],
                '#^/((themes|components|templates)(/(\d+|sync-build))?|wc-templates)$#',
                'edit_theme_options',
                'change site design code',
                null,
                'unfiltered_html',
            ],
            [$write, '#^/themes(/|$)#', 'edit_theme_options', 'create or change themes'],
            [$write, '#^/components(/|$)#', 'edit_theme_options', 'create or change components'],
            ['POST', '#^/templates/\d+/activate$#', 'switch_themes', 'activate templates'],
            [$write, '#^/templates(/|$)#', 'edit_theme_options', 'create or change templates'],
            [$write, '#^/wc-templates(/|$)#', 'edit_theme_options', 'change store templates'],

            // Widgets. Attaching one to a page is a page edit; everything else
            // about a widget is site design.
            [$write, '#^/pages/(?P<page_id>\d+)/widgets#', 'edit_post', 'edit pages', 'page_id'],
            // Routes that STORE widget template code also need unfiltered_html:
            // the code is kept as written and may carry <script>, so a user
            // WordPress would kses-filter (multisite site admin, or anyone under
            // DISALLOW_UNFILTERED_HTML) must not persist it (decision D3).
            [
                ['POST', 'PUT', 'PATCH'],
                '#^/widgets(/(\d+(/(html|css|js|replace))?|bulk-create|bulk-update|import|sync|drafts(/\d+/template)?))?$#',
                'edit_theme_options',
                'change widget code',
                null,
                'unfiltered_html',
            ],
            [$write, '#^/widgets(/|$)#', 'edit_theme_options', 'create or change widgets'],
            [$write, '#^/(datasource|search)/#', 'edit_theme_options', 'change widget data sources'],
            // Reads that expose widget code, diagnostics and the preview page.
            ['*', '#^/search/code$#', 'edit_theme_options', 'search widget code'],
            ['GET', '#^/widgets/\d+/export$#', 'edit_theme_options', 'export widgets'],
            ['GET', '#^/debug/errors$#', 'manage_options', 'read widget error logs'],
            ['*', '#^/debug/#', 'edit_theme_options', 'run widget diagnostics'],
            ['*', '#^/preview-page(/|$)#', 'edit_theme_options', 'change the widget preview page'],

            // Site settings and server-level actions.
            ['*', '#^/options(/|-|$)#', 'manage_options', 'read or change site settings'],
            ['POST', '#^/permalink-structure$#', 'manage_options', 'change site settings'],
            ['POST', '#^/privacy$#', 'manage_options', 'change site settings'],
            ['*', '#^/snippets(/|$)#', 'manage_options', 'work with code snippets'],
            // An import stores widget/template code from the bundle: unfiltered_html too.
            ['POST', '#^/bundles/import$#', 'manage_options', 'export or import site bundles', null, 'unfiltered_html'],
            ['*', '#^/bundles/#', 'manage_options', 'export or import site bundles'],
            [$write, '#^/optimization/#', 'manage_options', 'change performance settings'],
            // Host page cache (PG-059). Coarse floor only: the purge route's own
            // capability spec (WpEndpoints) also asks manage_options for a
            // site-wide purge and edit_post for each page of a per-page one.
            ['GET', '#^/cache$#', 'edit_posts', 'see the page cache'],
            [$write, '#^/cache/purge$#', 'edit_posts', 'purge the page cache'],
            [$write, '#^/seo/(settings|robots|llms-txt|redirects|migrate|engine|sitemap)#', 'manage_options', 'change SEO settings'],
            [$write, '#^/seo/#', 'edit_posts', 'change SEO details'],

            // People.
            ['POST', '#^/users/(?P<id>\d+)/meta$#', 'edit_user', 'edit users', 'id'],
            ['PUT', '#^/users/(?P<id>\d+)$#', 'edit_user', 'edit users', 'id'],
            ['DELETE', '#^/users/(?P<id>\d+)$#', 'delete_user', 'delete users', 'id'],
            ['POST', '#^/users$#', 'create_users', 'create users'],
            ['GET', '#^/users(/|$)#', 'list_users', 'view the user list'],

            // Content-adjacent.
            [$write, '#^/posts/(?P<id>\d+)/meta$#', 'edit_post', 'edit content', 'id'],
            [$write, '#^/images/#', 'upload_files', 'change media'],
            ['POST', '#^/pages/(?P<id>\d+)/convert-to-elementor$#', 'edit_post', 'edit pages', 'id'],
            [$write, '#^/gutenberg/(pages|posts)/(?P<id>\d+)/blocks#', 'edit_post', 'edit content', 'id'],
            ['POST', '#^/gutenberg/#', 'edit_posts', 'render content'],

            // Site-wide layout served by WpEndpoints: headers, footers, custom
            // post type templates and fonts. Theme-level work, not content.
            [$write, '#^/(site-header|site-footer|site-header-footer)(/|$)#', 'edit_theme_options', 'change the site header or footer'],
            [$write, '#^/site-404(/|$)#', 'edit_theme_options', 'change the site 404 page'],
            [$write, '#^/cpt-templates(/|$)#', 'edit_theme_options', 'change post type templates'],
            [$write, '#^/fonts(/|$)#', 'edit_theme_options', 'change site fonts'],
        ];
    }

    /**
     * @param mixed            $response
     * @param array            $handler
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public function enforce($response, $handler, $request)
    {
        if (is_wp_error($response) || !$request instanceof \WP_REST_Request) {
            return $response;
        }

        $route = $request->get_route();
        $path = self::pathFor($route);
        if ($path === null) {
            return $response;
        }

        // Routes that already declare their own per-action capability
        // (WpEndpoints) are enforced there.
        $attributes = $request->get_attributes();
        if (isset($attributes[ActionCapabilities::ATTR])) {
            return $response;
        }

        $rule = self::match($request->get_method(), $path);
        if ($rule === null) {
            return $response;
        }

        $user = $this->actingUser($request);
        if ($user === false) {
            return $response; // no identity to check; permission_callback decides
        }
        if ($user === null) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_CAPABILITY_DENIED,
                __(
                    "We couldn't verify your WordPress account for this action. Please sign out and back in, or contact your admin if this continues.",
                    'ai-agent-for-wpos'
                ),
                ['status' => 403]
            );
        }

        $args = [];
        if (!empty($rule['param'])) {
            $id = (int) $request->get_param($rule['param']);
            // An id that resolves to nothing is the handler's 404, not a 403
            // (core denies a meta capability on a missing object for everyone).
            if ($id <= 0 || ($rule['cap'] === 'edit_post' && !get_post($id))
                || (in_array($rule['cap'], ['edit_user', 'delete_user'], true) && !get_userdata($id))) {
                return $response;
            }
            $args[] = $id;
        }

        if (!user_can($user, $rule['cap'], ...$args)) {
            return ActionCapabilities::denied($rule['label'], $user, $rule['cap']);
        }

        if ($rule['also'] !== null && !user_can($user, $rule['also'])) {
            return ActionCapabilities::denied($rule['label'], $user, $rule['also']);
        }

        return $response;
    }

    /**
     * The path the rule table is written against, for a dispatched route; null
     * when the route is not one this gate covers.
     *
     * WordPress matches registered routes case-insensitively, so the namespace
     * is compared the same way: /WPCURSOR-EWB/V2/snippets is served by the same
     * handler as the lower-case route and must meet the same rule.
     */
    private static function pathFor(string $route): ?string
    {
        if (stripos($route, self::PREFIX . '/') === 0) {
            return substr($route, strlen(self::PREFIX));
        }
        if (stripos($route, self::WC_PREFIX . '/wc-templates') === 0) {
            return substr($route, strlen(self::WC_PREFIX));
        }

        return null;
    }

    /**
     * @return array{cap:string,label:string,param:?string,also:?string}|null
     */
    public static function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        foreach (self::rules() as $rule) {
            $methods = $rule[0];
            $applies = $methods === '*'
                || ($methods === 'WRITE' && in_array($method, self::WRITE, true))
                || (is_array($methods) && in_array($method, $methods, true))
                || (is_string($methods) && $methods === $method);
            if (!$applies) {
                continue;
            }
            // `i`: WordPress matches routes case-insensitively, so must we.
            if (preg_match($rule[1] . 'i', $path)) {
                return ['cap' => $rule[2], 'label' => $rule[3], 'param' => $rule[4] ?? null, 'also' => $rule[5] ?? null];
            }
        }

        return null;
    }

    /**
     * @return \WP_User|null|false User to check; null = header present but
     *   unresolvable (refuse); false = no identity here, nothing to check.
     */
    private function actingUser(\WP_REST_Request $request)
    {
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $stored = Security::getMcpApiKey();
            if (!empty($stored) && hash_equals($stored, $apiKey)) {
                $header = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
                if (empty($header)) {
                    return false; // owner/automation session: key's full trust
                }
                $user = ctype_digit((string) $header) ? get_userdata((int) $header) : false;

                return $user instanceof \WP_User ? $user : null;
            }
        }

        $nonce = $request->get_header('X-WP-Nonce');
        if (!empty($nonce) && wp_verify_nonce($nonce, 'wp_rest') && is_user_logged_in()) {
            return wp_get_current_user();
        }

        return false;
    }
}
