<?php
/**
 * In-process dispatcher from MCP tools to the plugin's (and WordPress's) REST routes.
 *
 * Every capability this plugin has — pages, Elementor trees, widgets, SEO,
 * snippets, introspection — already exists as a REST route with its own
 * validation and permission ladder, and the WPOS backend drives sites through
 * exactly those routes. The MCP tools therefore do not re-implement anything:
 * they build a WP_REST_Request and dispatch it through the live REST server,
 * so a tool and the route behind it cannot drift apart.
 *
 * The nested request runs as an administrator (the lowest-ID one, overridable
 * with the `wpos_site_mcp_run_user_id` filter) and carries the site's MCP
 * API key when one exists. Between them those satisfy every permission ladder
 * in the plugin and in core, and each route's own checks still make the final
 * decision — this bridge grants nothing a logged-in administrator could not do.
 *
 * Scope is enforced HERE, once, from the method and the route: a "read" token
 * can only GET, "write" can change content, and the routes that reconfigure
 * the site — users, options, code execution, the filesystem and database
 * introspection — need "admin". A tool never has to remember to ask.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Exception\ToolCallException;
use WPOS\Chat\Security;
use WPOS\Security\MetaKeyGuard;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class RestBridge
{
    /**
     * Routes a token may never reach, whatever its scope. These manage the
     * credentials and the handover of the site itself: a token that could
     * mint tokens, read secrets or clear the licence is a token that can
     * escalate, and the whole point of scopes is that it cannot.
     */
    private const FORBIDDEN_PATTERNS = [
        '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/(settings|handoff|token|auth|remote-handoff|remote-license-clear|validate-|license-info|member-permissions|connector-token|google-|jotform-|mcp-access|mcp-debug)#i',
        // The routes are /migrate/... (the word "migration" appears nowhere in a
        // path). They hand over whole tables, decrypted snippets and file
        // archives to whoever holds the MCP key, which this bridge injects.
        '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/(transfer|migrat)#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/(mcp|acf-mcp|mcp-key|oauth)#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/health/check#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/(bridge|elementor-ultra/provision)#i',
        // The builder bridge lives in its own namespace, not under
        // wpcursor-ewb/v1: its element writes, backups and restores accept
        // the MCP key this bridge injects, so they are backend-only.
        '#^/' . \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1 . '#i',
        // The wp_api_* door itself. It runs ApiGateway with the bridge's injected MCP key and the acting user the
        // backend bound; a wp_rest_call that reached it would be a second door with no tier, field or approval checks.
        '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect/api#i',
        // Core's batch endpoint dispatches its sub-requests in-process as the
        // current user — the bridge's run-as administrator — without passing
        // back through this class, so their routes skip both this list and the
        // scope rules. A write token could otherwise create an administrator
        // with one batched POST /wp/v2/users.
        '#^/batch/v1#i',
        '#^/wp/v2/users/me$#i',
        '#^/wp/v2/(application-passwords|users/(\d+|me)/application-passwords)#i',
        // PR0a. Plugin and theme installation/activation and the block
        // directory install arbitrary code from wordpress.org (or from a
        // package URL) onto the site; a token that can reach them can run
        // code however its scope is named. Themes and plugins have dedicated,
        // narrower tools; core's own routes are not for MCP.
        '#^/wp/v2/(plugins|themes|block-directory)(/|$)#i',
        // Server-side request primitives: both fetch an arbitrary URL from the
        // site's network position (SSRF to localhost, metadata endpoints and
        // internal hosts) and return the body or its metadata.
        '#^/wp-block-editor/v1/url-details(/|$)#i',
        '#^/oembed/1\.0/proxy(/|$)#i',
        // Site Health tests that make loopback or outbound requests.
        '#^/wp-site-health/v1/tests/(loopback-requests|dotorg-communication|https-status|background-updates|authorization-header)(/|$)#i',
        // Elementor's own doors to its abilities. Each checks only a WordPress
        // capability, which the bridge's run-as administrator always has, so a
        // write token would reach kit-level abilities and skip the per-ability
        // scope in Abilities::scopeFor(). The typed elementor_* tools and
        // wp_run_ability are the door. Elementor 4.3.5: the proxy is registered
        // whatever the MCP setting says (modules/mcp/rest-api/mcp-proxy-rest-api.php:29-58,
        // cap edit_posts); /elementor/mcp is its MCP server
        // (vendor/elementor/elementor-mcp-composer/src/Mcp/Server_Bootstrap.php:75-80).
        '#^/elementor/v\d+/mcp-proxy(/|$)#i',
        '#^/elementor/mcp(/|$)#i',
        // Core's REST runner for abilities: Elementor's whenever its MCP setting
        // registered them, and anyone's run, for the same reason.
        '#^/wp-abilities/v1/abilities/elementor(-pro)?/#i',
        '#^/wp-abilities/v1/abilities/.+/run(/|$)#i',
        // Elementor MCP's admin routes mint application passwords and switch
        // the MCP server on (elementor-mcp-composer/src/Admin/CredentialsController.php:19-40,
        // McpSettingsController.php:25-50, 4.3.5).
        '#^/elementor-mcp-composer/#i',
        // Code installation and account connection, like /wp/v2/plugins above:
        // the kit importer installs and activates the kit's plugins
        // (app/modules/import-export-customization/runners/import/plugins.php:72-73),
        // Elementor One activates and upgrades plugins and themes
        // (vendor/elementor/wp-one-package/src/Admin/Controllers/Plugins.php, Themes.php),
        // and both connect routes take an account token
        // (core/common/modules/connect/rest/rest-api.php:40-70).
        '#^/elementor/v\d+/(import-export|library/connect)#i',
        '#^/elementor-one/v\d+/(plugins|themes|connect)(/|$)#i',
    ];

    /**
     * Fields that may never appear in a write to /wp/v2/users, whatever the
     * scope: they change who can log in or what they may do, which turns a
     * content-writing token into an administrator. (Creating a user always
     * carries `password`, so creation is covered too.)
     */
    private const USER_WRITE_FORBIDDEN_FIELDS = [
        'roles', 'role', 'password', 'user_pass', 'capabilities', 'extra_capabilities',
        'email', 'user_email', 'username', 'user_login',
    ];

    /**
     * Route prefixes that need the "admin" scope even for a GET: they expose
     * configuration, other people's accounts, or raw code and data.
     */
    private const ADMIN_PATTERNS = [
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(users|options|options-|permalink-structure|privacy|snippets|debug)#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect/(fs-|db-|log-tail|ability-run|ability-gates)#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/(invalidate-update-cache)#i',
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(themes|bundles|widgets/(sync|import))#i',
        '#^/wp/v2/(users|settings|plugins|themes|block-directory)#i',
        '#^/wc/v3/(system_status|settings|webhooks)#i',
        // Elementor's editor and site-configuration routes: global classes,
        // variables, kit globals and element defaults, default styles,
        // components, settings (/elementor/v1/settings/{key} writes options),
        // form submissions (visitors' data), template library, licence. They
        // change or expose what every page renders, so admin whatever the verb.
        // Any version (v1, a future v2), so a new namespace version is not open by default.
        '#^/(elementor|elementor-pro|elementor-ai|elementor-one)/v\d+(/|$)#i',
        // Elementor's post types on core's REST controller. Elementor itself
        // refuses anyone without manage_options on both: the template library
        // with a rest_pre_dispatch guard (includes/template-library/sources/local.php:268-271,
        // 1901-1911, 4.3.5), floating buttons with manage_options as every post
        // capability (modules/floating-buttons/module.php:390-424, 4.3.5). Pro's
        // custom code stores <head>/<body> code for every page
        // (modules/custom-code/module.php:178-186, Pro 4.3.2). Templates are
        // theme-builder headers, footers and popups: site-wide, so admin.
        '#^/wp/v2/(elementor_library|e-floating-buttons|elementor_snippet)(/|$)#i',
        // ElementsKit Lite's header/footer templates and content items, the same way:
        // Elementor documents rendered site-wide or inside widgets
        // (modules/header-footer/cpt.php:34-49, modules/dynamic-content/cpt.php:52-73, 4.0.8).
        '#^/wp/v2/(elementskit-template|elementskit-content)(/|$)#i',
        // Elementor Engine (spec/elementor-engine/06 §3): the kit write and raw
        // abilities. By method alone a POST would be "write"; the kit read
        // (GET /el/kit) is on its own path and stays "read".
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/el/(kit/ops|abilities/)#i',
        // Gutenberg Engine (spec/gutenberg-engine/06 §4): the kit write, whole-site
        // plans, theme files and raw abilities. GET /gb/kit stays "read".
        '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gb/(kit/ops|site|theme|abilities/)#i',
    ];

    /**
     * Call a route and return its decoded body.
     *
     * @param array<string,mixed> $params Query params for GET, JSON body otherwise.
     * @param bool $dedicatedTool True only for the plugin's own typed tools (wp_create_user, wp_update_user,
     *                            wp_set_user_meta): their handlers carry their own guards, so the
     *                            privileged-field rule of the generic wp_rest_call door is not applied.
     * @return mixed The response data (already an array/scalar, never a WP_REST_Response).
     * @throws ToolCallException when the route refuses or fails.
     */
    public static function call(string $method, string $route, array $params = [], ?string $neededScope = null, bool $dedicatedTool = false)
    {
        $method = strtoupper($method);
        $route = '/' . ltrim($route, '/');
        $route = preg_replace('#/+#', '/', $route);

        if (self::isForbidden($route)) {
            RequestContext::markRefused();
            throw new ToolCallException(sprintf(
                'Route %s is not reachable over MCP: it manages this site\'s own credentials, migration or handover.',
                $route
            ));
        }

        if (self::isForbiddenMetaKey($method, $route, $params)) {
            RequestContext::markRefused();
            throw new ToolCallException(sprintf(
                '%s %s is not reachable over MCP: a meta key must be plain ASCII letters, digits, underscore, dot, colon or hyphen (the database treats look-alike spellings of a protected key as the same key).',
                $method,
                $route
            ));
        }

        if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)
            && self::isMetaWriteRoute(self::forMatching($route)) && self::namesElementorMeta($params)) {
            RequestContext::markRefused();
            throw new ToolCallException(sprintf(
                '%s %s is not reachable over MCP: Elementor document meta (%s) is written only by the el_* tools, which save through Elementor, keep CSS current and edit published pages in a draft.',
                $method,
                $route,
                implode(', ', self::ELEMENTOR_DOCUMENT_META)
            ));
        }

        $engineRow = self::engineOnlyWrite($method, $route);
        if ($engineRow !== null && !$dedicatedTool) {
            RequestContext::markRefused();
            throw new ToolCallException(sprintf(
                '%s %s needs the site owner\'s approval (tier T2): raw writes to block templates, template parts, global styles, navigation and synced patterns skip the Gutenberg Engine\'s drafts, validation and undo. %s Nothing was changed.',
                $method,
                $route,
                $engineRow['hint']
            ));
        }

        if (self::isForbiddenCall($method, $route, $params, $dedicatedTool)) {
            RequestContext::markRefused();
            throw new ToolCallException(sprintf(
                '%s %s is not reachable over MCP: writes to users may not touch roles, passwords, capabilities or login identity.',
                $method,
                $route
            ));
        }

        RequestContext::requireScope(
            $neededScope ?? self::scopeForCall($method, $route, $params),
            sprintf('%s %s', $method, $route)
        );

        $request = new \WP_REST_Request($method, $route);
        $request->set_header('X-WPOS-Site-MCP', '1');
        $mcpKey = Security::getMcpApiKey();
        if ($mcpKey !== '') {
            $request->set_header('X-MCP-API-Key', $mcpKey);
        }

        // Strip nulls so an omitted optional argument is genuinely omitted for
        // the route instead of arriving as an explicit null.
        $params = array_filter($params, static fn ($v): bool => $v !== null);

        if ($method === 'GET' || $method === 'DELETE') {
            // Query-string routes see strings over HTTP, and several handlers
            // compare literally (`get_param('force') === 'true'`), so a
            // boolean is sent the way a URL would carry it.
            foreach ($params as $key => $value) {
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $request->set_param($key, $value);
            }
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode((object) $params));
            // set_param would also work for most handlers, but a handful read
            // get_json_params() directly (introspect), so the body is the
            // canonical channel and params mirror it for the rest.
            foreach ($params as $key => $value) {
                $request->set_param($key, $value);
            }
        }

        $previousUser = get_current_user_id();
        $runAs = self::runUserId();
        if ($runAs > 0 && $runAs !== $previousUser) {
            wp_set_current_user($runAs);
        }

        // Undo ledger: bracket the nested write so the prior value of whatever it
        // changes is captured under this agent run (a no-op when already inside
        // the outer MCP request's session, which owns the run id).
        $undoOpened = false;
        if ($method !== 'GET' && !\WPOS\Undo\UndoRecorder::active() && \WPOS\Undo\UndoRecorder::enabled()) {
            [$undoRun, $undoChat] = \WPOS\Undo\UndoRecorder::resolveRun(
                static fn (string $h): string => (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))] ?? ''),
                'site_mcp:' . RequestContext::tokenId()
            );
            \WPOS\Undo\UndoRecorder::begin($undoRun, ['chat_id' => $undoChat, 'actor' => 'site_mcp:' . RequestContext::tokenId(), 'route' => $method . ' ' . $route]);
            $undoOpened = true;
        }

        self::$depth++;
        try {
            $response = rest_do_request($request);
        } finally {
            if ($undoOpened) {
                \WPOS\Undo\UndoRecorder::end();
            }
            self::$depth--;
            if ($runAs > 0 && $runAs !== $previousUser) {
                wp_set_current_user($previousUser);
            }
        }

        $status = $response->get_status();
        $data = self::normalise(rest_get_server()->response_to_data($response, false));

        if ($status >= 200 && $status < 300) {
            return $data;
        }

        // The Elementor and Gutenberg Engine routes answer the 07 envelope {error: {code, message, hint, ...}}
        // (Engine\EngineError::envelope); everything else WordPress's {code, message}.
        $envelope = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : null;
        $code = is_array($data) ? (string) ($data['code'] ?? ($envelope['code'] ?? '')) : '';
        if ($envelope !== null) {
            $message = (string) ($envelope['message'] ?? '');
            $hint = $envelope['hint'] ?? null;
            if (is_string($hint) && $hint !== '') {
                $message .= ($message !== '' ? ' ' : '') . $hint;
            }
            if (!empty($envelope['data']) && is_array($envelope['data'])) {
                $message .= ' ' . (string) wp_json_encode(['data' => $envelope['data']]);
            }
        } else {
            $message = is_array($data)
                ? (string) (is_scalar($data['message'] ?? null) ? $data['message'] : (is_scalar($data['error'] ?? null) ? $data['error'] : ''))
                : (string) $data;
        }
        if ($message === '') {
            $message = 'The route refused the request.';
        }

        if ($status === 404 && $code === 'rest_no_route') {
            throw new ToolCallException(sprintf(
                'No REST route matches %s %s on this site. Use wp_rest_list_routes to discover what exists.',
                $method,
                $route
            ));
        }

        throw new ToolCallException(sprintf(
            '%s %s answered HTTP %d%s: %s',
            $method,
            $route,
            $status,
            $code !== '' ? " ({$code})" : '',
            $message
        ));
    }

    /** Shorthand wrappers so tool code reads as what it does. */
    public static function get(string $route, array $params = [])
    {
        return self::call('GET', $route, $params);
    }

    public static function post(string $route, array $params = [])
    {
        return self::call('POST', $route, $params);
    }

    public static function put(string $route, array $params = [])
    {
        return self::call('PUT', $route, $params);
    }

    public static function delete(string $route, array $params = [])
    {
        return self::call('DELETE', $route, $params);
    }

    /**
     * Call from one of the plugin's own typed user tools (wp_create_user,
     * wp_update_user, wp_set_user_meta). These legitimately send role,
     * password and email; UserEndpoints' guardAdministratorRole() and
     * guardCapabilityGrants() decide what is allowed. Protected user-meta keys
     * are still refused here. Never use this for caller-chosen routes.
     *
     * @param array<string,mixed> $params
     * @return mixed
     */
    public static function fromUserTool(string $method, string $route, array $params = [])
    {
        return self::call($method, $route, $params, null, true);
    }

    /**
     * The form of a route every list is matched against.
     *
     * WordPress matches routes case-insensitively (`@^route$@i`), so
     * `/wpcursor-ewb/v1/MCP-key/rotate` reaches the same handler as the
     * lower-case spelling. A list that only knows one spelling is a list with
     * a hole in it: lower-case, decode and collapse before deciding anything.
     * The route itself is passed on to WordPress exactly as the caller wrote it.
     */
    public static function forMatching(string $route): string
    {
        // Decode until stable (bounded): `%252e%252e` must not survive as a
        // spelling the lists have never seen. A route that needed more than one
        // pass is refused outright by pathRefusal() anyway.
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($route);
            if ($decoded === $route) {
                break;
            }
            $route = $decoded;
        }
        $route = '/' . ltrim(str_replace('\\', '/', $route), '/');
        $route = (string) preg_replace('#/+#', '/', $route);
        $route = (string) preg_replace('#[?\#].*$#', '', $route);

        // Resolve dot segments, so `/wc/v3/orders/12/../../../wp/v2/plugins`
        // is matched as the route it names, not as the one it starts with.
        $kept = [];
        foreach (explode('/', $route) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($kept);
                continue;
            }
            $kept[] = $segment;
        }

        return strtolower('/' . implode('/', $kept));
    }

    /**
     * Why a route string is refused before it is matched against anything, or
     * null when it is acceptable. Dot segments, control characters, backslashes
     * and double encoding are never a legitimate REST path, and WordPress does
     * not resolve ".." itself, so a prefix match must not vouch for a path that
     * means something else downstream. (Same rules as the wp_api_*
     * classification table's path guard.)
     */
    public static function pathRefusal(string $route): ?string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $route) === 1) {
            return 'control character in route';
        }
        if (str_contains($route, '\\')) {
            return 'backslash in route';
        }
        $once = rawurldecode($route);
        if (preg_match('/[\x00-\x1f\x7f]/', $once) === 1) {
            return 'encoded control character in route';
        }
        if (str_contains($once, '%')) {
            return 'double-encoded route';
        }
        // Both with and without the query string: a "?" must not hide a "..".
        foreach ([$once, (string) preg_replace('#[?\#].*$#', '', $once)] as $candidate) {
            foreach (explode('/', $candidate) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    return 'dot segment in route';
                }
            }
        }

        return null;
    }

    /**
     * Is WordPress, right now, inside a request this bridge made?
     *
     * Routes that trust the site's MCP key alone (the migration reader, key
     * rotation, the transfer destination) were written for one caller: the WPOS
     * backend. The bridge injects that same key so the introspect routes work,
     * which means those routes cannot tell a scoped MCP token from the backend
     * by the key. They ask this instead, and refuse.
     */
    public static function inBridgeCall(): bool
    {
        return self::$depth > 0;
    }

    /** @var int nested bridge calls in flight */
    private static int $depth = 0;

    /**
     * Dispatch a request through the live REST server and return status, data
     * and headers. NO policy here: the caller (wp_api_*) has already
     * classified, scoped and field-checked it. Marks the call as a bridge call
     * (inBridgeCall()) exactly like call() does, injects the MCP key the same
     * way, and runs as $runAs (the acting user the backend bound to the
     * session) or, when null, as the default administrator.
     *
     * @param array<string,mixed> $params
     * @return array{status:int,data:mixed,headers:array<string,string>,run_as:int,bound:bool}
     */
    public static function dispatchRaw(string $method, string $route, array $params = [], ?int $runAs = null): array
    {
        $method = strtoupper($method);
        $route = '/' . ltrim($route, '/');
        $route = (string) preg_replace('#/+#', '/', $route);

        $request = new \WP_REST_Request($method, $route);
        $request->set_header('X-WPOS-Site-MCP', '1');
        $mcpKey = Security::getMcpApiKey();
        if ($mcpKey !== '') {
            $request->set_header('X-MCP-API-Key', $mcpKey);
        }
        $params = array_filter($params, static fn ($v): bool => $v !== null);
        if ($method === 'GET' || $method === 'DELETE') {
            foreach ($params as $key => $value) {
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $request->set_param($key, $value);
            }
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode((object) $params));
            foreach ($params as $key => $value) {
                $request->set_param($key, $value);
            }
        }

        $bound = $runAs !== null && $runAs > 0;
        $user = $bound ? (int) $runAs : self::runUserId();
        $previousUser = get_current_user_id();
        if ($user > 0 && $user !== $previousUser) {
            wp_set_current_user($user);
        }
        self::$depth++;
        try {
            $response = rest_do_request($request);
        } finally {
            self::$depth--;
            if ($user > 0 && $user !== $previousUser) {
                wp_set_current_user($previousUser);
            }
        }

        return [
            'status'  => $response->get_status(),
            'data'    => self::normalise(rest_get_server()->response_to_data($response, false)),
            'headers' => array_map('strval', (array) $response->get_headers()),
            'run_as'  => $user,
            'bound'   => $bound,
        ];
    }

    /** The scope a request needs, from its method and route alone. */
    public static function scopeFor(string $method, string $route): string
    {
        $route = self::forMatching($route);
        foreach (self::ADMIN_PATTERNS as $pattern) {
            if (preg_match($pattern, $route)) {
                return AccessTokens::SCOPE_ADMIN;
            }
        }
        return in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)
            ? AccessTokens::SCOPE_READ
            : AccessTokens::SCOPE_WRITE;
    }

    /**
     * The scope a call needs with its body: scopeFor(), except where a route's tool contract derives the scope
     * from an argument. POST /wpcursor-ewb/v2/gb/theme is the gb_theme tool, whose contract scope is "derived": `read`
     * for action "status", else `admin` (spec/gutenberg-engine/06 §4, GutenbergEngineTools::scopeFor), so the
     * generic doors (wp_rest_call, wp_api_write) ask what the typed tool asks. Only an exact route without a query
     * string is lowered; the engine checks admin scope again before any gb_theme write (ChildTheme::guards).
     *
     * @param array<string,mixed> $params the JSON body (or query params for GET)
     */
    public static function scopeForCall(string $method, string $route, array $params): string
    {
        $scope = self::scopeFor($method, $route);
        if (strtoupper($method) === 'POST' && !preg_match('#[?\#]#', $route)
            && preg_match('#^/' . preg_quote(\WPOS\Core\LegacyProtocol::NS_EWB_V2, '#') . '/gb/theme/?$#i', self::forMatching($route)) === 1
            && ($params['action'] ?? null) === 'status') {
            return AccessTokens::SCOPE_READ;
        }
        return $scope;
    }

    /**
     * Elementor's document meta, all registered as REST meta by Elementor 4.3.5
     * (modules/wp-rest/classes/elementor-post-meta.php:30-160): written only by the engine
     * (spec/elementor-engine 03 §4.4). Caches such as _elementor_css stay writable.
     */
    public const ELEMENTOR_DOCUMENT_META = ['_elementor_data', '_elementor_page_settings', '_elementor_conditions', '_elementor_edit_mode', '_elementor_template_type'];

    /**
     * GB-BRIDGE (spec/gutenberg-engine/06 §8): the RouteClassification row of a raw write that only the
     * Gutenberg Engine should make (core-gb-* rows, tier T2, in force while the engine flag is on), or null.
     * The generic wp_rest_call door has no approval path, so such a write is refused with the row's hint.
     *
     * @return array<string,mixed>|null
     */
    public static function engineOnlyWrite(string $method, string $route): ?array
    {
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $c = \WPOS\SiteMcp\Api\RouteClassification::classify($method, $route);
        if ($c === null || ($c['when'] ?? null) !== \WPOS\SiteMcp\Api\RouteClassification::WHEN_GB_ENGINE) {
            return null;
        }
        return $c;
    }

    /** Is a route reachable at all over MCP? Used by the route listing so it never advertises a refusal. */
    public static function isForbidden(string $route): bool
    {
        if (self::pathRefusal($route) !== null) {
            return true;
        }
        $route = self::forMatching($route);
        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $route)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Request-level refusals that depend on the method and body, not just the
     * route. Called by call() after isForbidden(); public so the wp_api_*
     * table can ask the same question.
     *
     * Three rules:
     *  - A write that names an Elementor document meta key (ELEMENTOR_DOCUMENT_META:
     *    _elementor_data, _elementor_page_settings, _elementor_conditions,
     *    _elementor_edit_mode, _elementor_template_type) on any meta-carrying route is refused: Elementor 4.3.5 registers those keys as REST meta on its
     *    post types (modules/wp-rest/classes/elementor-post-meta.php), and writing
     *    them directly skips the engine's writer, CSS and draft rules
     *    (spec/elementor-engine 03 §4.4 safety floor). The el_* routes are the door.
     *  - Meta writes (POST/PUT /users/{id}/meta on either namespace) may not
     *    name a key that ends in `capabilities` or `user_level` (any case, any
     *    table prefix, so `abc_capabilities` and multisite `wp_2_capabilities`
     *    are covered). Applies to every origin.
     *  - A write to /wp/v2/users or the plugin's /wpcursor-ewb/v2/users that
     *    carries a role, password, capability or login-identity field is
     *    refused for the generic wp_rest_call door. $dedicatedTool = true (the
     *    plugin's typed user tools) skips this one, because their handlers
     *    guard administrator grants themselves.
     *
     * @param array<string,mixed> $params
     */
    public static function isForbiddenCall(string $method, string $route, array $params, bool $dedicatedTool = false): bool
    {
        if (self::pathRefusal($route) !== null) {
            return true;
        }
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }
        $matchRoute = self::forMatching($route);
        if (self::isForbiddenMetaKey($method, $route, $params)) {
            return true;
        }
        if (self::isMetaWriteRoute($matchRoute) && self::namesElementorMeta($params)) {
            return true;
        }
        if (preg_match('#^/(wp/v2|' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . ')/users(/|$)#i', $matchRoute) !== 1) {
            return false;
        }
        if (preg_match('#^/(wp/v2|' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . ')/users/[^/]+/meta(/|$)#i', $matchRoute) === 1
            && self::hasProtectedMetaKey($params['meta'] ?? null)) {
            return true;
        }
        if ($dedicatedTool) {
            return false;
        }

        return self::hasForbiddenUserField($params);
    }

    /**
     * Meta-style writes: a key in the body that is not plain ASCII can be a
     * protected row spelled differently (the meta tables compare keys case-,
     * accent- and padding-insensitively; core's protected-key test is a literal
     * `_` prefix). Core REST routes take `meta` / `meta_input`, WooCommerce
     * `meta_data[].key`, the plugin's /posts|terms|comments|users/{id}/meta
     * `meta` or `meta_key`. Reads are not affected.
     *
     * @param array<string,mixed> $params
     */
    public static function isForbiddenMetaKey(string $method, string $route, array $params): bool
    {
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        return self::isMetaWriteRoute(self::forMatching($route)) && MetaKeyGuard::bodyHasNonPlainKey($params);
    }

    /** Routes whose body can carry meta keys that reach a wp_*meta table. */
    private static function isMetaWriteRoute(string $matchRoute): bool
    {
        return preg_match('#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(posts|terms|comments|users)/[^/]+/meta(/|$)#i', $matchRoute) === 1
            || preg_match('#^/(wp/v2|wc/v[0-9]+)/[^/]+#i', $matchRoute) === 1;
    }

    /**
     * Whether a write body names an Elementor document meta key (ELEMENTOR_DOCUMENT_META, any case) where
     * MetaKeyGuard reads meta keys: meta / meta_input maps (or their JSON), WooCommerce
     * meta_data[].key, the plugin's flat meta_key.
     *
     * @param array<string,mixed> $params
     */
    public static function namesElementorMeta(array $params): bool
    {
        $keys = [];
        foreach (['meta', 'meta_input'] as $field) {
            $meta = $params[$field] ?? null;
            if (is_string($meta)) {
                $decoded = json_decode($meta, true);
                $meta = is_array($decoded) ? $decoded : null;
            }
            if (is_array($meta)) {
                $keys = array_merge($keys, array_keys($meta));
            }
        }
        if (isset($params['meta_data']) && is_array($params['meta_data'])) {
            foreach ($params['meta_data'] as $entry) {
                if (is_array($entry) && isset($entry['key'])) {
                    $keys[] = $entry['key'];
                }
            }
        }
        $keys[] = $params['meta_key'] ?? null;
        foreach ($keys as $key) {
            if (is_string($key) && in_array(strtolower(trim($key)), self::ELEMENTOR_DOCUMENT_META, true)) {
                return true;
            }
        }
        return false;
    }

    /** @param mixed $meta */
    private static function hasProtectedMetaKey($meta): bool
    {
        if (!is_array($meta)) {
            return false;
        }
        foreach (array_keys($meta) as $key) {
            if (!is_string($key)) {
                // PHP turns "5" into int 5; a numeric meta key is not a role-map key.
                continue;
            }
            // wp_usermeta.meta_key is matched accent-, case- and padding-insensitively
            // by MySQL, so any key outside plain ASCII could be the role-map row
            // spelled differently ("wp_capabilit\u{E9}s", a zero-width space, a no-break
            // space, a trailing blank). Refuse it before comparing anything.
            if (preg_match('/\A[A-Za-z0-9_-]+\z/', $key) !== 1) {
                return true;
            }
            if (preg_match('/(capabilities|user_level|session_tokens)$/i', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param mixed $value */
    private static function hasForbiddenUserField($value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $key => $child) {
            if (is_string($key) && (in_array(strtolower($key), self::USER_WRITE_FORBIDDEN_FIELDS, true)
                || preg_match('/_(capabilities|user_level)$/i', $key) === 1)) {
                return true;
            }
            if (self::hasForbiddenUserField($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The WordPress user the nested request runs as.
     *
     * Mirrors AbilitiesBridge: the lowest-ID administrator, so content created
     * over MCP has a real author and every capability check has a real subject.
     */
    public static function runUserId(): int
    {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }

        $default = 0;
        $admins = get_users([
            'role'    => 'administrator',
            'orderby' => 'ID',
            'order'   => 'ASC',
            'number'  => 1,
            'fields'  => 'ID',
        ]);
        if (!empty($admins)) {
            $default = (int) $admins[0];
        }

        /**
         * Filters the user site-MCP tool calls run as. Return 0 to run as
         * nobody, in which case most routes will refuse.
         *
         * @param int $default Lowest-ID administrator, or 0 when the site has none.
         */
        $memo = (int) apply_filters('wpos_site_mcp_run_user_id', $default);
        return $memo;
    }

    /**
     * Convert a REST response's data to plain arrays/scalars so it serialises
     * cleanly into a tool result. WP_Error becomes its message shape.
     */
    private static function normalise($data)
    {
        if ($data instanceof \WP_Error) {
            return [
                'code'    => $data->get_error_code(),
                'message' => $data->get_error_message(),
            ];
        }
        if (is_object($data)) {
            $data = json_decode((string) wp_json_encode($data), true);
        }
        return $data;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
