<?php
/**
 * User REST Endpoints (Thin API)
 *
 * Provides CRUD operations for WordPress users, roles, and user meta.
 * Business logic and validation are handled by the backend MCP server.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

/**
 * Thin REST API for WordPress user operations
 */
class UserEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * Protected meta keys that cannot be modified via the API.
     */
    private const PROTECTED_META_KEYS = [
        'wp_capabilities',
        'wp_user_level',
        'session_tokens',
        'wp_user-settings',
        'wp_user-settings-time',
        'wp_dashboard_quick_press_last_post_id',
        'dismissed_wp_pointers',
        'rich_editing',
        'syntax_highlighting',
        'comment_shortcuts',
        'admin_color',
        'use_ssl',
        'show_admin_bar_front',
        'locale',
    ];

    /**
     * Capabilities that are an administrator in all but name.
     *
     * A per-user capability is the side door around guardAdministratorRole():
     * an "editor" who also holds install_plugins or promote_users can make
     * themselves an administrator in two clicks. So granting any of these asks
     * for the same explicit allow_administrator confirmation as the role does.
     */
    private const PRIVILEGED_CAPABILITIES = [
        'manage_options', 'install_plugins', 'activate_plugins', 'edit_plugins',
        'update_plugins', 'delete_plugins', 'install_themes', 'switch_themes',
        'edit_themes', 'update_themes', 'delete_themes', 'update_core',
        'create_users', 'edit_users', 'delete_users', 'promote_users',
        'remove_users', 'list_users', 'unfiltered_html', 'unfiltered_upload',
        'edit_files', 'import', 'export', 'customize', 'edit_theme_options',
        'manage_network', 'manage_sites', 'manage_network_users',
        'manage_network_plugins', 'manage_network_themes', 'manage_network_options',
        'upgrade_network', 'setup_network',
    ];

    /**
     * Privileged-to-GRANT capabilities that an ordinary editor holds anyway, so
     * holding one does not make an account a takeover target.
     */
    private const EDITOR_LEVEL_CAPABILITIES = ['unfiltered_html', 'unfiltered_upload', 'list_users', 'import', 'export'];

    /** Most overrides one request may carry. The whole core set is ~70. */
    private const MAX_CAPABILITY_OVERRIDES = 200;

    /**
     * Register the REST API routes.
     */
    public function register(): void
    {
        $this->registerRoutes();
    }

    /**
     * Register all routes.
     */
    public function registerRoutes(): void
    {
        // ========================================
        // User Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/users', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listUsers'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createUser'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/users/roles', [
            'methods' => 'GET',
            'callback' => [$this, 'listRoles'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/users/count', [
            'methods' => 'GET',
            'callback' => [$this, 'countUsers'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/users/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getUser'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateUser'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteUser'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/users/(?P<id>\d+)/meta', [
            'methods' => 'POST',
            'callback' => [$this, 'updateUserMeta'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    // ========================================
    // Permission Check
    // ========================================

    /**
     * Check permission for user endpoints.
     * All user routes require license + domain lock (user data is sensitive).
     */
    /**
     * Refuse to mint a WordPress administrator on a remote request's say-so.
     *
     * checkPermission() accepts an MCP API key and returns true without any
     * capability check — correct for reading posts, and far too much for this.
     * An administrator can install plugins, read every credential the site
     * holds, and create more administrators, so a key alone must not be able to
     * ask for one in passing: a wrong `role` field, a confused agent or a
     * leaked key would all be enough.
     *
     * A logged-in administrator working in wp-admin is a different caller and
     * is left alone — WordPress already lets them do this, and this endpoint is
     * not the place to take it away.
     *
     * Remote callers must say so explicitly with `allow_administrator: true`.
     * The point is not that the flag is hard to send; it is that it cannot
     * happen by accident, and that whoever sends it has decided to. WPOS sets
     * it only for a workspace OWNER (see siteUserService.js in the backend).
     *
     * WHY THE EXEMPTION IS A NONCE AND NOT A CAPABILITY. The obvious test for
     * "an administrator in their own admin" is current_user_can('manage_options'),
     * and it is wrong here: it was measured returning TRUE on a plain MCP-key
     * request carrying no session at all, as user 18730, the
     * `elementor_ultra_service` account, whose role holds manage_options. So
     * the capability branch swallowed every remote call and this guard never
     * once fired on the path it exists to protect.
     *
     * A capability answers "may this user do it", which a service account
     * legitimately may. The question here is "did a human ask", and only the
     * nonce answers that: it is issued to a browser session in wp-admin and
     * cannot be replayed by a key holder. Anything else, key or token or
     * service account, states the flag or is refused.
     *
     * @return \WP_REST_Response|null Response to return, or null to continue.
     */
    private function guardAdministratorRole(\WP_REST_Request $request, string $role, string $context = 'create')
    {
        if (strtolower($role) !== 'administrator') {
            return null;
        }

        return $this->guardPrivileged($request, $context);
    }

    /**
     * The confirmation behind guardAdministratorRole(), shared with capability
     * grants: a wp-admin nonce from a real administrator, or an explicit
     * allow_administrator: true. See guardAdministratorRole() for why.
     *
     * @return \WP_REST_Response|null Response to return, or null to continue.
     */
    private function guardPrivileged(\WP_REST_Request $request, string $context = 'create')
    {
        $nonce = $request->get_header('X-WP-Nonce');
        if (!empty($nonce) && wp_verify_nonce($nonce, 'wp_rest') && current_user_can('manage_options')) {
            return null; // a real administrator, working in their own admin
        }
        if ($request->get_param('allow_administrator') === true) {
            Security::logEvent('remote_administrator_created', [
                'route' => $request->get_route(),
                'ip' => Security::getClientIp(),
                'context' => $context,
            ]);
            return null;
        }

        Security::logEvent('remote_administrator_blocked', [
            'route' => $request->get_route(),
            'ip' => Security::getClientIp(),
            'context' => $context,
        ]);

        return new \WP_REST_Response([
            'error' => self::guardMessage($context),
            'code' => 'administrator_requires_confirmation',
        ], 403);
    }

    /** What the refused caller is told: the act it attempted, not always "creating". */
    private static function guardMessage(string $context): string
    {
        $needs = ' over the API requires allow_administrator: true. ';
        switch ($context) {
            case 'promote':
                return 'Granting the administrator role' . $needs
                    . 'An administrator can install plugins and read the credentials this site stores.';
            case 'capability':
                return 'Granting an administrator-level capability' . $needs
                    . 'It gives the account the same reach as an administrator.';
            case 'credentials':
                return 'Changing the email address or password of an administrator (or of an account holding administrator-level capabilities)'
                    . $needs . 'That is a login as that administrator.';
            case 'demote':
                return 'Demoting an administrator' . $needs
                    . 'It removes that person\'s access to the site.';
            default:
                return 'Creating a WordPress administrator' . $needs
                    . 'An administrator can install plugins and read the credentials this site stores.';
        }
    }

    /**
     * Is there an administrator other than $excludeId who could still log in
     * and run the site? On a network, a super admin counts.
     */
    private function otherAdministratorExists(int $excludeId): bool
    {
        $others = get_users(['role' => 'administrator', 'exclude' => [$excludeId], 'number' => 1, 'fields' => 'ID']);
        if (!empty($others)) {
            return true;
        }
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_super_admins')) {
            $target = get_userdata($excludeId);
            foreach ((array) get_super_admins() as $login) {
                if (!$target || strtolower((string) $login) !== strtolower((string) $target->user_login)) {
                    if (get_user_by('login', (string) $login)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Demoting an administrator (a lower role, or denying manage_options) is the
     * lock-out half of the takeover story: refused outright for the last
     * administrator whatever flag or nonce is sent, and for any other
     * administrator it takes the same confirmation as granting the role, which
     * the typed tools cannot send.
     *
     * @return \WP_REST_Response|null
     */
    private function guardAdministratorDemotion(\WP_REST_Request $request, \WP_User $user, ?string $newRole, ?array $capabilities)
    {
        $isAdministrator = in_array('administrator', (array) $user->roles, true)
            || (function_exists('is_multisite') && is_multisite() && function_exists('is_super_admin') && is_super_admin($user->ID));
        if (!$isAdministrator) {
            return null;
        }
        $demotesRole = $newRole !== null && strtolower($newRole) !== 'administrator';
        $deniesManage = is_array($capabilities) && ($capabilities['manage_options'] ?? null) === false;
        if (!$demotesRole && !$deniesManage) {
            return null;
        }
        if (!$this->otherAdministratorExists($user->ID)) {
            Security::logEvent('last_administrator_demotion_blocked', [
                'route' => $request->get_route(),
                'ip' => Security::getClientIp(),
            ]);
            return new \WP_REST_Response([
                'error' => 'Refusing to demote the only administrator of this site: nobody would be left to manage it. '
                    . 'Make another account an administrator first.',
                'code' => 'last_administrator',
            ], 409);
        }

        return $this->guardPrivileged($request, 'demote');
    }

    /**
     * Read the `capabilities` param: a map of capability => true (grant) or
     * false (deny), layered on top of the user's role the way wp-admin role
     * editors store them (WP_User::add_cap).
     *
     * Role slugs are refused as keys: add_cap('administrator') writes the ROLE
     * into wp_capabilities, which would walk straight past the role guard.
     *
     * @return array|\WP_REST_Response The normalized map, or an error response.
     */
    private function parseCapabilities($raw)
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || (count($raw) > 0 && array_is_list($raw))) {
            return new \WP_REST_Response([
                'error' => 'capabilities must be an object of capability => true|false, e.g. {"edit_posts": true, "delete_posts": false}',
                'code' => 'invalid_capabilities',
            ], 400);
        }
        if (count($raw) > self::MAX_CAPABILITY_OVERRIDES) {
            return new \WP_REST_Response([
                'error' => 'Too many capabilities in one request (max ' . self::MAX_CAPABILITY_OVERRIDES . ').',
                'code' => 'invalid_capabilities',
            ], 400);
        }

        $roleSlugs = array_keys(wp_roles()->roles);
        $caps = [];
        foreach ($raw as $cap => $grant) {
            $cap = (string) $cap;
            if (!preg_match('/^[a-z0-9_\-]{1,100}$/i', $cap) || !is_bool($grant)) {
                return new \WP_REST_Response([
                    'error' => 'Invalid capability entry: ' . $cap . ' (keys are capability names, values true or false).',
                    'code' => 'invalid_capabilities',
                ], 400);
            }
            if (in_array($cap, $roleSlugs, true) || in_array($cap, ['do_not_allow', 'exist'], true)) {
                return new \WP_REST_Response([
                    'error' => '"' . $cap . '" cannot be set as a capability. Use the role field for roles.',
                    'code' => 'invalid_capabilities',
                ], 400);
            }
            $caps[$cap] = $grant;
        }
        return $caps;
    }

    /** Refuse to grant an administrator-level capability without confirmation. */
    private function guardCapabilityGrants(\WP_REST_Request $request, array $caps)
    {
        $privileged = array_keys(array_filter(
            $caps,
            static fn ($grant, $cap) => $grant === true && in_array($cap, self::PRIVILEGED_CAPABILITIES, true),
            ARRAY_FILTER_USE_BOTH
        ));
        return $privileged ? $this->guardPrivileged($request, 'capability') : null;
    }

    /** Is this account an administrator, or does it hold any administrator-level capability? */
    private function isPrivilegedUser(\WP_User $user): bool
    {
        if (in_array('administrator', (array) $user->roles, true)) {
            return true;
        }
        if (function_exists('is_super_admin') && is_super_admin($user->ID)) {
            return true;
        }
        foreach (array_diff(self::PRIVILEGED_CAPABILITIES, self::EDITOR_LEVEL_CAPABILITIES) as $cap) {
            if ($user->has_cap($cap)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace the user's per-user capability overrides with $caps. Role entries
     * in wp_capabilities are left alone; everything else is cleared first, so
     * the map sent is the whole answer rather than a patch that accumulates.
     */
    private function applyCapabilities(\WP_User $user, array $caps): void
    {
        foreach ($this->capabilityOverrides($user) as $cap => $_) {
            $user->remove_cap($cap);
        }
        foreach ($caps as $cap => $grant) {
            $user->add_cap($cap, $grant);
        }
    }

    /** Capabilities set on this user directly, not through a role. */
    private function capabilityOverrides(\WP_User $user): array
    {
        $roleSlugs = array_keys(wp_roles()->roles);
        $out = [];
        foreach ((array) $user->caps as $cap => $grant) {
            if (!in_array($cap, $roleSlugs, true)) {
                $out[$cap] = (bool) $grant;
            }
        }
        return $out;
    }

    public function checkPermission(\WP_REST_Request $request)
    {
        /* Is this our own backend asking?
         *
         * Established here rather than further down only so the licence gate
         * can see it. The key is the same per-site secret the backend issued,
         * compared the same way with hash_equals; moving the comparison earlier
         * makes it no weaker.
         */
        $apiKey = $request->get_header('X-MCP-API-Key');
        $storedKey = Security::getMcpApiKey();
        $fromBackend = !empty($apiKey)
            && !empty($storedKey)
            && hash_equals($storedKey, $apiKey);

        /* SECURITY: user data is sensitive, so an unlicensed site does not hand
         * it out — with one exception, the backend that issued this site's key.
         *
         * Handing a site to a member deliberately clears its licence, so the
         * new holder lands on the licence screen and types their own key. With
         * this gate ahead of the key check, that locked the dashboard out of
         * the users list on every site it had just assigned, and the caller
         * being refused was the same service that had cleared the licence a
         * moment earlier and knows the site's licence state better than the
         * site does. A site cannot be both worth handing over and too
         * unlicensed to be administered while it changes hands.
         *
         * Nothing else moves. A browser or nonce caller still needs a live
         * licence, the domain lock below still runs for everyone, and who may
         * do what is still decided by workspace role in the backend, with the
         * administrator role reserved to the owner.
         */
        if (!$fromBackend && !Security::hasValidLicense()) {
            return new \WP_Error(
                'license_required',
                'User management operations require a valid license.',
                ['status' => 402]
            );
        }

        // SECURITY: Verify domain lock
        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']) {
            Security::logEvent('domain_lock_blocked_user_operation', [
                'code' => $domainCheck['code'],
                'ip' => Security::getClientIp(),
                'method' => $request->get_method(),
                'route' => $request->get_route(),
            ]);

            return new \WP_Error(
                'domain_lock_failed',
                $domainCheck['message'],
                ['status' => 403]
            );
        }

        // Check for WordPress nonce (admin UI requests)
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // Check for API key (MCP server requests). Already compared above.
        if ($fromBackend) {
            return true;
        }

        // Check for signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users even without nonce (for direct REST calls)
        if (current_user_can('manage_options')) {
            return true;
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /**
     * Verify a signed request token from the backend.
     */
    private function verifyRequestToken(string $token): bool
    {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded || !isset($decoded['timestamp'], $decoded['nonce'], $decoded['signature'])) {
                return false;
            }

            $age = time() - (int)$decoded['timestamp'];
            if ($age < 0 || $age > 300) {
                return false;
            }

            $siteId = get_option('wpos_site_id', '');
            $mcpApiKey = Security::getMcpApiKey();

            if (empty($mcpApiKey)) {
                return false;
            }

            $expectedSignature = hash_hmac(
                'sha256',
                $decoded['timestamp'] . $decoded['nonce'] . $siteId,
                $mcpApiKey
            );

            if (!hash_equals($expectedSignature, (string) $decoded['signature'])) {
                return false;
            }

            // Replay defense: a nonce is accepted only once per window (audit M5).
            return \WPOS\Rest\RequestNonceGuard::claim((string) $decoded['nonce']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ========================================
    // User Operations
    // ========================================

    /**
     * List users with filtering options.
     */
    public function listUsers(\WP_REST_Request $request): \WP_REST_Response
    {
        $role = $request->get_param('role');
        $search = $request->get_param('search');
        $per_page = (int) ($request->get_param('per_page') ?? 20);
        $page = (int) ($request->get_param('page') ?? 1);
        $orderby = $request->get_param('orderby') ?? 'registered';
        $order = $request->get_param('order') ?? 'DESC';

        $per_page = min(100, max(1, $per_page));
        $page = max(1, $page);

        // Validate orderby against allowlist
        $allowedOrderby = ['registered', 'display_name', 'user_login', 'user_email', 'ID', 'post_count'];
        if (!in_array($orderby, $allowedOrderby, true)) {
            $orderby = 'registered';
        }

        $args = [
            'number' => $per_page,
            'paged' => $page,
            'orderby' => $orderby,
            'order' => strtoupper($order) === 'ASC' ? 'ASC' : 'DESC',
        ];

        if ($role) {
            $args['role'] = $role;
        }

        if ($search) {
            $args['search'] = '*' . $search . '*';
            $args['search_columns'] = ['user_login', 'user_email', 'user_nicename', 'display_name'];
        }

        $query = new \WP_User_Query($args);
        $users = [];

        foreach ($query->get_results() as $user) {
            $users[] = $this->formatUserSummary($user);
        }

        return new \WP_REST_Response([
            'users' => $users,
            'total' => $query->get_total(),
            'pages' => ceil($query->get_total() / $per_page),
            'current_page' => $page,
        ]);
    }

    /**
     * Get a single user by ID.
     */
    public function getUser(\WP_REST_Request $request): \WP_REST_Response
    {
        $userId = (int) $request->get_param('id');
        $user = get_userdata($userId);

        if (!$user) {
            return new \WP_REST_Response([
                'error' => 'User not found',
                'user_id' => $userId,
            ], 404);
        }

        return new \WP_REST_Response($this->formatUserDetail($user));
    }

    /**
     * Create a new user.
     */
    public function createUser(\WP_REST_Request $request): \WP_REST_Response
    {
        /* `siteUsers.create` - MINTING A LOGIN ON A CUSTOMER'S WORDPRESS.
         *
         * Owner-only by default and never offered to an operator at all,
         * because it is a decision about the customer's site rather than about
         * who does the work: one more credential that exists, has to be
         * tracked, and outlives the assignment unless somebody deletes it.
         *
         * ONLY THE BROWSER PATH IS GATED HERE, and the limit is worth stating
         * plainly rather than papering over. checkPermission() admits two
         * callers: a signed-in administrator with a nonce, and our own backend
         * holding this site's MCP key. This gate binds the first. It cannot
         * bind the second, because the MCP transport authenticates a SITE
         * (site id + key) and carries no member identity at all - there is no
         * `wpUserId` on that request and nobody to resolve. The backend is the
         * only place that knows which member's session drove the agent, so the
         * agent-side half belongs in wp-mcp's create_user handler and is
         * recorded as an open gap rather than pretended away here.
         *
         * Detected by the nonce rather than by the absence of the key: a
         * browser request always carries one, a machine call never does. */
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            $state = Security::memberGrantState('canCreateSiteUsers');
            if ($state === Security::GRANT_UNREACHABLE) {
                return new \WP_REST_Response([
                    'error' => 'WPOS could not be reached to check your permissions, so no user was created. Try again in a moment.',
                    'code'  => 'permission_unavailable',
                ], 503);
            }
            if ($state !== Security::GRANT_ALLOWED) {
                Security::logEvent('site_user_create_denied', [
                    'reason' => 'siteUsers.create withheld',
                ]);
                return new \WP_REST_Response([
                    'error' => 'Your workspace owner has not given you permission to create WordPress users on this site.',
                    'code'  => 'site_users_create_forbidden',
                ], 403);
            }
        }

        $params = $request->get_json_params();

        $username = $params['username'] ?? '';
        $email = $params['email'] ?? '';
        $password = $params['password'] ?? wp_generate_password(24);
        $role = $params['role'] ?? 'subscriber';
        $firstName = $params['first_name'] ?? '';
        $lastName = $params['last_name'] ?? '';
        $displayName = $params['display_name'] ?? '';
        /* The rest of what wp-admin's Add New User screen collects. These were
           accepted by updateUser but dropped on the way in, so a caller could
           only set them by creating the user and immediately editing it. */
        $nickname = $params['nickname'] ?? '';
        $url = $params['url'] ?? '';
        $description = $params['description'] ?? '';

        if (empty($username)) {
            return new \WP_REST_Response([
                'error' => 'Username is required',
            ], 400);
        }

        if (empty($email)) {
            return new \WP_REST_Response([
                'error' => 'Email is required',
            ], 400);
        }

        if (!is_email($email)) {
            return new \WP_REST_Response([
                'error' => 'Invalid email address',
            ], 400);
        }

        if (username_exists($username)) {
            return new \WP_REST_Response([
                'error' => 'Username already exists',
            ], 409);
        }

        if (email_exists($email)) {
            return new \WP_REST_Response([
                'error' => 'Email already exists',
            ], 409);
        }

        // Validate role exists
        $wpRoles = wp_roles();
        if (!isset($wpRoles->roles[$role])) {
            return new \WP_REST_Response([
                'error' => 'Invalid role: ' . $role,
                'available_roles' => array_keys($wpRoles->roles),
            ], 400);
        }

        $guard = $this->guardAdministratorRole($request, $role);
        if ($guard !== null) {
            return $guard;
        }

        /* Checked before the insert so a refused grant leaves no half-made user. */
        $capabilities = $this->parseCapabilities($params['capabilities'] ?? null);
        if ($capabilities instanceof \WP_REST_Response) {
            return $capabilities;
        }
        $guard = $this->guardCapabilityGrants($request, $capabilities);
        if ($guard !== null) {
            return $guard;
        }

        $userId = wp_insert_user([
            'user_login' => $username,
            'user_email' => $email,
            'user_pass' => $password,
            'role' => $role,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'display_name' => $displayName ?: $username,
            // WordPress defaults nickname to the login when it is left empty,
            // and its own Add User screen treats it as required, so an empty
            // string here would be a worse answer than no answer.
            'nickname' => $nickname ?: $username,
            'user_url' => $url,
            'description' => $description,
        ]);

        if (is_wp_error($userId)) {
            return new \WP_REST_Response([
                'error' => $userId->get_error_message(),
            ], 400);
        }

        if ($capabilities) {
            $this->applyCapabilities(new \WP_User($userId), $capabilities);
        }

        /* wp-admin sends this from Add New User and the parameter was already
           being passed by WPOS, but nothing here ever read it: the checkbox
           was live in the UI and inert on the site. Default to sending, which
           is what WordPress does, so an omitted flag behaves like the screen
           it mirrors rather than silently going quiet. */
        $notificationSent = null;
        if (($params['send_user_notification'] ?? true) !== false) {
            require_once ABSPATH . 'wp-includes/pluggable.php';
            /* wp_new_user_notification() returns nothing and wp_mail() fails
               silently on a host with no mail transport, so the checkbox looked
               honoured while nobody got anything. Watch wp_mail's own outcome
               hooks and report it: WPOS sends the email itself when this is not
               true. Neither hook firing (a filter suppressed the email) counts as
               not sent. */
            $mailSucceeded = false;
            $mailFailed = false;
            $onSuccess = static function () use (&$mailSucceeded) { $mailSucceeded = true; };
            $onFailure = static function () use (&$mailFailed) { $mailFailed = true; };
            add_action('wp_mail_succeeded', $onSuccess);
            add_action('wp_mail_failed', $onFailure);
            try {
                wp_new_user_notification($userId, null, 'user');
            } catch (\Throwable $e) {
                $mailFailed = true;
            } finally {
                remove_action('wp_mail_succeeded', $onSuccess);
                remove_action('wp_mail_failed', $onFailure);
            }
            $notificationSent = $mailSucceeded && !$mailFailed;
        }

        $user = get_userdata($userId);
        $passwordGenerated = !isset($params['password']);

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'User created successfully',
            'password_generated' => $passwordGenerated,
            'notification_sent' => $notificationSent,
            'user' => $this->formatUserDetail($user),
        ], 201);
    }

    /**
     * Update an existing user.
     */
    public function updateUser(\WP_REST_Request $request): \WP_REST_Response
    {
        $userId = (int) $request->get_param('id');
        $user = get_userdata($userId);

        if (!$user) {
            return new \WP_REST_Response([
                'error' => 'User not found',
                'user_id' => $userId,
            ], 404);
        }

        $params = $request->get_json_params();
        $updateData = ['ID' => $userId];

        if (isset($params['email'])) {
            if (!is_email($params['email'])) {
                return new \WP_REST_Response(['error' => 'Invalid email address'], 400);
            }
            $existing = email_exists($params['email']);
            if ($existing && $existing !== $userId) {
                return new \WP_REST_Response(['error' => 'Email already in use by another user'], 409);
            }
            $updateData['user_email'] = $params['email'];
        }

        if (isset($params['first_name'])) {
            $updateData['first_name'] = $params['first_name'];
        }

        if (isset($params['last_name'])) {
            $updateData['last_name'] = $params['last_name'];
        }

        if (isset($params['display_name'])) {
            $updateData['display_name'] = $params['display_name'];
        }

        if (isset($params['nickname'])) {
            $updateData['nickname'] = $params['nickname'];
        }

        if (isset($params['password'])) {
            $updateData['user_pass'] = $params['password'];
        }

        if (isset($params['url'])) {
            $updateData['user_url'] = $params['url'];
        }

        if (isset($params['description'])) {
            $updateData['description'] = $params['description'];
        }

        // Handle role change
        if (isset($params['role'])) {
            $wpRoles = wp_roles();
            if (!isset($wpRoles->roles[$params['role']])) {
                return new \WP_REST_Response([
                    'error' => 'Invalid role: ' . $params['role'],
                    'available_roles' => array_keys($wpRoles->roles),
                ], 400);
            }
            /* Same confirmation as createUser, and for a stronger reason:
               promoting an existing account to administrator is the quieter
               half of the same act. Creating one leaves a new name in the
               users list; changing a role that is already there leaves
               nothing to notice. Guarding only the create path would have
               meant the flag could be walked around in two calls. */
            $guard = $this->guardAdministratorRole($request, (string) $params['role'], 'promote');
            if ($guard !== null) {
                return $guard;
            }

            $updateData['role'] = $params['role'];
        }

        /* Present = replace the user's overrides with this map ({} clears them);
           absent or null = leave them as they are. */
        $capabilities = null;
        if (isset($params['capabilities'])) {
            $capabilities = $this->parseCapabilities($params['capabilities']);
            if ($capabilities instanceof \WP_REST_Response) {
                return $capabilities;
            }
            $guard = $this->guardCapabilityGrants($request, $capabilities);
            if ($guard !== null) {
                return $guard;
            }
        }

        $guard = $this->guardAdministratorDemotion(
            $request,
            $user,
            isset($params['role']) ? (string) $params['role'] : null,
            is_array($capabilities) ? $capabilities : null
        );
        if ($guard !== null) {
            return $guard;
        }

        /* Taking over an existing privileged account is the same act as granting
           the role: a new email plus a password reset (or the reset alone) is a
           login as that administrator. The role/capability guards above only look
           at what is being GRANTED, so check the TARGET here. */
        $changesCredentials = isset($params['password'])
            || (isset($updateData['user_email']) && strtolower((string) $updateData['user_email']) !== strtolower((string) $user->user_email));
        if ($changesCredentials && $this->isPrivilegedUser($user)) {
            $guard = $this->guardPrivileged($request, 'credentials');
            if ($guard !== null) {
                return $guard;
            }
        }

        $result = wp_update_user($updateData);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'error' => $result->get_error_message(),
            ], 400);
        }

        if ($capabilities !== null) {
            $this->applyCapabilities(new \WP_User($userId), $capabilities);
        }

        $user = get_userdata($userId);

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'User updated successfully',
            'user' => $this->formatUserDetail($user),
        ]);
    }

    /**
     * Delete a user.
     */
    public function deleteUser(\WP_REST_Request $request): \WP_REST_Response
    {
        $userId = (int) $request->get_param('id');
        $user = get_userdata($userId);

        if (!$user) {
            return new \WP_REST_Response([
                'error' => 'User not found',
                'user_id' => $userId,
            ], 404);
        }

        // Safety: cannot delete user ID 1 (primary admin)
        if ($userId === 1) {
            return new \WP_REST_Response([
                'error' => 'Cannot delete the primary admin user (ID 1)',
            ], 403);
        }

        $reassignTo = $request->get_param('reassign');
        $reassignTo = $reassignTo !== null ? (int) $reassignTo : null;

        // Validate reassign user exists if specified
        if ($reassignTo !== null) {
            if ($reassignTo === $userId) {
                return new \WP_REST_Response([
                    'error' => 'Cannot reassign content to the user being deleted',
                ], 400);
            }
            if (!get_userdata($reassignTo)) {
                return new \WP_REST_Response([
                    'error' => 'Reassign target user not found',
                    'reassign_id' => $reassignTo,
                ], 404);
            }
        }

        // Include user deletion function if not available
        require_once ABSPATH . 'wp-admin/includes/user.php';

        $result = wp_delete_user($userId, $reassignTo);

        if (!$result) {
            return new \WP_REST_Response([
                'error' => 'Failed to delete user',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'User deleted successfully',
            'deleted_user_id' => $userId,
            'content_reassigned_to' => $reassignTo,
        ]);
    }

    /**
     * List all available roles with capabilities.
     */
    public function listRoles(\WP_REST_Request $request): \WP_REST_Response
    {
        $wpRoles = wp_roles();
        $roles = [];

        /* EVERY ROLE'S COUNT IN ONE QUERY, which is what makes this endpoint
         * usable on a site with real users on it.
         *
         * It used to run `count(get_users(['role' => $slug, 'fields' => 'ID']))`
         * once per role, inside the loop below. That is one unbounded user query
         * per role, each loading every matching ID into PHP just to measure the
         * array — so a site with eight roles and five thousand users paid eight
         * full scans to produce eight integers, and the dashboard panel that
         * fires this in parallel with the user list waited for all of them.
         *
         * count_users() is what WordPress core uses for its own Users screen: a
         * single grouped query returning `avail_roles`, a slug => count map, and
         * it honours the `count_users_queries` strategy filter that large
         * installs tune for exactly this.
         *
         * countUsers() three functions below has always called it. This endpoint
         * simply was not looking down its own file. */
        $counts = count_users();
        $byRole = is_array($counts['avail_roles'] ?? null) ? $counts['avail_roles'] : [];

        foreach ($wpRoles->roles as $slug => $role) {
            /* A role nobody holds is ABSENT from avail_roles rather than present
             * as zero, and it still needs a row: an empty role is a legitimate
             * thing to assign somebody to, so dropping it would take it out of
             * the picker. */
            $count = (int) ($byRole[$slug] ?? 0);
            $roles[] = [
                'slug' => $slug,
                'name' => translate_user_role($role['name']),
                'capabilities' => array_keys(array_filter(
                    \WPOS\Admin\AdminMenu::grantWposByDefault((array) $role['capabilities'])
                )),
                'user_count' => $count,
            ];
        }

        return new \WP_REST_Response([
            'roles' => $roles,
            'total' => count($roles),
        ]);
    }

    /**
     * Count users by role.
     */
    public function countUsers(\WP_REST_Request $request): \WP_REST_Response
    {
        $counts = count_users();

        return new \WP_REST_Response([
            'total' => $counts['total_users'],
            'by_role' => $counts['avail_roles'],
        ]);
    }

    /**
     * Update user meta (set or delete custom meta keys).
     */
    public function updateUserMeta(\WP_REST_Request $request): \WP_REST_Response
    {
        $userId = (int) $request->get_param('id');
        $user = get_userdata($userId);

        if (!$user) {
            return new \WP_REST_Response([
                'error' => 'User not found',
                'user_id' => $userId,
            ], 404);
        }

        $params = $request->get_json_params();
        $meta = $params['meta'] ?? [];

        if (empty($meta) || !is_array($meta)) {
            return new \WP_REST_Response([
                'error' => 'Meta parameter must be a non-empty object of key-value pairs',
            ], 400);
        }

        $updated = [];
        $errors = [];

        // Get the table prefix for protected key matching
        global $wpdb;
        $prefix = $wpdb->prefix;

        foreach ($meta as $key => $value) {
            // Check protected keys (with and without prefix)
            if (self::isProtectedMetaKey((string) $key, $prefix)) {
                $errors[] = "Protected meta key cannot be modified: {$key}";
                continue;
            }

            if ($value === null) {
                // Delete meta key
                delete_user_meta($userId, $key);
                $updated[$key] = null;
            } else {
                // Set/update meta key
                update_user_meta($userId, $key, $value);
                $updated[$key] = $value;
            }
        }

        $response = [
            'success' => true,
            'user_id' => $userId,
            'updated' => $updated,
        ];

        if (!empty($errors)) {
            $response['errors'] = $errors;
        }

        return new \WP_REST_Response($response);
    }

    /**
     * Is this user-meta key one WordPress reads roles or levels from?
     *
     * The role map lives in `{prefix}capabilities` and `{prefix}user_level`,
     * where the prefix is the blog prefix: `wp_` on a single site, `abc_` with
     * a custom table prefix, `wp_2_` for blog 2 on multisite. Comparing against
     * the literal `wp_capabilities` let `abc_capabilities` through. MySQL meta
     * lookups are case-insensitive, so the comparison is too.
     */
    public static function isProtectedMetaKey(string $key, ?string $prefix = null): bool
    {
        global $wpdb;
        /* MySQL matches wp_usermeta.meta_key accent-, case- and padding-insensitively
           (accents, zero-width and no-break spaces, trailing blanks, even a NUL),
           so a key that is not plain ASCII can be the role-map row under another
           spelling. Refuse those outright, before any compare. */
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $key) !== 1) {
            return true;
        }
        $key = strtolower($key);
        $prefixKey = strtolower((string) ($prefix ?? ($wpdb->prefix ?? '')));
        foreach (self::PROTECTED_META_KEYS as $protected) {
            $protected = strtolower($protected);
            if ($key === $protected || ($prefixKey !== '' && $key === $prefixKey . $protected)) {
                return true;
            }
            // The list carries the default "wp_" prefix; the same row exists under the real one.
            if (strncmp($protected, 'wp_', 3) === 0 && $prefixKey !== '' && $key === $prefixKey . substr($protected, 3)) {
                return true;
            }
        }
        $prefixes = [];
        foreach ([
            method_exists($wpdb, 'get_blog_prefix') ? $wpdb->get_blog_prefix() : '',
            $wpdb->prefix ?? '',
            $wpdb->base_prefix ?? '',
        ] as $p) {
            $prefixes[strtolower((string) $p)] = true;
        }
        foreach (array_keys($prefixes) as $p) {
            if ($key === $p . 'capabilities' || $key === $p . 'user_level') {
                return true;
            }
        }
        $base = strtolower((string) ($wpdb->base_prefix ?? $wpdb->prefix ?? 'wp_'));

        // Any blog of a network: {base_prefix}{blog_id}_capabilities.
        return preg_match('/^' . preg_quote($base, '/') . '\d+_(capabilities|user_level)$/', $key) === 1;
    }

    // ========================================
    // Formatting Helpers
    // ========================================

    /**
     * Format user data for list responses.
     */
    private function formatUserSummary(\WP_User $user): array
    {
        return [
            'id' => $user->ID,
            'username' => $user->user_login,
            'email' => $user->user_email,
            'display_name' => $user->display_name,
            'roles' => $user->roles,
            'registered' => $user->user_registered,
        ];
    }

    /**
     * Format full user data for detail responses.
     */
    private function formatUserDetail(\WP_User $user): array
    {
        $meta = get_user_meta($user->ID);
        $safeMeta = [];

        // Filter out protected/internal meta keys
        global $wpdb;
        $prefix = $wpdb->prefix;

        foreach ($meta as $key => $values) {
            $keyWithoutPrefix = preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $key);
            if (self::isProtectedMetaKey((string) $key, $prefix)) {
                continue;
            }
            // Skip internal WordPress meta
            if (strpos($key, $prefix) === 0 && in_array($keyWithoutPrefix, [
                'capabilities', 'user_level', 'user-settings', 'user-settings-time',
                'dashboard_quick_press_last_post_id',
            ], true)) {
                continue;
            }
            $safeMeta[$key] = count($values) === 1 ? $values[0] : $values;
        }

        return [
            'id' => $user->ID,
            'username' => $user->user_login,
            'email' => $user->user_email,
            'display_name' => $user->display_name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'nickname' => $user->nickname,
            'url' => $user->user_url,
            'description' => $user->description,
            'roles' => $user->roles,
            // Per-user grants (true) and denials (false) on top of the role.
            'capabilities' => (object) $this->capabilityOverrides($user),
            'registered' => $user->user_registered,
            'meta' => $safeMeta,
        ];
    }
}
