<?php
/**
 * WordPress Options (wp_options) REST Endpoints
 *
 * Provides endpoints for searching, inspecting, updating, and cleaning up
 * WordPress options. Supports autoload performance tuning and transient cleanup.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Core\OptionWrite;
use WPOS\Security\UserListPrivacy;

class OptionsEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * Options that cannot be modified (POST/PUT/DELETE) but can be read (GET).
     */
    /**
     * Permalink structure tags WordPress understands.
     */
    private const PERMALINK_TAGS = [
        '%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%',
        '%post_id%', '%postname%', '%category%', '%author%',
    ];

    /**
     * Tags that make a permalink unique per post. A structure without one of
     * these collapses every post onto the same URL.
     */
    private const PERMALINK_UNIQUE_TAGS = ['%post_id%', '%postname%'];

    private const BLOCKED_EXACT = [
        // Site-breaking. permalink_structure stays here because writing the raw
        // option leaves the cached rewrite_rules built for the old structure —
        // use POST /permalink-structure, which validates and flushes.
        'siteurl', 'home', 'permalink_structure', 'db_version', 'initial_db_version', 'db_upgraded',
        'WPLANG', 'blog_charset',
        // Security escalation
        'active_plugins', 'default_role', 'users_can_register', 'admin_email', 'new_admin_email',
        'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key',
        'auth_salt', 'secure_auth_salt', 'logged_in_salt', 'nonce_salt',
        // Code execution
        'template', 'stylesheet', 'current_theme', 'recently_activated', 'uninstall_plugins',
        'hack_file', 'file_uploads',
        // Internal state
        'cron', 'rewrite_rules', 'recently_edited',
        // Multisite
        'site_admins',
        // WPOS abilities on WordPress's official MCP adapter (D7). That door skips
        // WPOS credits, scopes and audit, so it opens only through the admin
        // Abilities route or wp_abilities_open_gate, which log it.
        'wpos_abilities_mcp_public',
    ];

    private const BLOCKED_PREFIXES = [
        'wpcursor_',    // Prevent self-modification through chat (pre-rename names; the wpos_ ones: RenameMigration::ownsOption below)
        'widget_',          // Complex serialized widget configs
        'sidebars_widgets', // Widget layout
        'wp_user_roles',    // Role definitions (any table prefix)
        'user_roles',       // Role definitions fallback
    ];

    public function __construct()
    {
    }

    /**
     * Register the REST API routes.
     */
    public function register(): void
    {
        $this->registerRoutes();
    }

    /**
     * Register all option routes.
     */
    public function registerRoutes(): void
    {
        // List/search options
        register_rest_route(self::NAMESPACE, '/options', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listOptions'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createOption'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Single option by name
        register_rest_route(self::NAMESPACE, '/options/(?P<name>.+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getOption'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateOption'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteOption'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Stats
        register_rest_route(self::NAMESPACE, '/options-stats', [
            'methods' => 'GET',
            'callback' => [$this, 'getStats'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Cleanup: transients
        register_rest_route(self::NAMESPACE, '/options-cleanup/transients', [
            'methods' => 'POST',
            'callback' => [$this, 'cleanupTransients'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Cleanup: batch autoload toggle
        register_rest_route(self::NAMESPACE, '/options-cleanup/autoload', [
            'methods' => 'POST',
            'callback' => [$this, 'updateAutoload'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Permalink structure — deliberately NOT reachable through the generic
        // option writer. Setting the raw option leaves rewrite_rules stale, so
        // every pretty URL 404s until something else flushes them. This route
        // validates the structure and flushes as one operation.
        register_rest_route(self::NAMESPACE, '/permalink-structure', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPermalinkStructure'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'setPermalinkStructure'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Privacy switches (PG-095). wpos_* options are off-limits to the
        // generic writer, so the owner and the agent change them here.
        register_rest_route(self::NAMESPACE, '/privacy', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPrivacy'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'setPrivacy'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
    }

    public function getPrivacy(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response(UserListPrivacy::view(), 200);
    }

    /**
     * {"hide_user_list": true|false}. The change applies from the next request.
     */
    public function setPrivacy(\WP_REST_Request $request): \WP_REST_Response
    {
        $raw = $request->get_param('hide_user_list');
        $on = is_bool($raw) ? $raw : (in_array($raw, ['true', '1', 1], true) ? true : (in_array($raw, ['false', '0', 0], true) ? false : null));
        if ($on === null) {
            return new \WP_REST_Response([
                'error' => 'hide_user_list is required (true or false).',
                'example' => ['hide_user_list' => true],
            ], 400);
        }
        UserListPrivacy::set($on);

        return new \WP_REST_Response(UserListPrivacy::view(), 200);
    }

    /**
     * Permission callback. Options writes and transient/autoload cleanup run
     * locally, so they are not licence-gated (WordPress.org guideline 5).
     * Protected options are still refused by the write handlers.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // Auth method 1: WordPress nonce (admin UI)
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // Auth method 2: MCP API key (backend MCP server)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Auth method 3: Signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users even without nonce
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
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate an option name is well-formed.
     * Rejects empty names and names with null bytes or excessive length.
     */
    private function isValidOptionName(string $name): bool
    {
        if (empty($name) || strlen($name) > 191) {
            return false;
        }
        // Reject null bytes and control characters
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $name)) {
            return false;
        }
        return true;
    }

    /**
     * Check if an option name is blocked from modification.
     */
    private function isBlocked(string $name): bool
    {
        return self::isBlockedName($name);
    }

    /** The blocklist, callable without an instance (the undo ledger reuses it so it never stores a blocked option). */
    public static function isBlockedName(string $name): bool
    {
        /* wp_options.option_name is matched case-, accent- and padding-insensitively
           by MySQL: "Default_Role", "default_role " and "d\u{E9}fault_role" all hit the
           real default_role row. Anything outside printable ASCII could be a
           look-alike of a protected row, so it is blocked; the rest is compared
           lowercased and trimmed. */
        if (preg_match('/\A[\x20-\x7E]+\z/', $name) !== 1) {
            return true;
        }
        $name = strtolower(trim($name));

        // Exact match
        foreach (self::BLOCKED_EXACT as $blocked) {
            if ($name === strtolower($blocked)) {
                return true;
            }
        }

        // Prefix match
        foreach (self::BLOCKED_PREFIXES as $prefix) {
            if (strpos($name, strtolower($prefix)) === 0) {
                return true;
            }
        }

        // The plugin's own options under their wpos_ names (licence, keys, ...).
        if (\WPOS\Core\RenameMigration::ownsOption($name)) {
            return true;
        }

        return self::isRoleMapOption($name);
    }

    /**
     * The role map is stored as `{prefix}user_roles`: the blog prefix, the base
     * prefix, or `{base_prefix}{blog_id}_user_roles` for a network blog.
     */
    private static function isRoleMapOption(string $lowerName): bool
    {
        global $wpdb;
        $prefixes = [];
        foreach ([
            method_exists($wpdb, 'get_blog_prefix') ? $wpdb->get_blog_prefix() : '',
            $wpdb->prefix ?? '',
            $wpdb->base_prefix ?? '',
        ] as $p) {
            $prefixes[strtolower((string) $p)] = true;
        }
        foreach (array_keys($prefixes) as $p) {
            if ($lowerName === $p . 'user_roles') {
                return true;
            }
        }
        $base = strtolower((string) ($wpdb->base_prefix ?? $wpdb->prefix ?? 'wp_'));

        return preg_match('/^' . preg_quote($base, '/') . '\d+_user_roles$/', $lowerName) === 1;
    }

    /**
     * Format an option value for API response.
     * Deserializes serialized values to JSON-friendly format.
     */
    private function formatValue(?string $rawValue, bool $truncate = false, int $maxLen = 500): array
    {
        if ($rawValue === null) {
            $rawValue = '';
        }
        $isSerialized = is_serialized($rawValue);
        $displayValue = $rawValue;

        if ($isSerialized) {
            $unserialized = maybe_unserialize($rawValue);
            $displayValue = json_encode($unserialized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($displayValue === false) {
                $displayValue = $rawValue;
            }
        }

        $truncated = false;
        if ($truncate && mb_strlen($displayValue) > $maxLen) {
            $displayValue = mb_substr($displayValue, 0, $maxLen);
            $truncated = true;
        }

        return [
            'value' => $displayValue,
            'is_serialized' => $isSerialized,
            'truncated' => $truncated,
            'size_bytes' => strlen($rawValue),
        ];
    }

    /**
     * GET /v2/options — List/search options with pagination & filters.
     */
    public function listOptions(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $search = $request->get_param('search');
        $autoload = $request->get_param('autoload');
        $excludeTransients = $request->get_param('exclude_transients') !== 'false';
        $perPage = min(200, max(1, (int) ($request->get_param('per_page') ?: 50)));
        $page = max(1, (int) ($request->get_param('page') ?: 1));
        $orderby = $request->get_param('orderby') ?: 'option_name';
        $order = strtoupper($request->get_param('order') ?: 'ASC') === 'DESC' ? 'DESC' : 'ASC';

        // Validate orderby (value_length handled specially in ORDER BY clause)
        $allowedOrderby = ['option_name', 'option_id', 'value_length'];
        if (!in_array($orderby, $allowedOrderby, true)) {
            $orderby = 'option_name';
        }

        $where = [];
        $params = [];

        // Search filter
        if ($search) {
            // First escape SQL LIKE wildcards (%, _) in the raw input
            // Then convert user wildcards (*) to SQL wildcards (%)
            $searchSql = $wpdb->esc_like($search);
            $searchSql = str_replace('*', '%', $searchSql);
            if (strpos($searchSql, '%') === false) {
                $searchSql = '%' . $searchSql . '%';
            }
            $where[] = 'option_name LIKE %s';
            $params[] = $searchSql;
        }

        // Autoload filter
        if ($autoload !== null && $autoload !== '') {
            $autoloadValues = ['yes', 'no', 'on', 'off', 'auto'];
            if (in_array($autoload, $autoloadValues, true)) {
                $where[] = 'autoload = %s';
                $params[] = $autoload;
            }
        }

        // Exclude transients
        if ($excludeTransients) {
            $where[] = "option_name NOT LIKE %s";
            $params[] = '_transient_%';
            $where[] = "option_name NOT LIKE %s";
            $params[] = '_site_transient_%';
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // Value length ordering requires a subquery
        $orderClause = "ORDER BY {$orderby} {$order}";
        if ($orderby === 'value_length') {
            $orderClause = "ORDER BY LENGTH(option_value) {$order}";
        }

        $offset = ($page - 1) * $perPage;

        // Count total
        $countSql = "SELECT COUNT(*) FROM {$wpdb->options} {$whereClause}";
        if (!empty($params)) {
            $total = (int) $wpdb->get_var($wpdb->prepare($countSql, ...$params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- WHERE/ORDER are built only from fixed fragments with %s placeholders and allowlisted column/direction; values go through prepare()
        } else {
            $total = (int) $wpdb->get_var($countSql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no WHERE fragments in this branch: the query is the fixed COUNT over the options table
        }

        // Fetch results
        $sql = "SELECT option_id, option_name, option_value, autoload FROM {$wpdb->options} {$whereClause} {$orderClause} LIMIT %d OFFSET %d";
        $allParams = array_merge($params, [$perPage, $offset]);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$allParams)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- WHERE/ORDER are built only from fixed fragments with %s placeholders and allowlisted column/direction; values go through prepare()

        $options = [];
        foreach ($rows as $row) {
            $formatted = $this->formatValue($row->option_value, true);
            $options[] = [
                'option_id' => (int) $row->option_id,
                'option_name' => $row->option_name,
                'option_value' => $formatted['value'],
                'autoload' => $row->autoload,
                'is_serialized' => $formatted['is_serialized'],
                'truncated' => $formatted['truncated'],
                'size_bytes' => $formatted['size_bytes'],
            ];
        }

        return new \WP_REST_Response([
            'options' => $options,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => (int) ceil($total / $perPage),
        ], 200);
    }

    /**
     * GET /v2/options/{name} — Get single option with full value.
     */
    public function getOption(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $name = $request->get_param('name');

        if (empty($name)) {
            return new \WP_REST_Response(['error' => 'Option name is required'], 400);
        }

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_id, option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));

        if (!$row) {
            // Transients are only rows in wp_options when there is NO persistent
            // object cache. With Redis/Memcached in front (WP Engine, most
            // managed hosts) they live in the cache and this table never sees
            // them — so a raw-SQL lookup reported "not found" for a transient
            // that demonstrably existed. Ask the transient API before giving up.
            $transient = $this->readTransient($name);
            if ($transient !== null) {
                $formatted = $this->formatValue(maybe_serialize($transient['value']), false);

                return new \WP_REST_Response([
                    'option_id' => null,
                    'option_name' => $name,
                    'option_value' => $formatted['value'],
                    'autoload' => 'no',
                    'is_serialized' => $formatted['is_serialized'] ?? false,
                    'size_bytes' => strlen((string) maybe_serialize($transient['value'])),
                    'is_blocked' => $this->isBlocked($name),
                    'storage' => 'object_cache',
                    'note' => 'Stored in the persistent object cache, not the wp_options table.',
                ], 200);
            }

            return new \WP_REST_Response(['error' => 'Option not found: ' . $name], 404);
        }

        $formatted = $this->formatValue($row->option_value, false);

        return new \WP_REST_Response([
            'option_id' => (int) $row->option_id,
            'option_name' => $row->option_name,
            'option_value' => $formatted['value'],
            'autoload' => $row->autoload,
            'is_serialized' => $formatted['is_serialized'],
            'size_bytes' => $formatted['size_bytes'],
            'is_blocked' => $this->isBlocked($row->option_name),
        ], 200);
    }

    /**
     * POST /v2/options — Create a new option.
     * Body: { name, value, autoload?, serialized? }
     */
    public function createOption(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $name = $request->get_param('name');
        $value = $request->get_param('value');
        $autoload = $request->get_param('autoload') ?: 'no';
        $serialized = (bool) $request->get_param('serialized');

        if (!$this->isValidOptionName($name)) {
            return new \WP_REST_Response(['error' => 'Invalid option name. Must be 1-191 characters with no control characters.'], 400);
        }

        if ($this->isBlocked($name)) {
            return new \WP_REST_Response([
                'error' => "Option '{$name}' is protected and cannot be created through the API.",
            ], 403);
        }

        // Validate autoload value
        if (!in_array($autoload, ['yes', 'no', 'on', 'off', 'auto'], true)) {
            return new \WP_REST_Response(['error' => "Invalid autoload value '{$autoload}'. Must be: yes, no, on, off, auto."], 400);
        }

        // Check if already exists (can't use get_option — returns false for both missing AND false-valued options)
        $exists = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));
        if ($exists) {
            return new \WP_REST_Response(['error' => "Option '{$name}' already exists. Use PUT to update."], 409);
        }

        // Handle serialized values
        if ($serialized && is_string($value)) {
            $decoded = json_decode($value, true);
            if ($decoded !== null || $value === 'null') {
                $value = $decoded;
            }
        }

        $result = add_option($name, $value, '', $autoload);

        if (!$result) {
            return new \WP_REST_Response(['error' => 'Failed to create option'], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'option_name' => $name,
            'message' => "Option '{$name}' created successfully.",
        ], 201);
    }

    /**
     * PUT /v2/options/{name} — Update an existing option.
     * Body: { value?, autoload?, serialized? }
     */
    public function updateOption(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $name = $request->get_param('name');

        if (!$this->isValidOptionName($name)) {
            return new \WP_REST_Response(['error' => 'Invalid option name.'], 400);
        }

        if ($this->isBlocked($name)) {
            $response = [
                'error' => "Option '{$name}' is protected and cannot be modified through the API.",
                'reason' => 'This option is on the security blocklist because modifying it could break or compromise your site.',
            ];
            // Some blocked options have a safe, purpose-built route. Say so
            // instead of leaving the caller at a dead end.
            if ($name === 'permalink_structure') {
                $response['use_instead'] = 'POST ' . self::NAMESPACE . '/permalink-structure';
                $response['reason'] = 'Writing this option directly leaves the cached rewrite rules built for the '
                    . 'old structure, so every pretty URL 404s. Use the dedicated route, which validates the '
                    . 'structure and flushes the rewrite rules in one step.';
            }

            return new \WP_REST_Response($response, 403);
        }

        // Check exists
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));

        if (!$exists) {
            return new \WP_REST_Response(['error' => 'Option not found: ' . $name], 404);
        }

        $updated = false;
        $warning = null;

        // Update value if provided
        $value = $request->get_param('value');
        if ($value !== null) {
            $serialized = (bool) $request->get_param('serialized');
            if ($serialized && is_string($value)) {
                $decoded = json_decode($value, true);
                if ($decoded !== null || $value === 'null') {
                    $value = $decoded;
                }
            }
            // A plugin listener on update_option_{$name} may throw after the row is
            // written (Elementor's kit sync of blogname / blogdescription does when no
            // WordPress user is acting). OptionWrite catches it, so the caller hears
            // what happened instead of a 500 for a change that was made.
            $write = $this->writeAsActingUser($request, $name, $value);
            if ($write['error'] !== null) {
                if (!$write['saved']) {
                    return new \WP_REST_Response([
                        'error' => "Option '{$name}' was not updated: a plugin hooked to the change failed: " . $write['error'],
                    ], 500);
                }
                $warning = "Option '{$name}' was saved, but a plugin's follow-up to the change failed: " . $write['error'];
                if (in_array($name, ['blogname', 'blogdescription'], true) && defined('ELEMENTOR_VERSION')) {
                    $warning .= ' Elementor copies the site title and tagline into its Site Settings (the active kit), '
                        . 'which may still show the old value until they are saved in Elementor.';
                }
            }
            $updated = true;
        }

        // Update autoload if provided
        $autoload = $request->get_param('autoload');
        if ($autoload !== null) {
            $validAutoload = ['yes', 'no', 'on', 'off', 'auto'];
            if (!in_array($autoload, $validAutoload, true)) {
                return new \WP_REST_Response([
                    'error' => "Invalid autoload value '{$autoload}'. Must be: yes, no, on, off, auto.",
                ], 400);
            }
            $wpdb->update(
                $wpdb->options,
                ['autoload' => $autoload],
                ['option_name' => $name],
                ['%s'],
                ['%s']
            );
            self::forgetOptionCaches($name);
            $updated = true;
        }

        if (!$updated) {
            return new \WP_REST_Response(['error' => 'No value or autoload provided to update'], 400);
        }

        $response = [
            'success' => true,
            'option_name' => $name,
            'message' => "Option '{$name}' updated successfully.",
        ];
        if ($warning !== null) {
            $response['warning'] = $warning;
        }

        return new \WP_REST_Response($response, 200);
    }

    /**
     * Write the option, as the acting WordPress user when an X-MCP-API-Key call
     * names one (X-WPCursor-Acting-User-Id) who may manage options, so listeners
     * that check the current user's capabilities (Elementor's kit sync) see that
     * person. RouteCapabilityGate has already refused the request when the header
     * names someone without manage_options; this only resolves the same user.
     * Without such a user the write runs as the request already does.
     *
     * @param mixed $value
     * @return array{saved: bool, error: ?string}
     */
    private function writeAsActingUser(\WP_REST_Request $request, string $name, $value): array
    {
        $previous = get_current_user_id();
        $acting = $this->keyActingUserId($request);
        $switch = $acting > 0 && $acting !== $previous;
        if ($switch) {
            wp_set_current_user($acting);
        }
        try {
            return OptionWrite::update($name, $value);
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /** The user an MCP-key request acts for, when it names one who may manage options; 0 otherwise. */
    private function keyActingUserId(\WP_REST_Request $request): int
    {
        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        $header = (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        if ($apiKey === '' || $header === '' || !ctype_digit($header)) {
            return 0;
        }
        $storedKey = Security::getMcpApiKey();
        if (empty($storedKey) || !hash_equals($storedKey, $apiKey)) {
            return 0;
        }
        $user = get_userdata((int) $header);

        return $user instanceof \WP_User && user_can($user, 'manage_options') ? (int) $user->ID : 0;
    }

    /**
     * DELETE /v2/options/{name} — Delete an option.
     */
    public function deleteOption(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $name = $request->get_param('name');

        if (!$this->isValidOptionName($name)) {
            return new \WP_REST_Response(['error' => 'Invalid option name.'], 400);
        }

        if ($this->isBlocked($name)) {
            return new \WP_REST_Response([
                'error' => "Option '{$name}' is protected and cannot be deleted through the API.",
            ], 403);
        }

        // Can't use get_option — returns false for both missing AND false-valued options
        $exists = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));
        if (!$exists) {
            return new \WP_REST_Response(['error' => 'Option not found: ' . $name], 404);
        }

        $result = delete_option($name);

        if (!$result) {
            return new \WP_REST_Response(['error' => 'Failed to delete option'], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'option_name' => $name,
            'message' => "Option '{$name}' deleted successfully.",
        ], 200);
    }

    /**
     * GET /v2/options-stats — Autoload stats, counts, top 20 bloated.
     */
    public function getStats(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $totalOptions = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");

        $autoloadedCount = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto')"
        );

        $autoloadedSize = (int) $wpdb->get_var(
            "SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto')"
        );

        $nonAutoloadedCount = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ('no', 'off')"
        );

        $transientCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            '_transient_%',
            '_site_transient_%'
        ));

        // Count expired transients
        $now = time();
        $expiredTransientCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} a
             INNER JOIN {$wpdb->options} b ON b.option_name = CONCAT('_transient_timeout_', SUBSTRING(a.option_name, 12))
             WHERE a.option_name LIKE %s
             AND a.option_name NOT LIKE %s
             AND b.option_value < %d",
            '_transient_%',
            '_transient_timeout_%',
            $now
        ));

        // Also count expired site transients
        $expiredSiteTransientCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} a
             INNER JOIN {$wpdb->options} b ON b.option_name = CONCAT('_site_transient_timeout_', SUBSTRING(a.option_name, 17))
             WHERE a.option_name LIKE %s
             AND a.option_name NOT LIKE %s
             AND b.option_value < %d",
            '_site_transient_%',
            '_site_transient_timeout_%',
            $now
        ));

        $totalExpired = $expiredTransientCount + $expiredSiteTransientCount;

        // Top 20 largest autoloaded options
        // Only fetch first 20 bytes of value to check serialization (avoid loading huge values)
        $topAutoloaded = $wpdb->get_results(
            "SELECT option_name, LENGTH(option_value) AS size_bytes, LEFT(option_value, 20) AS value_prefix
             FROM {$wpdb->options}
             WHERE autoload IN ('yes', 'on', 'auto')
             ORDER BY LENGTH(option_value) DESC
             LIMIT 20"
        );

        $topList = [];
        foreach ($topAutoloaded as $row) {
            // Serialized values start with a: s: i: b: O: or similar patterns
            $prefix = $row->value_prefix;
            $isSerialized = (
                preg_match('/^[aOsibd]:\d/', $prefix) === 1 ||
                $prefix === 'N;'
            );
            $topList[] = [
                'name' => $row->option_name,
                'size_bytes' => (int) $row->size_bytes,
                'is_serialized' => $isSerialized,
            ];
        }

        return new \WP_REST_Response([
            'total_options' => $totalOptions,
            'autoloaded_count' => $autoloadedCount,
            'autoloaded_size_bytes' => $autoloadedSize,
            'non_autoloaded_count' => $nonAutoloadedCount,
            'transient_count' => $transientCount,
            'expired_transient_count' => $totalExpired,
            'top_autoloaded' => $topList,
        ], 200);
    }

    /**
     * POST /v2/options-cleanup/transients — Delete expired (or all) transients.
     * Body: { purge_all?: boolean }
     */
    public function cleanupTransients(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $purgeAll = (bool) $request->get_param('purge_all');
        $deleted = 0;

        if ($purgeAll) {
            // Delete ALL transients (data + timeout rows)
            $deleted += (int) $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    '_transient_%',
                    '_site_transient_%'
                )
            );
        } else {
            // Delete only expired transients
            $now = time();

            // Expired regular transients
            $expired = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                 AND option_value < %d",
                '_transient_timeout_%',
                $now
            ));

            foreach ($expired as $timeout_name) {
                $transient_name = '_transient_' . substr($timeout_name, strlen('_transient_timeout_'));
                delete_option($transient_name);
                delete_option($timeout_name);
                $deleted++;
            }

            // Expired site transients
            $expiredSite = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                 AND option_value < %d",
                '_site_transient_timeout_%',
                $now
            ));

            foreach ($expiredSite as $timeout_name) {
                $transient_name = '_site_transient_' . substr($timeout_name, strlen('_site_transient_timeout_'));
                delete_option($transient_name);
                delete_option($timeout_name);
                $deleted++;
            }
        }

        return new \WP_REST_Response([
            'success' => true,
            'deleted_count' => $deleted,
            'purge_all' => $purgeAll,
            'message' => $purgeAll
                ? "Deleted all {$deleted} transient rows."
                : "Deleted {$deleted} expired transients.",
        ], 200);
    }

    /**
     * POST /v2/options-cleanup/autoload — Batch toggle autoload for multiple options.
     * Body: { options: [ { name: "...", autoload: "yes"|"no"|"auto" } ] }
     */
    public function updateAutoload(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $options = $request->get_param('options');
        if (is_string($options)) {
            $decoded = json_decode($options, true);
            $options = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($options) || empty($options)) {
            return new \WP_REST_Response(['error' => 'Options array is required'], 400);
        }

        $updated = 0;
        $blocked = [];
        $notFound = [];

        $validAutoload = ['yes', 'no', 'on', 'off', 'auto'];
        $invalid = [];

        foreach ($options as $opt) {
            $name = $opt['name'] ?? '';
            $autoload = $opt['autoload'] ?? '';

            if (empty($name) || empty($autoload)) {
                continue;
            }

            if (!in_array($autoload, $validAutoload, true)) {
                $invalid[] = $name;
                continue;
            }

            if ($this->isBlocked($name)) {
                $blocked[] = $name;
                continue;
            }

            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ));

            if (!$exists) {
                $notFound[] = $name;
                continue;
            }

            $wpdb->update(
                $wpdb->options,
                ['autoload' => $autoload],
                ['option_name' => $name],
                ['%s'],
                ['%s']
            );
            self::forgetOptionCaches($name);
            $updated++;
        }

        $response = [
            'success' => true,
            'updated_count' => $updated,
            'message' => "Updated autoload for {$updated} options.",
        ];

        if (!empty($blocked)) {
            $response['blocked'] = $blocked;
        }
        if (!empty($notFound)) {
            $response['not_found'] = $notFound;
        }
        if (!empty($invalid)) {
            $response['invalid_autoload'] = $invalid;
        }

        return new \WP_REST_Response($response, 200);
    }

    /**
     * Drop what WordPress keeps in the object cache about one option after a
     * raw `$wpdb->update()` of its row (autoload). Such an UPDATE bypasses
     * update_option(), so the 'alloptions' blob would keep (or lack) the option
     * and the next get_option() in this or a later request would disagree with
     * the table.
     */
    private static function forgetOptionCaches(string $name): void
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($name, 'options');
    }

    /**
     * Resolve a `_transient_` / `_site_transient_` name through the transient
     * API, which reads whichever backing store is actually in use.
     *
     * @return array{value: mixed}|null Null when the name is not a transient,
     *                                  or the transient is absent/expired.
     */
    private function readTransient(string $name): ?array
    {
        if (strpos($name, '_transient_timeout_') === 0
            || strpos($name, '_site_transient_timeout_') === 0
        ) {
            // Timeout companions are bookkeeping; there is no value to return.
            return null;
        }

        if (strpos($name, '_site_transient_') === 0) {
            $value = get_site_transient(substr($name, strlen('_site_transient_')));
        } elseif (strpos($name, '_transient_') === 0) {
            $value = get_transient(substr($name, strlen('_transient_')));
        } else {
            return null;
        }

        // get_transient() returns false for both "absent" and "stored false".
        // Treat false as absent: the caller gets the 404 it would have got
        // anyway, so this can only add information, never remove it.
        return $value === false ? null : ['value' => $value];
    }

    /**
     * Read the current permalink structure.
     */
    public function getPermalinkStructure(\WP_REST_Request $request): \WP_REST_Response
    {
        $structure = (string) get_option('permalink_structure', '');

        return new \WP_REST_Response([
            'structure' => $structure,
            'is_plain' => $structure === '',
            'sample_url' => $this->samplePermalinkUrl(),
            'available_tags' => self::PERMALINK_TAGS,
        ], 200);
    }

    /**
     * Set the permalink structure and flush the rewrite rules.
     *
     * `permalink_structure` stays on the generic writer's blocklist on purpose:
     * update_option() writes the string but leaves the cached `rewrite_rules`
     * option built for the OLD structure, so every pretty URL 404s until
     * something else happens to flush. This route does both halves, and
     * validates the structure first so a typo can't take the site's URLs down.
     */
    public function setPermalinkStructure(\WP_REST_Request $request): \WP_REST_Response
    {
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        if (!array_key_exists('structure', $params)) {
            return new \WP_REST_Response([
                'error' => 'structure is required (string). Use "" or "plain" for default ?p=123 URLs.',
                'example' => ['structure' => '/blog/%postname%/'],
                'available_tags' => self::PERMALINK_TAGS,
            ], 400);
        }

        $structure = $params['structure'];
        if (!is_string($structure)) {
            return new \WP_REST_Response([
                'error' => 'structure must be a string. Received: ' . gettype($structure),
            ], 400);
        }
        $structure = trim($structure);

        if ($structure === '' || strtolower($structure) === 'plain') {
            $normalized = '';
        } else {
            // Mirror wp-admin/options-permalink.php: strip "#", collapse
            // duplicate slashes, force exactly one leading slash.
            $normalized = preg_replace('#/+#', '/', '/' . str_replace('#', '', $structure));
            $normalized = preg_replace('#^/*#', '/', (string) $normalized);
            $normalized = (string) $normalized;

            preg_match_all('/%[^%\/]+%/', $normalized, $matches);
            $used = array_values(array_unique($matches[0]));

            $unknown = array_values(array_diff($used, self::PERMALINK_TAGS));
            if (!empty($unknown)) {
                return new \WP_REST_Response([
                    'error' => 'Unknown permalink tag(s): ' . implode(', ', $unknown),
                    'available_tags' => self::PERMALINK_TAGS,
                ], 400);
            }

            // Without a per-post tag every post resolves to the same URL and
            // the site loses its entire archive to a single page.
            $hasUnique = false;
            foreach (self::PERMALINK_UNIQUE_TAGS as $tag) {
                if (strpos($normalized, $tag) !== false) {
                    $hasUnique = true;
                    break;
                }
            }
            if (!$hasUnique) {
                return new \WP_REST_Response([
                    'error' => 'structure must contain ' . implode(' or ', self::PERMALINK_UNIQUE_TAGS)
                        . ' — without one, every post would share the same URL.',
                    'received' => $normalized,
                ], 400);
            }
        }

        global $wp_rewrite;
        if (!isset($wp_rewrite) || !is_object($wp_rewrite)) {
            return new \WP_REST_Response([
                'error' => 'Rewrite API is unavailable on this request.',
            ], 500);
        }

        $previous = (string) get_option('permalink_structure', '');

        // save_mod_rewrite_rules() / iis7_save_url_rewrite_rules() live in
        // wp-admin and are absent on a REST request. flush_rules() guards them
        // with function_exists, so without this include the .htaccess block is
        // silently skipped and Apache keeps serving the old rules.
        $misc = ABSPATH . 'wp-admin/includes/misc.php';
        if (file_exists($misc)) {
            require_once $misc;
        }

        $wp_rewrite->set_permalink_structure($normalized);
        $wp_rewrite->flush_rules(true);

        $current = (string) get_option('permalink_structure', '');

        return new \WP_REST_Response([
            'success' => true,
            'message' => $current === $previous
                ? 'Permalink structure unchanged; rewrite rules flushed.'
                : 'Permalink structure updated and rewrite rules flushed.',
            'previous_structure' => $previous,
            'structure' => $current,
            'is_plain' => $current === '',
            'sample_url' => $this->samplePermalinkUrl(),
        ], 200);
    }

    /**
     * A real permalink from the site, so the caller can see the change landed.
     */
    private function samplePermalinkUrl(): ?string
    {
        $posts = get_posts([
            'numberposts' => 1,
            'post_status' => 'publish',
            'post_type' => 'post',
            'suppress_filters' => false,
        ]);

        if (empty($posts)) {
            return null;
        }

        $link = get_permalink($posts[0]);

        return is_string($link) ? $link : null;
    }
}
