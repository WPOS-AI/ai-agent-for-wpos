<?php
/**
 * WPOS Composio API Class.
 *
 * Plugin-side REST surface for the Composio external-integrations system.
 * All routes are thin forwarders to the backend at
 *   {api_url}/api/composio/*
 * with the site's license key + site_id injected from local plugin storage.
 *
 * The browser never sees the license key — that's by design. Mirrors the
 * pattern Chat\Api::getJotformAuthUrl / disconnectJotform established.
 *
 * Contract: docs/composio-integration.md §5 + §9. Spec is canonical; if
 * this file drifts from it, the spec wins.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

class ComposioApi {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /**
     * Toolkits the plugin permits connecting to. The backend catalog has
     * ~1040 entries; only these are exposed/connectable through the
     * plugin UI. Slugs are Composio's own — copied verbatim, not
     * normalized, since a wrong guess here silently breaks connect for
     * that toolkit.
     */
    const ALLOWED_TOOLKITS = [
        'google_analytics',
        'google_search_console',
        'mailchimp',
        'stripe',
        'paypal',
        'hubspot',
        'calendly',
        'intercom',
        'googlesheets',
        'googledrive',
        'googledocs',
        'googlecalendar',
        'notion',
        'slack',
        'canva',
        'figma',
        'jotform',
        'monday',
        'shutterstock',
        'mobbin_mcp',
        'posthog',
        'metaads',
        'googleads',
        'google_adsense',
        'linkedin_ads',
        'tiktok_ads',
        'pinterest_ads',
        'reddit_ads',
        'threads',
    ];

    private static function isAllowedToolkit(string $slug): bool {
        return in_array($slug, self::ALLOWED_TOOLKITS, true);
    }

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void {
        /* THREE GATES, NOT ONE, and they mirror the dashboard's three grants.
         *
         * Every route here ran on restPermissionCallback — WordPress
         * administrator and nothing else — so an owner who withheld
         * `connectors.disconnect` from an agency manager had not withheld it:
         * the manager opened this site's WPOS panel and disconnected there.
         * That is the same second-door problem the Handoff panel had.
         *
         * Reads take `connectors.view`; linking an account or editing its
         * credentials takes `connectors.connect`; unlinking and deleting a
         * config take `connectors.disconnect`, which is owner-only by default
         * because it is felt by EVERY site on that connector rather than only
         * this one.
         *
         * The auth-config routes are split the same way: creating and updating
         * a BYO credential is connecting, deleting one is disconnecting —
         * deactivating a config cascades to every connection using it.
         */
        // GET /composio-toolkits — searchable catalog (24h cached server-side)
        register_rest_route(self::REST_NAMESPACE, '/composio-toolkits', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'listToolkits'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // GET /composio-connections — list this site's connections + account-shared ones
        register_rest_route(self::REST_NAMESPACE, '/composio-connections', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'listConnections'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // POST /composio-connect — initiate OAuth, returns redirectUrl for popup
        register_rest_route(self::REST_NAMESPACE, '/composio-connect', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'connect'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // GET /composio-connect-status — live status of an in-flight connect.
        // Polled while the OAuth popup is open: the popup's postMessage never
        // arrives when the provider ends a mid-flow signup in its own product
        // instead of redirecting back (Intercom opens its inbox), so this is how
        // the panel learns the connection succeeded and closes the popup itself.
        register_rest_route(self::REST_NAMESPACE, '/composio-connect-status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'connectStatus'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // POST /composio-disconnect — revoke. Body: { id }
        // POST instead of DELETE because the plugin's callBackend helper
        // only supports GET/POST. RESTful purity is sacrificed for transport
        // simplicity; the backend route is still DELETE — see disconnectRoute().
        register_rest_route(self::REST_NAMESPACE, '/composio-disconnect', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'disconnect'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);

        // Shutterstock picker proxies. The licence key + site id are injected here;
        // the browser never sends them. Backend: /api/shutterstock/*.
        register_rest_route(self::REST_NAMESPACE, '/shutterstock-status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'shutterstockStatus'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/shutterstock-auth-url', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'shutterstockAuthUrl'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/shutterstock-search', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'shutterstockSearch'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);
        // Import licenses the images on the customer's Shutterstock plan (paid)
        // and writes them into the Media Library, so it needs the connect grant,
        // the same as linking the account: viewing connectors is not enough to
        // spend licences (kanban #1935).
        register_rest_route(self::REST_NAMESPACE, '/shutterstock-import', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'shutterstockImport'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // BYO auth_configs — customer-supplied credentials for ~990 toolkits
        // without managed OAuth. See backend docs/composio-byo-auth.md.

        // GET /composio-auth-configs — list visible to caller
        register_rest_route(self::REST_NAMESPACE, '/composio-auth-configs', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'listAuthConfigs'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // POST /composio-auth-configs — create a new BYO config.
        // Body: { scope, toolkitSlug, authScheme, credentials, label? }
        register_rest_route(self::REST_NAMESPACE, '/composio-auth-configs', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'createAuthConfig'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // Deliverable-feedback proxies. The licence key + site id are injected
        // here; the browser never sends them. Backend: /api/feedback/*.
        register_rest_route(self::REST_NAMESPACE, '/feedback-pending', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'feedbackPending'],
            'permission_callback' => [Security::class, 'restMemberGatedPermissionCallback'],
        ]);
        foreach (['respond' => 'feedbackRespond', 'dismiss' => 'feedbackDismiss', 'opt-out' => 'feedbackOptOut', 'seen' => 'feedbackSeen'] as $route => $cb) {
            register_rest_route(self::REST_NAMESPACE, '/feedback-' . $route, [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [self::class, $cb],
                'permission_callback' => [Security::class, 'restMemberGatedPermissionCallback'],
            ]);
        }

        // POST /composio-auth-configs-update — update credentials/label.
        // Body: { id, credentials?, label? }
        register_rest_route(self::REST_NAMESPACE, '/composio-auth-configs-update', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'updateAuthConfig'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // POST /composio-auth-configs-delete — deactivate + cascade. Body: { id }
        register_rest_route(self::REST_NAMESPACE, '/composio-auth-configs-delete', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'deleteAuthConfig'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);
    }

    // ----------------------------------------------------------------------
    // Route handlers
    // ----------------------------------------------------------------------

    /**
     * How long a filtered catalog response is cached locally.
     *
     * The Connectors panel collects the whole ~1040-entry catalog to display the
     * ~22 slugs in ALLOWED_TOOLKITS. Against a backend that supports `all` that
     * is one request; against one that doesn't the client still walks the cursor,
     * ~6 sequential requests. Either way the catalog is global (identical for
     * every site) and already cached 24h on the backend, so re-fetching it per
     * panel open is pure waste and needless load on the shared API. 12h here
     * still picks up new toolkits within a day.
     */
    private const TOOLKIT_CACHE_TTL = 12 * HOUR_IN_SECONDS;

    public static function listToolkits(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $query = [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ];
        // `all` rides along so the client can ask for the whole catalog in one
        // request instead of walking the cursor a page at a time — the walk had
        // to cover every page because an allowed toolkit can land on any of
        // them (see filterToolkitsResponse). Backends without `all` support
        // ignore it and answer with a normal first page + next_cursor, which
        // the client still pages; it sends `limit` alongside `all` so that
        // fallback page is full-size rather than the backend's smaller default.
        foreach (['q', 'category', 'cursor', 'limit', 'all'] as $param) {
            $value = $request->get_param($param);
            if ($value !== null && $value !== '') {
                $query[$param] = (string) $value;
            }
        }

        // Cache per (cursor, limit, q, category) so a repeated page walk is served
        // locally. Keyed off the query only — never the license key or site id,
        // which don't affect the catalog and would just fragment the cache.
        //
        // The plugin version is in the key because ALLOWED_TOOLKITS is what we
        // filter by and it only ever changes in a plugin release: including the
        // version means an update that adds or removes a connector invalidates
        // every cached page immediately, instead of stranding the change for 12h.
        $cacheKey = 'wpos_composio_tk_' . md5(wp_json_encode([
            defined('WPOS_VERSION') ? WPOS_VERSION : '0',
            // The allowlist itself, so editing it busts the cache even when the
            // version constant hasn't moved (dev, or an unreleased build).
            md5(implode(',', self::ALLOWED_TOOLKITS)),
            $request->get_param('q'),
            $request->get_param('category'),
            $request->get_param('cursor'),
            $request->get_param('limit'),
            // Without this the one-shot full catalog and the default first page
            // would share a key and serve each other's payload.
            $request->get_param('all'),
        ]));

        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return self::withHiddenConnectors(new \WP_REST_Response($cached), $request, $licenseKey, $siteId);
        }

        $response = self::forwardGet('/api/composio/toolkits', $query);
        $filtered = self::filterToolkitsResponse($response);

        // Only cache a well-formed success. An error shape or an empty catalog is
        // almost always transient, and caching it would blank the panel for 12h.
        if ($filtered instanceof \WP_REST_Response && $filtered->get_status() === 200) {
            $data = $filtered->get_data();
            if (is_array($data) && !empty($data['toolkits'])) {
                set_transient($cacheKey, $data, self::TOOLKIT_CACHE_TTL);
            }
        }

        return self::withHiddenConnectors($filtered, $request, $licenseKey, $siteId);
    }

    /**
     * Overlay the per-account hidden-connector list (PostHog flags) on a catalog response. The catalog itself is
     * cached 12h and shared, so this is fetched fresh and never stored with it. Fails open: no list, nothing hidden.
     */
    private static function withHiddenConnectors($response, \WP_REST_Request $request, $licenseKey, $siteId) {
        if (!($response instanceof \WP_REST_Response)) return $response;
        $all = $request->get_param('all');
        if ($all !== '1' && $all !== 'true' && $all !== 1 && $all !== true) return $response;
        $data = $response->get_data();
        if (!is_array($data)) return $response;
        unset($data['hidden_connectors']);
        $hidden = self::forwardGet('/api/composio/hidden-connectors', ['licenseKey' => $licenseKey, 'siteId' => $siteId]);
        if ($hidden instanceof \WP_REST_Response && $hidden->get_status() === 200) {
            $h = $hidden->get_data();
            if (is_array($h) && isset($h['hidden_connectors']) && is_array($h['hidden_connectors'])) {
                $data['hidden_connectors'] = array_values($h['hidden_connectors']);
            }
        }
        $response->set_data($data);
        return $response;
    }

    /**
     * Restrict a /composio-toolkits response to ALLOWED_TOOLKITS. Leaves
     * next_cursor untouched — allowed toolkits can land anywhere in the
     * backend's ~1040-entry catalog, so whatever the client received has to
     * be covered in full: one `all` response, or every page of a cursor walk
     * against a backend without `all`. Either way we only filter the contents
     * down before they reach the client, and never shorten the walk.
     */
    private static function filterToolkitsResponse($response) {
        if (!($response instanceof \WP_REST_Response)) return $response;
        $data = $response->get_data();
        if (!is_array($data) || !isset($data['toolkits']) || !is_array($data['toolkits'])) {
            return $response;
        }
        $data['toolkits'] = array_values(array_filter(
            $data['toolkits'],
            static function ($toolkit) {
                return is_array($toolkit) && isset($toolkit['slug']) && self::isAllowedToolkit((string) $toolkit['slug']);
            }
        ));
        $response->set_data($data);
        return $response;
    }

    public static function listConnections(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $query = [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ];
        $status = $request->get_param('status');
        if (is_string($status) && $status !== '') {
            $query['status'] = $status;
        }

        return self::forwardGet('/api/composio/connections', $query);
    }

    public static function connect(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $scope = isset($body['scope']) ? (string) $body['scope'] : 'site';
        $toolkitSlug = isset($body['toolkitSlug']) ? (string) $body['toolkitSlug'] : '';
        $redirectAfter = isset($body['redirectAfter']) ? (string) $body['redirectAfter'] : '';

        if ($scope !== 'site' && $scope !== 'account') {
            return new \WP_REST_Response(['error' => 'scope must be "site" or "account"'], 400);
        }
        if ($toolkitSlug === '') {
            return new \WP_REST_Response(['error' => 'toolkitSlug required'], 400);
        }
        if (!self::isAllowedToolkit($toolkitSlug)) {
            return new \WP_REST_Response(['error' => 'Toolkit not available.'], 403);
        }

        return self::forwardPost('/api/composio/connect', [
            'licenseKey'    => $licenseKey,
            'siteId'        => $siteId,
            'scope'         => $scope,
            'toolkitSlug'   => $toolkitSlug,
            'redirectAfter' => $redirectAfter !== '' ? $redirectAfter : null,
        ]);
    }

    public static function shutterstockStatus(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forwardGet('/api/shutterstock/status', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    public static function shutterstockAuthUrl(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forwardGet('/api/shutterstock/oauth/connect-url', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    public static function shutterstockSearch(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $query = isset($body['query']) ? substr(sanitize_text_field((string) $body['query']), 0, 200) : '';
        if ($query === '') {
            return new \WP_REST_Response(['error' => 'query required'], 400);
        }

        return self::forwardPost('/api/shutterstock/search', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'query'      => $query,
            'page'       => isset($body['page']) ? max(1, (int) $body['page']) : 1,
        ]);
    }

    public static function shutterstockImport(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $ids = [];
        foreach ((array) ($body['imageIds'] ?? []) as $id) {
            $id = (string) $id;
            if (preg_match('/^\d{1,20}$/', $id)) $ids[] = $id;
        }
        $ids = array_slice(array_values(array_unique($ids)), 0, 12);
        if (empty($ids)) {
            return new \WP_REST_Response(['error' => 'imageIds required'], 400);
        }

        // Licensing + download + WP upload for several images: allow longer than the 30s default.
        return self::forwardPost('/api/shutterstock/import', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'imageIds'   => $ids,
            'query'      => isset($body['query']) ? substr(sanitize_text_field((string) $body['query']), 0, 200) : '',
        ], 120);
    }

    /**
     * Live status of the connect flow this site currently has in a popup.
     *
     * Read-only here; the backend does the promoting. Query: scope
     * ("site"|"account", default site) + toolkitSlug. Answers
     * { status, connected, ... } — see backend docs/composio-integration.md §5.
     */
    public static function connectStatus(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $scope = (string) ($request->get_param('scope') ?? '');
        if ($scope === '') $scope = 'site';
        $toolkitSlug = (string) ($request->get_param('toolkitSlug') ?? '');

        if ($scope !== 'site' && $scope !== 'account') {
            return new \WP_REST_Response(['error' => 'scope must be "site" or "account"'], 400);
        }
        if ($toolkitSlug === '') {
            return new \WP_REST_Response(['error' => 'toolkitSlug required'], 400);
        }
        if (!self::isAllowedToolkit($toolkitSlug)) {
            return new \WP_REST_Response(['error' => 'Toolkit not available.'], 403);
        }

        // siteId always rides along, as it does on connect: the backend needs it
        // for a site-scoped lookup and ignores it for an account-scoped one.
        return self::forwardGet('/api/composio/connect/status', [
            'licenseKey'  => $licenseKey,
            'siteId'      => $siteId,
            'scope'       => $scope,
            'toolkitSlug' => $toolkitSlug,
        ]);
    }

    public static function disconnect(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $rawId = isset($body['id']) ? $body['id'] : null;

        // Strict numeric validation — guards against the
        // Number('') === 0 / Boolean('false') === true patterns flagged in
        // feedback_validate_numeric_inputs_strictly. WP's intval('') is 0
        // and 0 would happily roundtrip through here without this guard.
        if (!is_numeric($rawId) || !preg_match('/^[1-9][0-9]{0,18}$/', (string) $rawId)) {
            return new \WP_REST_Response(['error' => 'Invalid connection id'], 400);
        }
        $connectionId = (int) $rawId;

        // Always forward siteId so the backend treats this as a LOCAL (site)
        // disconnect: disconnecting an account-wide connector from a site only
        // opts THIS site out — it does not delete the shared connection for
        // other sites or the dashboard. Global removal is dashboard-only (the
        // user-app forwarder sends no siteId). See backend routes/composio.js.
        $apiUrl = self::resolveApiUrl();
        $url = rtrim($apiUrl, '/')
             . '/api/composio/connections/' . $connectionId
             . '?licenseKey=' . rawurlencode($licenseKey)
             . '&siteId=' . rawurlencode($siteId);

        $response = wp_remote_request($url, [
            'method'    => 'DELETE',
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'        => 'application/json',
                'Accept'              => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE     => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION  => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
        ]);

        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code === 204) {
            return new \WP_REST_Response(null, 204);
        }
        $bodyDecoded = json_decode(wp_remote_retrieve_body($response), true);
        return new \WP_REST_Response(
            is_array($bodyDecoded) ? $bodyDecoded : ['error' => 'Disconnect failed'],
            $code ?: 500
        );
    }

    // ----------------------------------------------------------------------
    // BYO auth_configs — thin forwarders to backend /api/composio/auth-configs.
    // Credentials NEVER touch wp_options; they go directly to the backend,
    // which talks to Composio and stores encrypted copies in Postgres.
    // ----------------------------------------------------------------------

    public static function listAuthConfigs(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forwardGet('/api/composio/auth-configs', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    public static function createAuthConfig(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $scope       = isset($body['scope']) ? (string) $body['scope'] : 'site';
        $toolkitSlug = isset($body['toolkitSlug']) ? (string) $body['toolkitSlug'] : '';
        $authScheme  = isset($body['authScheme']) ? (string) $body['authScheme'] : '';
        $credentials = isset($body['credentials']) && is_array($body['credentials']) ? $body['credentials'] : [];
        $label       = isset($body['label']) ? (string) $body['label'] : null;

        if ($scope !== 'site' && $scope !== 'account') {
            return new \WP_REST_Response(['error' => 'scope must be "site" or "account"'], 400);
        }
        if ($toolkitSlug === '' || $authScheme === '') {
            return new \WP_REST_Response(['error' => 'toolkitSlug + authScheme required'], 400);
        }
        if (!self::isAllowedToolkit($toolkitSlug)) {
            return new \WP_REST_Response(['error' => 'Toolkit not available.'], 403);
        }

        return self::forwardPost('/api/composio/auth-configs', [
            'licenseKey'  => $licenseKey,
            'siteId'      => $scope === 'site' ? $siteId : null,
            'scope'       => $scope,
            'toolkitSlug' => $toolkitSlug,
            'authScheme'  => $authScheme,
            'credentials' => $credentials,
            'label'       => $label,
        ]);
    }

    public static function updateAuthConfig(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, , $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $rawId = isset($body['id']) ? $body['id'] : null;
        if (!is_numeric($rawId) || !preg_match('/^[1-9][0-9]{0,18}$/', (string) $rawId)) {
            return new \WP_REST_Response(['error' => 'Invalid auth config id'], 400);
        }
        $id = (int) $rawId;
        $credentials = isset($body['credentials']) && is_array($body['credentials']) ? $body['credentials'] : null;
        $label       = isset($body['label']) ? (string) $body['label'] : null;

        // Backend wants PATCH; we synthesise via wp_remote_request like
        // the existing disconnect route does.
        $apiUrl = self::resolveApiUrl();
        $url = rtrim($apiUrl, '/') . '/api/composio/auth-configs/' . $id;
        $payload = ['licenseKey' => $licenseKey];
        if ($credentials !== null) $payload['credentials'] = $credentials;
        if ($label       !== null) $payload['label']       = $label;

        $response = wp_remote_request($url, [
            'method'    => 'PATCH',
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'       => 'application/json',
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'body' => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code === 204) return new \WP_REST_Response(null, 204);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return new \WP_REST_Response(
            is_array($decoded) ? $decoded : ['error' => 'Update failed'],
            $code ?: 500
        );
    }

    public static function deleteAuthConfig(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, , $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $rawId = isset($body['id']) ? $body['id'] : null;
        if (!is_numeric($rawId) || !preg_match('/^[1-9][0-9]{0,18}$/', (string) $rawId)) {
            return new \WP_REST_Response(['error' => 'Invalid auth config id'], 400);
        }
        $id = (int) $rawId;

        $apiUrl = self::resolveApiUrl();
        $url = rtrim($apiUrl, '/') . '/api/composio/auth-configs/' . $id
             . '?licenseKey=' . rawurlencode($licenseKey);

        $response = wp_remote_request($url, [
            'method'    => 'DELETE',
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
        ]);
        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code === 204) return new \WP_REST_Response(null, 204);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return new \WP_REST_Response(
            is_array($decoded) ? $decoded : ['error' => 'Delete failed'],
            $code ?: 500
        );
    }

    // ----------------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------------

    /**
     * Resolve the (licenseKey, siteId) pair or return a 400 error response.
     */
    public static function feedbackPending(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forwardGet('/api/feedback/pending', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    public static function feedbackRespond(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $deliverableId = isset($body['deliverableId']) ? sanitize_text_field((string) $body['deliverableId']) : '';
        $rating = isset($body['rating']) ? (int) $body['rating'] : 0;
        if ($deliverableId === '' || $rating < 1 || $rating > 5) {
            return new \WP_REST_Response(['error' => 'deliverableId and a rating of 1-5 are required'], 400);
        }
        $comment = isset($body['comment']) ? mb_substr(sanitize_textarea_field((string) $body['comment']), 0, 2000) : '';

        return self::forwardPost('/api/feedback/respond', [
            'licenseKey'    => $licenseKey,
            'siteId'        => $siteId,
            'deliverableId' => $deliverableId,
            'rating'        => $rating,
            'comment'       => $comment !== '' ? $comment : null,
        ]);
    }

    public static function feedbackDismiss(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $deliverableId = isset($body['deliverableId']) ? sanitize_text_field((string) $body['deliverableId']) : '';
        if ($deliverableId === '') {
            return new \WP_REST_Response(['error' => 'deliverableId required'], 400);
        }

        return self::forwardPost('/api/feedback/dismiss', [
            'licenseKey'    => $licenseKey,
            'siteId'        => $siteId,
            'deliverableId' => $deliverableId,
        ]);
    }

    /**
     * The plugin's view beacon: fired once the user has had a delivered
     * page's preview open for its dwell time (or scrolled it), never on
     * mount alone. Only records that the view happened -- the backend still
     * waits for a settled turn before it ever asks for feedback.
     */
    public static function feedbackSeen(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $deliverableId = isset($body['deliverableId']) ? sanitize_text_field((string) $body['deliverableId']) : '';
        $url = isset($body['url']) ? sanitize_text_field((string) $body['url']) : '';
        if ($deliverableId === '' && $url === '') {
            return new \WP_REST_Response(['error' => 'deliverableId or url required'], 400);
        }

        return self::forwardPost('/api/feedback/seen', [
            'licenseKey'    => $licenseKey,
            'siteId'        => $siteId,
            'deliverableId' => $deliverableId !== '' ? $deliverableId : null,
            'url'           => $url !== '' ? $url : null,
        ]);
    }

    public static function feedbackOptOut(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forwardPost('/api/feedback/opt-out', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    private static function resolveCredentials(): array {
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');
        if (empty($licenseKey) || empty($siteId)) {
            return [null, null, new \WP_REST_Response([
                'error' => __('License not configured.', 'ai-agent-for-wpos'),
            ], 400)];
        }
        return [$licenseKey, $siteId, null];
    }

    private static function resolveApiUrl(): string {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }
        return $apiUrl;
    }

    private static function forwardGet(string $endpoint, array $query) {
        $apiUrl = self::resolveApiUrl();
        // NOTE: do NOT use add_query_arg here. WordPress's add_query_arg
        // (via its internal urlencode) drops trailing '=' characters from
        // values — so a base64 cursor "Mi0yMDA=" becomes "Mi0yMDA" on the
        // wire, and Composio responds 400. http_build_query encodes the
        // padding correctly to "Mi0yMDA%3D".
        $url = rtrim($apiUrl, '/') . $endpoint
             . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        $response = wp_remote_get($url, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
        ]);
        return self::unwrap($response);
    }

    private static function forwardPost(string $endpoint, array $payload, int $timeout = 30) {
        $apiUrl = self::resolveApiUrl();
        $url = rtrim($apiUrl, '/') . $endpoint;

        $response = wp_remote_post($url, [
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'       => 'application/json',
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'body'      => wp_json_encode($payload),
        ]);
        return self::unwrap($response);
    }

    private static function unwrap($response) {
        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        return new \WP_REST_Response(
            is_array($decoded) ? $decoded : ['raw' => $body],
            $code ?: 500
        );
    }
}
